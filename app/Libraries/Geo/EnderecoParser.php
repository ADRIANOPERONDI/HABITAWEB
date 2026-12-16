<?php

namespace App\Libraries\Geo;

/**
 * Separa o que o cadastro de origem mistura no campo de rua.
 *
 * O Simob grava a esquina, o apartamento e o box dentro do nome da rua —
 * "RUA LA SALLE, ESQUINA COM A RUA MARQUES DO HERVAL - APTO 2301 | BOX 41" —
 * e quase nunca informa número: no catálogo que motivou isto, metade dos
 * imóveis vinha como esquina e só 1 em 10 tinha número de porta. A esquina é
 * a informação mais precisa que esses anúncios têm, e era jogada fora: o
 * geocoder ficava só com a primeira rua e todo imóvel daquela rua caía no
 * mesmo ponto.
 *
 * Aqui não há I/O nem conhecimento de provedor. Devolve os nomes como vieram
 * (com "RUA"/"AVENIDA" na frente, que ajuda o Nominatim); quem precisa comparar
 * com a base do IBGE passa o nome por LogradouroKey.
 *
 * A terceira rua de "X ESQUINA COM Y E Z" NÃO é separada aqui: "E" também
 * existe dentro de nome de rua ("Cosme e Damião"), e só quem tem a lista de
 * ruas da cidade sabe distinguir — isso fica no CnefeGeocoder.
 */
final class EnderecoParser
{
    /** Onde o logradouro acaba e começa a descrição livre (apto, box, torre, lote). */
    private const INICIO_DA_DESCRICAO = [
        '/\s[-–—]\s/u',
        '/\|/u',
        '/\bN[º°]\b/iu',
    ];

    /** ESQUINA, ESQUINAS, ESQ., e o "ESQINAS" que aparece digitado errado no catálogo. */
    private const ESQUINA = 'ESQ(?:UINAS?|INAS?|\.)?';

    private const TIPO_DE_VIA = '(?:RUAS?|AVENIDAS?|AV\.?|TRAVESSAS?|ESTRADAS?|RODOVIAS?)';

    /** O que sobra nas pontas depois de cortar: vírgula, traço, barra. */
    private const APARAS = " \t\n\r\0\x0B,.;-–—|";

    /**
     * No campo `numero` o Simob também guarda lote, sala e apartamento. Nada
     * disso é número de porta, e tratar "LOTE 68" como o 68 da rua posicionaria
     * o terreno na casa de outra pessoa.
     */
    private const NAO_E_NUMERO_DE_PORTA = '/\b(?:LOTES?|LT|QUADRA|QD|SALAS?|APTO?S?|AP|APARTAMENTO|BOX|LOJA|KM|CASA|BLOCO|TORRE|GLEBA|CH[AÁ]CARA|FUNDOS)\b/iu';

    /**
     * @return array{ruas: list<string>, numero: ?int} `ruas` tem 0, 1 ou 2 nomes — dois quando é esquina
     */
    public static function parse(?string $rua, ?string $numero = null): array
    {
        return [
            'ruas'   => self::ruas((string) $rua),
            'numero' => self::numeroDePorta($numero),
        ];
    }

    /**
     * @return list<string> o logradouro, e a rua que cruza com ele quando o endereço é uma esquina
     */
    public static function ruas(string $rua): array
    {
        $texto = trim(preg_replace('/\s+/u', ' ', $rua) ?? '');

        if ($texto === '') {
            return [];
        }

        // "RUA X - ESQUINA COM RUA Y": aqui o traço separa as duas ruas, não
        // abre a descrição. Sem isto o corte abaixo levaria a esquina junto.
        $texto = preg_replace('/\s[-–—]\s+(?=' . self::ESQUINA . '\s)/iu', ' ', $texto) ?? $texto;

        $texto = self::semDescricao($texto);

        $ruas = [];

        foreach (self::separarEsquina($texto) as $parte) {
            $parte = trim($parte, self::APARAS);

            if ($parte !== '') {
                $ruas[] = $parte;
            }
        }

        return array_slice($ruas, 0, 2);
    }

    /**
     * Número de porta, ou null quando o campo está vazio, é "S/N" ou guarda
     * outra coisa (lote, sala, apartamento).
     */
    public static function numeroDePorta(?string $numero): ?int
    {
        $texto = trim((string) $numero);

        if ($texto === '' || preg_match(self::NAO_E_NUMERO_DE_PORTA, $texto) === 1) {
            return null;
        }

        // "N° 04", "Nº 123", "No. 5", "Nro 7".
        $texto = preg_replace('/^N(?:[º°o]|RO|[UÚ]MERO)?\.?\s*(?=\d)/iu', '', $texto) ?? $texto;

        if (preg_match('/^(\d{1,6})(?!\d)/', $texto, $m) !== 1) {
            return null;
        }

        $valor = (int) $m[1];

        return $valor > 0 ? $valor : null;
    }

    private static function semDescricao(string $texto): string
    {
        $corte = strlen($texto);

        foreach (self::INICIO_DA_DESCRICAO as $padrao) {
            if (preg_match($padrao, $texto, $m, PREG_OFFSET_CAPTURE) === 1 && $m[0][1] < $corte) {
                $corte = $m[0][1];
            }
        }

        // Offsets do preg são em bytes e o corte também: substr, não mb_substr.
        return substr($texto, 0, $corte);
    }

    /**
     * @return list<string>
     */
    private static function separarEsquina(string $texto): array
    {
        // "ESQUINA DAS RUAS X COM (RUA) Y", "ESQUINA DA RUA X COM Y".
        $prefixo = '/^' . self::ESQUINA . '\s+(?:D[AEO]S?\s+)?(?:' . self::TIPO_DE_VIA . '\s+)?/iu';

        if (preg_match($prefixo, $texto) === 1) {
            $resto = preg_replace($prefixo, '', $texto) ?? $texto;

            return preg_split('/\s+COM\s+(?:AS?\s+)?/iu', $resto, 2) ?: [$resto];
        }

        // "X ESQUINA COM (A) RUA Y", "X, ESQUINA COM Y", "X ESQ. Y".
        $meio   = '/[\s,]+' . self::ESQUINA . '(?:\s+COM)?(?:\s+AS?(?=\s))?(?:\s+|$)/iu';
        $partes = preg_split($meio, $texto, 2);

        if (is_array($partes) && count($partes) === 2) {
            return $partes;
        }

        // "X COM (A) RUA Y", sem a palavra esquina. Só quando o que vem depois
        // é claramente outra via: "COM" solto pode ser parte de um nome.
        $partes = preg_split('/\s+COM\s+(?:AS?\s+)?(?=' . self::TIPO_DE_VIA . '\s)/iu', $texto, 2);

        return is_array($partes) && count($partes) === 2 ? $partes : [$texto];
    }
}
