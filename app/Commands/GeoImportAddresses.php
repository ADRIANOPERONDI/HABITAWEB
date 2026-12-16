<?php

namespace App\Commands;

use App\Libraries\Geo\Cnefe\CnefeImporter;
use App\Models\GeoMunicipioModel;
use App\Services\PropertyGeocodingService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Importa a base de endereços do IBGE (CNEFE) de uma cidade.
 *
 * É o que dá ao geocoder número de porta, esquina e linha rural — coisas que
 * o OpenStreetMap não tem em cidade pequena. Sem a cidade importada o
 * CnefeGeocoder não responde nada e a geocodificação cai no Nominatim.
 *
 * Uso:
 *   php spark geo:importar-enderecos --todas                           # todas as cidades que têm imóvel cadastrado
 *   php spark geo:importar-enderecos --pendentes                       # cron: as cidades que o geocoder pediu
 *   php spark geo:importar-enderecos --cidade "Chapecó" --uf SC        # uma cidade, agora
 *   php spark geo:importar-enderecos --cidade "X" --uf SC --arquivo /caminho/4200000_X.zip
 *   php spark geo:importar-enderecos --cidade "Curitiba" --uf PR --max-mb 200
 *
 * `--pendentes` é seguro de rodar com frequência: cada cidade é reservada com
 * um UPDATE condicional (GeoMunicipioModel::reservar), então duas passadas não
 * baixam o mesmo arquivo, e a que falha só volta para a fila no dia seguinte.
 */
class GeoImportAddresses extends BaseCommand
{
    protected $group       = 'Portal';
    protected $name        = 'geo:importar-enderecos';
    protected $description = 'Importa a base de endereços do IBGE (CNEFE) usada na geocodificação.';
    protected $options     = [
        '--todas'     => 'Descobre as cidades pelos imóveis cadastrados e importa as que ainda faltam.',
        '--pendentes' => 'Importa as cidades que estão na fila (modo cron).',
        '--cidade'    => 'Nome da cidade.',
        '--uf'        => 'UF da cidade (2 letras).',
        '--arquivo'   => 'Zip do IBGE já baixado, em vez de buscar na rede.',
        '--limite'    => 'Máximo de cidades por execução no modo --pendentes (default 3).',
        '--max-mb'    => 'Tamanho máximo do zip a importar (default ' . CnefeImporter::MAX_MB_PADRAO . ').',
    ];

    public function run(array $params)
    {
        // Código novo com banco antigo (deploy sem `migrate`): sem esta checagem
        // o comando morria com "Call to a member function getFirstRow() on
        // bool", que não diz a ninguém o que fazer. `false` = sem cache: a
        // lista de tabelas em cache é justamente a de antes da migration.
        $db = \Config\Database::connect();

        if (! $db->tableExists('geo_municipios', false) || ! $db->tableExists('geo_enderecos', false)) {
            CLI::error('As tabelas da base de endereços ainda não existem. Rode `php spark migrate` e tente de novo.');

            return EXIT_ERROR;
        }

        $maxMb    = (int) ($this->valor($params, 'max-mb') ?? CnefeImporter::MAX_MB_PADRAO);
        $importer = $this->importer(max(1, $maxMb));

        if ($this->flag($params, 'todas')) {
            return $this->importarTodas($importer);
        }

        if ($this->flag($params, 'pendentes')) {
            return $this->importarFila($importer, (int) ($this->valor($params, 'limite') ?? 3));
        }

        $cidade = $this->valor($params, 'cidade');
        $uf     = $this->valor($params, 'uf');

        if ($cidade === null || $uf === null) {
            CLI::error('Informe --cidade e --uf, ou use --todas (todas as cidades com imóvel) ou --pendentes (fila do cron).');

            return EXIT_ERROR;
        }

        $arquivo   = $this->valor($params, 'arquivo');
        $resultado = $arquivo !== null
            ? $importer->importarArquivo($cidade, $uf, $arquivo)
            : $importer->importarCidade($cidade, $uf);

        $this->relatar($cidade . '/' . strtoupper($uf), $resultado);
        $this->reprocessar($cidade, $uf, $resultado);

        return $resultado['ok'] ? EXIT_SUCCESS : EXIT_ERROR;
    }

