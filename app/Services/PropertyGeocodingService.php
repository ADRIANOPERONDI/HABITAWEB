<?php

namespace App\Services;

use App\Libraries\Geo\GeocoderInterface;
use App\Libraries\Text\NeighborhoodName;
use CodeIgniter\Database\BaseConnection;

/**
 * Recalcula a coordenada de imóveis que já estão gravados.
 *
 * Dois chamadores: `spark imoveis:geocodificar` (o lote, com a sua própria
 * seleção de quem é suspeito) e `spark geo:importar-enderecos`, que ao terminar
 * de importar a base do IBGE de uma cidade reprocessa os imóveis dela — até
 * ali eles tinham sido resolvidos só pelo OpenStreetMap.
 *
 * Grava direto na tabela, sem passar por PropertyService: é manutenção de
 * coordenada, não edição do imóvel, e não deve disparar limite de plano,
 * moderação nem marcar a coordenada como "posta à mão".
 */
class PropertyGeocodingService
{
    public const ATUALIZADO    = 'atualizado';
    public const INALTERADO    = 'inalterado';
    public const SEM_RESULTADO = 'sem-resultado';
    public const FALHA         = 'falha';

    private GeocoderInterface $geocoder;

    private BaseConnection $db;

    public function __construct(?GeocoderInterface $geocoder = null)
    {
        $this->geocoder = $geocoder ?? service('geocoder');
        $this->db       = \Config\Database::connect();
    }

    /**
     * @param iterable<object> $imoveis linhas com id, rua, numero, bairro, cidade, estado,
     *                                  latitude, longitude e geo_precisao
     * @param callable(object, string, ?array): void|null $aoProcessar chamado a cada imóvel com o
     *                                  desfecho (constantes acima) e a coordenada nova, se houve
     *
     * @return array{atualizados: int, inalterados: int, sem_resultado: int, falhas: int}
     */
    public function geocodificar(iterable $imoveis, ?callable $aoProcessar = null): array
    {
        $totais = ['atualizados' => 0, 'inalterados' => 0, 'sem_resultado' => 0, 'falhas' => 0];

        foreach ($imoveis as $imovel) {
            $coordenadas = $this->geocoder->geocode([
                'rua'    => $imovel->rua,
                'numero' => $imovel->numero,
                'bairro' => $imovel->bairro,
                'cidade' => $imovel->cidade,
                'estado' => $imovel->estado,
            ]);

            if ($coordenadas === null) {
                $totais['sem_resultado']++;
                $aoProcessar && $aoProcessar($imovel, self::SEM_RESULTADO, null);

                continue;
            }

            $precisao = $coordenadas['precisao'] ?? null;
            $mesma    = $imovel->latitude !== null && $imovel->longitude !== null
                && abs((float) $imovel->latitude - $coordenadas['lat']) < 0.000001
                && abs((float) $imovel->longitude - $coordenadas['lng']) < 0.000001;

            if ($mesma && ($imovel->geo_precisao ?? null) === $precisao) {
                $totais['inalterados']++;
                $aoProcessar && $aoProcessar($imovel, self::INALTERADO, $coordenadas);

                continue;
            }

            // `coordenadas_manuais = false` de novo aqui: a imobiliária pode ter
            // arrastado o pino entre a seleção e esta linha.
            $gravou = $this->db->table('properties')
                ->where('id', $imovel->id)
                ->where('coordenadas_manuais', false)
                ->update([
                    'latitude'     => $coordenadas['lat'],
                    'longitude'    => $coordenadas['lng'],
                    'geo_precisao' => $precisao,
                ]);

            // Em produção o banco roda com DBDebug desligado: UPDATE recusado
            // devolve false em vez de lançar. Sem olhar o retorno, o comando
            // dizia "atualizado" para imóvel que continuava no mesmo lugar.
            if ($gravou === false) {
                $totais['falhas']++;
                log_message('error', '[PropertyGeocodingService] Falha ao gravar a coordenada do imóvel ' . $imovel->id . '.');
                $aoProcessar && $aoProcessar($imovel, self::FALHA, null);

                continue;
            }

            // Nenhuma linha afetada = o pino foi arrastado à mão no meio do lote.
            if ($this->db->affectedRows() === 0) {
                $totais['inalterados']++;
                $aoProcessar && $aoProcessar($imovel, self::INALTERADO, null);

                continue;
            }

            // Mesma coordenada com precisão nova (linha antiga, de antes da
            // coluna existir) não é pino que mudou de lugar.
            $desfecho = $mesma ? self::INALTERADO : self::ATUALIZADO;
            $totais[$mesma ? 'inalterados' : 'atualizados']++;
            $aoProcessar && $aoProcessar($imovel, $desfecho, $coordenadas);
        }

        if ($totais['atualizados'] > 0) {
            // Os pinos do mapa público ficam em cache; sem isto o conserto só
            // apareceria quando o cache vencesse.
            PublicPropertyVisibilityService::invalidateCaches();
        }

        return $totais;
    }

