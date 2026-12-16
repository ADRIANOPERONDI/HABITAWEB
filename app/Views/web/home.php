<?= $this->extend('Layouts/public') ?>

<?= $this->section('title') ?>Encontre seu lugar ideal<?= $this->endSection() ?>

<?= $this->section('content') ?>

<!-- Hero Section Airbnb-style -->
<section class="hero-section-clean" style="background-image: url('<?= app_setting('home.hero_banner', 'https://images.unsplash.com/photo-1512917774080-9991f1c4c750?auto=format&fit=crop&w=1920&q=80') ?>');">
    <div class="hero-text-content px-3">
        <h1 class="display-3 fw-bold text-white mb-2 animate-fade-in"><?= app_setting('home.hero_title', 'Onde você quer morar?') ?></h1>
        <p class="fs-4 text-white opacity-75 animate-fade-in" style="animation-delay: 0.1s;"><?= app_setting('home.hero_subtitle', 'Descubra os melhores imóveis da sua região com quem entende do assunto.') ?></p>
    </div>
</section>

<!-- Floating Search Bar -->
<div class="container animate-fade-in" style="animation-delay: 0.2s;">
    
    <form action="<?= site_url('imoveis') ?>" method="GET" class="search-container-floating">
        
        <div class="search-item">
            <label>QUERO</label>
            <select name="tipo_negocio" class="select2-public">
                <option value="VENDA" selected>Comprar</option>
            <option value="ALUGUEL">Alugar</option>
            </select>
        </div>

        <div class="search-item flex-large">
            <label>CIDADE</label>
            <select name="cidade" class="select2-public">
                <option value="">Selecione</option>
                <?php foreach($cidades as $c): ?>
                    <option value="<?= esc($c->cidade) ?>"><?= esc($c->cidade) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="search-item">
            <label>CATEGORIA</label>
            <select name="tipo_imovel" class="select2-public">
                <option value="">Selecione</option>
                <?php foreach($tipos as $t): ?>
                    <option value="<?= esc($t->tipo_imovel) ?>"><?= esc(ucfirst(strtolower($t->tipo_imovel))) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="search-item flex-large">
            <label>BAIRRO</label>
            <select name="bairro" class="select2-public">
                <option value="">Selecione</option>
                <?php foreach($bairros as $b): ?>
                    <option value="<?= esc($b->bairro) ?>"><?= esc($b->bairro) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="search-submit">
            <button type="submit" class="btn-search-round" aria-label="Buscar imóveis">
                <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
            </button>
        </div>
    </form>
</div>

<?php if(!empty($mapPins)): ?>
<!-- Mapa + lista de imóveis (réplica contida da tela de pesquisa) -->
<section class="py-4 mt-4">
    <div class="container">
        <div class="d-flex align-items-center mb-3 px-2">
            <div class="bg-primary rounded-circle d-flex flex-shrink-0 align-items-center justify-content-center me-3" style="width: 45px; height: 45px;">
                <i class="fa-solid fa-map-location-dot text-white fs-5"></i>
            </div>
            <div>
                <h2 class="section-title mb-0">Imóveis no mapa</h2>
                <p class="section-subtitle mb-0"><?= count($mapProperties) ?> <?= count($mapProperties) === 1 ? 'imóvel' : 'imóveis' ?> em destaque · clique num pin para localizar na lista ou desenhe uma área para buscar</p>
            </div>
        </div>

        <div class="home-map-wrapper row g-3">
            <div class="col-lg-7 order-lg-2">
                <div id="homeMap"></div>
            </div>
            <div class="col-lg-5 order-lg-1">
                <div id="homeMapList" class="home-map-list">
                    <?= view('web/partials/_property_map_list', ['properties' => $mapProperties]) ?>
                </div>
            </div>
        </div>
    </div>
</section>
<?php endif; ?>

