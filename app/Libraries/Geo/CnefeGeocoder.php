<?php

namespace App\Libraries\Geo;

use App\Models\GeoMunicipioModel;
use CodeIgniter\Database\BaseConnection;

/**
 * Geocoder pela base de endereços do IBGE (CNEFE), já carregada em
 * `geo_enderecos` pelo CnefeImporter. Não faz rede: é uma consulta ao banco.
 *
 * Existe porque o OpenStreetMap, em cidade pequena, não tem numeração de
 * porta, devolve um ponto só por rua e não conhece linha rural — e o cadastro
 * de origem (Simob) manda metade dos imóveis como "RUA X ESQUINA COM RUA Y",
 * sem número. O resultado eram dezenas de pinos empilhados na mesma esquina.
 *
 * A escada, do mais preciso para o menos:
 *   1. rua + número que existe na base ......... `numero`
 *   2. duas ruas (esquina) ..................... `esquina` — o par de endereços
 *      mais próximo entre as duas; só vale até LIMITE_ESQUINA_METROS
 *   3. rua + número que não existe na base ..... `rua` — no número vizinho
 *   4. só a rua ................................ `rua` — no endereço mais central
 *      dela, restrito ao bairro do imóvel quando a rua passa por ele (uma rua
 *      comprida atravessa três bairros; o meio dela pode ficar a 2 km)
 *   5. "LINHA X" que é uma localidade .......... `localidade`
 *   6. rua desconhecida, bairro conhecido ...... `bairro`
 *
 * Os degraus 4 a 6 devolvem um endereço REAL da base (o mais próximo da
 * média), nunca a média em si — a média de uma rua em curva cai no meio da
 * quadra.
 *
 * Cidade que ainda não foi importada: registra em `geo_municipios` como
 * pendente (é assim que o cron do importador fica sabendo dela) e devolve
 * null, para o próximo geocoder da cadeia responder enquanto isso.
 *
 * Fail-open como todo geocoder: nunca lança.
 */
class CnefeGeocoder implements GeocoderInterface
{
    /**
     * Duas ruas que "se cruzam" a mais que isto não se cruzam: ou o cadastro
     * citou uma rua paralela, ou o casamento de nome pegou a rua errada.
     * No catálogo real as esquinas verdadeiras ficam entre 14 e 80 m — a
     * distância é entre os dois ENDEREÇOS mais próximos, não entre os eixos
     * das ruas, e esquina com terreno baldio não tem endereço colado nela.
     */
    private const LIMITE_ESQUINA_METROS = 150;

    /** Abaixo disto dois nomes de rua são ruas diferentes, não a mesma com erro de digitação. */
    private const SIMILARIDADE_MINIMA = 0.85;

    /**
     * Grafia mais distante só é aceita quando a rua candidata passa pelo
     * bairro do imóvel — "GIOVANI BAICHELO" no cadastro é a "GIOVANE
     * BARICHELLO" da base (0,83), e as duas estão em Santa Rita. Sem o bairro
     * para confirmar, três letras de diferença são chute.
     */
    private const SIMILARIDADE_NO_BAIRRO = 0.75;

    /** "LINHA FÁTIMA" é a localidade Fátima, não uma eventual Rua Fátima na cidade. */
    private const NOME_RURAL = '/^(?:LINHA|LOCALIDADE|COMUNIDADE|DISTRITO)\b/iu';

    private GeoMunicipioModel $municipios;

    private BaseConnection $db;

    /** @var array<int, list<string>> ruas distintas do município — só carregadas quando a chave exata falha */
    private array $ruasDoMunicipio = [];

    public function __construct(?GeoMunicipioModel $municipios = null)
    {
        $this->municipios = $municipios ?? new GeoMunicipioModel();
        $this->db         = \Config\Database::connect();
    }

