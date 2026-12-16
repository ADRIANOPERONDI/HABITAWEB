<?php

namespace App\Libraries\Geo\Cnefe;

use App\Libraries\Geo\LogradouroKey;
use App\Models\GeoMunicipioModel;
use CodeIgniter\Database\BaseConnection;

/**
 * Carrega para `geo_enderecos` o arquivo de um município do CNEFE — o Cadastro
 * Nacional de Endereços do IBGE (Censo 2022): um CSV zipado por cidade, com
 * cada endereço visitado e a coordenada dele.
 *
 * Só fica o que o geocoder consulta (rua, número, localidade, lat/lng). As
 * chaves passam por LogradouroKey, a mesma função que o CnefeGeocoder usa na
 * consulta.
 *
 * Três cuidados que vêm do próprio arquivo:
 *  - `NV_GEO_COORD` diz de onde saiu a coordenada. Níveis 1 a 3 são do
 *    endereço (original, ajustada para apartamentos no mesmo número, ou
 *    estimada); 4, 5 e 6 são da face de quadra, da localidade e do setor
 *    censitário — coordenada emprestada, que poria a casa no lugar errado.
 *  - `NUM_ENDERECO` = 0 é "sem número", não a casa zero.
 *  - um prédio aparece uma vez por apartamento, com a mesma coordenada. Sem
 *    deduplicar, o "ponto central da rua" seria puxado para o maior edifício.
 *
 * Nunca lança: uma cidade que falha fica marcada com o motivo e volta para a
 * fila depois, sem derrubar a rodada das outras.
 */
class CnefeImporter
{
    public const MAX_MB_PADRAO = 40;

    private const BASE_ARQUIVOS = 'https://ftp.ibge.gov.br/Cadastro_Nacional_de_Enderecos_para_Fins_Estatisticos/Censo_Demografico_2022/Arquivos_CNEFE/CSV/Municipio/';

    private const API_MUNICIPIOS = 'https://servicodados.ibge.gov.br/api/v1/localidades/estados/%s/municipios';

    private const USER_AGENT = 'Habitaweb-Geo/1.0';

    private const NIVEIS_DO_ENDERECO = ['1', '2', '3'];

    private const COLUNAS = [
        'NOM_TITULO_SEGLOGR', 'NOM_SEGLOGR', 'NUM_ENDERECO', 'DSC_LOCALIDADE',
        'LATITUDE', 'LONGITUDE', 'NV_GEO_COORD',
    ];

    private const LOTE = 1000;

    /**
     * Os apartamentos de um prédio vêm em linhas vizinhas, então basta lembrar
     * das últimas chaves — guardar todas custaria centenas de MB numa cidade
     * grande, só para pegar repetição que acontece a poucas linhas de distância.
     */
    private const JANELA_DE_DUPLICADOS = 50000;

    private const CACHE_MUNICIPIOS_SEGUNDOS = 60 * 60 * 24 * 30;

    private GeoMunicipioModel $municipios;

    private BaseConnection $db;

    public function __construct(?GeoMunicipioModel $municipios = null, private int $maxMb = self::MAX_MB_PADRAO)
    {
        $this->municipios = $municipios ?? new GeoMunicipioModel();
        $this->db         = \Config\Database::connect();
    }

    /**
     * Descobre o arquivo da cidade no IBGE, baixa e carrega.
     *
     * @return array{ok: bool, status: string, total: int, mensagem: string}
     */
    public function importarCidade(string $cidade, string $uf): array
    {
        $municipio = $this->municipios->garantir($cidade, $uf);

        if ($municipio === null) {
            return $this->resposta(false, GeoMunicipioModel::STATUS_ERRO, 0, 'Informe a cidade e a UF com 2 letras.');
        }

        if (! $this->municipios->reservar((int) $municipio->id)) {
            return $this->resposta(false, GeoMunicipioModel::STATUS_IMPORTANDO, 0, 'Já existe uma importação em andamento para esta cidade.');
        }

        $arquivo = null;

        try {
            $codigo = $this->codigoIbge($municipio->cidade_key, $municipio->uf);

            if ($codigo === null) {
                // `indisponivel`, não `erro`: a lista do IBGE respondeu e a
                // cidade não está nela — é nome digitado errado no cadastro, e
                // tentar de novo amanhã daria o mesmo resultado para sempre.
                return $this->encerrar($municipio, GeoMunicipioModel::STATUS_INDISPONIVEL, 'Município não encontrado na lista do IBGE para ' . $municipio->uf . '.');
            }

            $url = $this->urlDoArquivo($codigo, $municipio->uf);

            if ($url === null) {
                return $this->encerrar($municipio, GeoMunicipioModel::STATUS_ERRO, 'Arquivo do município ' . $codigo . ' não encontrado no IBGE.');
            }

            $limite = $this->maxMb * 1024 * 1024;

            if (($this->tamanhoRemoto($url) ?? 0) > $limite) {
                return $this->encerrar($municipio, GeoMunicipioModel::STATUS_INDISPONIVEL, $this->mensagemGrande());
            }

            $arquivo = $this->baixar($url, $codigo);

            if (filesize($arquivo) > $limite) {
                return $this->encerrar($municipio, GeoMunicipioModel::STATUS_INDISPONIVEL, $this->mensagemGrande());
            }

            return $this->carregar($municipio, $arquivo, $codigo);
        } catch (\Throwable $e) {
            return $this->encerrar($municipio, GeoMunicipioModel::STATUS_ERRO, $e->getMessage());
        } finally {
            if ($arquivo !== null && is_file($arquivo)) {
                @unlink($arquivo);
            }
        }
    }

