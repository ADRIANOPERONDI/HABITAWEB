<?php

namespace Tests\Feature;

use App\Libraries\Geo\Cnefe\CnefeImporter;
use App\Libraries\Geo\CnefeGeocoder;
use App\Models\GeoMunicipioModel;
use Tests\Support\HabitawebTestCase;

/**
 * Geocodificação pela base do IBGE, contra o recorte real de São Miguel do
 * Oeste (a mesma fixture do importador). Os endereços consultados são literais
 * do catálogo Simob que apareciam empilhados no mapa.
 *
 * @internal
 */
final class CnefeGeocoderTest extends HabitawebTestCase
{
    private const FIXTURE = SUPPORTPATH . 'fixtures/cnefe/4217204_SAO_MIGUEL_DO_OESTE.zip';

    private CnefeGeocoder $geocoder;

    protected function setUp(): void
    {
        parent::setUp();

        $resultado = (new CnefeImporter())->importarArquivo('São Miguel do Oeste', 'SC', self::FIXTURE);
        $this->assertTrue($resultado['ok'], $resultado['mensagem']);

        $this->geocoder = new CnefeGeocoder();
    }

    private function geocode(array $endereco): ?array
    {
        return $this->geocoder->geocode($endereco + ['cidade' => 'São Miguel do Oeste', 'estado' => 'SC']);
    }

    /** @return list<array{0:float, 1:float}> coordenadas dos endereços da base que casam com o filtro */
    private function pontos(array $filtro): array
    {
        $linhas = db_connect()->table('geo_enderecos')->where($filtro)->get()->getResult();

        return array_map(static fn (object $l): array => [(float) $l->latitude, (float) $l->longitude], $linhas);
    }

    private function assertPerto(array $esperado, ?array $resultado, float $graus = 0.0003): void
    {
        $this->assertNotNull($resultado);
        $this->assertEqualsWithDelta($esperado[0], $resultado['lat'], $graus);
        $this->assertEqualsWithDelta($esperado[1], $resultado['lng'], $graus);
    }

    // ---------------------------------------------------------------- número

    public function testNumeroQueExisteNaBaseCaiEmCimaDoEndereco(): void
    {
        $resultado = $this->geocode(['rua' => 'RUA ODILON CAIRO DE OLIVEIRA', 'numero' => '303', 'bairro' => 'PROGRESSO']);

        $this->assertSame('numero', $resultado['precisao']);
        $this->assertSame(
            $this->pontos(['logradouro_key' => 'odilon cairo oliveira', 'numero' => 303])[0],
            [$resultado['lat'], $resultado['lng']],
        );
    }

    /** Casa nova ou numeração trocada: fica no número vizinho, e admite que é aproximado. */
    public function testNumeroQueNaoExisteFicaNoVizinhoComoRua(): void
    {
        $resultado = $this->geocode(['rua' => 'RUA ODILON CAIRO DE OLIVEIRA', 'numero' => '300']);

        $this->assertSame('rua', $resultado['precisao']);
        $this->assertSame(
            $this->pontos(['logradouro_key' => 'odilon cairo oliveira', 'numero' => 303])[0],
            [$resultado['lat'], $resultado['lng']],
        );
    }

    /** "LOTE 68" não é o número 68: não pode virar endereço exato. */
    public function testLoteNaoEContadoComoNumero(): void
    {
        $resultado = $this->geocode(['rua' => 'RUA ODILON CAIRO DE OLIVEIRA', 'numero' => 'LOTE 303']);

        $this->assertSame('rua', $resultado['precisao']);
    }

    // --------------------------------------------------------------- esquina

    /**
     * A esquina da foto que abriu o trabalho. Antes, todo imóvel desta rua
     * caía no mesmo ponto do OpenStreetMap; agora cai no cruzamento.
     */
    public function testEsquinaFicaNoCruzamentoDasDuasRuas(): void
    {
        $resultado = $this->geocode(['rua' => 'RUA ALMIRANTE TAMANDARÉ, ESQUINA COM RUA DUQUE DE CAXIAS', 'bairro' => 'CENTRO']);

        $this->assertSame('esquina', $resultado['precisao']);
        $this->assertPerto([-26.727895, -53.517844], $resultado);
    }

    public function testEsquinaEscritaComPrefixoEOrdinal(): void
    {
        $resultado = $this->geocode(['rua' => 'ESQUINA DA RUA 1º DE JANEIRO COM DUQUE DE CAXIAS']);

        $this->assertSame('esquina', $resultado['precisao']);
        $this->assertPerto([-26.732282, -53.517452], $resultado);
    }

    public function testEsquinaComAbreviacaoDePatente(): void
    {
        $resultado = $this->geocode(['rua' => 'RUA LA SALLE ESQUINA COM RUA MAL. FLORIANO - APTO 1001']);

        $this->assertSame('esquina', $resultado['precisao']);
        $this->assertPerto([-26.726052, -53.524046], $resultado);
    }

