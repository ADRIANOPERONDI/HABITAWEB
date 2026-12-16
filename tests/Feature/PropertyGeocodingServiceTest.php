<?php

namespace Tests\Feature;

use App\Libraries\Geo\ChainGeocoder;
use App\Libraries\Geo\CnefeGeocoder;
use App\Libraries\Geo\GeocoderInterface;
use App\Models\PropertyModel;
use App\Services\PropertyGeocodingService;
use Config\Services;
use Tests\Support\Factories\TenantFactory;
use Tests\Support\HabitawebTestCase;

/**
 * Reprocessamento de uma cidade depois que a base do IBGE dela é importada.
 *
 * A regra delicada é QUEM entra. Roda num cron, sem ninguém olhando: só pode
 * mexer em coordenada que foi um geocoder que gravou. Sobrescrever a de um
 * imóvel antigo, que pode ter sido digitada à mão, é perder a informação.
 *
 * @internal
 */
final class PropertyGeocodingServiceTest extends HabitawebTestCase
{
    private const FIXTURE = SUPPORTPATH . 'fixtures/cnefe/4217204_SAO_MIGUEL_DO_OESTE.zip';

    /** O centro da cidade segundo o OpenStreetMap — onde os imóveis ficavam empilhados. */
    private const CENTRO = ['latitude' => -26.7278977, 'longitude' => -53.5176689];