    /**
     * Cidades que têm imóvel cadastrado — o que `geo:importar-enderecos --todas`
     * usa para descobrir sozinho o que importar.
     *
     * `cidade` é texto livre: "São Miguel do Oeste" e "SAO MIGUEL DO OESTE" são
     * a mesma cidade e viram UMA entrada (a grafia do primeiro imóvel). Imóvel
     * sem UF de 2 letras fica de fora e é devolvido à parte: sem a UF não dá
     * para saber de qual das cidades homônimas se trata.
     *
     * @return array{cidades: list<array{cidade: string, uf: string, imoveis: int}>, sem_uf: list<string>}
     */
    public function cidadesComImoveis(): array
    {
        $consulta = $this->db->table('properties')
            ->select('cidade, estado, COUNT(*) AS total')
            ->where('deleted_at', null)
            ->where('cidade IS NOT NULL')
            ->where('TRIM(cidade) <>', '')
            ->groupBy('cidade, estado')
            ->orderBy('cidade', 'ASC')
            ->get();

        // Com DBDebug desligado (produção) uma consulta que falha devolve false.
        $linhas  = $consulta === false ? [] : $consulta->getResult();
        $cidades = [];
        $semUf   = [];

        foreach ($linhas as $linha) {
            $uf = strtoupper(trim((string) $linha->estado));

            if (preg_match('/^[A-Z]{2}$/', $uf) !== 1) {
                $semUf[NeighborhoodName::key($linha->cidade)] = trim((string) $linha->cidade);

                continue;
            }

            $chave = NeighborhoodName::key($linha->cidade) . '|' . $uf;

            $cidades[$chave] ??= ['cidade' => trim((string) $linha->cidade), 'uf' => $uf, 'imoveis' => 0];
            $cidades[$chave]['imoveis'] += (int) $linha->total;
        }

        return ['cidades' => array_values($cidades), 'sem_uf' => array_values($semUf)];
    }

    /**
     * Reprocessa os imóveis de uma cidade cuja coordenada veio de um geocoder.
     *
     * Só entram: os sem coordenada, os que já têm `geo_precisao` (foi um
     * geocoder que gravou) e os espelhos de integração (a origem nunca manda
     * coordenada, então a deles também é calculada). Fica de fora o imóvel
     * antigo, de cadastro próprio, com coordenada e sem precisão: não dá para
     * saber se foi digitada à mão antes de `coordenadas_manuais` existir, e
     * sobrescrevê-la num cron, sem ninguém olhando, seria perder a informação.
     * Para esses existe o lote manual, `imoveis:geocodificar --todos --dry-run`.
     *
     * @return array{atualizados: int, inalterados: int, sem_resultado: int, falhas: int}
     */
    public function reprocessarCidade(string $cidade, string $uf, int $limite = 5000): array
    {
        $chave = NeighborhoodName::key($cidade);
        $uf    = strtoupper(trim($uf));

        // `cidade` é texto: a comparação sem caixa/acento é feita aqui, sobre
        // os poucos valores distintos, em vez de depender de unaccent no banco.
        $grafias = [];

        foreach ($this->db->table('properties')->distinct()->select('cidade')
            ->where('deleted_at', null)->where('UPPER(estado)', $uf)->get()->getResult() as $linha) {
            if (NeighborhoodName::key($linha->cidade) === $chave) {
                $grafias[] = $linha->cidade;
            }
        }

        if ($grafias === []) {
            return ['atualizados' => 0, 'inalterados' => 0, 'sem_resultado' => 0, 'falhas' => 0];
        }

        $imoveis = $this->db->table('properties')
            ->select('id, rua, numero, bairro, cidade, estado, latitude, longitude, geo_precisao')
            ->where('deleted_at', null)
            ->where('coordenadas_manuais', false)
            ->where('UPPER(estado)', $uf)
            ->whereIn('cidade', $grafias)
            ->groupStart()
                ->where('latitude IS NULL')
                ->orWhere('geo_precisao IS NOT NULL')
                ->orWhere('EXISTS (SELECT 1 FROM property_external_refs r WHERE r.property_id = properties.id)', null, false)
            ->groupEnd()
            ->orderBy('id', 'ASC')
            ->limit($limite)
            ->get()->getResult();

        return $this->geocodificar($imoveis);
    }
}