    /** "X ESQUINA COM Y E Z": a terceira rua vem colada na segunda. */
    public function testEsquinaComTresRuasUsaAsDuasPrimeiras(): void
    {
        $resultado = $this->geocode([
            'rua' => 'AVENIDA SALGADO FILHO ESQUINA COM A RUA ALMIRANTE TAMANDARE E SETE DE SETEMBRO - APTO 502 | TORRE NORTE',
        ]);

        $this->assertSame('esquina', $resultado['precisao']);
        $this->assertPerto([-26.728398, -53.526329], $resultado);
    }

    /** Duas ruas que não se encontram não viram esquina: fica na primeira. */
    public function testRuasQueNaoSeCruzamNaoViramEsquina(): void
    {
        $resultado = $this->geocode(['rua' => 'RUA ODILON CAIRO DE OLIVEIRA ESQUINA COM RUA LA SALLE']);

        $this->assertSame('rua', $resultado['precisao']);
        $this->assertContains([$resultado['lat'], $resultado['lng']], $this->pontos(['logradouro_key' => 'odilon cairo oliveira']));
    }

    /** O imóvel está na rua que cruza com a conhecida — em algum ponto dela. */
    public function testEsquinaComARuaPrincipalDesconhecidaUsaAOutra(): void
    {
        $resultado = $this->geocode(['rua' => 'RUA QUE NAO EXISTE NA BASE ESQUINA COM RUA LA SALLE', 'numero' => '55']);

        $this->assertSame('rua', $resultado['precisao']);
        $this->assertContains([$resultado['lat'], $resultado['lng']], $this->pontos(['logradouro_key' => 'la salle']));
    }

    // ------------------------------------------------------------------- rua

    /**
     * A Willy Barth atravessa vários bairros. Sem restringir ao bairro do
     * imóvel, o "meio da rua" ficaria a quilômetros de quem mora na ponta.
     */
    public function testSoARuaFicaNoTrechoDoBairroDoImovel(): void
    {
        $andreatta = $this->geocode(['rua' => 'RUA WILLY BARTH', 'bairro' => 'ANDREATTA']);
        $progresso = $this->geocode(['rua' => 'RUA WILLY BARTH', 'bairro' => 'Progresso']);

        $this->assertSame('rua', $andreatta['precisao']);
        $this->assertContains(
            [$andreatta['lat'], $andreatta['lng']],
            $this->pontos(['logradouro_key' => 'willy barth', 'localidade_key' => 'andreatta']),
        );
        $this->assertContains(
            [$progresso['lat'], $progresso['lng']],
            $this->pontos(['logradouro_key' => 'willy barth', 'localidade_key' => 'progresso']),
        );
        $this->assertNotSame([$andreatta['lat'], $andreatta['lng']], [$progresso['lat'], $progresso['lng']]);
    }

    /** Bairro com outro nome no cadastro não pode fazer a rua "sumir". */
    public function testBairroQueARuaNaoAtravessaNaoImpedeDeAcharARua(): void
    {
        $resultado = $this->geocode(['rua' => 'RUA WILLY BARTH', 'bairro' => 'BAIRRO INVENTADO']);

        $this->assertSame('rua', $resultado['precisao']);
        $this->assertContains([$resultado['lat'], $resultado['lng']], $this->pontos(['logradouro_key' => 'willy barth']));
    }

    public function testErroDeDigitacaoNoNomeDaRua(): void
    {
        // Na base está "JOHN KENEDY", com um N só.
        $resultado = $this->geocode(['rua' => 'RUA JOHN KENNEDY']);

        $this->assertSame('rua', $resultado['precisao']);
        $this->assertContains([$resultado['lat'], $resultado['lng']], $this->pontos(['logradouro_key' => 'john kenedy']));
    }

    /**
     * Grafia mais distante (4 letras em 21) só vale com o bairro confirmando:
     * a rua candidata tem de passar pelo bairro do imóvel. Sem isso é chute.
     */
    public function testGrafiaDistanteSoCasaQuandoOBairroConfirma(): void
    {
        $torta = 'RUA ODILOM KAIRU DE OLIVERA';

        $noBairro = $this->geocode(['rua' => $torta, 'bairro' => 'Progresso']);
        $this->assertSame('rua', $noBairro['precisao']);
        $this->assertContains([$noBairro['lat'], $noBairro['lng']], $this->pontos(['logradouro_key' => 'odilon cairo oliveira']));

        // Em outro bairro a rua não é aceita: sobra o centro do bairro informado.
        $this->assertSame('bairro', $this->geocode(['rua' => $torta, 'bairro' => 'Centro'])['precisao']);
        $this->assertNull($this->geocode(['rua' => $torta]));
    }

