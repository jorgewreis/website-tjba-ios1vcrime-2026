const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const os = require('node:os');
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');

const base = process.env.REI351_PREVIEW_URL || 'http://127.0.0.1:8173';
const previewOrigin = new URL(base).origin;
const evidence = process.env.REI351_EVIDENCE_DIR || fs.mkdtempSync(path.join(os.tmpdir(), 'rei351-ui-evidence-'));
fs.mkdirSync(evidence, { recursive: true });

async function prepare(page) {
  await page.route('**/*', route => {
    const url = new URL(route.request().url());
    return url.origin === previewOrigin || ['fonts.googleapis.com', 'fonts.gstatic.com'].includes(url.hostname)
      ? route.continue()
      : route.abort();
  });
}

(async () => {
  const browser = await chromium.launch({ headless: true, executablePath: process.env.CHROMIUM_BIN || undefined });
  try {
    for (const [name, routePath] of [['dashboard', '/preview-dashboard'], ['dashboard2', '/preview-dashboard2']]) {
      const desktop = await browser.newPage({ viewport: { width: 1468, height: 941 }, deviceScaleFactor: 1 });
      await prepare(desktop);
      if (name === 'dashboard2') await desktop.route('**/api/dashboard/resumo-v2.php', async route => {
        await new Promise(resolve => setTimeout(resolve, 450));
        return route.continue();
      });
      const consoleErrors = [];
      desktop.on('pageerror', error => consoleErrors.push(error.message));
      desktop.on('console', message => { if (message.type() === 'error') consoleErrors.push(message.text()); });
      desktop.on('requestfailed', request => {
        if (new URL(request.url()).origin === previewOrigin) consoleErrors.push(`request failed: ${request.method()} ${request.url()} (${request.failure()?.errorText || 'unknown'})`);
      });
      const response = await desktop.goto(base + routePath, { waitUntil: 'domcontentloaded' });
      assert.equal(response.status(), 200, `${name} HTTP`);
      await desktop.getByText('DADOS SINTÉTICOS · PRÉVIA VISUAL LOCAL · NÃO É HOMOLOGAÇÃO').waitFor();
      if (name === 'dashboard2') {
        assert.equal(await desktop.locator('#dashboard2').getAttribute('aria-busy'), 'true', 'dashboard inicia em carregamento acessível');
        assert.ok(await desktop.locator('.dashboard2-skeleton').count() >= 15, 'skeletons individuais visíveis durante carga');
        await desktop.locator('#dashboard2[aria-busy="false"]').waitFor();
      }
      await desktop.waitForTimeout(500);
      if (name === 'dashboard2') await desktop.locator('.synthetic-preview-banner').evaluate(element => element.remove());
      assert.equal(await desktop.evaluate(() => document.documentElement.scrollWidth), 1468, `${name} sem overflow desktop`);
      if (name === 'dashboard2') {
        assert.equal(await desktop.locator('.spacing-top-page').evaluate(element => parseFloat(getComputedStyle(element).height)) <= 5, true, 'sem espaço superior herdado');
      }

      if (name === 'dashboard2') {
        const rows = await desktop.locator('.dashboard2-row').evaluateAll(items => items.map(row => [...row.querySelectorAll(':scope > section h2')].map(h => h.textContent.trim())));
        assert.deepEqual(rows, [
          ['Meu trabalho', 'Fluxo operacional de expedientes', 'Radar de prazos', 'Evolução da fila de trabalho', 'Pendências da unidade'],
          ['Agenda da unidade', 'Visão da Vara (últimos 30 dias)', 'Envelhecimento das pendências', 'Prontidão das audiências'],
        ]);
        assert.equal(await desktop.locator('.dashboard2-unit-kpi').count(), 6, 'seis indicadores da produtividade geral no topo');
        assert.equal(await desktop.locator('.dashboard2-unit-kpi canvas').evaluateAll(items => items.filter(canvas => Chart.getChart(canvas)).length), 6, 'cada KPI tem um gráfico Chart.js ativo');
        assert.deepEqual(await desktop.locator('.dashboard2-unit-kpi .dashboard2-work-value').allTextContents(), ['148', '86 / 73', '12', '7', '52', '39']);
        const chart = key => desktop.evaluate(id => {
          const instance = Chart.getChart(document.getElementById(`d2-unit-${id}-chart`));
          return { type: instance.config.type, datasets: instance.data.datasets.map(item => ({ type: item.type, stepped: item.stepped, tension: item.tension, fill: item.fill, color: item.borderColor })), labels: instance.data.labels };
        }, key);
        assert.equal((await chart('offices')).type, 'bar');
        assert.deepEqual((await chart('letters')).datasets.map(item => item.color), ['#7b20e8', '#38bd63']);
        assert.equal((await chart('letters')).type, 'bar', 'Cartas renderiza barras agrupadas no Chart.js');
        assert.deepEqual((await chart('letters')).datasets.map(item => item.type), ['bar', 'bar'], 'Cartas exibe duas séries de barras pareadas');
        assert.equal((await chart('edicts')).datasets[0].tension, 0);
        assert.deepEqual((await chart('protection')).labels, ['Jan', 'Fev', 'Mar', 'Abr', 'Mai', 'Jun']);
        assert.equal((await chart('guides')).datasets[0].fill, true);
        assert.equal((await chart('hearings')).datasets[0].stepped, true);
        assert.equal(await desktop.locator('.dashboard2-unit-vision .dashboard2-vision-legend span').count(), 2, 'Visão da Vara compara dois períodos');
        assert.deepEqual(await desktop.locator('.dashboard2-work-demo-head > span').allTextContents(), ['Atividade', 'Resultado', 'Tendência', 'Evolução (30 dias)'], 'Meu trabalho usa resultado e evolução para o período selecionado');
        assert.equal(await desktop.locator('.dashboard2-work-sparkline-chart').evaluateAll(items => items.filter(canvas => Chart.getChart(canvas)).length), 8, 'oito tendências individuais são gráficos ativos');
        assert.equal(await desktop.locator('.dashboard2-agenda-days').evaluate(element => getComputedStyle(element).gridTemplateRows.split(' ').length), 7, 'agenda mostra semana lateral no desktop');
        assert.ok(await desktop.locator('.dashboard2-sr-only').count() >= 17, 'gráficos oferecem tabela de dados acessível');

        const edicts = desktop.locator('#d2-unit-edicts-chart');
        await edicts.focus();
        await edicts.press('ArrowRight');
        assert.equal(await edicts.evaluate(canvas => Chart.getChart(canvas).getActiveElements().length), 1, 'gráfico navega por teclado');
        await edicts.press('Escape');

        await desktop.locator('#d2-period-toggle').click();
        await desktop.keyboard.press('ArrowDown');
        assert.equal(await desktop.getByRole('option').nth(2).evaluate(option => option === document.activeElement), true, 'seta para baixo navega nas opções do período');
        await desktop.keyboard.press('End');
        assert.equal(await desktop.getByRole('option').nth(2).evaluate(option => option === document.activeElement), true, 'End leva à última opção do período');
        await desktop.keyboard.press('Home');
        await desktop.keyboard.press('ArrowDown');
        await desktop.keyboard.press('Enter');
        assert.equal(await desktop.locator('#d2-period-label').innerText(), 'Últimos 30 dias', 'Enter seleciona a opção focada');
        await desktop.locator('#d2-period-toggle').click();
        await desktop.keyboard.press('Escape');
        assert.equal(await desktop.locator('#d2-period-toggle').getAttribute('aria-expanded'), 'false', 'Escape fecha o menu de períodos');
        await desktop.locator('#d2-period-toggle').click();
        await desktop.getByRole('option', { name: 'Últimos 7 dias' }).click();
        assert.equal(await desktop.locator('#d2-period-label').innerText(), 'Últimos 7 dias');
        assert.equal(await desktop.locator('#d2-unit-offices-value').innerText(), '35');
        await desktop.locator('#d2-filter-toggle').click();
        assert.equal(await desktop.locator('#d2-filter-notice').isVisible(), true, 'limitação do filtro aparece sem simular dados');
        await desktop.locator('#d2-filter-toggle').click();
        await desktop.locator('#d2-layout-toggle').click();
        assert.equal(await desktop.locator('#dashboard2').evaluate(element => element.classList.contains('is-compact')), true, 'layout compacto é alternável');
        await desktop.locator('#d2-layout-toggle').click();
        await desktop.locator('#d2-customize-toggle').click();
        assert.equal(await desktop.locator('.dashboard2-unit-kpi').first().getAttribute('draggable'), 'true');
        const originalKpi = await desktop.locator('.dashboard2-unit-kpi h2').first().innerText();
        await desktop.locator('.dashboard2-unit-kpi').first().focus();
        await desktop.keyboard.press('ArrowDown');
        assert.notEqual(await desktop.locator('.dashboard2-unit-kpi h2').first().innerText(), originalKpi, 'cards podem ser reordenados por teclado');
        await desktop.keyboard.press('ArrowUp');
        await desktop.locator('#d2-customize-toggle').click();
        await desktop.locator('#d2-add-widget').click();
        await desktop.getByRole('dialog', { name: 'Widgets do dashboard' }).waitFor();
        await desktop.locator('#d2-widget-dialog-done').click();
        const expand = desktop.getByRole('button', { name: 'Expandir Radar de prazos' });
        await expand.click();
        assert.equal(await desktop.getByRole('dialog', { name: 'Radar de prazos' }).count(), 1, 'card expande em diálogo acessível');
        await desktop.keyboard.press('Escape');
        assert.equal(await desktop.getByRole('dialog').count(), 0);
        assert.equal(await desktop.evaluate(() => document.activeElement?.getAttribute('aria-label')), 'Expandir Radar de prazos');
        await desktop.locator('#d2-agenda-next').click();
        assert.match(await desktop.locator('#d2-agenda-range').innerText(), /jun/);
        await desktop.locator('.dashboard2-agenda-day').nth(1).click();
        assert.match(await desktop.locator('.dashboard2-agenda-selected-day h3').innerText(), /terça-feira/i);
        await desktop.locator('#d2-agenda-prev').click();
        await desktop.locator('.dashboard2-agenda-day').first().click();
        await desktop.locator('#d2-period-toggle').click();
        await desktop.getByRole('option', { name: 'Últimos 30 dias' }).click();
      }
      assert.deepEqual(consoleErrors, [], `${name} sem erros de JavaScript no console`);
      await desktop.screenshot({ path: path.join(evidence, `${name}-desktop.png`), fullPage: true });
      await desktop.close();

      const mobile = await browser.newPage({ viewport: { width: 390, height: 844 }, deviceScaleFactor: 1, isMobile: true, hasTouch: true });
      await prepare(mobile);
      const mobileResponse = await mobile.goto(base + routePath, { waitUntil: 'domcontentloaded' });
      assert.equal(mobileResponse.status(), 200, `${name} mobile HTTP`);
      await mobile.getByText('DADOS SINTÉTICOS · PRÉVIA VISUAL LOCAL · NÃO É HOMOLOGAÇÃO').waitFor();
      await mobile.waitForTimeout(500);
      if (name === 'dashboard2') await mobile.locator('.synthetic-preview-banner').evaluate(element => element.remove());
      const mobileState = await mobile.evaluate(() => ({ width: visualViewport.width, documentWidth: document.documentElement.scrollWidth }));
      assert.equal(mobileState.documentWidth, mobileState.width, `${name} sem overflow mobile`);
      if (name === 'dashboard2') {
        assert.equal(await mobile.locator('.dashboard2-unit-kpi canvas').evaluateAll(items => items.filter(canvas => Chart.getChart(canvas)).length), 6, 'gráficos dos KPIs ativos no celular');
        assert.equal(await mobile.locator('.dashboard2-agenda-days').evaluate(element => getComputedStyle(element).display), 'flex', 'agenda vira trilho horizontal no celular');
      }
      await mobile.screenshot({ path: path.join(evidence, `${name}-mobile.png`), fullPage: true });
      await mobile.close();
    }
    const liveLike = await browser.newPage({ viewport: { width: 1468, height: 941 } });
    await prepare(liveLike);
    let sentTotal = 30;
    await liveLike.route('**/api/dashboard/resumo-v2.php', route => route.fulfill({ json: {
      geral: { cartas_cadastradas: { expedidas: sentTotal, recebidas: 60, ultimos_30_dias: { labels: Array.from({ length: 30 }, (_, i) => String(i + 1)), expedidas: Array(30).fill(1), recebidas: Array(30).fill(2) } } },
      setor: { conectado: false }, alertas: []
    } }));
    await liveLike.goto(base + '/preview-dashboard2');
    await liveLike.locator('#dashboard2[aria-busy="false"]').waitFor();
    assert.equal(await liveLike.locator('#d2-unit-letters-value').innerText(), '30 / 60');
    assert.equal(await liveLike.locator('#d2-unit-letters-chart').evaluate(el => !!Chart.getChart(el)), true);
    assert.equal(await liveLike.locator('#d2-unit-letters-chart-data-table tbody tr').count(), 30);
    sentTotal = 31;
    await liveLike.reload();
    await liveLike.locator('#dashboard2[aria-busy="false"]').waitFor();
    assert.equal(await liveLike.locator('#d2-unit-letters-value').innerText(), 'Indisponível');
    assert.equal(await liveLike.locator('#d2-unit-letters-chart').isVisible(), false);
    await liveLike.close();
    console.log(`PASS desktop/mobile para as duas páginas; evidências sintéticas: ${evidence}`);
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exitCode = 1; });
