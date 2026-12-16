<?php

namespace Tests\Feature;

use App\Libraries\Geo\ChainGeocoder;
use App\Libraries\Geo\Cnefe\CnefeImporter;
use App\Libraries\Geo\CnefeGeocoder;
use App\Models\GeoMunicipioModel;
use App\Models\PropertyModel;
use CodeIgniter\Test\StreamFilterTrait;
use Config\Services;
use Tests\Support\Factories\TenantFactory;
use Tests\Support\HabitawebTestCase;

/**
 * Importação da base de endereços do IBGE (CNEFE).
 *
 * A fixture é um recorte do arquivo público de São Miguel do Oeste: 102 linhas
 * reais escolhidas para cobrir o que o importador precisa decidir — um prédio
 * repetido por apartamento, uma coordenada emprestada da localidade (nível 5)
 * e endereços sem número. Nenhum teste toca em rede.
 *
 * @internal
 */
final class CnefeImporterTest extends HabitawebTestCase
{
    use StreamFilterTrait;

    private const FIXTURE = SUPPORTPATH . 'fixtures/cnefe/4217204_SAO_MIGUEL_DO_OESTE.zip';

    /** @var list<string> */
    private array $temporarios = [];

    private ?int $contaId = null;

    protected function setUp(): void
    {
        parent::setUp();
        cache()->delete('ibge_municipios_sc');
    }

    protected function tearDown(): void
    {
        foreach ($this->temporarios as $arquivo) {
            if (is_file($arquivo)) {
                unlink($arquivo);
            }
        }

        cache()->delete('ibge_municipios_sc');
        parent::tearDown();
    }

    private function criarImovel(string $cidade, ?string $uf): int
    {
        $this->contaId ??= (int) (new TenantFactory())->create()['account']->id;

        $id = (int) (new PropertyModel())->insert([
            'account_id'   => $this->contaId,
            'titulo'       => 'Imóvel ' . bin2hex(random_bytes(3)),
            'tipo_negocio' => 'VENDA',
            'tipo_imovel'  => 'casa',
            'rua'          => 'RUA LA SALLE',
            'bairro'       => 'Centro',
            'cidade'       => $cidade,
            'estado'       => $uf,
            'status'       => 'ACTIVE',
            'preco'        => 300000,
        ], true);

        // Dentro da transação do teste um INSERT recusado não lança: sem esta
        // conferência a falha só apareceria adiante, como erro de outra coisa.
        $this->assertGreaterThan(0, $id, 'o imóvel do cenário não foi gravado');

        return $id;
    }

    private function municipio(): ?object
    {
        return (new GeoMunicipioModel())->localizar('São Miguel do Oeste', 'SC');
    }

    private function enderecos(string $logradouroKey): array
    {
        return db_connect()->table('geo_enderecos')
            ->where('municipio_id', $this->municipio()->id)
            ->where('logradouro_key', $logradouroKey)
            ->get()->getResult();
    }

