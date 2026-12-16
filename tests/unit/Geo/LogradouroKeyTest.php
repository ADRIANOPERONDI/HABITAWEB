<?php

namespace Tests\Unit\Geo;

use App\Libraries\Geo\LogradouroKey;
use PHPUnit\Framework\TestCase;

/**
 * Cada par abaixo é a mesma rua escrita pelo cadastro da imobiliária e pela
 * base do IBGE (grafias reais de São Miguel do Oeste). A chave tem de ser a
 * mesma dos dois lados, senão o geocoder não acha a rua.
 *
 * @internal
 */
final class LogradouroKeyTest extends TestCase
{
    /**
     * @dataProvider pares
     */
    public function testCadastroEIbgeDaoAMesmaChave(string $doCadastro, string $doIbge, string $chave): void
    {
        $this->assertSame($chave, LogradouroKey::make($doCadastro));
        $this->assertSame($chave, LogradouroKey::make($doIbge));
    }

    public static function pares(): array
    {
        return [
            'tipo e acento'           => ['RUA ALMIRANTE TAMANDARÉ', 'ALMIRANTE TAMANDARE', 'almirante tamandare'],
            'abreviacao de patente'   => ['RUA MAL. FLORIANO', 'MARECHAL FLORIANO', 'marechal floriano'],
            'ordinal'                 => ['1º DE JANEIRO', 'PRIMEIRO DE JANEIRO', '1 janeiro'],
            'numero por extenso'      => ['RUA 7 DE SETEMBRO', 'SETE DE SETEMBRO', '7 setembro'],
            'numero composto'         => ['RUA 21 DE ABRIL', 'VINTE E UM DE ABRIL', '21 abril'],
            'numeral romano'          => ['RUA 15 DE NOVEMBRO', 'XV DE NOVEMBRO', '15 novembro'],
            'dom abreviado'           => ['RUA D. PEDRO II', 'DOM PEDRO II', 'dom pedro 2'],
            'avenida'                 => ['AVENIDA SALGADO FILHO', 'SALGADO FILHO', 'salgado filho'],
            'travessa abreviada'      => ['T. PEDRO RODRIGUES DA SILVA', 'PEDRO RODRIGUES DA SILVA', 'pedro rodrigues silva'],
            'padre abreviado'         => ['RUA PE. AURELIO CANZI', 'PADRE AURELIO CANZI', 'padre aurelio canzi'],
            'linha rural e localidade' => ['LINHA FÁTIMA', 'FATIMA', 'fatima'],
            'preposicao'              => ['Rua Barão do Rio Branco', 'BARAO DO RIO BRANCO', 'barao rio branco'],
        ];
    }

    public function testInicialNoMeioDoNomeNaoViraDom(): void
    {
        $this->assertSame('elza d balbinot', LogradouroKey::make('RUA ELZA D. BALBINOT'));
    }

    public function testTipoSozinhoNaoSomeComONome(): void
    {
        // "RUA ESTRADA" perderia tudo se o laço não parasse no último termo.
        $this->assertSame('estrada', LogradouroKey::make('RUA ESTRADA'));
    }

    public function testVazio(): void
    {
        $this->assertSame('', LogradouroKey::make(null));
        $this->assertSame('', LogradouroKey::make('   '));
    }

    /**
     * Nome genérico existe em todo loteamento: casar "por parecido" pega a rua
     * errada. No protótipo uma "RUA PROJETADA C" foi parar a 4 km do terreno.
     *
     * @dataProvider genericas
     */
    public function testReconheceNomeGenerico(string $nome, bool $generica): void
    {
        $this->assertSame($generica, LogradouroKey::ehGenerica(LogradouroKey::make($nome)));
    }

    public static function genericas(): array
    {
        return [
            'projetada com letra'  => ['RUA PROJETADA C', true],
            'projetada com numero' => ['RUA PROJETADA 9', true],
            'sem denominacao'      => ['SEM DENOMINACAO 12', true],
            'erro de digitacao do IBGE' => ['SEM DENOMIMACAO 6', true],
            'letra'                => ['RUA A', true],
            'numero'               => ['RUA 12', true],
            'rua de verdade'       => ['RUA OIAPOQUE', false],
            'data'                 => ['RUA 7 DE SETEMBRO', false],
        ];
    }
}
