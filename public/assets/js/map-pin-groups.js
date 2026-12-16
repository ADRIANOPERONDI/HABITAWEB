/**
 * Pinos do mapa público: imóveis no mesmo ponto viram um pino só.
 *
 * Várias unidades do mesmo prédio (ou vários anúncios que a origem só soube
 * localizar pela mesma esquina) têm exatamente a mesma coordenada. Um pino por
 * imóvel, nesse caso, vira uma pilha: o agrupador do Leaflet abre os pinos em
 * leque, uns por cima dos outros, e não dá para ler nem clicar. Aqui eles são
 * juntados ANTES de virar marcador — um pino "6 imóveis" que, ao clicar, lista
 * os seis.
 *
 * Compartilhado entre a busca (web/search_map.php) e o mapa da home
 * (web/home.php), no molde de map-draw-toolbar.js. Cada tela decide o que o
 * clique faz; daqui saem o agrupamento, o HTML do pino e as buscas por id.
 */
(function (global) {
    'use strict';

    // 6 casas decimais são ~11 cm: só junta o que é o MESMO ponto. Imóveis
    // vizinhos continuam com o agrupamento por proximidade do Leaflet.
    var CASAS = 6;

    function chave(item) {
        return Number(item.lat).toFixed(CASAS) + ',' + Number(item.lng).toFixed(CASAS);
    }

    /**
     * @param {Array<{id: number, lat: number|string, lng: number|string}>} itens
     * @returns {Array<{lat: number, lng: number, itens: Array}>} na ordem em que os pontos apareceram
     */
    function agrupar(itens) {
        var porChave = {};
        var grupos = [];

        (itens || []).forEach(function (item) {
            var k = chave(item);

            if (!porChave[k]) {
                porChave[k] = { lat: Number(item.lat), lng: Number(item.lng), itens: [] };
                grupos.push(porChave[k]);
            }

            porChave[k].itens.push(item);
        });

        return grupos;
    }

    function ids(grupo) {
        return grupo.itens.map(function (item) { return item.id; });
    }

    /**
     * Pino de um imóvel: a pílula de preço de sempre. Pino de vários: a
     * contagem. O `data-property-ids` (separado por espaço) é o que permite
     * achar o pino a partir de qualquer um dos imóveis dele — ver pilula().
     */
    function htmlDoPino(grupo) {
        var patrocinado = grupo.itens.some(function (item) { return item.is_sponsored; }) ? ' sponsored' : '';

        if (grupo.itens.length === 1) {
            var item = grupo.itens[0];

            return '<div class="price-marker-pill' + patrocinado + '" id="marker-pill-' + item.id + '">' + item.price + '</div>';
        }

        var lista = ids(grupo);

        return '<div class="price-marker-pill multi' + patrocinado + '"'
            + ' id="marker-pill-group-' + lista[0] + '"'
            + ' data-property-ids="' + lista.join(' ') + '"'
            + ' role="button" aria-label="' + lista.length + ' imóveis neste endereço">'
            + '<span class="pill-count">' + lista.length + '</span> imóveis</div>';
    }

    /** Tamanho do ícone: o pino de grupo é um pouco mais largo ("120 imóveis"). */
    function tamanhoDoPino(grupo) {
        return grupo.itens.length === 1
            ? { iconSize: [84, 34], iconAnchor: [42, 34] }
            : { iconSize: [96, 34], iconAnchor: [48, 34] };
    }

    /** A pílula que representa o imóvel no mapa — a dele, ou a do grupo em que ele está. */
    function pilula(id) {
        var limpo = String(id).replace(/[^0-9A-Za-z_-]/g, '');

        if (limpo === '') {
            return null;
        }

        return document.getElementById('marker-pill-' + limpo)
            || document.querySelector('.price-marker-pill[data-property-ids~="' + limpo + '"]');
    }

    /** Todos os imóveis por trás de um conjunto de marcadores (um cluster, por exemplo). */
    function idsDosMarcadores(marcadores) {
        var todos = [];

        (marcadores || []).forEach(function (marcador) {
            var doMarcador = marcador.options.propertyIds
                || (marcador.options.propertyId != null ? [marcador.options.propertyId] : []);

            todos = todos.concat(doMarcador);
        });

        return todos;
    }

    /**
     * Quantos IMÓVEIS um cluster representa. Contar marcadores mostraria "3"
     * num agrupamento que tem um pino de 6 unidades e mais dois imóveis.
     */
    function totalDeImoveis(marcadores) {
        return idsDosMarcadores(marcadores).length;
    }

    global.HabitawebPinGroups = {
        agrupar: agrupar,
        ids: ids,
        htmlDoPino: htmlDoPino,
        tamanhoDoPino: tamanhoDoPino,
        pilula: pilula,
        idsDosMarcadores: idsDosMarcadores,
        totalDeImoveis: totalDeImoveis
    };
})(window);