<!-- Featured Properties Section -->
<section class="py-5 bg-white">
    <div class="container py-4">
        <div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-4 px-2">
            <div>
                <h2 class="section-title">Destaques Recomendados</h2>
                <p class="section-subtitle mb-0">Imóveis em destaque e os anúncios mais recentes.</p>
            </div>
            <a href="<?= site_url('imoveis') ?>" class="btn btn-link text-dark fw-bold text-decoration-none text-nowrap">
                Ver todos <i class="fa-solid fa-chevron-right ms-1"></i>
            </a>
        </div>
        
        <div class="row g-4 p-2">
            <?php if(empty($featuredProperties)): ?>
                <div class="col-12 text-center py-5">
                    <h4>Novos imóveis em breve.</h4>
                </div>
            <?php else: ?>
                <?php foreach($featuredProperties as $property): ?>
                <div class="col-md-6 col-lg-3 mb-4">
                    <div class="card property-card h-100 animate-fade-in shadow-sm border-0 d-flex flex-column">
                        <a href="<?= site_url('imovel/' . $property->id) ?>" class="text-decoration-none h-100 d-flex flex-column">
                            <?php // Sem height inline: .property-card .card-img-top-wrapper ja define a
                                  // proporcao por padding-top:75% (public.css). O height nao
                                  // cancela o padding, ele SOMA - o card saia com quase o dobro
                                  // da altura pretendida. ?>
                            <div class="card-img-top-wrapper position-relative" style="overflow: hidden;">
                                     <div class="position-absolute top-0 start-0 m-3 z-3 d-flex flex-column gap-2">
                                        <span class="badge bg-white text-dark shadow-sm rounded-pill px-3 py-2 fw-bold">
                                            <?= $property->tipo_negocio === 'VENDA' ? 'Venda' : 'Aluguel' ?>
                                        </span>
                                        <?php if($property->is_destaque || (isset($property->highlight_level) && $property->highlight_level > 0)): ?>
                                            <span class="badge bg-warning text-dark shadow-sm rounded-pill px-3 py-2 fw-bold"><i class="fa-solid fa-certificate me-1"></i> Patrocinado</span>
                                        <?php endif; ?>
                                        <?php if($property->is_novo && !$property->is_destaque): ?>
                                            <span class="badge bg-success text-white shadow-sm rounded-pill px-3 py-2 fw-bold">Novo</span>
                                        <?php endif; ?>
                                        <?php if($property->is_exclusivo): ?>
                                            <span class="badge bg-primary text-white shadow-sm rounded-pill px-3 py-2 fw-bold" style="background-color: #6f42c1 !important;">
                                                <i class="fa-solid fa-shield-halved me-1"></i> Exclusivo
                                            </span>
                                        <?php endif; ?>
                                        <?php if($property->is_verified): ?>
                                            <span class="badge bg-info text-white shadow-sm rounded-pill px-3 py-2 fw-bold" style="background-color: #0d6efd !important;">
                                                <i class="fa-solid fa-check-double me-1"></i> Verificado
                                            </span>
                                        <?php endif; ?>
                                     </div>
                                    
                                    <?php if($property->cover_image): ?>
                                        <img src="<?= media_variant_url($property->cover_image, 'card') ?>" class="card-img-top w-100 h-100" style="object-fit: cover;" alt="<?= esc($property->titulo) ?>" loading="lazy" decoding="async" onerror="this.src='<?= base_url('assets/img/placeholder-house.png') ?>'">
                                    <?php else: ?>
                                        <img src="<?= base_url('assets/img/placeholder-house.png') ?>" class="card-img-top w-100 h-100" style="object-fit: cover;" alt="Sem Foto" loading="lazy" decoding="async">
                                    <?php endif; ?>
                                </div>
                                <div class="card-body p-3 d-flex flex-column flex-grow-1">
                                    <div class="d-flex justify-content-between align-items-start mb-1">
                                        <h6 class="fw-bold mb-0 text-dark text-truncate w-75"><?= esc($property->bairro) ?>, <?= esc($property->cidade) ?></h6>
                                        <?php if(isset($property->highlight_level) && $property->highlight_level > 0): ?>
                                            <small class="badge bg-secondary text-white"><i class="fa-solid fa-arrow-up me-1"></i> Top</small>
                                        <?php endif; ?>
                                    </div>
                                    <p class="text-muted x-small mb-2 text-truncate"><?= esc($property->titulo) ?></p>

                                    <?php $specs = property_specs($property); ?>
                                    <?php if ($specs): ?>
                                    <div class="property-specs d-flex gap-2 mb-2 text-muted x-small border-bottom pb-2">
                                        <?php foreach ($specs as $spec): ?>
                                            <span title="<?= esc($spec['label']) ?>"><i class="fa-solid <?= $spec['icon'] ?>"></i> <?= esc($spec['value']) ?></span>
                                        <?php endforeach; ?>
                                    </div>
                                    <?php endif; ?>
                                    
                                    <div class="mt-auto d-flex align-items-center justify-content-between">
                                        <div class="fw-bold text-dark"><?= price_label((float) $property->preco, $property->tipo_negocio) ?></div>
                                    </div>
                                </div>
                            </a>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
</section>

