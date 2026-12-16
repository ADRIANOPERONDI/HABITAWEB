<?php

namespace Tests\Feature;

use App\Libraries\Geo\GeocoderInterface;
use App\Models\PropertyModel;
use Config\Services;
use Tests\Support\Factories\TenantFactory;
use Tests\Support\HabitawebTestCase;

/**
 * O painel avisa a imobiliária de quais pinos conferir.
 *
 * A origem das integrações quase nunca manda número de porta, então cerca de
 * um terço dos imóveis fica "em algum ponto da rua". Sem o aviso, a
 * imobiliária não tem como saber quais são — e o único conserto possível para
 * esses é ela arrastar o pino.
 *
 * @internal
 */
final class PropertyApproximateLocationPanelTest extends HabitawebTestCase
{
    private array $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = (new TenantFactory())->create();
    }

    private function criarImovel(string $titulo, array $overrides = []): int
    {
        return (int) (new PropertyModel())->insert(array_merge([
            'account_id'   => $this->tenant['account']->id,
            'titulo'       => $titulo,
            'tipo_negocio' => 'VENDA',
            'tipo_imovel'  => 'casa',
            'rua'          => 'RUA SANTOS DUMONT',
            'cidade'       => 'São Miguel do Oeste',
            'estado'       => 'SC',
            'bairro'       => 'Centro',
            'status'       => 'ACTIVE',
            'preco'        => 300000,
            'latitude'     => -26.7293910,
            'longitude'    => -53.5201520,
        ], $overrides), true);
    }

    private function html(string $rota): string
    {
        $r = $this->actingAs($this->tenant['user'])->get($rota);
        $r->assertOK();

        // response()->getBody(): o getBody() do TestResponse passa pelo
        // DOMParser e troca os acentos por entidades.
        return (string) $r->response()->getBody();
    }

    public function testListaMarcaSoOImovelDePinoAproximado(): void
    {
        $this->criarImovel('Casa Pela Rua', ['geo_precisao' => 'rua']);
        $this->criarImovel('Casa Na Esquina', ['geo_precisao' => 'esquina']);
        $this->criarImovel('Casa Antiga Sem Precisao');

        $html = $this->html('admin/properties');

        $this->assertStringContainsString('Casa Pela Rua', $html);
        $this->assertStringContainsString('Casa Na Esquina', $html);
        $this->assertSame(1, substr_count($html, 'Localização aproximada'));
    }

    /** Pino arrastado é a palavra final: não se pede para conferir de novo. */
    public function testPinoAjustadoAMaoNaoEMarcado(): void
    {
        $this->criarImovel('Casa Ajustada', ['geo_precisao' => 'rua', 'coordenadas_manuais' => true]);

        $this->assertSame(0, substr_count($this->html('admin/properties'), 'Localização aproximada'));
    }

    public function testFiltroMostraSoOsAproximados(): void
    {
        $this->criarImovel('Casa Pela Rua', ['geo_precisao' => 'rua']);
        $this->criarImovel('Casa No Bairro', ['geo_precisao' => 'bairro']);
        $this->criarImovel('Casa Na Esquina', ['geo_precisao' => 'esquina']);
        $this->criarImovel('Casa Ajustada', ['geo_precisao' => 'rua', 'coordenadas_manuais' => true]);
        $this->criarImovel('Casa Antiga Sem Precisao');

        $html = $this->html('admin/properties?geo=aproximada');

        $this->assertStringContainsString('Casa Pela Rua', $html);
        $this->assertStringContainsString('Casa No Bairro', $html);
        $this->assertStringNotContainsString('Casa Na Esquina', $html);
        $this->assertStringNotContainsString('Casa Ajustada', $html);
        $this->assertStringNotContainsString('Casa Antiga Sem Precisao', $html);
    }

    /** O filtro fica marcado depois de aplicado — senão a pessoa não sabe o que está vendo. */
    public function testFiltroAplicadoFicaSelecionado(): void
    {
        $this->assertMatchesRegularExpression(
            '/<option value="aproximada"\s+selected/',
            $this->html('admin/properties?geo=aproximada'),
        );
    }

    /** É na tela de edição que a imobiliária pode arrastar o pino. */
    public function testFormularioAvisaQuandoOPinoEAproximado(): void
    {
        $id = $this->criarImovel('Casa Pela Rua', ['geo_precisao' => 'rua']);

        $html = $this->html('admin/properties/' . $id . '/edit');

        $this->assertStringContainsString('var avisoPrecisao = "Localizado pela rua, sem o número.', $html);
    }

    public function testFormularioNaoAvisaQuandoOPinoEPreciso(): void
    {
        $id = $this->criarImovel('Casa Na Esquina', ['geo_precisao' => 'esquina']);

        $this->assertStringContainsString('var avisoPrecisao = null;', $this->html('admin/properties/' . $id . '/edit'));
    }

    public function testFormularioDeImovelNovoNaoAvisa(): void
    {
        $this->assertStringContainsString('var avisoPrecisao = null;', $this->html('admin/properties/new'));
    }

    /** O formulário troca o "posição encontrada" pelo aviso quando o ponto é só a rua. */
    public function testEndpointDeGeocodeDevolveAPrecisaoEOAviso(): void
    {
        Services::injectMock('geocoder', new class () implements GeocoderInterface {
            public function geocode(array $endereco): ?array
            {
                return ['lat' => -26.72939, 'lng' => -53.52015, 'precisao' => 'rua'];
            }
        });

        $r = $this->actingAs($this->tenant['user'])->post('admin/properties/geocode', [
            csrf_token() => csrf_hash(),
            'rua'        => 'Rua Santos Dumont',
            'cidade'     => 'São Miguel do Oeste',
            'estado'     => 'SC',
        ]);

        $corpo = json_decode($r->getJSON(), true);

        $this->assertTrue($corpo['success']);
        $this->assertSame('rua', $corpo['precisao']);
        $this->assertStringContainsString('Arraste o pino', $corpo['aviso']);
    }

    public function testEndpointDeGeocodeSemAvisoQuandoAchouAEsquina(): void
    {
        Services::injectMock('geocoder', new class () implements GeocoderInterface {
            public function geocode(array $endereco): ?array
            {
                return ['lat' => -26.72790, 'lng' => -53.51784, 'precisao' => 'esquina'];
            }
        });

        $r = $this->actingAs($this->tenant['user'])->post('admin/properties/geocode', [
            csrf_token() => csrf_hash(),
            'rua'        => 'Rua Almirante Tamandaré esquina com Rua Duque de Caxias',
            'cidade'     => 'São Miguel do Oeste',
            'estado'     => 'SC',
        ]);

        $corpo = json_decode($r->getJSON(), true);

        $this->assertSame('esquina', $corpo['precisao']);
        $this->assertNull($corpo['aviso']);
    }
}