    /**
     * Carrega um zip que já está em disco — para o operador que baixou o
     * arquivo à mão (cidade acima do teto, servidor sem saída para o IBGE) e
     * para os testes, que não tocam em rede.
     *
     * @return array{ok: bool, status: string, total: int, mensagem: string}
     */
    public function importarArquivo(string $cidade, string $uf, string $caminhoDoZip): array
    {
        $municipio = $this->municipios->garantir($cidade, $uf);

        if ($municipio === null) {
            return $this->resposta(false, GeoMunicipioModel::STATUS_ERRO, 0, 'Informe a cidade e a UF com 2 letras.');
        }

        if (! is_file($caminhoDoZip)) {
            return $this->resposta(false, GeoMunicipioModel::STATUS_ERRO, 0, 'Arquivo não encontrado: ' . $caminhoDoZip);
        }

        if (! $this->municipios->reservar((int) $municipio->id)) {
            return $this->resposta(false, GeoMunicipioModel::STATUS_IMPORTANDO, 0, 'Já existe uma importação em andamento para esta cidade.');
        }

        try {
            return $this->carregar($municipio, $caminhoDoZip, null);
        } catch (\Throwable $e) {
            return $this->encerrar($municipio, GeoMunicipioModel::STATUS_ERRO, $e->getMessage());
        }
    }

    /**
     * @return array{ok: bool, status: string, total: int, mensagem: string}
     */
    private function carregar(object $municipio, string $caminhoDoZip, ?int $codigo): array
    {
        $zip = new \ZipArchive();

        if ($zip->open($caminhoDoZip) !== true) {
            throw new \RuntimeException('Não foi possível abrir o zip do IBGE.');
        }

        // transStatus é uma flag da CONEXÃO e o rollback não a limpa: no modo
        // --pendentes várias cidades passam por este mesmo processo, e a falha
        // de uma faria a seguinte ser dada como erro com tudo gravado certo.
        $this->db->resetTransStatus();
        $this->db->transBegin();

        try {
            $stream = $this->abrirCsv($zip);
            $indice = $this->lerCabecalho($stream);

            $this->db->table('geo_enderecos')->where('municipio_id', $municipio->id)->delete();

            $total  = 0;
            $lote   = [];
            $vistos = [];

            while (($linha = fgetcsv($stream, null, ';', '"', '')) !== false) {
                $endereco = $this->endereco($linha, $indice);

                if ($endereco === null) {
                    continue;
                }

                $chave = implode('|', $endereco);

                if (isset($vistos[$chave])) {
                    continue;
                }

                if (count($vistos) >= self::JANELA_DE_DUPLICADOS) {
                    $vistos = [];
                }

                $vistos[$chave] = true;
                $lote[]         = ['municipio_id' => $municipio->id] + $endereco;

                if (count($lote) >= self::LOTE) {
                    $this->db->table('geo_enderecos')->insertBatch($lote);
                    $this->exigirGravacao();
                    $total += count($lote);
                    $lote = [];
                }
            }

            if ($lote !== []) {
                $this->db->table('geo_enderecos')->insertBatch($lote);
                $total += count($lote);
            }

            $this->exigirGravacao();

            fclose($stream);

            if ($total === 0) {
                throw new \RuntimeException('O arquivo do IBGE não trouxe nenhum endereço aproveitável.');
            }

            $agora = date('Y-m-d H:i:s');
            $dados = [
                'status'          => GeoMunicipioModel::STATUS_IMPORTADO,
                'total_enderecos' => $total,
                'importado_em'    => $agora,
                'ultimo_erro'     => null,
                'updated_at'      => $agora,
            ];

            if ($codigo !== null) {
                $dados['cod_ibge'] = $codigo;
            }

            $this->db->table('geo_municipios')->where('id', $municipio->id)->update($dados);
            $this->exigirGravacao();
            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();

            throw $e;
        } finally {
            $zip->close();
        }

        return $this->resposta(true, GeoMunicipioModel::STATUS_IMPORTADO, $total, $total . ' endereços importados.');
    }