<!-- Partners / Agencies Section -->
<?php // Só imobiliárias com vitrine no plano (AccountService::getFeaturedPartners). Sem nenhuma, a seção some. ?>
<?php if (! empty($partners)): ?>
<section class="py-5 border-top bg-light">
    <div class="container">
        <div class="text-center mb-5">
            <h2 class="section-title">Parceiros em destaque</h2>
            <p class="section-subtitle">Conheça as imobiliárias em destaque na plataforma.</p>
        </div>
        
        <div class="row g-4 justify-content-center">
            <?php foreach($partners as $partner): ?>
            <div class="col-6 col-md-3 col-lg-2">
                <a href="<?= partner_url($partner) ?>" class="text-decoration-none">
                    <div class="partner-card animate-fade-in bg-white shadow-sm h-100 p-3 rounded-4 position-relative">
                        <?php if($partner->is_verified): ?>
                            <div class="position-absolute top-0 end-0 m-2 text-primary" title="Parceiro Verificado">
                                <i class="fa-solid fa-circle-check fs-6"></i>
                            </div>
                        <?php endif; ?>
                        <?php if (!empty($partner->logo)): ?>
                            <img src="<?= media_url($partner->logo) ?>" alt="<?= esc($partner->nome) ?>" class="partner-logo mb-2" loading="lazy" decoding="async">
                        <?php else: ?>
                            <?php // Logo não é obrigatório no cadastro. Sem ele, saía <img src=""> (ícone de
                                  // imagem quebrada); a inicial do nome no mesmo círculo de 80px mantém a grade
                                  // alinhada — padrão de web/partners/index.php. ?>
                            <div class="partner-logo partner-logo-fallback mb-2 d-inline-flex align-items-center justify-content-center text-primary fw-bold fs-3" aria-hidden="true"><?= esc(mb_strtoupper(mb_substr(trim((string) $partner->nome), 0, 1))) ?></div>
                        <?php endif; ?>
                        <div class="small fw-bold text-dark text-truncate d-block"><?= esc($partner->nome) ?></div>
                        <span class="xsmall text-muted text-uppercase" style="font-size: 10px;"><?= esc($partner->tipo_conta) ?></span>
                    </div>
                </a>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
</section>
<?php endif; ?>

<!-- Call to Action Section -->
<section class="py-5">
    <div class="container">
        <div class="rounded-5 overflow-hidden position-relative p-5 text-white" style="background: linear-gradient(rgba(0,0,0,0.4), rgba(0,0,0,0.4)), url('<?= app_setting('home.cta_banner', 'https://images.unsplash.com/photo-1560518883-ce09059eeffa?auto=format&fit=crop&w=1200&q=80') ?>'); background-size: cover; background-position: center;">
            <div class="row align-items-center">
                <div class="col-lg-6">
                    <h2 class="display-5 fw-bold mb-4"><?= app_setting('home.cta_title', 'Anuncie seu imóvel para milhares de pessoas') ?></h2>
                    <p class="fs-5 mb-5 opacity-75"><?= app_setting('home.cta_subtitle', 'Seja você um proprietário, corretor ou imobiliária, o nosso portal é o lugar certo para fechar negócio.') ?></p>
                    <a href="<?= site_url('register') ?>" class="btn btn-light btn-lg rounded-pill px-5 py-3 fw-bold text-primary">Começar agora</a>
                </div>
            </div>
        </div>
    </div>
</section>

<?= $this->endSection() ?>

