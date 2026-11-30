const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const os = require('node:os');
const { loadPlaywright } = require('../helpers/playwright-runtime.cjs');
const { chromium } = loadPlaywright();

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
      if (name === 'dashboard2') await desktop.route('**/api/dashboard/resumo-v2.php*', async route => {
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
      if (name === 'dashboard2') {
        assert.equal(await desktop.locator('#dashboard2').getAttribute('aria-busy'), 'true', 'dashboard inicia em carregamento acessível');
        assert.ok(await desktop.locator('.dashboard2-skeleton').count() >= 15, 'skeletons individuais visíveis durante carga');
        await desktop.locator('#dashboard2[aria-busy="false"]').waitFor();
      }
      await desktop.getByText('DADOS SINTÉTICOS · PRÉVIA VISUAL LOCAL · NÃO É HOMOLOGAÇÃO').waitFor();
      await desktop.waitForTimeout(500);
      if (name === 'dashboard2') await desktop.locator('.synthetic-preview-banner').evaluate(element => element.remove());
      assert.equal(await desktop.evaluate(() => document.documentElement.scrollWidth), 1468, `${name} sem overflow desktop`);
      if (name === 'dashboard2') {
        assert.ok(await desktop.locator('.spacing-top-page').evaluate(element => parseFloat(getComputedStyle(element).height)) >= 100, 'reserva espaço para a barra fixa desktop do shell TJBA');
        const topbar = await desktop.evaluate(() => {
          const bar = document.createElement('div');
          bar.id = 'test-shell-navbar';
          bar.style.cssText = 'position:fixed;z-index:700;top:16px;left:0;width:100%;height:64px';
          document.body.append(bar);
          const barBottom = bar.getBoundingClientRect().bottom;
          const titleTop = document.querySelector('.dashboard2-welcome h1').getBoundingClientRect().top;
          bar.remove();
          return { barBottom, titleTop };
        });
        assert.ok(topbar.titleTop >= topbar.barBottom + 16, 'há espaço visível entre barra superior e título');
        assert.match(await desktop.locator('.dashboard2-welcome h1').evaluate(element => getComputedStyle(element).fontFamily), /Bebas Neue/i, 'título usa a fonte aprovada');
        assert.equal(await desktop.locator('.dashboard2-welcome h1').evaluate(element => getComputedStyle(element).textTransform), 'uppercase', 'título acompanha o tratamento tipográfico da página de Cartas');
        assert.equal(await desktop.locator('.dashboard2-page').evaluate(element => getComputedStyle(element).backgroundColor), 'rgb(251, 249, 254)', 'fundo externo acompanha Cartas expedidas e recebidas');
        assert.ok(await desktop.locator('.dashboard2-unit-kpi, .dashboard2-card').evaluateAll(cards => cards.every(card => getComputedStyle(card).backgroundImage.includes('linear-gradient'))), 'todos os cards usam branco em degradê');
        const bebasFaces = await desktop.evaluate(async () => {
          await document.fonts.load('400 42px "Bebas Neue"');
          return [...document.fonts].filter(face => face.family.replaceAll('"', '') === 'Bebas Neue').map(face => face.status);
        });
        assert.ok(bebasFaces.includes('loaded'), 'arquivo Bebas Neue foi carregado pelo navegador');
      }

      if (name === 'dashboard2') {
        const rows = await desktop.locator('.dashboard2-row').evaluateAll(items => items.map(row => [...row.querySelectorAll(':scope > section h2')].map(h => h.textContent.trim())));
        assert.deepEqual(rows, [
          ['Meu trabalho', 'Fluxo operacional', 'Radar de prazos', 'Evolução da fila de trabalho', 'Pendências da unidade'],
          ['Agenda da unidade', 'Visão da Vara (período selecionado)', 'Envelhecimento das pendências', 'Prontidão das audiências'],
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
        assert.equal(await desktop.locator('.dashboard2-unit-vision .dashboard2-vision-legend:visible span').count(), 2, 'Visão da Vara compara dois períodos na visualização ativa');
        assert.deepEqual(await desktop.locator('.dashboard2-work-demo-head > span').allTextContents(), ['Atividade', 'Resultado', 'Comparativo'], 'Meu trabalho substitui a tendência pelo comparativo de produtividade');
        assert.equal(await desktop.locator('.dashboard2-work-sparkline-chart').count(), 0, 'Meu trabalho não exibe mais a tendência individual');
        assert.equal(await desktop.locator('.dashboard2-agenda-days').evaluate(element => getComputedStyle(element).gridTemplateRows.split(' ').length), 7, 'agenda mostra semana lateral no desktop');
        assert.ok(await desktop.locator('.dashboard2-sr-only').count() >= 11, 'os gráficos restantes oferecem tabelas de dados acessíveis');

        const edicts = desktop.locator('#d2-unit-edicts-chart');
        await edicts.focus();
        await edicts.press('ArrowRight');
        assert.equal(await edicts.evaluate(canvas => Chart.getChart(canvas).getActiveElements().length), 1, 'gráfico navega por teclado');
        await edicts.press('Escape');

        const lettersChart = desktop.locator('#d2-unit-letters-chart');
        await lettersChart.focus();
        await lettersChart.press('ArrowRight');
        const chartTooltip = desktop.locator('#dashboard2-chart-tooltip');
        await chartTooltip.waitFor({ state: 'visible' });
        assert.match(await chartTooltip.innerText(), /Expedidas[\s\S]*10[\s\S]*Recebidas[\s\S]*7/, 'tooltip mostra valores das duas séries');
        const tooltipBounds = await chartTooltip.boundingBox();
        assert.ok(tooltipBounds.x >= 0 && tooltipBounds.x + tooltipBounds.width <= 1468, 'tooltip não é cortado na viewport');
        assert.equal(await chartTooltip.evaluate(el => el.parentElement === document.body), true, 'tooltip fica fora do canvas e do card');
        await lettersChart.press('Escape');
        assert.equal(await chartTooltip.isVisible(), false, 'Escape fecha o tooltip');
        const protectionChart = desktop.locator('#d2-unit-protection-chart');
        const hoverPoint = await protectionChart.evaluate(canvas => {
          const point = Chart.getChart(canvas).getDatasetMeta(0).data[0];
          const bounds = canvas.getBoundingClientRect();
          return { x: bounds.left + point.x, y: bounds.top + point.y };
        });
        await desktop.mouse.move(hoverPoint.x, hoverPoint.y);
        await chartTooltip.waitFor({ state: 'visible' });
        assert.match(await chartTooltip.innerText(), /Jan[\s\S]*Medidas protetivas cadastradas[\s\S]*1/, 'tooltip do modo sintético informa período e valor');
        const hoverBounds = await chartTooltip.boundingBox();
        assert.ok(hoverBounds.x >= 0 && hoverBounds.x + hoverBounds.width <= 1468, 'tooltip de mouse cabe na viewport');
        await desktop.mouse.move(2, 2);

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
        assert.equal(await desktop.locator('.dashboard2-layout-handle:visible').count(), 30, '15 cards têm alças de mover e redimensionar');
        assert.equal(await desktop.locator('.dashboard2-work').evaluate(el => getComputedStyle(el).gridRowStart), 'span 2');
        assert.equal(await desktop.locator('.dashboard2-row-secondary > section').first().evaluate(el => getComputedStyle(el).gridRowStart), 'span 2');
        const originalKpi = await desktop.locator('.dashboard2-unit-kpi h2').first().innerText();
        await desktop.locator('.dashboard2-unit-kpi .dashboard2-move-handle').first().focus();
        await desktop.keyboard.press('ArrowDown');
        assert.notEqual(await desktop.locator('.dashboard2-unit-kpi h2').first().innerText(), originalKpi, 'cards podem ser reordenados por teclado');
        await desktop.keyboard.press('ArrowUp');
        const flow = desktop.locator('.dashboard2-flow');
        const moveFlow = flow.locator('.dashboard2-move-handle');
        await moveFlow.scrollIntoViewIfNeeded();
        const from = await moveFlow.boundingBox();
        const to = await desktop.locator('.dashboard2-radar').boundingBox();
        await desktop.mouse.move(from.x + from.width / 2, from.y + from.height / 2);
        await desktop.mouse.down();
        await desktop.mouse.move(to.x + to.width / 2, to.y + to.height / 2, { steps: 8 });
        await desktop.mouse.up();
        assert.equal(await desktop.locator('.dashboard2-row-primary > section').nth(1).getAttribute('class'), await desktop.locator('.dashboard2-radar').getAttribute('class'), 'arrastar altera a ordem da faixa');
        const resizeFlow = flow.locator('.dashboard2-resize-handle');
        await resizeFlow.focus();
        await desktop.keyboard.press('ArrowRight');
        assert.equal(await flow.getAttribute('data-cols'), '2', 'teclado aumenta largura');
        await resizeFlow.scrollIntoViewIfNeeded();
        const grip = await resizeFlow.boundingBox();
        await desktop.mouse.move(grip.x + grip.width / 2, grip.y + grip.height / 2);
        await desktop.mouse.down();
        await desktop.mouse.move(grip.x + grip.width / 2, grip.y + grip.height / 2 + 210, { steps: 8 });
        await desktop.mouse.up();
        assert.equal(await flow.getAttribute('data-rows'), '2', 'ponteiro aumenta altura');
        await desktop.locator('#d2-customize-toggle').click();
        assert.equal(await desktop.locator('#dashboard2').evaluate(el => el.classList.contains('has-custom-layout')), true);
        await desktop.reload();
        await desktop.locator('#dashboard2[aria-busy="false"]').waitFor();
        assert.equal(await desktop.locator('.dashboard2-row-primary > section').nth(1).getAttribute('class'), await desktop.locator('.dashboard2-radar').getAttribute('class'), 'ordem persiste após reload');
        assert.equal(await desktop.locator('.dashboard2-flow').getAttribute('data-cols'), '2');
        assert.equal(await desktop.locator('.dashboard2-flow').getAttribute('data-rows'), '2');
        await desktop.locator('#d2-customize-toggle').click();
        await desktop.locator('#d2-layout-reset').click();
        await desktop.locator('#d2-customize-toggle').click();
        assert.equal(await desktop.locator('#dashboard2').evaluate(el => el.classList.contains('has-custom-layout')), false, 'restaura layout original');
        assert.equal(await desktop.locator('.dashboard2-row-primary > section').nth(1).getAttribute('class'), await desktop.locator('.dashboard2-flow').getAttribute('class'));
        await desktop.locator('#d2-add-widget').click();
        const widgetsDialog = desktop.getByRole('dialog', { name: 'Widgets do dashboard' });
        await widgetsDialog.waitFor();
        assert.equal(await desktop.locator('#d2-widget-list input[type="checkbox"]').count(), 15, 'catálogo lista os seis KPIs e nove painéis aprovados');
        const widgetNames = await desktop.locator('#d2-widget-list label span').allTextContents();
        assert.ok(widgetNames.includes('Ofícios Expedidos'), `nomes do catálogo mantêm espaços em títulos com quebra de linha: ${JSON.stringify(widgetNames)}`);
        await widgetsDialog.screenshot({ path: path.join(evidence, 'dashboard2-widgets-dialog.png') });
        await desktop.getByLabel('Exibir Radar de prazos').uncheck();
        assert.equal(await desktop.locator('.dashboard2-radar').isHidden(), true, 'ocultar widget atualiza o painel');
        await desktop.reload();
        await desktop.locator('#dashboard2[aria-busy="false"]').waitFor();
        assert.equal(await desktop.locator('.dashboard2-radar').isHidden(), true, 'preferência por usuário persiste após recarregar');
        await desktop.locator('#d2-add-widget').click();
        await desktop.getByLabel('Exibir Radar de prazos').check();
        assert.equal(await desktop.locator('.dashboard2-radar').isVisible(), true, 'widget retorna ao painel pelo catálogo');
        await desktop.locator('#d2-widget-reset').click();
        await desktop.keyboard.press('Escape');
        assert.equal(await desktop.locator('#d2-widget-dialog').evaluate(element => element.open), false, 'Escape fecha o catálogo acessível');
        assert.equal(await desktop.evaluate(() => document.activeElement?.id), 'd2-add-widget', 'foco retorna ao botão que abriu o catálogo');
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
        await mobile.locator('#d2-customize-toggle').click();
        const firstTitle = await mobile.locator('.dashboard2-unit-kpi h2').first().innerText();
        const moveHandle = mobile.locator('.dashboard2-unit-kpi .dashboard2-move-handle').first();
        await moveHandle.scrollIntoViewIfNeeded();
        const touchFrom = await moveHandle.boundingBox();
        const touchTarget = await mobile.locator('.dashboard2-unit-kpi').nth(1).boundingBox();
        const cdp = await mobile.context().newCDPSession(mobile);
        await cdp.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x: touchFrom.x + 10, y: touchFrom.y + 10 }] });
        await cdp.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x: touchTarget.x + touchTarget.width / 2, y: touchTarget.y + touchTarget.height / 2 }] });
        await cdp.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
        assert.notEqual(await mobile.locator('.dashboard2-unit-kpi h2').first().innerText(), firstTitle, 'toque move card dentro da faixa');
        const resized = mobile.locator('.dashboard2-unit-kpi').first();
        const resizedTitle = await resized.locator('h2').getAttribute('id');
        const touchGrip = await resized.locator('.dashboard2-resize-handle').boundingBox();
        await cdp.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x: touchGrip.x + 10, y: touchGrip.y + 10 }] });
        await cdp.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x: touchGrip.x + 120, y: touchGrip.y + 130 }] });
        await cdp.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
        assert.equal(await resized.getAttribute('data-cols'), '2', 'toque aumenta largura');
        assert.equal(await resized.getAttribute('data-rows'), '2', 'toque aumenta altura');
        await mobile.locator('#d2-customize-toggle').click();
        await mobile.reload();
        await mobile.locator('#dashboard2[aria-busy="false"]').waitFor();
        assert.notEqual(await mobile.locator('.dashboard2-unit-kpi h2').first().innerText(), firstTitle, 'ordem por toque persiste após reload');
        assert.equal(await mobile.locator(`#${resizedTitle}`).locator('xpath=ancestor::article').getAttribute('data-cols'), '2', 'tamanho por toque persiste após reload');
        await mobile.locator('#d2-customize-toggle').click();
        await mobile.locator('#d2-layout-reset').click();
        await mobile.locator('#d2-customize-toggle').click();
        await cdp.detach();
      }
      await mobile.screenshot({ path: path.join(evidence, `${name}-mobile.png`), fullPage: true });
      await mobile.close();
    }
    const liveLike = await browser.newPage({ viewport: { width: 1468, height: 941 } });
    await prepare(liveLike);
    let sentTotal = 30;
    let officeTotal = 30;
    let edictTotal = 30;
    let protectionTotal = 30;
    let monthlyProtectionTotal = 21;
    let hearingsTotal = 30;
    let lettersAvailable = true;
    let otherMetricsAvailable = true;
    let alerts = [];
    let readiness = { disponivel: true, escopo: 'partes_audiencias_futuras', total_partes: 39, partes_cumpridas: 34, partes_nao_concluidas: 5, percentual_cumprido: 87.2 };
    let readinessRequestFails = false;
    let pending = { disponivel: true, escopo: 'cartorio', escopo_prazos: 'cartas_expedidas_e_recebidas', itens: { cartas_prazos_vencidos: 4, cartas_expedidas_envio: 2, guias_expedicao: 3, guias_envio: null, editais_publicacao: 5, oficios_envio: 2, oficios_juntada: 1 }, detalhes: { cartas_prazos_vencidos: { responsaveis: [{ nome: 'Pessoa Exemplo Vencidas', proprio: true }] }, cartas_expedidas_envio: { tempo_fila_dias: 7, tempo_fila_cobertura: 'completa', prazo_dias: 16, responsaveis: [{ nome: 'Moacir Bastos Facundo de Almeida', proprio: true, vinculo: 'regra_envio' }] }, oficios_envio: { responsaveis: [{ nome: 'Pessoa Sintética', proprio: false, vinculo: 'regra_alocacao' }] }, oficios_juntada: { responsaveis: [{ nome: 'Pessoa Juntada', proprio: true, vinculo: 'regra_alocacao' }] }, guias_expedicao: { responsaveis: [{ nome: 'Maria Nome Expedição', proprio: true }] }, guias_envio: { responsaveis: [{ nome: 'Maria Nome Expedição', proprio: true }] } } };
    let radar = { disponivel: true, escopo: 'cartas_expedidas_e_recebidas', vencidos: 0, vence_hoje: 0, proximas_48_horas: 0, apos_48_horas_ate_7_dias: 0, proximos_7_dias: 0, total_monitorado: 0 };
    let outgoing = { disponivel: true, escopo: 'cartas_expedidas', vencidos: 0, vence_hoje: 0, proximas_48_horas: 0, apos_48_horas_ate_7_dias: 0, proximos_7_dias: 0, total_monitorado: 0 };
    const todayParts = Object.fromEntries(new Intl.DateTimeFormat('en-US', { timeZone: 'America/Bahia', year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(new Date()).map(part => [part.type, part.value]));
    const agendaDates = Array.from({ length: 7 }, (_, index) => new Date(Date.UTC(Number(todayParts.year), Number(todayParts.month) - 1, Number(todayParts.day) + index)).toISOString().slice(0, 10));
    await liveLike.route('**/api/dashboard/resumo-v2.php*', route => {
      if (readinessRequestFails) return route.fulfill({ status: 403, json: { error: 'Acesso indisponível' } });
      const requestedDays = Number(new URL(route.request().url()).searchParams.get('dias') || 30);
      const days = [7, 30, 90].includes(requestedDays) ? requestedDays : 30;
      const labels = Array.from({ length: days }, (_, i) => String(i + 1));
      const series = (value, total = days * value) => ({ labels, values: otherMetricsAvailable ? Array(days).fill(value) : Array(days).fill(null), total: otherMetricsAvailable ? total : null });
      const sent = Array(days).fill(1);
      if (days === 30 && sentTotal !== 30) sent[0] = sentTotal - 29;
      const offices = Array(days).fill(1);
      if (days === 30 && officeTotal !== 30) offices[0] = officeTotal - 29;
      const edicts = series(1, days === 30 ? edictTotal : days);
      const hearings = series(1, days === 30 ? hearingsTotal : days);
      const protection = series(1, days === 30 ? protectionTotal : days);
      const flow = { disponivel: true, escopo: 'posicao_atual', fluxos: [{ chave: 'guias', titulo: 'Guias', cobertura: 'completa', etapas: [
        { key: 'cadastradas', label: 'Cadastradas', count: days }, { key: 'aguardando_expedicao', label: 'Aguardando expedição', count: 4 },
        { key: 'expedidas', label: 'Expedidas', count: 3 }, { key: 'enviadas', label: 'Enviadas', count: 2 }, { key: 'cumpridas', label: 'Cumpridas', count: 1 },
      ] }, { chave: 'cartas_expedidas', titulo: 'Cartas expedidas', cobertura: 'completa', etapas: [
        { key: 'envio', label: 'Aguardando envio', count: 8 }, { key: 'devolucao', label: 'Aguardando juntada/devolução', count: 3 }, { key: 'finalizadas', label: 'Finalizadas', count: 12 },
      ] }] };
      const queue = { escopo: 'tarefas_com_trilha', interpretacao: 'variacao_acumulada_sem_estoque_inicial', labels, entradas: Array(days).fill(2), conclusoes: Array(days).fill(1), saldo: Array.from({ length: days }, (_, index) => index - 10), cobertura_inicio: null, completa: true };
      const vision = { escopo: 'etapas_concluidas_trilha', labels, atividades: Array(days).fill(1), total: days, periodo_anterior_total: days - 5, cobertura_inicio: null, completa: true };
      const ageing = { faixas: [{ key: 'ate_7', label: 'Até 7 dias', count: 4 }, { key: '8_15', label: 'De 8 a 15 dias', count: 3 }, { key: '16_30', label: 'De 16 a 30 dias', count: 2 }, { key: 'mais_30', label: 'Mais de 30 dias', count: 1 }], rastreadas: 10, total_pendencias: 10, sem_data: 0, completa: true };
      return route.fulfill({ json: {
        periodo_dias: days,
        geral: {
          radar_prazos_cartas: radar,
          radar_prazos_cartas_expedidas: outgoing,
          fluxo_operacional: flow,
          evolucao_fila: queue,
          visao_vara: vision,
          envelhecimento_pendencias: ageing,
          cartas_cadastradas: { periodo: { labels, expedidas: lettersAvailable ? sent : Array(days).fill(null), recebidas: lettersAvailable ? Array(days).fill(2) : Array(days).fill(null) } },
          oficios_cadastrados: { periodo: { labels, cartorio: otherMetricsAvailable ? offices : Array(days).fill(null), gabinete: otherMetricsAvailable ? Array(days).fill(2) : Array(days).fill(null), totais: { cartorio: otherMetricsAvailable ? (days === 30 ? officeTotal : days) : null, gabinete: otherMetricsAvailable ? days * 2 : null } } },
          editais_cadastrados: { periodo: edicts },
          medidas_cejusc_cadastradas: { periodo: protection, ultimos_6_meses: { labels: ['Jun/26', 'Jul/26', 'Ago/26', 'Set/26', 'Out/26', 'Nov/26'], values: [1, 2, 3, 4, 5, 6], total: monthlyProtectionTotal } },
          audiencias_cadastradas: { periodo: hearings },
        },
        usuario: { dashboard2: { periodo_dias: days, metricas: { pessoas_cadastradas: { labels, values: labels.map((_, i) => i === 0 ? 2 : null), total: 2, coverage_started_at: '2026-01-01T00:00:00Z', complete: false, identified_partial: true } } } },
        agenda: { prontidao: readiness, disponivel: true, escopo: 'audiencias_ativas_na_unidade', inicio: agendaDates[0], fim: agendaDates[6], total: 2, dias: agendaDates.map((data, index) => ({ data, eventos: index === 1 ? [{ time: '10:30', title: 'Audiência restrita', detail: '', tag: 'designada', processo: { sigilo: 'sigiloso', numero: 'NUMERO-PRIVADO', classe: 'CLASSE-PRIVADA', assuntos: ['ASSUNTO-PRIVADO'], prioridades: [] }, detalhes: { alocados: [{ nome: 'NOME-PRIVADO' }], partes: [] } }] : index === 0 ? [{ time: '09:30', title: 'Audiência sintética', detail: 'Sala 01', tag: 'designada', tone: 'purple', processo: { numero: '8000123-45.2025.8.05.0103', classe: 'Classe sintética', sigilo: 'publico', assuntos: ['Assunto sintético'], prioridades: ['Prioritária'] }, detalhes: { alocados: [{ nome: 'Pessoa sintética' }], partes: [{ nome: 'Parte sintética', papel: 'Autor', cumprimento: 'Cumprido' }, { nome: 'Parte pendente', papel: 'Réu', cumprimento: 'Pendente' }, { nome: 'Parte não cumprida', papel: 'Testemunha', cumprimento: 'Não cumprido' }, { nome: 'Parte parcial', papel: 'Parte', cumprimento: 'Parcial' }, { nome: 'Parte sem estado', papel: 'Parte', cumprimento: null }] } }] : [] })) },
        setor: { conectado: true, areas: ['CARTORIO'], selecionado: 'CARTORIO' }, alertas: alerts, pendencias_cartorio: pending,
      } });
    });
    await liveLike.goto(base + '/preview-dashboard2');
    await liveLike.locator('#dashboard2[aria-busy="false"]').waitFor();
    assert.deepEqual(await liveLike.locator('#d2-work-real .dashboard2-work-demo-head > span').allTextContents(), ['Atividade', 'Resultado', 'Comparativo'], 'tabela real substitui a tendência pelo comparativo e segue o período global');
    assert.equal(await liveLike.locator('#d2-work-real .dashboard2-work-sparkline-chart').count(), 0, 'tabela real não renderiza tendências individuais');
    assert.equal(await liveLike.locator('#d2-work-real .dashboard2-work-average-unavailable').count(), 0, 'não mostra uma média de unidade sem fonte');
    assert.equal(await liveLike.locator('#d2-work-real .dashboard2-work-comparison-unavailable').count(), 8, 'comparativo não comprovado aparece como indisponível para as oito atividades');
    const checkKpiTypography = async () => {
      const results = await liveLike.locator('.dashboard2-unit-kpi').evaluateAll(cards => cards.map(card => {
        const title = card.querySelector('h2');
        const value = card.querySelector('.dashboard2-work-value');
        const chart = card.querySelector('.dashboard2-kpi-chart');
        const style = getComputedStyle(title);
        return { title: title.textContent, lines: title.getBoundingClientRect().height / parseFloat(style.lineHeight), font: getComputedStyle(value).fontSize,
          valueRight: value.getBoundingClientRect().left + value.scrollWidth, chartLeft: chart.getBoundingClientRect().left };
      }));
      assert.equal(results.length, 6);
      assert.equal(new Set(results.map(result => result.font)).size, 1, 'os seis valores usam fonte uniforme');
      for (const result of results) assert.ok(result.lines <= 2.05, `título em até duas linhas: ${result.title} (${result.lines})`);
      assert.ok(results[1].valueRight <= results[1].chartLeft, 'valor duplo não colide com gráfico');
    };
    await checkKpiTypography();
    assert.equal(await liveLike.locator('#d2-unit-letters-title').getAttribute('aria-label'), 'Cartas expedidas e recebidas cadastradas');
    assert.match(await liveLike.locator('#d2-work-real [aria-label^="Pessoas cadastradas:"]').getAttribute('aria-label'), /Pelo menos 2.*sem autoria e registros excluídos/);
    assert.match(await liveLike.locator('#d2-work-real [aria-label^="Pessoas cadastradas:"]').innerText(), /≥ 2/);
    assert.equal(await liveLike.locator('#d2-work-real [aria-label^="Consultas realizadas:"]').evaluate(el => el.getBoundingClientRect().bottom <= el.closest('.dashboard2-work').getBoundingClientRect().bottom), true, 'última linha de Meu trabalho permanece visível');
    assert.equal(await liveLike.locator('#d2-unit-letters-value').innerText(), '30 / 60');
    assert.equal(await liveLike.locator('#d2-unit-offices-value').innerText(), '90');
    assert.equal(await liveLike.locator('#d2-unit-edicts-value').innerText(), '30');
    assert.equal(await liveLike.locator('#d2-unit-protection-value').innerText(), '30');
    assert.equal(await liveLike.locator('#d2-unit-protection-title').innerText(), 'Protetivas (CEJUSC)');
    assert.equal(await liveLike.locator('#d2-unit-protection-title').getAttribute('aria-label'), 'Medidas protetivas cadastradas no CEJUSC');
    assert.equal(await liveLike.locator('#d2-unit-hearings-value').innerText(), '30');
    assert.deepEqual(await liveLike.locator('.dashboard2-flow-real-stages > span > strong').allTextContents(), ['30', '4', '3', '2', '1']);
    assert.equal(await liveLike.locator('#d2-flow-real-progress').isVisible(), true, 'fluxo completo renderiza distribuição proporcional');
    assert.equal(await liveLike.locator('#d2-flow-module').isVisible(), true, 'seletor permite alternar módulos com fontes e etapas próprias');
    await liveLike.locator('#d2-flow-module').selectOption('cartas_expedidas');
    assert.deepEqual(await liveLike.locator('.dashboard2-flow-real-stages > span > strong').allTextContents(), ['8', '3', '12'], 'cartas exibem suas etapas sem reutilizar contagens de guias');
    await liveLike.locator('#d2-flow-module').selectOption('guias');
    assert.equal(await liveLike.locator('#d2-queue-evolution-real-chart-data-table tbody tr').count(), 6, 'evolução real inclui entradas, conclusões e saldo');
    assert.equal(await liveLike.locator('#d2-unit-vision-total').innerText(), '30');
    assert.equal(await liveLike.locator('#d2-unit-vision-real-chart-data-table tbody tr').count(), 6, 'visão da Vara apresenta dados da série real');
    assert.equal(await liveLike.locator('#d2-ageing-list .dashboard2-ageing-row').count(), 4, 'envelhecimento mostra as quatro faixas reais');
    assert.equal(await liveLike.locator('#d2-ageing-note').isVisible(), false, 'cobertura integral não exibe aviso parcial');
    assert.equal(await liveLike.locator('#d2-unit-guides-chart').isVisible(), false, 'sem fonte de expedição validada, o gráfico sintético de guias não aparece');
    assert.equal(await liveLike.locator('#d2-unit-protection-chart-data-table tbody tr').count(), 6, 'medidas mostram seis totais mensais reais');
    assert.deepEqual(await liveLike.locator('#d2-unit-protection-chart-data-table tbody tr').evaluateAll(rows => rows.map(row => [...row.cells].map(cell => cell.textContent.trim()))), [
      ['Jun/26', '1'], ['Jul/26', '2'], ['Ago/26', '3'], ['Set/26', '4'], ['Out/26', '5'], ['Nov/26', '6'],
    ], 'a tabela acessível de medidas expõe os mesmos seis meses e valores do gráfico');
    monthlyProtectionTotal = 22;
    await liveLike.reload();
    await liveLike.locator('#dashboard2[aria-busy="false"]').waitFor();
    assert.equal(await liveLike.locator('#d2-unit-protection-value').innerText(), '30', 'um total válido do período continua visível se a tendência mensal falhar na validação');
    assert.equal(await liveLike.locator('#d2-unit-protection-chart').isVisible(), false, 'série mensal inconsistente não é desenhada');
    assert.equal(await liveLike.locator('#d2-unit-protection-chart-data-table').count(), 0, 'tabela acessível inconsistente não permanece na tela');
    monthlyProtectionTotal = 21;
    await liveLike.reload();
    await liveLike.locator('#dashboard2[aria-busy="false"]').waitFor();
    assert.equal(await liveLike.locator('#d2-unit-hearings-chart-data-table tbody tr').count(), 6, 'audiências agrupadas em seis faixas no formato aprovado');
    assert.equal(await liveLike.locator('#d2-unit-hearings-delta').innerText(), 'Variação indisponível');
    assert.equal(await liveLike.locator('#d2-unit-edicts-delta').innerText(), 'Variação indisponível');
    assert.equal(await liveLike.locator('#d2-unit-edicts-chart-data-table tbody tr').count(), 7, 'editais agrupados em sete pontos no formato aprovado');
    assert.equal(await liveLike.locator('#d2-unit-offices-delta').innerText(), 'Variação indisponível');
    assert.match(await liveLike.locator('#d2-unit-offices-chart').getAttribute('aria-label'), /90 ofícios expedidos, 30 do cartório e 60 do gabinete/);
    assert.equal(await liveLike.locator('#d2-unit-offices-chart-data-table tbody tr').count(), 6, 'ofícios agrupados em seis faixas no formato aprovado');
    assert.match(await liveLike.locator('#d2-unit-letters-title').innerText(), /Cartas exp\. e rec\./);
    assert.equal(await liveLike.locator('#d2-unit-letters-delta').innerText(), 'Variação indisponível');
    assert.match(await liveLike.locator('#d2-unit-letters-chart').getAttribute('aria-label'), /30 cartas expedidas e 60 cartas recebidas cadastradas/);
    assert.equal(await liveLike.locator('#d2-pending-list tr').count(), 7);
    const pendingRows = liveLike.locator('#d2-pending-list tr');
    assert.match(await pendingRows.nth(0).innerText(), /4/);
    assert.match(await pendingRows.nth(0).innerText(), /Pessoa Vencidas\s+Você/);
    assert.match(await pendingRows.nth(2).innerText(), /Maria Expedição\s+Você/);
    assert.match(await pendingRows.nth(3).innerText(), /Maria Expedição\s+Você/);
    assert.doesNotMatch(await pendingRows.nth(3).innerText(), /Pedro Envio/, 'o responsável do envio segue a regra de expedição');
    assert.equal(await pendingRows.nth(3).locator('.dashboard2-pending-self-badge').count(), 1);
    assert.doesNotMatch(await pendingRows.nth(0).innerText(), /regra/);

    assert.match(await liveLike.locator('#d2-pending-list tr').nth(1).innerText(), /Atenção/);
    assert.match(await liveLike.locator('#d2-pending-list tr').nth(1).innerText(), /7 dias/);
    assert.match(await liveLike.locator('#d2-pending-list tr').nth(1).innerText(), /Moacir Almeida\s+Você/);
    assert.doesNotMatch(await liveLike.locator('#d2-pending-list tr').nth(1).innerText(), /regra de envio/);
    assert.match(await liveLike.locator('#d2-pending-list tr').nth(1).getAttribute('class'), /is-own/);
    assert.equal(await liveLike.locator('#d2-pending-list tr').nth(1).locator('.dashboard2-pending-avatar').innerText(), 'MA');
    assert.equal(await liveLike.locator('#d2-pending-list tr').nth(1).locator('.dashboard2-pending-self-badge').innerText(), 'Você');
    assert.equal(await liveLike.locator('#d2-pending-list tr').nth(1).locator('.dashboard2-pending-calendar').getAttribute('aria-hidden'), 'true');
    assert.equal(await liveLike.locator('#d2-pending-list tr').nth(1).locator('.dashboard2-pending-icon').isVisible(), false);
    assert.equal(await liveLike.locator('#d2-pending-list tr').nth(1).locator('.dashboard2-pending-avatar').getAttribute('aria-hidden'), 'true');
    assert.match(await liveLike.locator('#d2-pending-list tr').nth(1).getAttribute('class'), /dashboard2-pending-row--amarelo/);
    assert.deepEqual(await liveLike.locator('#d2-pending-list tr td:nth-child(2) strong').allTextContents(), ['4', '2', '3', 'Indisponível', '5', '2', '1']);
    assert.match(await pendingRows.nth(5).innerText(), /Ofícios aguardando envio[\s\S]*Pessoa Sintética/);
    assert.match(await pendingRows.nth(6).innerText(), /Ofício aguardando juntada de termo de envio[\s\S]*Pessoa Juntada\s+Você/);
    assert.match(await liveLike.locator('#d2-pending-list').innerText(), /Guias aguardando expedição/);
    assert.match(await liveLike.locator('.dashboard2-pending-scope').innerText(), /cartório/i);
    await liveLike.locator('.dashboard2-pending-alerts summary').focus();
    await liveLike.keyboard.press('Enter');
    assert.equal(await liveLike.locator('.dashboard2-pending-alerts').getAttribute('open'), '');
    assert.match(await liveLike.locator('#d2-alerts-list').innerText(), /Nenhum alerta retornado; cobertura das fontes\s+Indisponível/);
    await liveLike.keyboard.press('Enter');
    assert.equal(await liveLike.locator('.dashboard2-pending-table').count(), 1, 'a tabela de pendências é exibida');
    assert.equal(await liveLike.locator('#d2-pending-list tr').last().evaluate(el => el.getBoundingClientRect().bottom <= el.closest('.dashboard2-alerts').getBoundingClientRect().bottom), true, 'as sete pendências ficam visíveis no desktop');
    assert.equal(await liveLike.locator('#d2-unit-letters-chart').evaluate(el => !!Chart.getChart(el)), true);
    assert.equal(await liveLike.locator('#d2-unit-letters-chart-data-table tbody tr').count(), 6, 'cartas mostram seis pares agregados no formato aprovado');
    assert.equal(await liveLike.locator('#d2-period-toggle').isDisabled(), false, 'período real fica disponível');
    assert.equal(await liveLike.locator('#d2-readiness-percent').innerText(), '87,2%');
    assert.equal(await liveLike.locator('#d2-readiness-count').innerText(), '34 de 39 partes');
    assert.match(await liveLike.locator('#d2-readiness-real-chart').getAttribute('aria-label'), /34 de 39.*audiências futuras/);
    assert.equal(await liveLike.locator('#d2-readiness-real-chart-data-table tbody tr').count(), 2, 'rosca tem dados acessíveis');
    const changePeriodForReadiness = async label => {
      await liveLike.locator('#d2-period-toggle').click();
      await Promise.all([liveLike.waitForResponse(response => response.url().includes('/api/dashboard/resumo-v2.php')), liveLike.getByRole('option', { name: label }).click()]);
      await liveLike.locator('#dashboard2[aria-busy="false"]').waitFor();
    };
    assert.equal(await liveLike.locator('#d2-flow-sent').innerText(), '≥2', 'fluxo real carrega a série do período de 30 dias');
    readiness = { disponivel: false, escopo: 'partes_audiencias_futuras', total_partes: null, partes_cumpridas: null, partes_nao_concluidas: null, percentual_cumprido: null };
    await changePeriodForReadiness('Últimos 7 dias');
    assert.equal(await liveLike.locator('#d2-flow-sent').innerText(), '≥1', 'fluxo operacional recarrega quando o seletor muda para 7 dias');
    assert.equal(await liveLike.locator('#d2-readiness-real').isVisible(), false);
    assert.match(await liveLike.locator('#d2-readiness-unavailable').innerText(), /indisponíveis/);
    assert.equal(await liveLike.locator('#d2-readiness-real-chart-data-table').count(), 0, 'transição elimina dados anteriores');
    readiness = { disponivel: true, escopo: 'partes_audiencias_futuras', total_partes: 0, partes_cumpridas: 0, partes_nao_concluidas: 0, percentual_cumprido: null };
    await changePeriodForReadiness('Últimos 30 dias');
    assert.match(await liveLike.locator('#d2-readiness-unavailable').innerText(), /Sem partes cadastradas nas audiências futuras/);
    assert.equal(await liveLike.locator('#d2-readiness-real').isVisible(), false, 'zero partes não resulta em 0%');
    readiness = { disponivel: true, escopo: 'partes_audiencias_futuras', total_partes: 39, partes_cumpridas: 34, partes_nao_concluidas: 5, percentual_cumprido: 87.2 };
    await changePeriodForReadiness('Últimos 7 dias');
    readinessRequestFails = true;
    await changePeriodForReadiness('Últimos 30 dias');
    assert.equal(await liveLike.locator('#d2-readiness-real').isVisible(), false, 'erro de autorização remove valor anterior');
    assert.match(await liveLike.locator('#d2-readiness-unavailable').innerText(), /indisponíveis/);
    readinessRequestFails = false;
    await changePeriodForReadiness('Últimos 7 dias');
    await changePeriodForReadiness('Últimos 30 dias');
    assert.equal(await liveLike.locator('#d2-agenda-demo').isVisible(), true, 'agenda semanal renderiza eventos reais do contrato');
    assert.match(await liveLike.locator('#d2-agenda-demo').innerText(), /Audiência sintética/);
    const hearing = liveLike.locator('.dashboard2-agenda-event').first();
    assert.match(await hearing.innerText(), /8000123-45.2025.8.05.0103/);
    assert.match(await hearing.innerText(), /Classe sintética/);
    await hearing.hover();
    const details = liveLike.locator('#d2-agenda-details');
    await details.waitFor({ state: 'visible' });
    assert.match(await details.innerText(), /Pessoa sintética/);
    assert.match(await details.innerText(), /Parte sintética/);
    assert.match(await details.innerText(), /Cumprido/);
    for (const kind of ['done', 'pending', 'not-done', 'partial', 'unknown']) assert.equal(await details.locator(`.dashboard2-agenda-fulfilment--${kind}`).count(), 1, `indicador ${kind} preserva estado textual`);
    assert.deepEqual(await details.locator('h4').allTextContents(), ['◇Detalhes', '♙Alocados', '♧Partes']);
    assert.equal(await details.evaluate(el => { const r = el.getBoundingClientRect(); return r.left >= 0 && r.right <= innerWidth && r.top >= 0 && r.bottom <= innerHeight; }), true, 'detalhes permanecem dentro do viewport');
    await liveLike.screenshot({ path: path.join(evidence, 'agenda-detalhes-desktop.png') });
    await hearing.focus();
    await liveLike.keyboard.press('Enter');
    assert.equal(await liveLike.locator('.dashboard2-agenda-details-close').evaluate(el => el === document.activeElement), true, 'detalhes acessíveis pelo teclado');
    await liveLike.keyboard.press('Escape');
    assert.equal(await details.isVisible(), false, 'Escape fecha os detalhes');
    assert.equal(await hearing.evaluate(el => el === document.activeElement), true, 'foco retorna ao evento');
    await liveLike.locator('.dashboard2-agenda-day').nth(1).click();
    const restricted = liveLike.locator('.dashboard2-agenda-event').first();
    assert.match(await restricted.innerText(), /Sigiloso/);
    assert.doesNotMatch(await restricted.innerText(), /PRIVADO/);
    await restricted.click();
    assert.doesNotMatch(await details.innerText(), /PRIVADO/, 'nenhum detalhe sigiloso é exibido');
    await liveLike.keyboard.press('Escape');
    await liveLike.locator('.dashboard2-agenda-day').first().click();


    alerts = [
      { key: 'prazos_proximos', label: 'Prazo sintético próximo', value: 25, unit: 'count' },
      { key: 'cumprimento_expedido_excedido', label: 'Prazo sintético excedido', value: 10, unit: 'days' },
      { key: 'fila_mais_antiga', label: 'Fila sintética antiga', value: 4, unit: 'days' },
    ];
    await liveLike.evaluate(() => {
      document.querySelector('#d2-radar-real').hidden = false;
      document.querySelector('#d2-radar-total').textContent = '61';
      document.querySelector('#d2-radar-real-chart').hidden = false;
      document.querySelector('#d2-radar-real-chart').setAttribute('aria-label', 'dado antigo');
      const stale = document.createElement('table'); stale.id = 'd2-radar-real-chart-data-table';
      document.querySelector('#d2-radar-real').append(stale);
    });
    await liveLike.locator('#d2-period-toggle').click();
    await liveLike.getByRole('option', { name: 'Últimos 7 dias' }).click();
    await liveLike.waitForFunction(() => document.querySelector('#d2-work-real .dashboard2-work-demo-head')?.textContent.includes('Comparativo'));
    assert.deepEqual(await liveLike.locator('#d2-work-real .dashboard2-work-demo-head > span').allTextContents(), ['Atividade', 'Resultado', 'Comparativo'], 'tabela mantém resultado do período selecionado e comparação');
    await liveLike.waitForFunction(() => document.querySelector('#d2-unit-letters-value')?.textContent === '7 / 14');
    assert.equal(await liveLike.locator('#d2-unit-protection-value').innerText(), '7', 'o valor de medidas acompanha o período global');
    assert.deepEqual(await liveLike.locator('#d2-unit-protection-chart-data-table tbody tr').evaluateAll(rows => rows.map(row => row.cells[0].textContent.trim())),
      ['Jun/26', 'Jul/26', 'Ago/26', 'Set/26', 'Out/26', 'Nov/26'], 'a série CEJUSC continua mensal após trocar o período global');
    assert.equal(await liveLike.locator('#d2-radar-real').isVisible(), false);
    assert.equal(await liveLike.locator('#d2-radar-total').textContent(), 'Indisponível');
    assert.equal(await liveLike.locator('#d2-radar-real-chart').getAttribute('aria-label'), 'Dados de prazos indisponíveis.');
    assert.equal(await liveLike.locator('#d2-radar-real-chart-data-table').count(), 0, 'tabela anterior é removida');
    await liveLike.locator('.dashboard2-pending-alerts summary').focus();
    await liveLike.keyboard.press('Enter');
    assert.match(await liveLike.locator('#d2-alerts-list').innerText(), /Fila sintética antiga\s+4 dias/);
    assert.match(await liveLike.locator('#d2-alerts-list').innerText(), /Alertas de prazo em verificação/);
    assert.doesNotMatch(await liveLike.locator('#d2-alerts-list').innerText(), /Prazo sintético (próximo|excedido)/);
    await liveLike.keyboard.press('Enter');
    assert.equal(await liveLike.locator('#d2-unit-offices-value').innerText(), '21');
    assert.equal(await liveLike.locator('#d2-unit-letters-chart-data-table tbody tr').count(), 7, 'período de sete dias atualiza série real e tabela equivalente');
    await liveLike.locator('#d2-period-toggle').click();
    await liveLike.getByRole('option', { name: 'Últimos 30 dias' }).click();
    await liveLike.waitForFunction(() => document.querySelector('#d2-unit-letters-value')?.textContent === '30 / 60');
    await liveLike.screenshot({ path: path.join(evidence, 'dashboard2-dados-sinteticos-desktop.png'), fullPage: true });
    await liveLike.setViewportSize({ width: 390, height: 844 });
    assert.equal(await liveLike.locator('#d2-readiness-percent').innerText(), '87,2%', 'prontidão real também aparece no celular');
    await liveLike.locator('.dashboard2-readiness').screenshot({ path: path.join(evidence, 'prontidao-mobile.png') });
    await checkKpiTypography();
    await hearing.click();
    assert.equal(await details.isVisible(), true, 'toque abre detalhes');
    assert.equal(await details.evaluate(el => { const r = el.getBoundingClientRect(); return r.left >= 0 && r.right <= innerWidth && r.top >= 0 && r.bottom <= innerHeight; }), true, 'detalhes cabem no celular');
    await liveLike.screenshot({ path: path.join(evidence, 'agenda-detalhes-mobile.png') });
    await liveLike.locator('.dashboard2-agenda-details-close').click();
    await liveLike.evaluate(() => window.scrollTo(0, 0));

    assert.equal(await liveLike.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, 'dados reais não causam overflow horizontal no celular');
    const mobileTopbar = await liveLike.evaluate(() => {
      const bar = document.createElement('div');
      bar.style.cssText = 'position:fixed;z-index:700;top:8px;left:0;width:100%;height:56px';
      document.body.append(bar);
      const result = {
        barBottom: bar.getBoundingClientRect().bottom,
        titleTop: document.querySelector('.dashboard2-welcome h1').getBoundingClientRect().top,
        spacer: parseFloat(getComputedStyle(document.querySelector('.spacing-top-page')).height),
      };
      bar.remove();
      return result;
    });
    assert.ok(mobileTopbar.spacer >= 80, 'reserva espaço para a barra fixa mobile do shell TJBA');
    assert.ok(mobileTopbar.titleTop >= mobileTopbar.barBottom, 'barra superior mobile não cobre o título do dashboard');
    assert.equal(await liveLike.locator('#d2-unit-letters-delta').evaluate(el => el.getBoundingClientRect().right <= el.closest('.dashboard2-unit-kpi').getBoundingClientRect().right), true, 'variação indisponível cabe no card de cartas');
    assert.equal(await liveLike.locator('#d2-pending-list tr').count(), 7);
    assert.equal(await liveLike.locator('.dashboard2-pending-table-wrap').getAttribute('tabindex'), '0', 'a tabela pode ser percorrida pelo teclado no celular');
    assert.equal(await liveLike.locator('#d2-pending-list tr').last().evaluate(el => el.getBoundingClientRect().bottom <= el.closest('.dashboard2-alerts').getBoundingClientRect().bottom), true, 'as sete pendências ficam visíveis no celular');
    await liveLike.screenshot({ path: path.join(evidence, 'dashboard2-dados-sinteticos-mobile.png'), fullPage: true });
    sentTotal = 31;
    lettersAvailable = false;
    otherMetricsAvailable = false;
    officeTotal = 31;
    edictTotal = 31;
    protectionTotal = 31;
    hearingsTotal = null;
    outgoing = null;
    pending = { disponivel: false, escopo: 'cartorio', itens: { cartas_expedidas_envio: 9 } };
    await liveLike.reload();
    await liveLike.locator('#dashboard2[aria-busy="false"]').waitFor();
    assert.equal(await liveLike.locator('#d2-unit-letters-value').innerText(), 'Indisponível');
    assert.equal(await liveLike.locator('#d2-unit-letters-chart').isVisible(), false);
    assert.equal(await liveLike.locator('#d2-unit-offices-value').innerText(), 'Indisponível');
    assert.equal(await liveLike.locator('#d2-unit-offices-chart').isVisible(), false);
    assert.equal(await liveLike.locator('#d2-unit-edicts-value').innerText(), 'Indisponível');
    assert.equal(await liveLike.locator('#d2-unit-edicts-chart').isVisible(), false);
    assert.equal(await liveLike.locator('#d2-unit-protection-value').innerText(), 'Indisponível');
    assert.equal(await liveLike.locator('#d2-unit-hearings-value').innerText(), 'Indisponível');
    assert.equal(await liveLike.locator('#d2-unit-protection-chart').isVisible(), false);
    assert.equal(await liveLike.locator('#d2-unit-hearings-chart').isVisible(), false);
    assert.deepEqual(await liveLike.locator('#d2-pending-list tr td:nth-child(2) strong').allTextContents(), ['Indisponível', '9', 'Indisponível', 'Indisponível', 'Indisponível', 'Indisponível', 'Indisponível']);
    pending = { escopo: 'cartorio', itens: { guias_expedicao: null, guias_envio: null }, cobertura_guias: { completa: false, desconhecidas: 2, expedicao_minimo: 3, envio_minimo: 0 } };
    await liveLike.reload();
    await liveLike.locator('#dashboard2[aria-busy="false"]').waitFor();
    assert.deepEqual(await liveLike.locator('#d2-pending-list tr td:nth-child(2) strong').allTextContents(), ['Indisponível', 'Indisponível', '≥ 3', '≥ 0', 'Indisponível', 'Indisponível', 'Indisponível']);
    assert.match(await liveLike.locator('#d2-pending-list tr').nth(2).innerText(), /dados parciais/);
    assert.match(await liveLike.locator('#d2-pending-list tr').nth(2).locator('strong').getAttribute('aria-label'), /2 guias com situação desconhecida/);
    await liveLike.locator('.dashboard2-alerts').screenshot({ path: path.join(evidence, 'pendencias-cobertura-parcial-mobile.png') });
    pending = { escopo: 'cartorio', escopo_prazos: 'cartas_expedidas_e_recebidas', itens: { cartas_prazos_vencidos: 61 } };
    radar = { disponivel: false };
    outgoing = { disponivel: true, escopo: 'cartas_expedidas', vencidos: 61, vence_hoje: 0, proximas_48_horas: 0, apos_48_horas_ate_7_dias: 0, proximos_7_dias: 0, total_monitorado: 61 };
    await liveLike.reload();
    await liveLike.locator('#dashboard2[aria-busy="false"]').waitFor();
    assert.match(await liveLike.locator('.dashboard2-pending-scope').innerText(), /expedidas e recebidas aguardando cumprimento/);
    assert.equal(await liveLike.locator('#d2-pending-list tr').first().locator('strong').innerText(), '61');
    assert.equal(await liveLike.locator('#d2-radar-real').isVisible(), true, 'fonte expedidas isolada é exibida com escopo explícito');
    assert.equal(await liveLike.locator('.dashboard2-radar-scope').innerText(), 'Prazos de cartas expedidas');
    await liveLike.locator('.dashboard2-alerts').screenshot({ path: path.join(evidence, 'pendencias-prazos-verificacao-mobile.png') });
    pending = { disponivel: true, escopo: 'gabinete', itens: { cartas_expedidas_envio: 9 } };
    await liveLike.reload();
    await liveLike.locator('#dashboard2[aria-busy="false"]').waitFor();
    assert.deepEqual(await liveLike.locator('#d2-pending-list tr td:nth-child(2) strong').allTextContents(), Array(7).fill('Indisponível'));
    await liveLike.close();
    console.log(`PASS desktop/mobile para as duas páginas; evidências sintéticas: ${evidence}`);
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exitCode = 1; });
