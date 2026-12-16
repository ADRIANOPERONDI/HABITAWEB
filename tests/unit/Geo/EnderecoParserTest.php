<?php

namespace Tests\Unit\Geo;

use App\Libraries\Geo\EnderecoParser;
use PHPUnit\Framework\TestCase;

/**
 * Os endereços abaixo são literais do catálogo Simob que motivou o parser:
 * metade dos imóveis vinha como esquina, e a esquina era descartada.
 *
 * @internal
 */
final class EnderecoParserTest extends TestCase
{
    /**
     * @dataProvider enderecos
     *
     * @param list<string> $esperado
     */
    public function testSeparaAsRuas(string $cru, array $esperado): void
    {
        $this->assertSame($esperado, EnderecoParser::ruas($cru));
    }

    public static function enderecos(): array
    {
        return [
            'esquina com virgula, apto e box' => [
                'RUA LA SALLE, ESQUINA COM A RUA MARQUES DO HERVAL - APTO 2301 | BOX 41, 42 E 43',
                ['RUA LA SALLE', 'RUA MARQUES DO HERVAL'],
            ],
            'esquina sem virgula' => [
                'RUA LA SALLE ESQUINA COM RUA RUI BARBOSA - APTO 1001',
                ['RUA LA SALLE', 'RUA RUI BARBOSA'],
            ],
            'esquina com abreviacao' => [
                'RUA LA SALLE ESQUINA COM RUA MAL. FLORIANO',
                ['RUA LA SALLE', 'RUA MAL. FLORIANO'],
            ],
            'caixa mista e virgula sobrando' => [
                'Rua Almirante Tamandaré, esquina com Rua Duque de Caxias,',
                ['Rua Almirante Tamandaré', 'Rua Duque de Caxias'],
            ],
            'esquina com estrada' => [
                'RUA LEONYR BERNARDI ESQUINA COM A ESTRADA ELPIDIO WUNSCH',
                ['RUA LEONYR BERNARDI', 'ESTRADA ELPIDIO WUNSCH'],
            ],
            'comeca com ESQUINA DAS RUAS' => [
                'ESQUINA DAS RUAS MARCÍLIO DIAS COM RUA ALMIRANTE BARROSO - APTO 604',
                ['MARCÍLIO DIAS', 'RUA ALMIRANTE BARROSO'],
            ],
            'comeca com ESQUINA DA RUA, segunda sem tipo' => [
                'ESQUINA DA RUA DUQUE DE CAXIAS COM BARÃO DO RIO BRANCO',
                ['DUQUE DE CAXIAS', 'BARÃO DO RIO BRANCO'],
            ],
            'ordinal no nome' => [
                'ESQUINA DA RUA 1º DE JANEIRO COM DUQUE DE CAXIAS',
                ['1º DE JANEIRO', 'DUQUE DE CAXIAS'],
            ],
            'esquina digitada errado' => [
                'ESQINAS DAS RUAS DUQUE DE CAXIAS COM BARÃO DO RIO BRANCO',
                ['DUQUE DE CAXIAS', 'BARÃO DO RIO BRANCO'],
            ],
            // A terceira rua fica colada na segunda de propósito: só quem tem
            // a lista de ruas da cidade sabe se o "E" separa ou faz parte do nome.
            'tres ruas' => [
                'AVENIDA SALGADO FILHO ESQUINA COM A RUA ALMIRANTE TAMANDARE E SETE DE SETEMBRO - APTO 502 | TORRE NORTE',
                ['AVENIDA SALGADO FILHO', 'RUA ALMIRANTE TAMANDARE E SETE DE SETEMBRO'],
            ],
            'traco antes da esquina separa as ruas' => [
                'RUA SANTOS DUMONT - ESQUINA COM A RUA ITABERABA',
                ['RUA SANTOS DUMONT', 'RUA ITABERABA'],
            ],
            'COM RUA sem a palavra esquina' => [
                'RUA XV DE NOVEMBRO COM RUA ALMIRANTE BARROSO',
                ['RUA XV DE NOVEMBRO', 'RUA ALMIRANTE BARROSO'],
            ],
            'esquina sem a segunda rua' => ['RUA TIRADENTES ESQUINA', ['RUA TIRADENTES']],
            'descricao depois do traco'  => ['Rua La Sale - Casa - Centro', ['Rua La Sale']],
            'lote'                       => ['RUA PROJETADA A - LOTE 30', ['RUA PROJETADA A']],
            'rua limpa fica intacta'     => ['RUA VEREADOR NERCI ZINO GRACIOLLI', ['RUA VEREADOR NERCI ZINO GRACIOLLI']],
            'travessa abreviada'         => ['T. PEDRO RODRIGUES DA SILVA', ['T. PEDRO RODRIGUES DA SILVA']],
            'linha rural'                => ['LINHA NEREU RAMOS', ['LINHA NEREU RAMOS']],
            'espaco repetido colapsa'    => ['Rua  Rudolfo   Spier', ['Rua Rudolfo Spier']],
            'vazio'                      => ['', []],
            'so pontuacao'               => [' - | ', []],
        ];
    }

    /**
     * "LOTE 68" não é o número 68 da rua. Tratar como número de porta poria
     * o terreno em cima da casa de outra pessoa.
     *
     * @dataProvider numeros
     */
    public function testNumeroDePorta(?string $cru, ?int $esperado): void
    {
        $this->assertSame($esperado, EnderecoParser::numeroDePorta($cru));
    }

    public static function numeros(): array
    {
        return [
            'numero simples'   => ['303', 303],
            'com prefixo N°'   => ['N° 04', 4],
            'com prefixo Nº'   => ['Nº 1066', 1066],
            'com letra depois' => ['914 A', 914],
            'lote'             => ['LOTE 68', null],
            'sala'             => ['SALA 07', null],
            'apartamento'      => ['APTO 302', null],
            'quilometro'       => ['KM 12', null],
            'sem numero'       => ['S/N', null],
            'sn colado'        => ['SN', null],
            'zero'             => ['0', null],
            'vazio'            => ['', null],
            'nulo'             => [null, null],
        ];
    }

    public function testParseJuntaAsDuasPartes(): void
    {
        $this->assertSame(
            ['ruas' => ['RUA SANTOS DUMONT', 'RUA ITABERABA'], 'numero' => 1066],
            EnderecoParser::parse('RUA SANTOS DUMONT ESQUINA COM A RUA ITABERABA', '1066'),
        );
    }
}
