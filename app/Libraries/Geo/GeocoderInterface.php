<?php

namespace App\Libraries\Geo;

/**
 * Converte um endereço em coordenadas.
 *
 * Sem ligação alguma com um provedor específico: o chamador não sabe (nem
 * precisa saber) se a implementação por trás é a Nominatim, um cache, ou um
 * dublê de teste que nunca toca em rede.
 */
interface GeocoderInterface
{
    /**
     * @param array{rua?:?string, numero?:?string, bairro?:?string, cidade?:?string, estado?:?string} $endereco
     *
     * @return array{lat:float, lng:float, precisao?:string}|null null quando não encontrou ou a
     *         consulta falhou — a implementação deve ser fail-open, nunca lançar. `precisao` é uma
     *         das constantes de GeoPrecisao e diz quão perto do imóvel o ponto está; quem não sabe
     *         informar simplesmente omite a chave.
     */
    public function geocode(array $endereco): ?array;
}
