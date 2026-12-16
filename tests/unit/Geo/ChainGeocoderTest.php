<?php

namespace Tests\Unit\Geo;

use App\Libraries\Geo\ChainGeocoder;
use App\Libraries\Geo\GeocoderInterface;
use PHPUnit\Framework\TestCase;

/**
 * A cadeia não é "o primeiro que responder": centro de bairro é uma resposta,
 * mas significa "não achei a rua" — e o geocoder seguinte pode conhecê-la.
 *
 * @internal
 */
final class ChainGeocoderTest extends TestCase
{
    private function fixo(?array $resultado): GeocoderInterface
    {
        return new class ($resultado) implements GeocoderInterface {
            public int $chamadas = 0;

            public function __construct(private ?array $resultado)
            {
            }

            public function geocode(array $endereco): ?array
            {
                $this->chamadas++;

                return $this->resultado;
            }
        };
    }

    private function ponto(float $lat, ?string $precisao): array
    {
        return $precisao === null
            ? ['lat' => $lat, 'lng' => -53.5]
            : ['lat' => $lat, 'lng' => -53.5, 'precisao' => $precisao];
    }

    public function testRespostaPrecisaEncerraSemConsultarOProximo(): void
    {
        $primeiro = $this->fixo($this->ponto(-26.1, 'esquina'));
        $segundo  = $this->fixo($this->ponto(-26.2, 'numero'));

        $resultado = (new ChainGeocoder([$primeiro, $segundo]))->geocode(['cidade' => 'X']);

        $this->assertSame(-26.1, $resultado['lat']);
        $this->assertSame(0, $segundo->chamadas);
    }

    /** O caso do loteamento novo: o IBGE só sabe o bairro, o OpenStreetMap acha a rua. */
    public function testCentroDeBairroPerdeParaQuemAchaARua(): void
    {
        $resultado = (new ChainGeocoder([
            $this->fixo($this->ponto(-26.1, 'bairro')),
            $this->fixo($this->ponto(-26.2, 'rua')),
        ]))->geocode(['cidade' => 'X']);

        $this->assertSame(-26.2, $resultado['lat']);
        $this->assertSame('rua', $resultado['precisao']);
    }

    public function testCentroDeBairroGanhaDeCentroDeCidade(): void
    {
        $resultado = (new ChainGeocoder([
            $this->fixo($this->ponto(-26.1, 'bairro')),
            $this->fixo($this->ponto(-26.2, 'cidade')),
        ]))->geocode(['cidade' => 'X']);

        $this->assertSame(-26.1, $resultado['lat']);
    }

    /** A ordem da lista é a ordem de confiança. */
    public function testNoEmpateFicaOPrimeiro(): void
    {
        $resultado = (new ChainGeocoder([
            $this->fixo($this->ponto(-26.1, 'bairro')),
            $this->fixo($this->ponto(-26.2, 'bairro')),
        ]))->geocode(['cidade' => 'X']);

        $this->assertSame(-26.1, $resultado['lat']);
    }

    public function testQuemNaoRespondePassaAVez(): void
    {
        $resultado = (new ChainGeocoder([
            $this->fixo(null),
            $this->fixo($this->ponto(-26.2, 'cidade')),
        ]))->geocode(['cidade' => 'X']);

        $this->assertSame(-26.2, $resultado['lat']);
    }

    /** Geocoder que não declara precisão (dublês, implementações antigas) é aceito como veio. */
    public function testRespostaSemPrecisaoEncerra(): void
    {
        $segundo = $this->fixo($this->ponto(-26.2, 'numero'));

        $resultado = (new ChainGeocoder([$this->fixo($this->ponto(-26.1, null)), $segundo]))->geocode(['cidade' => 'X']);

        $this->assertSame(['lat' => -26.1, 'lng' => -53.5], $resultado);
        $this->assertSame(0, $segundo->chamadas);
    }

    public function testNinguemAchouDevolveNull(): void
    {
        $this->assertNull((new ChainGeocoder([$this->fixo(null), $this->fixo(null)]))->geocode(['cidade' => 'X']));
        $this->assertNull((new ChainGeocoder([]))->geocode(['cidade' => 'X']));
    }
}
