<?php

namespace App\Libraries\Geo;

use App\Libraries\Text\NeighborhoodName;

/**
 * Chave de comparação de um logradouro (ou localidade).
 *
 * A base do IBGE e o cadastro da imobiliária escrevem a mesma rua de jeitos
 * diferentes: "RUA MAL. FLORIANO" e "MARECHAL FLORIANO", "1º DE JANEIRO" e
 * "PRIMEIRO DE JANEIRO", "7 DE SETEMBRO" e "SETE DE SETEMBRO" (o próprio IBGE
 * usa as duas formas no mesmo município). Esta é a ÚNICA função que decide a
 * forma canônica, e roda dos dois lados — na importação e na consulta. Se um
 * lado normalizar diferente do outro, eles simplesmente deixam de se encontrar.
 *
 * O tipo da via sai da frente ("RUA", "AV.", "T."): o IBGE guarda o tipo em
 * coluna separada, e o cadastro de origem troca rua por avenida à vontade.
 */
final class LogradouroKey
{
    private const TIPOS = [
        'rua', 'r', 'avenida', 'av', 'travessa', 'trav', 'tv', 't', 'estrada', 'estr', 'est',
        'linha', 'rodovia', 'rod', 'servidao', 'beco', 'acesso', 'alameda', 'al', 'praca', 'pc',
        'largo', 'via', 'viela', 'entrada', 'saida', 'passagem',
    ];

    private const ABREVIACOES = [
        'mal'  => 'marechal', 'dr'   => 'doutor', 'dra'   => 'doutora', 'pe'   => 'padre',
        'alm'  => 'almirante', 'pref' => 'prefeito', 'ver'   => 'vereador', 'gen'  => 'general',
        'gal'  => 'general', 'cel'  => 'coronel', 'cap'   => 'capitao', 'ten'  => 'tenente',
        'sgt'  => 'sargento', 'sta'  => 'santa', 'sto'   => 'santo', 'prof' => 'professor',
        'profa' => 'professora', 'dep'  => 'deputado', 'gov'   => 'governador', 'pres' => 'presidente',
        'sen'  => 'senador', 'eng'  => 'engenheiro', 'brig'  => 'brigadeiro', 'visc' => 'visconde',
        'cons' => 'conselheiro', 'des'  => 'desembargador', 'min'   => 'ministro', 'mons' => 'monsenhor',
        'fr'   => 'frei',
    ];

    private const PREPOSICOES = ['de', 'da', 'do', 'das', 'dos', 'e'];

    private const UNIDADES = [
        'um' => 1, 'dois' => 2, 'tres' => 3, 'quatro' => 4, 'cinco' => 5,
        'seis' => 6, 'sete' => 7, 'oito' => 8, 'nove' => 9,
    ];

    private const DEZENAS = ['vinte' => 20, 'trinta' => 30];

    /** "um" fica de fora: sozinho é artigo, só vale como número em "vinte e um". */
    private const NUMEROS = [
        'primeiro' => 1, 'dois' => 2, 'tres' => 3, 'quatro' => 4, 'cinco' => 5, 'seis' => 6,
        'sete' => 7, 'oito' => 8, 'nove' => 9, 'dez' => 10, 'onze' => 11, 'doze' => 12,
        'treze' => 13, 'quatorze' => 14, 'catorze' => 14, 'quinze' => 15, 'dezesseis' => 16,
        'dezessete' => 17, 'dezoito' => 18, 'dezenove' => 19, 'vinte' => 20, 'trinta' => 30,
    ];

    /** Sem "i", "v" e "x" soltos: sozinhos são iniciais de nome, não numeral. */
    private const ROMANOS = [
        'ii' => 2, 'iii' => 3, 'iv' => 4, 'vi' => 6, 'vii' => 7, 'viii' => 8, 'ix' => 9,
        'xi' => 11, 'xii' => 12, 'xiii' => 13, 'xiv' => 14, 'xv' => 15, 'xvi' => 16,
        'xix' => 19, 'xx' => 20, 'xxi' => 21, 'xxiii' => 23, 'xxv' => 25, 'xxxi' => 31,
    ];

    public static function make(?string $nome): string
    {
        $texto = NeighborhoodName::key($nome);

        // "1º", "1°", "1ª" e o "1o" digitado com a letra viram só o número.
        $texto = preg_replace('/(\d+)\s*(?:[º°ª]|o\b)/u', '$1', $texto) ?? $texto;
        $texto = preg_replace('/[^a-z0-9 ]+/', ' ', $texto) ?? $texto;

        $palavras = preg_split('/\s+/', trim($texto), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        while (count($palavras) > 1 && in_array($palavras[0], self::TIPOS, true)) {
            array_shift($palavras);
        }

        // "D. PEDRO II". Só na frente: no meio do nome "D." é inicial.
        if (count($palavras) > 1 && $palavras[0] === 'd') {
            $palavras[0] = 'dom';
        }

        $palavras = array_values(array_filter(
            array_map(static fn (string $p): string => self::ABREVIACOES[$p] ?? $p, $palavras),
            static fn (string $p): bool => ! in_array($p, self::PREPOSICOES, true),
        ));

        return implode(' ', self::numerais($palavras));
    }

    /**
     * Nome que não identifica uma rua: "RUA A", "RUA 12", "RUA PROJETADA C",
     * "SEM DENOMINAÇÃO 3". Existe um desses em cada loteamento, então casar um
     * deles "por parecido" é quase garantia de pegar a rua errada — no
     * protótipo uma "RUA PROJETADA C" foi parar a 4 km do terreno.
     */
    public static function ehGenerica(string $chave): bool
    {
        return preg_match('/^(?:projetada|sem denomi\w*|sem nome)\b/', $chave) === 1
            || preg_match('/^(?:[a-z]|\d+)$/', $chave) === 1;
    }

    /**
     * @param list<string> $palavras
     *
     * @return list<string>
     */
    private static function numerais(array $palavras): array
    {
        $saida = [];
        $total = count($palavras);

        for ($i = 0; $i < $total; $i++) {
            $palavra = $palavras[$i];
            $proxima = $palavras[$i + 1] ?? null;

            // "vinte e um": a preposição já saiu, sobra "vinte um".
            if (isset(self::DEZENAS[$palavra]) && $proxima !== null && isset(self::UNIDADES[$proxima])) {
                $saida[] = (string) (self::DEZENAS[$palavra] + self::UNIDADES[$proxima]);
                $i++;

                continue;
            }

            $saida[] = (string) (self::NUMEROS[$palavra] ?? self::ROMANOS[$palavra] ?? $palavra);
        }

        return $saida;
    }
}