    private int $accountId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->accountId = (new TenantFactory())->create()['account']->id;
    }

    private function criarImovel(array $overrides = []): int
    {
        return (int) (new PropertyModel())->insert(array_merge([
            'account_id'   => $this->accountId,
            'titulo'       => 'Imóvel ' . bin2hex(random_bytes(3)),
            'tipo_negocio' => 'VENDA',
            'tipo_imovel'  => 'casa',
            'rua'          => 'RUA LA SALLE',
            'cidade'       => 'São Miguel do Oeste',
            'estado'       => 'SC',
            'bairro'       => 'Centro',
            'status'       => 'ACTIVE',
            'preco'        => 300000,
        ], self::CENTRO, $overrides), true);
    }

    private function espelhar(int $propertyId): void
    {
        db_connect()->table('property_external_refs')->insert([
            'property_id'   => $propertyId,
            'account_id'    => $this->accountId,
            'provider_code' => 'simob',
            'external_id'   => 'ext-' . $propertyId,
        ]);
    }

    private function reprocessar(string $cidade = 'São Miguel do Oeste', string $uf = 'SC'): array
    {
        $geocoder = new class () implements GeocoderInterface {
            public function geocode(array $endereco): ?array
            {
                return ['lat' => -26.7260520, 'lng' => -53.5240460, 'precisao' => 'esquina'];
            }
        };

        return (new PropertyGeocodingService($geocoder))->reprocessarCidade($cidade, $uf);
    }

    private function imovel(int $id): object
    {
        return (new PropertyModel())->find($id);
    }

    private function assertIntacto(int $id): void
    {
        $imovel = $this->imovel($id);

        $this->assertSame(self::CENTRO['latitude'], (float) $imovel->latitude);
        $this->assertSame(self::CENTRO['longitude'], (float) $imovel->longitude);
    }

    private function assertReposicionado(int $id): void
    {
        $imovel = $this->imovel($id);

        $this->assertSame(-26.7260520, (float) $imovel->latitude);
        $this->assertSame('esquina', $imovel->geo_precisao);
    }

    /** A origem da integração nunca manda coordenada: a do espelho é sempre calculada. */
    public function testEspelhoDeIntegracaoEReposicionado(): void
    {
        $id = $this->criarImovel();
        $this->espelhar($id);

        $totais = $this->reprocessar();

        $this->assertSame(1, $totais['atualizados']);
        $this->assertReposicionado($id);
    }

    public function testImovelCujaCoordenadaVeioDeGeocoderEReposicionado(): void
    {
        $id = $this->criarImovel(['geo_precisao' => 'cidade']);

        $this->reprocessar();

        $this->assertReposicionado($id);
    }

    public function testImovelSemCoordenadaEGeocodificado(): void
    {
        $id = $this->criarImovel(['latitude' => null, 'longitude' => null]);

        $this->reprocessar();

        $this->assertReposicionado($id);
    }

    /**
     * Cadastro próprio, com coordenada e sem precisão: pode ter sido digitada
     * à mão antes de `coordenadas_manuais` existir. Num cron não se mexe.
     */
    public function testCadastroProprioAntigoFicaIntacto(): void
    {
        $id = $this->criarImovel();

        $totais = $this->reprocessar();

        $this->assertSame(0, $totais['atualizados']);
        $this->assertIntacto($id);
    }

    public function testPinoPostoAMaoFicaIntacto(): void
    {
        $id = $this->criarImovel(['coordenadas_manuais' => true]);
        $this->espelhar($id);

        $this->reprocessar();

        $this->assertIntacto($id);
    }

    public function testOutraCidadeEOutraUfFicamDeFora(): void
    {
        $outraCidade = $this->criarImovel(['cidade' => 'Descanso', 'geo_precisao' => 'cidade']);
        $outraUf     = $this->criarImovel(['estado' => 'PR', 'geo_precisao' => 'cidade']);

        $this->reprocessar();

        $this->assertIntacto($outraCidade);
        $this->assertIntacto($outraUf);
    }

    /**
     * Em produção o banco roda com DBDebug desligado: um UPDATE recusado
     * devolve false em vez de lançar. Contar isso como "atualizado" faria o
     * comando dizer que reposicionou imóveis que continuam no mesmo lugar.
     *
     * A constraint é só o jeito de fazer o UPDATE falhar; some no rollback.
     */
    public function testGravacaoRecusadaPeloBancoNaoContaComoAtualizado(): void
    {
        $id = $this->criarImovel(['geo_precisao' => 'cidade']);
        db_connect()->query("ALTER TABLE properties ADD CONSTRAINT ck_teste_falha CHECK (geo_precisao <> 'esquina')");

        $totais = $this->reprocessar();

        $this->assertSame(0, $totais['atualizados']);
        $this->assertSame(1, $totais['falhas']);
    }

    /** A imobiliária arrastou o pino entre a seleção e a gravação: não é "atualizado". */
    public function testPinoArrastadoNoMeioDoLoteNaoContaComoAtualizado(): void
    {
        $id      = $this->criarImovel(['geo_precisao' => 'cidade']);
        $imoveis = db_connect()->table('properties')
            ->select('id, rua, numero, bairro, cidade, estado, latitude, longitude, geo_precisao')
            ->where('id', $id)->get()->getResult();

        db_connect()->table('properties')->where('id', $id)->update(['coordenadas_manuais' => true]);

        $geocoder = new class () implements GeocoderInterface {
            public function geocode(array $endereco): ?array
            {
                return ['lat' => -26.7260520, 'lng' => -53.5240460, 'precisao' => 'esquina'];
            }
        };
        $totais = (new PropertyGeocodingService($geocoder))->geocodificar($imoveis);

        $this->assertSame(0, $totais['atualizados']);
        $this->assertSame(0, $totais['falhas']);
        $this->assertIntacto($id);
    }

    /**
     * `geo:importar-enderecos --todas` precisa saber quais cidades têm imóvel.
     * `cidade` é texto livre: a mesma cidade em duas grafias é UMA cidade, e
     * sem UF não dá para saber de qual das homônimas se trata.
     */
    public function testLevantaAsCidadesDosImoveisSemRepetirGrafia(): void
    {
        $this->criarImovel(['cidade' => 'Cidade Teste Geo', 'estado' => 'SC']);
        $this->criarImovel(['cidade' => 'CIDADE TESTE GEO', 'estado' => 'sc']);
        $this->criarImovel(['cidade' => 'Cidade Teste Sem Uf', 'estado' => null]);
        $apagado = $this->criarImovel(['cidade' => 'Cidade Teste Apagada', 'estado' => 'SC']);
        (new PropertyModel())->delete($apagado);

        $levantamento = (new PropertyGeocodingService())->cidadesComImoveis();

        $daCidade = array_values(array_filter(
            $levantamento['cidades'],
            static fn (array $c): bool => mb_strtolower($c['cidade']) === 'cidade teste geo',
        ));

        $this->assertCount(1, $daCidade, 'duas grafias da mesma cidade têm de virar uma entrada só');
        $this->assertSame('SC', $daCidade[0]['uf']);
        $this->assertSame(2, $daCidade[0]['imoveis']);

        $nomes = array_map('mb_strtolower', array_column($levantamento['cidades'], 'cidade'));
        $this->assertNotContains('cidade teste sem uf', $nomes);
        $this->assertNotContains('cidade teste apagada', $nomes);
        $this->assertContains('Cidade Teste Sem Uf', $levantamento['sem_uf']);
    }

    /** O importador conhece a cidade pela chave sem caixa nem acento. */
    public function testCidadeCasaSemCaixaNemAcento(): void
    {
        $id = $this->criarImovel(['geo_precisao' => 'cidade']);

        $this->reprocessar('sao miguel do oeste', 'sc');

        $this->assertReposicionado($id);
    }

    /**
     * O caminho inteiro, com a base de verdade: importar a cidade tira o
     * imóvel do centro e põe na esquina que o cadastro informa.
     */
    public function testImportarACidadeReposicionaOsImoveisDela(): void
    {
        $id = $this->criarImovel(['rua' => 'RUA ALMIRANTE TAMANDARÉ, ESQUINA COM RUA SALGADO FILHO']);
        $this->espelhar($id);

        // Só a base do IBGE na cadeia: o teste não pode depender de rede.
        Services::injectMock('geocoder', new ChainGeocoder([new CnefeGeocoder()]));

        command('geo:importar-enderecos --cidade "São Miguel do Oeste" --uf SC --arquivo ' . self::FIXTURE);

        $imovel = $this->imovel($id);
        $this->assertSame('esquina', $imovel->geo_precisao);
        $this->assertEqualsWithDelta(-26.728398, (float) $imovel->latitude, 0.0003);
        $this->assertEqualsWithDelta(-53.526329, (float) $imovel->longitude, 0.0003);
    }
}