    /**
     * O cadastro encurta nome de pessoa.
     *
     * @dataProvider nomesAbreviados
     */
    public function testNomeDePessoaAbreviado(string $doCadastro, string $chaveNaBase): void
    {
        $resultado = $this->geocode(['rua' => $doCadastro]);

        $this->assertNotNull($resultado);
        $this->assertSame('rua', $resultado['precisao']);
        $this->assertContains([$resultado['lat'], $resultado['lng']], $this->pontos(['logradouro_key' => $chaveNaBase]));
    }

    public static function nomesAbreviados(): array
    {
        return [
            'nome do meio omitido' => ['RUA ZIMERMANN DOS SANTOS', 'zimermann marques santos'],
            'nome do meio inicial' => ['RUA ELZA B. BALBINOT', 'elza biasus balbinot'],
        ];
    }

    /**
     * Nome genérico existe em todo loteamento. Casar "PROJETADA C" ou "SEM
     * DENOMINAÇÃO 2" com a mais parecida poria o terreno em outro bairro.
     *
     * @dataProvider ruasGenericas
     */
    public function testRuaGenericaSoCasaExata(string $rua): void
    {
        $this->assertNull($this->geocode(['rua' => $rua, 'bairro' => 'LOTEAMENTO NOVO']));
    }

    public static function ruasGenericas(): array
    {
        return [
            'projetada'              => ['RUA PROJETADA C'],
            'sem denominacao vizinha' => ['RUA SEM DENOMINACAO 2'],
            'letra'                  => ['RUA B'],
        ];
    }

    /** "21 DE ABRIL" e "22 DE ABRIL" diferem em uma letra e são ruas diferentes. */
    public function testNumeroNoNomeDaRuaTemDeBaterExato(): void
    {
        // A base tem "SETE DE SETEMBRO" (7 setembro); "6 de setembro" não é ela.
        $this->assertNull($this->geocode(['rua' => 'RUA 6 DE SETEMBRO']));
        $this->assertSame('rua', $this->geocode(['rua' => 'RUA 7 DE SETEMBRO'])['precisao']);
    }

    // ------------------------------------------------- localidade e bairro

    /** Linha rural: o OpenStreetMap devolvia vazio e o imóvel ia para o centro da cidade. */
    public function testLinhaRuralFicaNaLocalidade(): void
    {
        $resultado = $this->geocode(['rua' => 'LINHA NEREU RAMOS', 'bairro' => 'INTERIOR']);

        $this->assertSame('localidade', $resultado['precisao']);
        $this->assertContains([$resultado['lat'], $resultado['lng']], $this->pontos(['localidade_key' => 'nereu ramos']));
    }

    /** Rua aberta depois do Censo: sobra o bairro, e a cadeia ainda pergunta ao OpenStreetMap. */
    public function testRuaDesconhecidaEmBairroConhecidoFicaNoBairro(): void
    {
        $resultado = $this->geocode(['rua' => 'RUA ALBINO SCAIN', 'numero' => '109', 'bairro' => 'Centro']);

        $this->assertSame('bairro', $resultado['precisao']);
        $this->assertContains([$resultado['lat'], $resultado['lng']], $this->pontos(['localidade_key' => 'centro']));
    }

    public function testSemRuaNemBairroConhecidosDevolveNull(): void
    {
        $this->assertNull($this->geocode(['rua' => 'RUA ALBINO SCAIN', 'bairro' => 'BAIRRO INVENTADO']));
        $this->assertNull($this->geocode([]));
    }

    // ---------------------------------------------------------------- cidade

    /** É assim que o cron do importador fica sabendo de uma cidade nova. */
    public function testCidadeNaoImportadaEntraNaFilaEDevolveNull(): void
    {
        $resultado = $this->geocoder->geocode(['rua' => 'Rua Teste', 'cidade' => 'Chapecó', 'estado' => 'SC']);

        $this->assertNull($resultado);
        $this->assertSame(
            GeoMunicipioModel::STATUS_PENDENTE,
            (new GeoMunicipioModel())->localizar('Chapecó', 'SC')->status,
        );
    }

    /** Sem UF não há como saber de qual cidade homônima se trata — nem registra. */
    public function testSemUfNaoConsultaNemRegistra(): void
    {
        $antes = (new GeoMunicipioModel())->countAllResults();

        $this->assertNull($this->geocoder->geocode(['rua' => 'Rua Teste', 'cidade' => 'Chapecó']));
        $this->assertSame($antes, (new GeoMunicipioModel())->countAllResults());
    }

    public function testMesmaCidadeEmOutraUfNaoUsaABaseErrada(): void
    {
        $this->assertNull($this->geocoder->geocode([
            'rua' => 'RUA ALMIRANTE TAMANDARÉ', 'cidade' => 'São Miguel do Oeste', 'estado' => 'PR',
        ]));
    }

    public function testCaixaEAcentoDaCidadeNaoImportam(): void
    {
        $resultado = $this->geocoder->geocode([
            'rua' => 'RUA LA SALLE', 'cidade' => 'SAO MIGUEL DO OESTE', 'estado' => 'sc',
        ]);

        $this->assertSame('rua', $resultado['precisao']);
    }
}