    /**
     * Ninguém digita cidade: o comando olha os imóveis cadastrados e importa a
     * base de cada cidade que ainda não tem. É o que se roda na implantação, e
     * de novo sempre que se quiser garantir que nada ficou para trás — cidade
     * já importada é pulada, então repetir não custa nada.
     *
     * O cron (--pendentes) não substitui isto: ele só conhece a cidade que o
     * geocoder pediu, e o geocoder não é chamado para imóvel que já tem
     * coordenada. Os imóveis que estavam empilhados antes da base existir só
     * saem do lugar por aqui.
     */
    private function importarTodas(CnefeImporter $importer): int
    {
        $levantamento = (new PropertyGeocodingService())->cidadesComImoveis();
        $municipios   = new GeoMunicipioModel();
        $importadas   = $prontas = $naoImportadas = 0;

        foreach ($levantamento['cidades'] as $item) {
            $rotulo = sprintf('%s/%s (%d imóvel(is))', $item['cidade'], $item['uf'], $item['imoveis']);
            $atual  = $municipios->localizar($item['cidade'], $item['uf']);

            if ($atual !== null && $atual->status === GeoMunicipioModel::STATUS_IMPORTADO) {
                $prontas++;
                CLI::write($rotulo . ': já importada.');

                continue;
            }

            $resultado = $importer->importarCidade($item['cidade'], $item['uf']);

            $this->relatar($rotulo, $resultado);
            $this->reprocessar($item['cidade'], $item['uf'], $resultado);

            $resultado['ok'] ? $importadas++ : $naoImportadas++;
        }

        if ($levantamento['sem_uf'] !== []) {
            CLI::write('');
            CLI::write(
                'Sem UF no cadastro do imóvel (não dá para saber qual cidade é): ' . implode(', ', $levantamento['sem_uf']),
                'yellow',
            );
        }

        CLI::write('');
        CLI::write(
            sprintf('%d cidade(s) importada(s) agora, %d já estavam prontas, %d não importada(s).', $importadas, $prontas, $naoImportadas),
            'yellow',
        );

        // Cidade grande demais ou que o IBGE não conhece não é falha do
        // comando: fica marcada em geo_municipios com o motivo.
        return EXIT_SUCCESS;
    }

    private function importarFila(CnefeImporter $importer, int $limite): int
    {
        $fila = (new GeoMunicipioModel())->fila($limite);

        if ($fila === []) {
            // No cron, fila vazia é o resultado esperado — não é erro.
            CLI::write('Nada a importar: nenhuma cidade na fila.', 'green');

            return EXIT_SUCCESS;
        }

        foreach ($fila as $municipio) {
            $resultado = $importer->importarCidade($municipio->cidade_key, $municipio->uf);

            $this->relatar($municipio->cidade_key . '/' . $municipio->uf, $resultado);
            $this->reprocessar($municipio->cidade_key, $municipio->uf, $resultado);
        }

        // Uma cidade que falhou não é falha do cron: ela fica marcada e volta
        // para a fila no dia seguinte.
        return EXIT_SUCCESS;
    }

    /**
     * @param array{ok: bool, status: string, total: int, mensagem: string} $resultado
     */
    private function relatar(string $rotulo, array $resultado): void
    {
        CLI::write(
            sprintf('%s: %s', $rotulo, $resultado['mensagem']),
            $resultado['ok'] ? 'green' : 'red',
        );
    }

    /**
     * A cidade acabou de ganhar número de porta, esquina e linha rural: os
     * imóveis dela que tinham sido resolvidos só pelo OpenStreetMap são
     * recalculados agora, em vez de ficarem empilhados até alguém rodar o lote.
     *
     * @param array{ok: bool, status: string, total: int, mensagem: string} $resultado
     */
    private function reprocessar(string $cidade, string $uf, array $resultado): void
    {
        if (! $resultado['ok']) {
            return;
        }

        $totais = (new PropertyGeocodingService())->reprocessarCidade($cidade, $uf);

        CLI::write(sprintf(
            '  imóveis reprocessados: %d atualizados, %d inalterados, %d sem resultado',
            $totais['atualizados'],
            $totais['inalterados'],
            $totais['sem_resultado'],
        ));

        if ($totais['falhas'] > 0) {
            CLI::error(sprintf('  %d imóvel(is) com falha ao gravar a coordenada — ver writable/logs.', $totais['falhas']));
        }
    }

    /**
     * Service para o teste do comando trocar por dublê: command() não deixa
     * injetar por construtor.
     */
    private function importer(int $maxMb): CnefeImporter
    {
        return service('cnefeImporter', $maxMb);
    }

    /** Lê das duas fontes — ver GeocodeProperties::flag(). */
    private function flag(array $params, string $nome): bool
    {
        return CLI::getOption($nome) !== null || array_key_exists($nome, $params);
    }

    private function valor(array $params, string $nome): ?string
    {
        $daCli = CLI::getOption($nome);

        if ($daCli !== null && $daCli !== true) {
            return (string) $daCli;
        }

        return isset($params[$nome]) && $params[$nome] !== true ? (string) $params[$nome] : null;
    }
}
