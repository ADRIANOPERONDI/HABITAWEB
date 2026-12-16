<?php

namespace App\Libraries\Geo;

/**
 * Pergunta a vários geocoders, em ordem, e fica com a melhor resposta.
 *
 * Não é "o primeiro que responder": a base do IBGE responde "centro do bairro"
 * quando não conhece a rua (loteamento aberto depois do Censo), e nesse caso o
 * OpenStreetMap pode conhecer. Então uma resposta só encerra a busca quando já
 * é o melhor que o endereço permite (GeoPrecisao::basta); centro de bairro ou
 * de cidade fica guardado enquanto o próximo tenta fazer melhor.
 *
 * No empate fica o primeiro da lista — a ordem em que os geocoders são passados
 * é a ordem de confiança.
 */
class ChainGeocoder implements GeocoderInterface
{
    /**
     * @param list<GeocoderInterface> $geocoders
     */
    public function __construct(private array $geocoders)
    {
    }

    public function geocode(array $endereco): ?array
    {
        $melhor = null;

        foreach ($this->geocoders as $geocoder) {
            $resultado = $geocoder->geocode($endereco);

            if ($resultado === null) {
                continue;
            }

            $precisao = $resultado['precisao'] ?? null;

            // Sem precisão declarada não há como comparar: aceita como veio.
            if ($precisao === null || GeoPrecisao::basta($precisao)) {
                return $resultado;
            }

            if ($melhor === null || GeoPrecisao::rank($precisao) > GeoPrecisao::rank($melhor['precisao'] ?? null)) {
                $melhor = $resultado;
            }
        }

        return $melhor;
    }
}
