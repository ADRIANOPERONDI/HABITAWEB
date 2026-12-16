<?php

namespace App\Libraries\Geo;

/**
 * Quão perto do imóvel a coordenada está (`properties.geo_precisao`).
 *
 * A origem das integrações quase nunca manda número de porta, então boa parte
 * das coordenadas é "em algum ponto desta rua". Guardar isso é o que permite
 * avisar a imobiliária de quais pinos conferir e deixar um geocoder melhor
 * substituir a resposta de um pior.
 */
final class GeoPrecisao
{
    public const NUMERO     = 'numero';
    public const ESQUINA    = 'esquina';
    public const RUA        = 'rua';
    public const LOCALIDADE = 'localidade';
    public const BAIRRO     = 'bairro';
    public const CIDADE     = 'cidade';

    /** Do mais preciso para o menos. */
    private const ORDEM = [
        self::CIDADE     => 1,
        self::BAIRRO     => 2,
        self::LOCALIDADE => 3,
        self::RUA        => 4,
        self::ESQUINA    => 5,
        self::NUMERO     => 6,
    ];

    /**
     * O pino não está em cima do imóvel: vale a pena a imobiliária conferir.
     * Pino arrastado à mão (`coordenadas_manuais`) nunca entra aqui.
     */
    public const APROXIMADAS = [self::RUA, self::LOCALIDADE, self::BAIRRO, self::CIDADE];

    public static function rank(?string $precisao): int
    {
        return self::ORDEM[$precisao] ?? 0;
    }

    /**
     * A resposta já é o melhor que o endereço permite — não adianta perguntar
     * a outro geocoder. Centro de bairro e de cidade ficam abaixo: significam
     * "não achei a rua", e outra fonte pode conhecê-la.
     */
    public static function basta(?string $precisao): bool
    {
        return self::rank($precisao) >= self::ORDEM[self::LOCALIDADE];
    }

    public static function ehAproximada(?string $precisao): bool
    {
        return in_array($precisao, self::APROXIMADAS, true);
    }

    /**
     * O painel deve pedir para a imobiliária conferir este pino? Só quando é
     * aproximado E ninguém o ajustou à mão — pino arrastado é a palavra final.
     *
     * `$manual` aceita o que vier do banco: bool pelo model, 't'/'f' cru do Postgres.
     */
    public static function pedeConferencia(?string $precisao, mixed $manual): bool
    {
        $ajustadoAMao = $manual === true || $manual === 't' || $manual === 1 || $manual === '1';

        return self::ehAproximada($precisao) && ! $ajustadoAMao;
    }

    /** Texto do aviso no painel, ou null quando não há o que avisar. */
    public static function aviso(?string $precisao): ?string
    {
        return match ($precisao) {
            self::RUA        => 'Localizado pela rua, sem o número. Arraste o pino para o ponto exato.',
            self::LOCALIDADE => 'Localizado pela localidade. Arraste o pino para o ponto exato.',
            self::BAIRRO     => 'Rua não encontrada: o pino está no centro do bairro. Arraste para o ponto exato.',
            self::CIDADE     => 'Endereço não encontrado: o pino está no centro da cidade. Arraste para o ponto exato.',
            default          => null,
        };
    }
}