    private function zipCom(string $nomeInterno, string $conteudo): string
    {
        $caminho             = tempnam(sys_get_temp_dir(), 'cnefe') . '.zip';
        $this->temporarios[] = $caminho;

        $zip = new \ZipArchive();
        $zip->open($caminho, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString($nomeInterno, $conteudo);
        $zip->close();

        return $caminho;
    }

    public function testImportaOArquivoERegistraACidade(): void
    {
        $resultado = (new CnefeImporter())->importarArquivo('São Miguel do Oeste', 'SC', self::FIXTURE);

        $this->assertTrue($resultado['ok'], $resultado['mensagem']);

        $municipio = $this->municipio();
        $this->assertSame(GeoMunicipioModel::STATUS_IMPORTADO, $municipio->status);
        $this->assertSame($resultado['total'], (int) $municipio->total_enderecos);
        $this->assertNotNull($municipio->importado_em);
        $this->assertSame(
            $resultado['total'],
            db_connect()->table('geo_enderecos')->where('municipio_id', $municipio->id)->countAllResults(),
        );
    }

    /**
     * Título e nome vêm em colunas separadas no IBGE ("ALMIRANTE" | "TAMANDARE")
     * e a chave tem de sair igual à que o cadastro da imobiliária gera.
     */
    public function testChavesSaemNaFormaQueAConsultaUsa(): void
    {
        (new CnefeImporter())->importarArquivo('São Miguel do Oeste', 'SC', self::FIXTURE);

        $tamandare = $this->enderecos('almirante tamandare');
        $this->assertNotEmpty($tamandare);
        $this->assertContains('centro', array_column($tamandare, 'localidade_key'));

        // "PRIMEIRO DE JANEIRO" no IBGE, "1º DE JANEIRO" no cadastro.
        $this->assertNotEmpty($this->enderecos('1 janeiro'));
        $this->assertNotEmpty($this->enderecos('marechal floriano'));
    }

    /**
     * O prédio da John Kenedy 900 aparece uma vez por apartamento, todos na
     * mesma coordenada. Sem deduplicar, o "meio da rua" seria puxado para ele.
     */
    public function testPredioRepetidoPorApartamentoViraUmEnderecoSo(): void
    {
        (new CnefeImporter())->importarArquivo('São Miguel do Oeste', 'SC', self::FIXTURE);

        $predio = array_filter(
            $this->enderecos('john kenedy'),
            static fn (object $e): bool => (int) $e->numero === 900,
        );

        $this->assertCount(1, $predio);
    }

    /** Nível 5 = coordenada da localidade, não do endereço: poria a casa no lugar errado. */
    public function testDescartaCoordenadaEmprestadaDaLocalidade(): void
    {
        (new CnefeImporter())->importarArquivo('São Miguel do Oeste', 'SC', self::FIXTURE);

        $this->assertSame([], $this->enderecos('canela gaucha para gramado'));
    }

    /** NUM_ENDERECO = 0 é "sem número", não a casa zero. */
    public function testEnderecoSemNumeroFicaComNumeroNulo(): void
    {
        (new CnefeImporter())->importarArquivo('São Miguel do Oeste', 'SC', self::FIXTURE);

        $rural = $this->enderecos('7 setembro a sao miguel');
        $this->assertNotEmpty($rural);

        foreach ($rural as $endereco) {
            $this->assertNull($endereco->numero);
            $this->assertSame('nereu ramos', $endereco->localidade_key);
        }
    }

    public function testReimportarSubstituiEmVezDeDuplicar(): void
    {
        $importer = new CnefeImporter();
        $primeira = $importer->importarArquivo('São Miguel do Oeste', 'SC', self::FIXTURE);
        $segunda  = $importer->importarArquivo('São Miguel do Oeste', 'SC', self::FIXTURE);

        $this->assertTrue($segunda['ok'], $segunda['mensagem']);
        $this->assertSame($primeira['total'], $segunda['total']);
        $this->assertSame(
            $primeira['total'],
            db_connect()->table('geo_enderecos')->where('municipio_id', $this->municipio()->id)->countAllResults(),
        );
    }

    public function testArquivoInexistenteNaoMexeNaCidade(): void
    {
        $resultado = (new CnefeImporter())->importarArquivo('São Miguel do Oeste', 'SC', '/nao/existe.zip');

        $this->assertFalse($resultado['ok']);
        $this->assertSame(GeoMunicipioModel::STATUS_PENDENTE, $this->municipio()->status);
    }

    public function testZipSemCsvMarcaErroComOMotivo(): void
    {
        $resultado = (new CnefeImporter())->importarArquivo(
            'São Miguel do Oeste',
            'SC',
            $this->zipCom('leia-me.txt', 'nada aqui'),
        );

        $this->assertFalse($resultado['ok']);

        $municipio = $this->municipio();
        $this->assertSame(GeoMunicipioModel::STATUS_ERRO, $municipio->status);
        $this->assertStringContainsString('CSV', (string) $municipio->ultimo_erro);
    }

    /** O IBGE mudar o layout não pode virar importação silenciosa de lixo. */
    public function testCsvSemColunaEsperadaMarcaErro(): void
    {
        $resultado = (new CnefeImporter())->importarArquivo(
            'São Miguel do Oeste',
            'SC',
            $this->zipCom('x.csv', "COD;NOME\n1;RUA A\n"),
        );

        $this->assertFalse($resultado['ok']);
        $this->assertStringContainsString('falta a coluna', $resultado['mensagem']);
        $this->assertSame(GeoMunicipioModel::STATUS_ERRO, $this->municipio()->status);
    }

    /**
     * Dentro de uma transação o CodeIgniter NÃO lança quando uma query falha:
     * devolve false e marca transStatus. Sem conferir isso, um INSERT recusado
     * pelo banco (disco cheio, conexão caída, constraint) era relatado como
     * "N endereços importados" com a tabela vazia.
     *
     * A constraint abaixo é só o jeito de fazer o INSERT falhar com o DELETE
     * anterior passando; DDL é transacional no Postgres e some no rollback.
     */
    public function testFalhaAoGravarNaoERelatadaComoSucesso(): void
    {
        db_connect()->query('ALTER TABLE geo_enderecos ADD CONSTRAINT ck_teste_falha CHECK (latitude > 0)');

        $resultado = (new CnefeImporter())->importarArquivo('São Miguel do Oeste', 'SC', self::FIXTURE);

        $this->assertFalse($resultado['ok'], 'importação que não gravou nada foi relatada como sucesso');
        $this->assertSame(GeoMunicipioModel::STATUS_ERRO, $resultado['status']);
        $this->assertSame(0, $resultado['total']);
    }

    /**
     * transStatus é uma flag da CONEXÃO e o rollback não a limpa. No modo
     * --pendentes várias cidades passam pelo mesmo processo: a falha de uma
     * não pode fazer a seguinte, que gravou tudo certo, ser dada como erro.
     */
    public function testFalhaAnteriorNaConexaoNaoContaminaAProximaImportacao(): void
    {
        $db = db_connect();
        $db->transBegin();
        $db->query('SELECT * FROM tabela_que_nao_existe_de_proposito');
        // A query quebrada aborta a transação do Postgres: volta ao ponto
        // anterior para o teste poder continuar usando a conexão.
        $db->transRollback();
        $db->query('ROLLBACK');
        $db->query('BEGIN');
        $this->assertFalse($db->transStatus(), 'pré-condição: a flag ficou grudada na conexão');

        $resultado = (new CnefeImporter())->importarArquivo('São Miguel do Oeste', 'SC', self::FIXTURE);

        $this->assertTrue($resultado['ok'], $resultado['mensagem']);
    }

    public function testImportacaoEmAndamentoNaoEAtropelada(): void
    {
        $municipios = new GeoMunicipioModel();
        $municipio  = $municipios->garantir('São Miguel do Oeste', 'SC');
        $this->assertTrue($municipios->reservar((int) $municipio->id));

        $resultado = (new CnefeImporter())->importarArquivo('São Miguel do Oeste', 'SC', self::FIXTURE);

        $this->assertFalse($resultado['ok']);
        $this->assertSame(GeoMunicipioModel::STATUS_IMPORTANDO, $resultado['status']);
    }

    public function testSemUfNaoRegistraCidade(): void
    {
        $resultado = (new CnefeImporter())->importarArquivo('São Miguel do Oeste', '', self::FIXTURE);

        $this->assertFalse($resultado['ok']);
        $this->assertSame(0, (new GeoMunicipioModel())->countAllResults());
    }

    // ------------------------------------------------------------------ rede

    public function testImportarCidadeDescobreOCodigoBaixaECarrega(): void
    {
        $importer  = new CnefeImporterSemRede(self::FIXTURE);
        $resultado = $importer->importarCidade('SÃO MIGUEL DO OESTE', 'sc');

        $this->assertTrue($resultado['ok'], $resultado['mensagem']);
        $this->assertSame(4217204, (int) $this->municipio()->cod_ibge);
        $this->assertStringEndsWith('/42_SC/4217204_SAO_MIGUEL_DO_OESTE.zip', $importer->baixado);
        $this->assertFileDoesNotExist($importer->copia, 'o zip baixado tem de ser apagado depois de carregar');
    }

    /**
     * Nome de cidade digitado errado no cadastro: a lista do IBGE respondeu e
     * a cidade não está nela. Não volta para a fila — amanhã daria no mesmo.
     */
    public function testCidadeQueOIbgeNaoConheceSaiDaFila(): void
    {
        $resultado = (new CnefeImporterSemRede(self::FIXTURE))->importarCidade('Cidade Que Não Existe', 'SC');

        $this->assertFalse($resultado['ok']);

        $municipio = (new GeoMunicipioModel())->localizar('Cidade Que Não Existe', 'SC');
        $this->assertSame(GeoMunicipioModel::STATUS_INDISPONIVEL, $municipio->status);
        $this->assertStringContainsString('não encontrado', (string) $municipio->ultimo_erro);
    }

    /** Uma capital não pode encher o banco sem alguém decidir. */
    public function testArquivoAcimaDoTetoFicaIndisponivelSemBaixar(): void
    {
        $importer          = new CnefeImporterSemRede(self::FIXTURE);
        $importer->tamanho = 900 * 1024 * 1024;

        $resultado = $importer->importarCidade('São Miguel do Oeste', 'SC');

        $this->assertFalse($resultado['ok']);
        $this->assertSame(GeoMunicipioModel::STATUS_INDISPONIVEL, $this->municipio()->status);
        $this->assertNull($importer->baixado);
    }

    public function testIbgeForaDoArViraErroENaoExcecao(): void
    {
        $importer           = new CnefeImporterSemRede(self::FIXTURE);
        $importer->semLista = true;

        $resultado = $importer->importarCidade('São Miguel do Oeste', 'SC');

        $this->assertFalse($resultado['ok']);
        $this->assertSame(GeoMunicipioModel::STATUS_ERRO, $this->municipio()->status);
    }

    // ------------------------------------------------------------------ fila

    public function testFilaTrazPendenteErroAntigoEReservaAbandonada(): void
    {
        $db     = db_connect();
        $agora  = date('Y-m-d H:i:s');
        $antigo = date('Y-m-d H:i:s', time() - 3 * 86400);

        $linhas = [
            'pendente'         => [GeoMunicipioModel::STATUS_PENDENTE, null],
            'erro recente'     => [GeoMunicipioModel::STATUS_ERRO, $agora],
            'erro antigo'      => [GeoMunicipioModel::STATUS_ERRO, $antigo],
            'importando agora' => [GeoMunicipioModel::STATUS_IMPORTANDO, $agora],
            'importando morto' => [GeoMunicipioModel::STATUS_IMPORTANDO, $antigo],
            'importado'        => [GeoMunicipioModel::STATUS_IMPORTADO, $antigo],
            'indisponivel'     => [GeoMunicipioModel::STATUS_INDISPONIVEL, $antigo],
        ];

        foreach ($linhas as $cidade => [$status, $tentadoEm]) {
            $db->table('geo_municipios')->insert([
                'cidade_key' => $cidade, 'uf' => 'SC', 'status' => $status, 'tentado_em' => $tentadoEm,
            ]);
        }

        $naFila = array_column((new GeoMunicipioModel())->fila(10), 'cidade_key');
        sort($naFila);

        $this->assertSame(['erro antigo', 'importando morto', 'pendente'], $naFila);
    }

    // --------------------------------------------------------------- comando

    public function testComandoImportaArquivoInformado(): void
    {
        command('geo:importar-enderecos --cidade "São Miguel do Oeste" --uf SC --arquivo ' . self::FIXTURE);

        $this->assertSame(GeoMunicipioModel::STATUS_IMPORTADO, $this->municipio()->status);
    }

    public function testComandoPendentesImportaAFila(): void
    {
        (new GeoMunicipioModel())->garantir('São Miguel do Oeste', 'SC');
        Services::injectMock('cnefeImporter', new CnefeImporterSemRede(self::FIXTURE));

        command('geo:importar-enderecos --pendentes');

        $this->assertSame(GeoMunicipioModel::STATUS_IMPORTADO, $this->municipio()->status);
    }

    /**
     * Deploy sem `migrate`: o comando quebrava com "Call to a member function
     * getFirstRow() on bool", que não diz a ninguém o que fazer.
     */
    public function testComandoAvisaQuandoFaltaRodarAsMigrations(): void
    {
        $db = db_connect();
        $db->query('ALTER TABLE geo_enderecos RENAME TO geo_enderecos_ausente');
        $db->query('ALTER TABLE geo_municipios RENAME TO geo_municipios_ausente');

        command('geo:importar-enderecos --cidade "São Miguel do Oeste" --uf SC');
        command('geo:importar-enderecos --pendentes');

        $saida = $this->getStreamFilterBuffer();
        $this->assertStringContainsString('php spark migrate', $saida);
        $this->assertStringNotContainsString('getFirstRow', $saida);
    }

    /**
     * `--todas`: ninguém digita cidade. O comando olha os imóveis cadastrados,
     * descobre cidade e UF de cada um e importa as que ainda faltam.
     */
    public function testComandoTodasDescobreAsCidadesPelosImoveis(): void
    {
        $this->criarImovel('São Miguel do Oeste', 'SC');
        $this->criarImovel('SÃO MIGUEL DO OESTE', 'sc');
        $this->criarImovel('Chapecó', 'SC');
        $this->criarImovel('Cidade Teste Sem Uf', null);

        $importer = new CnefeImporterSemRede(self::FIXTURE);
        Services::injectMock('cnefeImporter', $importer);
        // Só a base do IBGE na cadeia: o reprocessamento não pode ir à rede.
        Services::injectMock('geocoder', new ChainGeocoder([new CnefeGeocoder()]));

        command('geo:importar-enderecos --todas');

        $municipios = new GeoMunicipioModel();
        $this->assertSame(GeoMunicipioModel::STATUS_IMPORTADO, $municipios->localizar('São Miguel do Oeste', 'SC')->status);
        $this->assertSame(GeoMunicipioModel::STATUS_IMPORTADO, $municipios->localizar('Chapecó', 'SC')->status);

        // Duas grafias da mesma cidade = um download só.
        $this->assertCount(1, preg_grep('/4217204_/', $importer->baixados));
        $this->assertCount(1, preg_grep('/4204202_/', $importer->baixados));

        // Sem UF não dá para saber qual cidade é: não importa, mas avisa.
        $this->assertNull($municipios->where('cidade_key', 'cidade teste sem uf')->first());
        $this->assertStringContainsString('Cidade Teste Sem Uf', $this->getStreamFilterBuffer());
    }

    /** Rodar de novo não rebaixa o que já está pronto. */
    public function testComandoTodasPulaCidadeJaImportada(): void
    {
        $this->criarImovel('São Miguel do Oeste', 'SC');
        (new CnefeImporter())->importarArquivo('São Miguel do Oeste', 'SC', self::FIXTURE);

        $importer = new CnefeImporterSemRede(self::FIXTURE);
        Services::injectMock('cnefeImporter', $importer);
        Services::injectMock('geocoder', new ChainGeocoder([new CnefeGeocoder()]));

        command('geo:importar-enderecos --todas');

        $this->assertSame([], preg_grep('/4217204_/', $importer->baixados));
        $this->assertStringContainsString('já importada', $this->getStreamFilterBuffer());
    }

    public function testComandoSemCidadeNemPendentesNaoFazNada(): void
    {
        command('geo:importar-enderecos');

        $this->assertSame(0, (new GeoMunicipioModel())->countAllResults());
    }
}

/** Dublê: a rede é trocada por respostas fixas e o "download" copia a fixture. */
final class CnefeImporterSemRede extends CnefeImporter
{
    public ?string $baixado = null;

    /** @var list<string> todas as URLs baixadas, na ordem */
    public array $baixados = [];

    public ?string $copia = null;

    public ?int $tamanho = 3000;

    public bool $semLista = false;

    public function __construct(private string $fixture)
    {
        parent::__construct();
    }

    protected function buscar(string $url): ?string
    {
        if (str_contains($url, 'servicodados.ibge.gov.br')) {
            return $this->semLista ? null : json_encode([
                ['id' => 4204202, 'nome' => 'Chapecó'],
                ['id' => 4217204, 'nome' => 'São Miguel do Oeste'],
            ]);
        }

        return '<a href="4204202_CHAPECO.zip">x</a><a href="4217204_SAO_MIGUEL_DO_OESTE.zip">y</a>';
    }

    protected function tamanhoRemoto(string $url): ?int
    {
        return $this->tamanho;
    }

    protected function baixar(string $url, int $codigo): string
    {
        $this->baixado    = $url;
        $this->baixados[] = $url;
        $this->copia   = tempnam(sys_get_temp_dir(), 'cnefe-dl');
        copy($this->fixture, $this->copia);

        return $this->copia;
    }
}
