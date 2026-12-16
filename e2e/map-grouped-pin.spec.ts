import { test, expect, type Page } from '@playwright/test';

/**
 * Imóveis no mesmo ponto viram um pino só, com a contagem.
 *
 * Várias unidades do mesmo prédio (ou anúncios que a origem só localiza pela
 * mesma esquina) têm exatamente a mesma coordenada. Com um pino por imóvel, o
 * mapa abria uma pilha de preços sobrepostos que não dava para ler nem clicar
 * — o defeito que motivou este trabalho, numa esquina de São Miguel do Oeste.
 *
 * A resposta da API do mapa é roteirizada: o teste é sobre o que a TELA faz
 * com dois imóveis na mesma coordenada, não sobre quais imóveis as fixtures do
 * e2e têm. Por isso também não precisa de login nem de `e2e:setup`.
 */
const ESQUINA = { lat: '-26.7278950', lng: '-53.5178440' };

type Pino = { id: number; lat: string; lng: string; price: string };

function pino(id: number, ponto: { lat: string; lng: string }, price: string): Pino & Record<string, unknown> {
  return { id, ...ponto, price, operation: 'VENDA', is_sponsored: false, url: `/imovel/${id}` };
}

async function abrirMapaCom(page: Page, pinos: ReturnType<typeof pino>[]): Promise<void> {
  await page.route('**/api/imoveis/mapa**', (route) =>
    route.fulfill({
      json: {
        success: true,
        map_data: pinos,
        list_html: '',
        count: pinos.length,
        map_count: pinos.length,
        page: 1,
        per_page: 18,
        has_more: false,
        next_page: null,
      },
    }),
  );
  await page.goto('/imoveis/mapa');
  await expect(page.locator('#map .leaflet-marker-icon').first()).toBeVisible({ timeout: 15_000 });
}

test.describe('Pino único para imóveis no mesmo ponto', () => {
  test('dois imóveis na mesma coordenada viram um pino com a contagem', async ({ page }) => {
    await abrirMapaCom(page, [
      pino(9101, ESQUINA, 'R$ 230 mil'),
      pino(9102, ESQUINA, 'R$ 450 mil'),
      // Salvador: longe o bastante para não entrar em agrupamento por
      // proximidade com São Miguel do Oeste no zoom inicial (Brasil inteiro).
      pino(9103, { lat: '-12.9714000', lng: '-38.5014000' }, 'R$ 1,2 mi'),
    ]);

    const grupo = page.locator('.price-marker-pill.multi');
    await expect(grupo).toHaveCount(1);
    await expect(grupo).toHaveText('2 imóveis');
    await expect(grupo).toHaveAttribute('data-property-ids', '9101 9102');

    // Os dois não aparecem também como pinos de preço soltos, um em cima do outro.
    await expect(page.locator('#marker-pill-9101')).toHaveCount(0);
    await expect(page.locator('#marker-pill-9102')).toHaveCount(0);

    // Imóvel sozinho no ponto dele continua sendo a pílula de preço de sempre.
    await expect(page.locator('#marker-pill-9103')).toHaveText('R$ 1,2 mi');
  });

  test('clicar no pino de grupo lista só os imóveis dele', async ({ page }) => {
    await abrirMapaCom(page, [
      pino(9101, ESQUINA, 'R$ 230 mil'),
      pino(9102, ESQUINA, 'R$ 450 mil'),
      pino(9103, { lat: '-12.9714000', lng: '-38.5014000' }, 'R$ 1,2 mi'),
    ]);

    const pedidoDaLista = page.waitForRequest((req) => {
      const url = decodeURIComponent(req.url());

      return url.includes('/api/imoveis/mapa') && url.includes('list_only=1') && url.includes('property_ids=9101,9102');
    });

    await page.locator('.price-marker-pill.multi').click();
    await pedidoDaLista;

    await expect(page.locator('.price-marker-pill.multi')).toHaveClass(/active/);
    // A resposta desse clique é só da lista; "0 imóveis no mapa" seria falso.
    await expect(page.locator('#mapResultsSubtitle')).toHaveText('Imóveis do ponto selecionado no mapa');
  });

  test('o agrupamento por proximidade conta imóveis, não marcadores', async ({ page }) => {
    // Um pino de 2 unidades e um vizinho a ~300 m: no zoom do Brasil inteiro
    // os dois marcadores se juntam numa bolha — que tem de dizer 3, não 2.
    await abrirMapaCom(page, [
      pino(9101, ESQUINA, 'R$ 230 mil'),
      pino(9102, ESQUINA, 'R$ 450 mil'),
      pino(9103, { lat: '-26.7305000', lng: '-53.5190000' }, 'R$ 1,2 mi'),
    ]);

    await expect(page.locator('.premium-cluster-bubble')).toHaveCount(1);
    await expect(page.locator('.premium-cluster-bubble')).toHaveText('3');
  });
});