    public function geocode(array $endereco): ?array
    {
        try {
            return $this->resolver($endereco);
        } catch (\Throwable $e) {
            log_message('warning', '[CnefeGeocoder] Falha ao consultar: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * @return array{lat:float, lng:float, precisao:string}|null
     */
    private function resolver(array $endereco): ?array
    {
        $municipio = $this->municipios->garantir($endereco['cidade'] ?? null, $endereco['estado'] ?? null);

        if ($municipio === null || $municipio->status !== GeoMunicipioModel::STATUS_IMPORTADO) {
            return null;
        }

        $id     = (int) $municipio->id;
        $partes = EnderecoParser::parse($endereco['rua'] ?? null, $endereco['numero'] ?? null);
        $bairro = LogradouroKey::make((string) ($endereco['bairro'] ?? ''));
        $nomes  = $partes['ruas'];
        $numero = $partes['numero'];

        if (isset($nomes[0]) && preg_match(self::NOME_RURAL, $nomes[0]) === 1) {
            $ponto = $this->pontoDaLocalidade($id, LogradouroKey::make($nomes[0]));

            if ($ponto !== null) {
                return $this->resposta($ponto, GeoPrecisao::LOCALIDADE);
            }
        }

        $principal  = isset($nomes[0]) ? $this->acharRua($id, $nomes[0], $bairro) : null;
        $cruzamento = isset($nomes[1]) ? $this->acharRua($id, $nomes[1], $bairro) : null;

        if ($principal !== null && $numero !== null) {
            $ponto = $this->pontoDoNumero($id, $principal, $numero, $bairro);

            if ($ponto !== null) {
                return $this->resposta($ponto, GeoPrecisao::NUMERO);
            }
        }

        if ($principal !== null && $cruzamento !== null && $principal !== $cruzamento) {
            $ponto = $this->pontoDaEsquina($id, $principal, $cruzamento);

            if ($ponto !== null) {
                return $this->resposta($ponto, GeoPrecisao::ESQUINA);
            }
        }

        if ($principal !== null) {
            $ponto = ($numero !== null ? $this->pontoDoNumeroVizinho($id, $principal, $numero, $bairro) : null)
                ?? $this->pontoCentral($this->filtroDaRua($id, $principal, $bairro));

            if ($ponto !== null) {
                return $this->resposta($ponto, GeoPrecisao::RUA);
            }
        }

        // A rua do imóvel não existe na base, mas a que cruza com ela existe:
        // o imóvel está em algum ponto dela. O número não vale aqui — é da
        // outra rua.
        if ($cruzamento !== null) {
            $ponto = $this->pontoCentral($this->filtroDaRua($id, $cruzamento, $bairro));

            if ($ponto !== null) {
                return $this->resposta($ponto, GeoPrecisao::RUA);
            }
        }

        $ponto = $this->pontoDaLocalidade($id, $bairro);

        return $ponto === null ? null : $this->resposta($ponto, GeoPrecisao::BAIRRO);
    }

    // ------------------------------------------------------- nome da rua

    /**
     * Chave da rua como está na base, ou null se a cidade não tem essa rua.
     */
    private function acharRua(int $municipioId, string $nome, string $bairro, bool $tentarSemATerceira = true): ?string
    {
        $chave = LogradouroKey::make($nome);

        if ($chave === '') {
            return null;
        }

        if ($this->existe(['municipio_id' => $municipioId, 'logradouro_key' => $chave])) {
            return $chave;
        }

        if (! LogradouroKey::ehGenerica($chave)) {
            $parecida = $this->ruaParecida($municipioId, $chave, $bairro);

            if ($parecida !== null) {
                return $parecida;
            }
        }

        // "X ESQUINA COM ALMIRANTE TAMANDARE E SETE DE SETEMBRO": a terceira
        // rua vem colada na segunda. Só chega aqui depois de o nome inteiro
        // não existir — "Cosme e Damião", que é uma rua só, casa antes.
        if ($tentarSemATerceira && preg_match('/^(.+?)\s+E\s+\S/iu', $nome, $m) === 1) {
            return $this->acharRua($municipioId, $m[1], $bairro, false);
        }

        return null;
    }

    /**
     * A rua da base que é a mesma com outra grafia. Dois critérios, e nos dois
     * um empate entre candidatas é tratado como "não sei" — melhor cair para o
     * bairro do que escolher a rua errada com cara de certa.
     */
    private function ruaParecida(int $municipioId, string $chave, string $bairro): ?string
    {
        $ruas   = $this->ruas($municipioId);
        $achada = $this->porSemelhanca($chave, $ruas, self::SIMILARIDADE_MINIMA)
            ?? $this->porNomeAbreviado($chave, $ruas);

        if ($achada !== null || $bairro === '') {
            return $achada;
        }

        $candidata = $this->porSemelhanca($chave, $ruas, self::SIMILARIDADE_NO_BAIRRO);

        if ($candidata === null) {
            return null;
        }

        $passaPeloBairro = $this->existe([
            'municipio_id'   => $municipioId,
            'logradouro_key' => $candidata,
            'localidade_key' => $bairro,
        ]);

        return $passaPeloBairro ? $candidata : null;
    }

    /**
     * Erro de digitação: "JOHN KENNEDY" x "JOHN KENEDY", "LUDWING" x "LUDWIG".
     *
     * @param list<string> $ruas
     */
    private function porSemelhanca(string $chave, array $ruas, float $minimo): ?string
    {
        $tamanho = strlen($chave);
        $numeros = $this->numerosDe($chave);
        $melhor  = null;
        $nota    = 0.0;
        $empate  = false;

        foreach ($ruas as $rua) {
            $maior = max($tamanho, strlen($rua));

            // Diferença de tamanho maior que a tolerância já reprova: poupa o levenshtein.
            if (abs($tamanho - strlen($rua)) > $maior * (1 - $minimo)) {
                continue;
            }

            // "21 DE ABRIL" e "22 DE ABRIL" diferem em uma letra e são ruas
            // diferentes: número tem de bater exato.
            if ($this->numerosDe($rua) !== $numeros || LogradouroKey::ehGenerica($rua)) {
                continue;
            }

            $atual = 1 - levenshtein($chave, $rua) / $maior;

            if ($atual > $nota) {
                $melhor = $rua;
                $nota   = $atual;
                $empate = false;
            } elseif ($atual === $nota) {
                $empate = true;
            }
        }

        return $melhor !== null && $nota >= $minimo && ! $empate ? $melhor : null;
    }

    /**
     * O cadastro encurta nome de pessoa: "ZIMERMANN DOS SANTOS" é a "ZIMERMANN
     * MARQUES DOS SANTOS" da base, "ELZA B. BALBINOT" é a "ELZA BIASUS
     * BALBINOT". Vale quando primeiro e último nome batem, o que sobra aparece
     * na mesma ordem (inicial conta) e só UMA rua da cidade satisfaz.
     *
     * @param list<string> $ruas
     */
    private function porNomeAbreviado(string $chave, array $ruas): ?string
    {
        $curto = explode(' ', $chave);

        if (count($curto) < 2) {
            return null;
        }

        $achada = null;

        foreach ($ruas as $rua) {
            $longo = explode(' ', $rua);

            // Mesmo número de palavras também vale: "ELZA B. BALBINOT" tem as
            // três de "ELZA BIASUS BALBINOT", uma delas só com a inicial.
            if (count($longo) < count($curto) || $longo[0] !== $curto[0] || end($longo) !== end($curto)) {
                continue;
            }

            if (! $this->cabeEmOrdem($curto, $longo)) {
                continue;
            }

            if ($achada !== null) {
                return null;
            }

            $achada = $rua;
        }

        return $achada;
    }

    /**
     * @param list<string> $curto
     * @param list<string> $longo
     */
    private function cabeEmOrdem(array $curto, array $longo): bool
    {
        $posicao = 0;

        foreach ($curto as $palavra) {
            $achou = false;

            for (; $posicao < count($longo); $posicao++) {
                $candidata = $longo[$posicao];

                if ($candidata === $palavra || (strlen($palavra) === 1 && str_starts_with($candidata, $palavra))) {
                    $achou = true;
                    $posicao++;

                    break;
                }
            }

            if (! $achou) {
                return false;
            }
        }

        return true;
    }

    /** @return list<string> */
    private function numerosDe(string $chave): array
    {
        preg_match_all('/\d+/', $chave, $m);

        return $m[0];
    }

    /** @return list<string> */
    private function ruas(int $municipioId): array
    {
        return $this->ruasDoMunicipio[$municipioId] ??= array_column(
            $this->db->table('geo_enderecos')
                ->distinct()
                ->select('logradouro_key')
                ->where('municipio_id', $municipioId)
                ->get()->getResultArray(),
            'logradouro_key',
        );
    }

    // ------------------------------------------------------------ pontos

    /**
     * @return array{0:float, 1:float}|null
     */
    private function pontoDoNumero(int $municipioId, string $rua, int $numero, string $bairro): ?array
    {
        return $this->pontoCentral($this->filtroDaRua($municipioId, $rua, $bairro, ['numero' => $numero]));
    }

    /**
     * O número informado não está na base (casa nova, numeração trocada): fica
     * no número mais próximo da mesma rua. A numeração brasileira é métrica,
     * então número vizinho é casa vizinha.
     *
     * @return array{0:float, 1:float}|null
     */
    private function pontoDoNumeroVizinho(int $municipioId, string $rua, int $numero, string $bairro): ?array
    {
        $linha = $this->db->table('geo_enderecos')
            ->select('latitude, longitude')
            ->where($this->filtroDaRua($municipioId, $rua, $bairro))
            ->where('numero IS NOT NULL')
            // No empate de distância, o mesmo lado da rua (mesma paridade).
            ->orderBy('ABS(numero - ' . $numero . ')', 'ASC', false)
            ->orderBy('ABS(MOD(numero, 2) - ' . ($numero % 2) . ')', 'ASC', false)
            ->limit(1)
            ->get()->getRow();

        return $linha === null ? null : [(float) $linha->latitude, (float) $linha->longitude];
    }

    /**
     * Ponto médio do par de endereços mais próximo entre as duas ruas.
     *
     * @return array{0:float, 1:float}|null null quando as ruas não se encontram
     */
    private function pontoDaEsquina(int $municipioId, string $ruaA, string $ruaB): ?array
    {
        $par = $this->db->query(
            'SELECT a.latitude AS alat, a.longitude AS alng, b.latitude AS blat, b.longitude AS blng
               FROM geo_enderecos a
               JOIN geo_enderecos b ON b.municipio_id = a.municipio_id
              WHERE a.municipio_id = ? AND a.logradouro_key = ? AND b.logradouro_key = ?
              ORDER BY POWER(a.latitude - b.latitude, 2)
                     + POWER((a.longitude - b.longitude) * COS(RADIANS(a.latitude)), 2) ASC
              LIMIT 1',
            [$municipioId, $ruaA, $ruaB]
        )->getRow();

        if ($par === null) {
            return null;
        }

        $a = [(float) $par->alat, (float) $par->alng];
        $b = [(float) $par->blat, (float) $par->blng];

        if ($this->metros($a, $b) > self::LIMITE_ESQUINA_METROS) {
            return null;
        }

        return [($a[0] + $b[0]) / 2, ($a[1] + $b[1]) / 2];
    }

    /**
     * @return array{0:float, 1:float}|null
     */
    private function pontoDaLocalidade(int $municipioId, string $localidade): ?array
    {
        if ($localidade === '') {
            return null;
        }

        return $this->pontoCentral(['municipio_id' => $municipioId, 'localidade_key' => $localidade]);
    }

    /**
     * O endereço da base mais próximo da média dos que casam com o filtro.
     *
     * @param array<string, int|string> $filtro
     *
     * @return array{0:float, 1:float}|null
     */
    private function pontoCentral(array $filtro): ?array
    {
        $media = $this->db->table('geo_enderecos')
            ->select('AVG(latitude) AS lat, AVG(longitude) AS lng')
            ->where($filtro)
            ->get()->getRow();

        if ($media === null || $media->lat === null) {
            return null;
        }

        $lat = sprintf('%.7F', (float) $media->lat);
        $lng = sprintf('%.7F', (float) $media->lng);

        $linha = $this->db->table('geo_enderecos')
            ->select('latitude, longitude')
            ->where($filtro)
            ->orderBy("POWER(latitude - ({$lat}), 2) + POWER(longitude - ({$lng}), 2)", 'ASC', false)
            ->limit(1)
            ->get()->getRow();

        return $linha === null ? null : [(float) $linha->latitude, (float) $linha->longitude];
    }

    /**
     * Filtro da rua, já restrito ao bairro do imóvel quando a rua passa por
     * ele. Quando não passa (bairro com outro nome no cadastro), vale a rua
     * inteira — errar o trecho é melhor que não achar a rua.
     *
     * @param array<string, int|string> $extra
     *
     * @return array<string, int|string>
     */
    private function filtroDaRua(int $municipioId, string $rua, string $bairro, array $extra = []): array
    {
        $filtro = ['municipio_id' => $municipioId, 'logradouro_key' => $rua] + $extra;

        if ($bairro !== '' && $this->existe($filtro + ['localidade_key' => $bairro])) {
            $filtro['localidade_key'] = $bairro;
        }

        return $filtro;
    }

    /**
     * @param array<string, int|string> $filtro
     */
    private function existe(array $filtro): bool
    {
        return $this->db->table('geo_enderecos')->select('id')->where($filtro)->limit(1)->get()->getRow() !== null;
    }

    /**
     * @param array{0:float, 1:float} $a
     * @param array{0:float, 1:float} $b
     */
    private function metros(array $a, array $b): float
    {
        $porGrau = 111320.0;

        return hypot(
            ($a[0] - $b[0]) * $porGrau,
            ($a[1] - $b[1]) * $porGrau * cos(deg2rad($a[0])),
        );
    }

    /**
     * @param array{0:float, 1:float} $ponto
     *
     * @return array{lat:float, lng:float, precisao:string}
     */
    private function resposta(array $ponto, string $precisao): array
    {
        return ['lat' => $ponto[0], 'lng' => $ponto[1], 'precisao' => $precisao];
    }
}