<?php if(!empty($mapPins)): ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin="" />
<link rel="stylesheet" href="https://unpkg.com/leaflet.markercluster@1.4.1/dist/MarkerCluster.css" />
<style>
    #homeMap { height: 560px; border-radius: 1rem; overflow: hidden; z-index: 0; }
    .home-map-list { height: 560px; overflow-y: auto; padding-right: 6px; }
    .map-property-card.is-active { outline: 2px solid var(--bs-primary, #0d6efd); outline-offset: 2px; border-radius: 1rem; }
    @media (max-width: 991.98px) {
        #homeMap { height: 380px; }
        .home-map-list { height: auto; max-height: 520px; margin-top: .5rem; }
    }
</style>
<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin=""></script>
<script src="https://unpkg.com/leaflet.markercluster@1.4.1/dist/leaflet.markercluster.js"></script>
<script src="<?= base_url('assets/js/map-draw-toolbar.js') ?>?v=<?= filemtime(FCPATH . 'assets/js/map-draw-toolbar.js') ?>"></script>
<script src="<?= base_url('assets/js/map-pin-groups.js') ?>?v=<?= filemtime(FCPATH . 'assets/js/map-pin-groups.js') ?>"></script>
<script>
document.addEventListener('DOMContentLoaded', function() {
    const el = document.getElementById('homeMap');
    if (!el || typeof L === 'undefined') return;

    const pins = <?= json_encode($mapPins, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    if (!pins.length) return;

    const map = L.map('homeMap', { zoomControl: false, scrollWheelZoom: false })
        .setView([-14.235, -51.925], 4);
    // Botões de zoom com nome em português (o Leaflet usa o title como nome acessível).
    L.control.zoom({ zoomInTitle: 'Aproximar', zoomOutTitle: 'Afastar' }).addTo(map);
    L.tileLayer(<?= json_encode(config('Map')->tileUrl) ?>, {
        maxZoom: <?= (int) config('Map')->tileMaxZoom ?>,
        tileSize: <?= (int) config('Map')->tileSize ?>,
        zoomOffset: <?= (int) config('Map')->tileZoomOffset ?>,
        referrerPolicy: <?= json_encode(config('Map')->tileReferrerPolicy) ?>,
        attribution: <?= json_encode(config('Map')->tileAttribution) ?>

    }).addTo(map);

    const markers = L.markerClusterGroup({
        showCoverageOnHover: false,
        maxClusterRadius: 42,
        spiderfyOnMaxZoom: true,
        iconCreateFunction: function(cluster) {
            // Imóveis, não marcadores: um pino de grupo vale pelas unidades que tem.
            const count = HabitawebPinGroups.totalDeImoveis(cluster.getAllChildMarkers());
            const size = count > 100 ? 58 : (count > 40 ? 50 : 42);
            const sizeClass = count > 100 ? 'xlarge' : (count > 40 ? 'large' : '');
            return L.divIcon({
                html: `<div class="premium-cluster-bubble ${sizeClass}">${count}</div>`,
                className: 'premium-cluster-icon',
                iconSize: L.point(size, size)
            });
        }
    });

    const markersById = {};

    // Sincroniza pin <-> card (como na tela de pesquisa): destaca o pin e a
    // ficha correspondente e rola a lista até ela.
    function activateProperty(id) {
        document.querySelectorAll('.price-marker-pill.active').forEach(e => e.classList.remove('active'));
        document.querySelectorAll('.map-property-card.is-active').forEach(e => e.classList.remove('is-active'));

        const pill = HabitawebPinGroups.pilula(id);
        if (pill) pill.classList.add('active');

        const card = document.getElementById('property-card-' + id);
        if (card) {
            card.classList.add('is-active');
            card.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }
    }

    // Pino de grupo (várias unidades no mesmo endereço): destaca todas as
    // fichas dele e rola até a primeira.
    function activateGroup(ids) {
        activateProperty(ids[0]);
        ids.slice(1).forEach(function(id) {
            const card = document.getElementById('property-card-' + id);
            if (card) card.classList.add('is-active');
        });
    }

    // Imóveis no mesmo ponto entram como UM pino com a contagem, em vez de uma
    // pilha de preços sobrepostos (assets/js/map-pin-groups.js).
    const layers = HabitawebPinGroups.agrupar(pins).map(function(grupo) {
        const ids = HabitawebPinGroups.ids(grupo);
        const icon = L.divIcon(Object.assign({
            className: 'custom-pin',
            html: HabitawebPinGroups.htmlDoPino(grupo)
        }, HabitawebPinGroups.tamanhoDoPino(grupo)));
        const marker = L.marker([grupo.lat, grupo.lng], { icon, propertyId: ids[0], propertyIds: ids });
        ids.forEach(function(id) { markersById[id] = marker; });
        marker.on('click', function() { activateGroup(ids); });
        return marker;
    });
    markers.addLayers(layers);
    map.addLayer(markers);

    const bounds = L.latLngBounds(pins.map(p => [p.lat, p.lng]));
    if (bounds.isValid()) {
        map.fitBounds(bounds.pad(0.2), { maxZoom: 14 });
    }
    requestAnimationFrame(() => map.invalidateSize());

    // Perímetro: desenhar uma área aqui leva para a busca com o polígono já
    // aplicado — lá existem o filtro por polígono, os demais filtros, paginação
    // e a lista do celular; a home segue sendo só a vitrine de destaques.
    // Controle no canto superior direito: o zoom fica à esquerda e a atribuição
    // embaixo à direita, então nada se sobrepõe (também no celular).
    if (window.HabitawebMapDraw) {
        HabitawebMapDraw.attach(map, {
            position: 'topright',
            assetsBase: <?= json_encode(base_url('assets/js/leaflet-draw'), JSON_UNESCAPED_SLASHES) ?>,
            onCreated: function (layer, coords) {
                window.location.href = <?= json_encode(site_url('imoveis/mapa'), JSON_UNESCAPED_SLASHES) ?>
                    + '?polygon=' + encodeURIComponent(JSON.stringify(coords));
            }
        });
    }

    // Passar o mouse sobre uma ficha destaca o pin correspondente no mapa.
    document.querySelectorAll('#homeMapList .map-property-card').forEach(function(card) {
        card.addEventListener('mouseenter', function() {
            const id = card.getAttribute('data-id');
            document.querySelectorAll('.price-marker-pill.active').forEach(e => e.classList.remove('active'));
            const pill = HabitawebPinGroups.pilula(id);
            if (pill) pill.classList.add('active');
        });
    });
});
</script>
<?= $this->endSection() ?>
<?php endif; ?>