    /**
     * Dentro de uma transação o CodeIgniter NÃO lança quando uma query falha
     * (nem com DBDebug ligado): devolve false e marca transStatus. Sem esta
     * conferência, um INSERT recusado pelo banco — disco cheio, conexão caída
     * — terminava em "N endereços importados" com a tabela vazia e a cidade
     * presa em `importando`.
     */
    private function exigirGravacao(): void
    {
        if ($this->db->transStatus() === false) {
            $erro = $this->db->error();

            throw new \RuntimeException(
                'O banco recusou a gravação dos endereços' . (($erro['message'] ?? '') !== '' ? ': ' . $erro['message'] : '.')
            );
        }
    }

    /**
     * @return resource
     */
    private function abrirCsv(\ZipArchive $zip)
    {
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $nome = (string) $zip->getNameIndex($i);

            if (str_ends_with(strtolower($nome), '.csv')) {
                $stream = $zip->getStream($nome);

                if ($stream !== false) {
                    return $stream;
                }
            }
        }

        throw new \RuntimeException('O zip do IBGE não contém um CSV.');
    }

    /**
     * @param resource $stream
     *
     * @return array<string, int> nome da coluna => posição
     */
    private function lerCabecalho($stream): array
    {
        $cabecalho = fgetcsv($stream, null, ';', '"', '');

        if (! is_array($cabecalho)) {
            throw new \RuntimeException('O CSV do IBGE está vazio.');
        }

        // BOM no começo do arquivo grudaria no nome da primeira coluna.
        $cabecalho[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $cabecalho[0]);
        $indice       = array_flip(array_map(static fn ($c): string => strtoupper(trim((string) $c)), $cabecalho));

        foreach (self::COLUNAS as $coluna) {
            if (! isset($indice[$coluna])) {
                throw new \RuntimeException('Formato inesperado do CSV do IBGE: falta a coluna ' . $coluna . '.');
            }
        }

        return $indice;
    }

    /**
     * @param list<?string>      $linha
     * @param array<string, int> $indice
     *
     * @return array{logradouro_key: string, numero: ?int, localidade_key: string, latitude: string, longitude: string}|null
     */
    private function endereco(array $linha, array $indice): ?array
    {
        $campo = static fn (string $coluna): string => trim((string) ($linha[$indice[$coluna]] ?? ''));

        if (! in_array($campo('NV_GEO_COORD'), self::NIVEIS_DO_ENDERECO, true)) {
            return null;
        }

        $latitude  = (float) $campo('LATITUDE');
        $longitude = (float) $campo('LONGITUDE');

        if ($latitude === 0.0 || $longitude === 0.0 || abs($latitude) > 90 || abs($longitude) > 180) {
            return null;
        }

        $logradouro = LogradouroKey::make($campo('NOM_TITULO_SEGLOGR') . ' ' . $campo('NOM_SEGLOGR'));

        if ($logradouro === '') {
            return null;
        }

        $numero = (int) $campo('NUM_ENDERECO');

        return [
            'logradouro_key' => mb_substr($logradouro, 0, 160),
            'numero'         => $numero > 0 ? $numero : null,
            'localidade_key' => mb_substr(LogradouroKey::make($campo('DSC_LOCALIDADE')), 0, 120),
            'latitude'       => number_format($latitude, 7, '.', ''),
            'longitude'      => number_format($longitude, 7, '.', ''),
        ];
    }

    /**
     * O geocoder só conhece nome e UF; o arquivo do IBGE é nomeado pelo código
     * de 7 dígitos do município.
     */
    private function codigoIbge(string $cidadeKey, string $uf): ?int
    {
        $cacheKey = 'ibge_municipios_' . strtolower($uf);
        $mapa     = cache($cacheKey);

        if (! is_array($mapa)) {
            $corpo = $this->buscar(sprintf(self::API_MUNICIPIOS, $uf));
            $lista = $corpo === null ? null : json_decode($corpo, true);

            if (! is_array($lista) || $lista === []) {
                throw new \RuntimeException('Não foi possível consultar a lista de municípios do IBGE.');
            }

            $mapa = [];

            foreach ($lista as $item) {
                if (is_array($item) && isset($item['id'], $item['nome'])) {
                    $mapa[GeoMunicipioModel::chaveCidade((string) $item['nome'])] = (int) $item['id'];
                }
            }

            cache()->save($cacheKey, $mapa, self::CACHE_MUNICIPIOS_SEGUNDOS);
        }

        return $mapa[$cidadeKey] ?? null;
    }

    private function urlDoArquivo(int $codigo, string $uf): ?string
    {
        $pasta = self::BASE_ARQUIVOS . substr((string) $codigo, 0, 2) . '_' . $uf . '/';
        $html  = $this->buscar($pasta);

        if ($html === null || preg_match('/href="(' . $codigo . '_[A-Za-z0-9_\-]+\.zip)"/', $html, $m) !== 1) {
            return null;
        }

        return $pasta . $m[1];
    }

    private function mensagemGrande(): string
    {
        return 'Arquivo do IBGE acima de ' . $this->maxMb . ' MB. Importe à mão com --max-mb maior se quiser esta cidade.';
    }

    /**
     * @return array{ok: bool, status: string, total: int, mensagem: string}
     */
    private function encerrar(object $municipio, string $status, string $mensagem): array
    {
        $agora = date('Y-m-d H:i:s');

        $this->db->table('geo_municipios')->where('id', $municipio->id)->update([
            'status'      => $status,
            'ultimo_erro' => mb_substr($mensagem, 0, 500),
            'tentado_em'  => $agora,
            'updated_at'  => $agora,
        ]);

        log_message('warning', '[CnefeImporter] ' . $municipio->cidade_key . '/' . $municipio->uf . ': ' . $mensagem);

        return $this->resposta(false, $status, 0, $mensagem);
    }

    /**
     * @return array{ok: bool, status: string, total: int, mensagem: string}
     */
    private function resposta(bool $ok, string $status, int $total, string $mensagem): array
    {
        return ['ok' => $ok, 'status' => $status, 'total' => $total, 'mensagem' => $mensagem];
    }

    // ------------------------------------------------------------------ rede
    // Protected e isolados para o teste trocar por respostas roteirizadas,
    // sem tocar em socket (mesmo padrão de NominatimGeocoder::consultar()).

    protected function buscar(string $url): ?string
    {
        $response = \Config\Services::curlrequest([
            'timeout'     => 20,
            'http_errors' => false,
        ])->get($url, ['headers' => ['User-Agent' => self::USER_AGENT]]);

        return $response->getStatusCode() === 200 ? (string) $response->getBody() : null;
    }

    protected function tamanhoRemoto(string $url): ?int
    {
        $response = \Config\Services::curlrequest([
            'timeout'     => 20,
            'http_errors' => false,
        ])->request('HEAD', $url, ['headers' => ['User-Agent' => self::USER_AGENT]]);

        $tamanho = $response->getHeaderLine('Content-Length');

        return $response->getStatusCode() === 200 && ctype_digit($tamanho) ? (int) $tamanho : null;
    }

    /**
     * Baixa direto para o disco: o arquivo de uma cidade média tem dezenas de
     * MB, e passar pelo corpo de uma resposta em memória estouraria o limite.
     *
     * @return string caminho do zip baixado
     */
    protected function baixar(string $url, int $codigo): string
    {
        $pasta = WRITEPATH . 'geo';

        if (! is_dir($pasta) && ! mkdir($pasta, 0775, true) && ! is_dir($pasta)) {
            throw new \RuntimeException('Não foi possível criar a pasta ' . $pasta . '.');
        }

        $destino = $pasta . '/' . $codigo . '.zip';
        $arquivo = fopen($destino, 'wb');

        if ($arquivo === false) {
            throw new \RuntimeException('Não foi possível gravar em ' . $destino . '.');
        }

        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_FILE           => $arquivo,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT        => 900,
            CURLOPT_FAILONERROR    => true,
            CURLOPT_USERAGENT      => self::USER_AGENT,
            CURLOPT_MAXFILESIZE    => $this->maxMb * 1024 * 1024,
        ]);

        $ok   = curl_exec($curl);
        $erro = curl_error($curl);
        fclose($arquivo);

        if ($ok === false) {
            @unlink($destino);

            throw new \RuntimeException('Falha ao baixar o arquivo do IBGE: ' . $erro);
        }

        return $destino;
    }
}
