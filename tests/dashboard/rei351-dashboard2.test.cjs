const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.resolve(__dirname, '../..');
const view = fs.readFileSync(path.join(root, 'app/views/internal/dashboard-2.php'), 'utf8');
const frame = fs.readFileSync(path.join(root, 'public/frame.php'), 'utf8');
const api = fs.readFileSync(path.join(root, 'public/api/dashboard/resumo-v2.php'), 'utf8');
const access = fs.readFileSync(path.join(root, 'app/access/PageAccessRegistry.php'), 'utf8');
const oldView = fs.readFileSync(path.join(root, 'app/views/internal/dashboard.php'), 'utf8');
const home = fs.readFileSync(path.join(root, 'public/home.php'), 'utf8');

assert.match(frame, /'dashboard'\s+=>\s+\$PAGES\s*\.\s*'\/dashboard\.php'/);
assert.match(frame, /'dashboard2'\s+=>\s+\$PAGES\s*\.\s*'\/dashboard-2\.php'/);
assert.match(frame, /DASHBOARD2_ENABLED',\s*'1'/);
assert.match(api, /AccessEvaluator::canAccessPage\('dashboard2'/);
assert.match(access, /'dashboard2'\s*=>\s*\['kind'\s*=>\s*'all_internal'\]/);
assert.match(home, /DASHBOARD2_ENABLED',\s*'1'/);
assert.match(home, /AccessEvaluator::canAccessPage\('dashboard2',\s*\$userPerfisEfectivos\)/);
assert.match(home, /appendDashboard2Link\(\);[\s\S]*appendLogoutItem\(\);/);
assert.match(home, /link\.dataset\.target\s*=\s*'dashboard2'/);
assert.match(home, /Dashboard 2/);
assert.doesNotMatch(home, /Dashboard 2 \(teste\)/);
assert.match(view, /Produtividade geral da unidade[\s\S]*data-unit-chart="offices"[\s\S]*data-unit-chart="letters"[\s\S]*data-unit-chart="edicts"[\s\S]*data-unit-chart="protection"[\s\S]*data-unit-chart="guides"[\s\S]*data-unit-chart="hearings"[\s\S]*Meu trabalho[\s\S]*Fluxo operacional/);
assert.match(view, /vendor-chart\.umd\.js[\s\S]*dashboard-2-charts\.js[\s\S]*dashboard-2\.js/);
assert.match(view, /dashboard2-radar[\s\S]*Radar de prazos[\s\S]*Evolução da fila de trabalho[\s\S]*Pendências da unidade[\s\S]*Visão da Vara[\s\S]*Envelhecimento das pendências[\s\S]*Prontidão das audiências/);
assert.match(view, /Agenda da unidade[\s\S]*d2-agenda-prev[\s\S]*d2-agenda-next/);
assert.match(view, /dashboard2-unit-footer[\s\S]*dashboard2-unit-period[\s\S]*Últimos 30 dias/);
assert.match(view, /d2-period-toggle[\s\S]*d2-filter-toggle[\s\S]*d2-layout-toggle[\s\S]*d2-customize-toggle[\s\S]*d2-add-widget/);
assert.match(view, /Fluxo operacional[\s\S]*d2-flow-module[\s\S]*d2-flow-real-stages/);
assert.match(oldView, /dashboard-interno\.js/);

class Element {
  constructor(id = '') { this.id = id; this.textContent = ''; this.hidden = false; this.children = []; this.dataset = {}; this.style = {}; this.classList = { add() {}, toggle() {} }; }
  setAttribute(name, value) { this[name] = value; }
  getAttribute(name) { return this[name] ?? null; }
  removeAttribute(name) { delete this[name]; }
  querySelector(selector) {
    if (selector === 'small') return this.children.find(child => child.tagName === 'small') || null;
    return null;
  }
  addEventListener() {}
  append(...children) { this.children.push(...children); }
  replaceChildren(...children) { this.children = children; }
  after() {}
}

async function executeDashboard(payload, responseOk = true) {
  const elements = new Map();
  const renderedCharts = [];
  const requestedUrls = [];
  const getElementById = id => {
    if (!elements.has(id)) elements.set(id, new Element(id));
    return elements.get(id);
  };
  const selectorIds = {
    '.dashboard2-work-footnote': 'd2-work-footnote',
    '.dashboard2-pending-scope': 'd2-pending-scope',
    '.dashboard2-flow .dashboard2-unavailable': 'd2-flow-unavailable',
    '.dashboard2-radar-scope': 'd2-radar-scope',
  };
  getElementById('d2-radar-real').querySelector = selector => selector === '.dashboard2-radar-scope'
    ? getElementById('d2-radar-scope') : null;
  getElementById('d2-agenda').textContent = 'Agenda de compromissos não disponível neste resumo.';
  getElementById('d2-radar-real').hidden = true;
  let onReady;
  const document = {
    getElementById,
    createElement: tagName => Object.assign(new Element(), { tagName }),
    createTextNode: text => ({ textContent: text }),
    querySelector: selector => selectorIds[selector] ? getElementById(selectorIds[selector]) : null,
    addEventListener: (_name, callback) => { onReady = callback; },
  };
  const sandbox = {
    document,
    window: { Dashboard2Charts: { render: (canvas, spec) => renderedCharts.push({ canvas, spec }), destroyAll: () => {} } },
    Intl,
    fetch: async url => { requestedUrls.push(url); return { ok: responseOk, json: async () => payload }; },
    console,
  };
  vm.runInNewContext(fs.readFileSync(path.join(root, 'public/assets/js/dashboard-2.js'), 'utf8'), sandbox);
  await onReady({ type: 'DOMContentLoaded' });
  return { elements, renderedCharts, requestedUrls };
}

(async () => {
  const { elements: data, renderedCharts, requestedUrls } = await executeDashboard({
    visual_demo: true,
    geral: {
      cartas_cadastradas: { expedidas: 3, recebidas: 5, ultimos_30_dias: { expedidas: [1, 2], recebidas: [2, 3] } },
      oficios_cadastrados: { ano: { cartorio: 2, gabinete: 4 } },
      tarefas_abertas: 8,
    },
    setor: { conectado: true, filas: [{ key: 'cartas_expedidas', label: 'Envio de carta', count: 0 }] },
    agenda: { audiencias_7d: 0 },
    alertas: [], fila_parcial: false,
  });
  assert.deepEqual(requestedUrls, ['/api/dashboard/resumo-v2.php?dias=30'], 'DOMContentLoaded event is not interpreted as the selected period');
  assert.equal(data.get('d2-offices').textContent, '6');
  assert.equal(data.get('d2-queues').textContent, '8');
  assert.equal(data.get('d2-agenda').textContent, 'Agenda de compromissos não disponível neste resumo.');
  assert.deepEqual(['offices', 'letters', 'edicts', 'protection', 'guides', 'hearings'].map(key => data.get(`d2-unit-${key}-value`).textContent), ['148', '86 / 73', '12', '7', '52', '39']);
  assert.equal(renderedCharts.length, 6, 'os seis KPIs renderizam gráficos Chart.js na prévia sintética');
  assert.deepEqual(Array.from(renderedCharts.find(chart => chart.canvas.id === 'd2-unit-protection-chart').spec.labels), ['Jan', 'Fev', 'Mar', 'Abr', 'Mai', 'Jun']);
  const chartSpec = id => renderedCharts.find(chart => chart.canvas.id === id).spec;
  assert.equal(chartSpec('d2-unit-offices-chart').type, 'bar', 'ofícios usa colunas semanais');
  assert.equal(chartSpec('d2-unit-letters-chart').type, 'barline', 'cartas usa duas séries de barras pareadas');
  assert.deepEqual(Array.from(chartSpec('d2-unit-letters-chart').datasets, dataset => dataset.color), ['#7b20e8', '#38bd63']);
  assert.equal(chartSpec('d2-unit-edicts-chart').type, 'line', 'editais usa linha com pontos');
  assert.equal(chartSpec('d2-unit-edicts-chart').datasets[0].tension, 0, 'linha de editais sem interpolação suavizada');
  assert.equal(chartSpec('d2-unit-protection-chart').type, 'bar', 'medidas usa colunas mensais');
  assert.equal(chartSpec('d2-unit-guides-chart').type, 'area', 'guias usa área suave');
  assert.equal(chartSpec('d2-unit-hearings-chart').type, 'line', 'audiências usa linha');
  assert.equal(chartSpec('d2-unit-hearings-chart').datasets[0].stepped, true, 'audiências usa linha em degraus');
  assert.equal(data.get('d2-lotacao').children[0].children[1].textContent, '0');

  const { elements: unavailable, renderedCharts: noDemoCharts } = await executeDashboard({
    geral: {
      cartas_cadastradas: { expedidas: null, recebidas: null, ultimos_30_dias: { expedidas: Array(30).fill(0), recebidas: Array(30).fill(0) } },
      oficios_cadastrados: { ano: { cartorio: null, gabinete: null } },
      tarefas_abertas: null,
    },
    setor: { conectado: true, filas: [{ key: 'cartas_expedidas', label: 'Envio de carta', error: true, count: null }] },
    agenda: { audiencias_7d: null },
    alertas: null,
  });
  for (const id of ['d2-offices', 'd2-queues']) assert.equal(unavailable.get(id).textContent, 'Indisponível');
  assert.equal(unavailable.get('d2-agenda').textContent, 'Agenda de compromissos não disponível neste resumo.');
  for (const key of ['offices', 'letters', 'edicts', 'protection', 'guides', 'hearings']) assert.equal(unavailable.get(`d2-unit-${key}-value`).textContent, 'Indisponível');
  assert.equal(noDemoCharts.length, 0, 'modo normal não mostra séries inventadas');
  assert.equal(unavailable.get('d2-lotacao').children[0].children[1].textContent, 'Indisponível');

  const complete = { labels: Array.from({length: 30}, (_, i) => String(i + 1)), expedidas: Array(30).fill(1), recebidas: Array(30).fill(2) };
  const { elements: valid, renderedCharts: realCharts } = await executeDashboard({ periodo_dias: 30, geral: { cartas_cadastradas: { periodo: complete } }, setor: {}, alertas: [] });
  assert.equal(valid.get('d2-unit-letters-value').textContent, '30 / 60');
  assert.equal(realCharts.length, 1);
  const { elements: mismatched, renderedCharts: invalidCharts } = await executeDashboard({ periodo_dias: 7, geral: { cartas_cadastradas: { periodo: complete } }, setor: {}, alertas: [] });
  assert.equal(mismatched.get('d2-unit-letters-value').textContent, 'Indisponível');
  assert.equal(invalidCharts.length, 0);

  const week = { labels: Array.from({length: 7}, (_, i) => `D${i + 1}`), expedidas: [1, 0, 2, 1, 0, 1, 2], recebidas: [0, 1, 1, 1, 0, 1, 0] };
  const { elements: weekly, renderedCharts: weeklyCharts } = await executeDashboard({ periodo_dias: 7, geral: { cartas_cadastradas: { periodo: week } }, setor: {}, alertas: [] });
  assert.equal(weekly.get('d2-unit-letters-value').textContent, '7 / 4');
  assert.equal(weeklyCharts[0].spec.labels.length, 7, 'período de sete dias mantém uma observação por dia');

  for (const days of [7, 30, 90]) {
    const values = Array.from({ length: days }, (_, index) => index % 3);
    const labels = values.map((_, index) => `D${index + 1}`);
    const total = values.reduce((sum, value) => sum + value, 0);
    const { elements, renderedCharts: charts } = await executeDashboard({ periodo_dias: days, geral: {
      medidas_cejusc_cadastradas: { periodo: { labels, values, total, previous_total: total / 2 } },
    }, setor: {}, alertas: [] });
    const protection = charts.find(item => item.canvas.id === 'd2-unit-protection-chart');
    assert.ok(protection, `medidas deve renderizar para ${days} dias`);
    assert.equal(protection.spec.labels.length, days === 7 ? 7 : days === 30 ? 6 : 9, 'o número de colunas acompanha o período selecionado');
    assert.equal(protection.spec.datasets[0].data.reduce((sum, value) => sum + value, 0), total, 'as colunas agrupadas reconciliam com o total real do período');
    assert.equal(elements.get('d2-unit-protection-delta').textContent, '↑ +100%', 'a variação compara janelas consecutivas iguais');
    assert.equal(elements.get('d2-unit-protection-value').textContent, String(total));
    const { elements: mismatchedElements, renderedCharts: mismatchedMonthly } = await executeDashboard({ periodo_dias: days, geral: {
      medidas_cejusc_cadastradas: { periodo: { labels, values, total: total + 1 } },
    }, setor: {}, alertas: [] });
    assert.equal(mismatchedMonthly.some(item => item.canvas.id === 'd2-unit-protection-chart'), false, 'série divergente deve falhar fechada');
    assert.equal(mismatchedElements.get('d2-unit-protection-value').textContent, 'Indisponível', 'total não conciliado não é apresentado como dado real');
  }

  const { elements: radarElements, renderedCharts: radarCharts } = await executeDashboard({ geral: { radar_prazos_cartas: {
    disponivel: true, escopo: 'cartas_expedidas_e_recebidas', vencidos: 4, vence_hoje: 2, proximas_48_horas: 3,
    apos_48_horas_ate_7_dias: 4, proximos_7_dias: 9, total_monitorado: 13,
  } }, setor: {}, alertas: [] });
  assert.equal(radarElements.get('d2-radar-total').textContent, '13');
  assert.equal(radarElements.get('d2-radar-overdue').textContent, '4');
  assert.equal(radarElements.get('d2-radar-real').hidden, false);
  assert.equal(radarElements.get('d2-radar-unavailable').hidden, true);
  assert.equal(radarCharts[0].spec.type, 'doughnut', 'radar usa gráfico de rosca real');
  const { elements: unitRadar, renderedCharts: unitRadarCharts } = await executeDashboard({ geral: { radar_prazos_unidade: {
    disponivel: true, escopo: 'cartas_e_editais', granularidade: 'dia_calendario', vencidos: 5, vence_hoje: 2,
    proximos_2_dias: 3, dias_3_a_7: 4, proximos_7_dias: 9, total_monitorado: 14,
  } }, setor: {}, alertas: [] });
  assert.equal(unitRadar.get('d2-radar-total').textContent, '14');
  assert.equal(unitRadar.get('d2-radar-48h').textContent, '3');
  assert.match(unitRadar.get('d2-radar-scope').textContent, /cartas e editais.*dias-calendário/);
  assert.deepEqual(Array.from(unitRadarCharts[0].spec.labels), ['Vencidos', 'Vencendo hoje', 'Próx. 2 dias', 'Dias 3 a 7']);
  const { elements: outgoingRadar, renderedCharts: outgoingCharts } = await executeDashboard({ geral: {
    radar_prazos_cartas: { disponivel: false },
    radar_prazos_cartas_expedidas: { disponivel: true, escopo: 'cartas_expedidas', vencidos: 1, vence_hoje: 1, proximas_48_horas: 2, apos_48_horas_ate_7_dias: 1, proximos_7_dias: 4, total_monitorado: 5 },
  }, setor: {}, alertas: [] });
  assert.equal(outgoingRadar.get('d2-radar-total').textContent, '5');
  assert.equal(outgoingRadar.get('d2-radar-real').hidden, false);
  assert.equal(outgoingCharts[0].spec.type, 'doughnut', 'radar expedidas mostra o escopo explicitado');
  const { elements: partialRadar, renderedCharts: partialRadarCharts } = await executeDashboard({ geral: {
    radar_prazos_cartas: { disponivel: false, escopo: 'cartas_expedidas_e_recebidas', vencidos: 6, vencidos_disponivel: true, cobertura_vencidos: 'completa' },
  }, setor: {}, alertas: [] });
  assert.equal(partialRadar.get('d2-radar-overdue').textContent, '6', 'a contagem comprovada de vencidas aparece mesmo sem buckets futuros');
  assert.equal(partialRadar.get('d2-radar-today').textContent, 'Indisponível', 'faixas sem fonte confiável permanecem indisponíveis');
  assert.equal(partialRadar.get('d2-radar-real').hidden, false);
  assert.equal(partialRadarCharts.length, 0, 'não desenha rosca com cobertura incompleta');
  const { elements: mixedAlerts } = await executeDashboard({ alertas: [
    { key: 'prazos_proximos', label: 'Prazos próximos', value: 25, unit: 'count' },
    { key: 'cumprimento_expedido_excedido', label: 'Prazo excedido', value: 10, unit: 'days' },
    { key: 'fila_mais_antiga', label: 'Fila mais antiga', detail: 'Cartas aguardando envio', value: 4, unit: 'days' },
  ], setor: {} });
  const alertRows = mixedAlerts.get('d2-alerts-list').children;
  assert.equal(alertRows.length, 2, 'alertas de prazo são suspensos, sem remover alertas de outra natureza');
  assert.equal(alertRows[0].children[0].textContent, 'Fila mais antiga Cartas aguardando envio');
  assert.equal(alertRows[0].children[1].textContent, '4 dias');
  assert.equal(alertRows[1].children[0].textContent, 'Alertas de prazo em verificação');
  assert.equal(alertRows[1].children[1].textContent, 'Indisponível');
  const { elements: realPending } = await executeDashboard({
    pendencias_cartorio: {
      disponivel: true,
      escopo: 'cartorio',
      escopo_prazos: 'cartas_expedidas_e_recebidas',
    itens: { cartas_prazos_vencidos: 4, cartas_expedidas_cadastro: 0, cartas_expedidas_envio: 6, guias_expedicao: 9, guias_envio: 5, editais_publicacao: 3, oficios_envio: 2, oficios_juntada: 1 },
    },
    geral: { radar_prazos_cartas_expedidas: { disponivel: true, escopo: 'cartas_expedidas', vencidos: 4, vence_hoje: 0, proximas_48_horas: 0, apos_48_horas_ate_7_dias: 0, proximos_7_dias: 0, total_monitorado: 4 } },
    setor: { conectado: true, areas: ['CARTORIO'], selecionado: 'CARTORIO' }, alertas: [],
  });
  const pendingRows = realPending.get('d2-pending-list').children;
  assert.equal(pendingRows.length, 8, 'real pending card renders all eight configured categories');
  assert.equal(pendingRows[0].children[1].children[0].textContent, '4', 'usa o total confiável do serviço (expedidas e recebidas)');
  assert.equal(pendingRows[2].children[1].children[0].textContent, '6', 'letter dispatch queue uses the real pending count');
  assert.equal(pendingRows[6].children[1].children[0].textContent, '2', 'office dispatch queue uses its active subtask count');
  assert.equal(pendingRows[7].children[1].children[0].textContent, '1', 'office term joining queue uses its active subtask count');

  const pendingRadar = (scope, count) => ({ disponivel: true, escopo: scope, vencidos: count, vence_hoje: 0, proximas_48_horas: 0, apos_48_horas_ate_7_dias: 0, proximos_7_dias: 0, total_monitorado: count });
  const allowedSector = { conectado: true, areas: ['CARTORIO'], selecionado: 'CARTORIO' };
  async function overdueRow(general, sector = allowedSector, sourceCount = 61) {
    const result = await executeDashboard({ geral: general, setor: sector, pendencias_cartorio: { escopo: 'cartorio', escopo_prazos: 'cartas_expedidas_e_recebidas', itens: { cartas_prazos_vencidos: sourceCount }, detalhes: { cartas_prazos_vencidos: { tempo_fila_dias: 500, prazo_dias: -5 } } }, alertas: [] });
    return result.elements.get('d2-pending-list').children[0];
  }
  for (const count of [0, 61]) {
    const row = await overdueRow({ radar_prazos_cartas: { disponivel: false }, radar_prazos_cartas_expedidas: pendingRadar('cartas_expedidas', count) }, allowedSector, count);
    assert.equal(row.children[1].children[0].textContent, String(count), 'card mostra o total confiável calculado pelo serviço');
    assert.equal(row.children[0].children[0].children[1].children[1].textContent, count === 0 ? 'Sem pendências' : 'Crítico');
    assert.equal(row.children[2].textContent, count === 0 ? '—' : 'Indisponível', 'idade não é estimada sem data comprovada');
  }
  const wrongTotal = { ...pendingRadar('cartas_expedidas_e_recebidas', 61), total_monitorado: 1 };
  assert.equal((await overdueRow({ radar_prazos_cartas: wrongTotal }, allowedSector, null)).children[1].children[0].textContent, 'Indisponível', 'sem total agregado confiável mantém indisponível');

  const { elements: partialPending } = await executeDashboard({ pendencias_cartorio: {
    disponivel: false, escopo: 'cartorio', escopo_prazos: 'cartas_expedidas_e_recebidas',
    itens: { cartas_prazos_vencidos: null, cartas_expedidas_envio: 4, guias_expedicao: 0, guias_envio: null, editais_publicacao: 3 },
  }, setor: {}, alertas: [] });
  assert.deepEqual(partialPending.get('d2-pending-list').children.map(row => row.children[1].children[0].textContent),
    ['Indisponível', 'Indisponível', '4', '0', 'Indisponível', '3', 'Indisponível', 'Indisponível'], 'fontes disponíveis permanecem visíveis com cobertura parcial');

  const { elements: partialGuides } = await executeDashboard({ pendencias_cartorio: {
    escopo: 'cartorio', itens: { guias_expedicao: null, guias_envio: null },
    cobertura_guias: { completa: false, desconhecidas: 2, expedicao_minimo: 3, envio_minimo: 0 },
  }, setor: {}, alertas: [] });
  const guideRows = partialGuides.get('d2-pending-list').children;
  assert.equal(guideRows[3].children[1].children[0].textContent, '≥ 3', 'contagem comprovada é identificada como mínimo');
  assert.match(guideRows[3].children[1].children[0]['aria-label'], /2 guias com situação desconhecida/);
  assert.equal(guideRows[3].children[1].children[1].textContent, 'dados parciais');
  assert.equal(guideRows[3].children[0].children[0].children[1].children[1].textContent, 'Normal');
  assert.match(guideRows[3].children[0].children[0].children[1].children[1].className, /--verde$/, 'a cor usa a urgência mínima comprovada pela quantidade conhecida');
  assert.equal(guideRows[4].children[1].children[0].textContent, '≥ 0', 'mínimo zero não afirma ausência de pendências');
  assert.equal(guideRows[4].children[0].children[0].children[1].children[1].textContent, 'Urgência indisponível');

  const days30 = Array.from({ length: 30 }, (_, index) => `D${index + 1}`);
  const completeWidgets = await executeDashboard({ periodo_dias: 30, geral: {
    fluxo_operacional: { disponivel: true, escopo: 'posicao_atual', fluxos: [{ chave: 'guias', titulo: 'Guias', cobertura: 'completa', etapas: [
      { key: 'cadastradas', label: 'Cadastradas', count: 10 }, { key: 'aguardando_expedicao', label: 'Aguardando expedição', count: 4 },
      { key: 'expedidas', label: 'Expedidas', count: 3 }, { key: 'enviadas', label: 'Enviadas', count: 2 }, { key: 'cumpridas', label: 'Cumpridas', count: 1 },
    ] }] },
    evolucao_fila: { escopo: 'tarefas_com_trilha', interpretacao: 'variacao_acumulada_sem_estoque_inicial', labels: days30, entradas: Array(30).fill(2), conclusoes: Array(30).fill(1), saldo: Array.from({ length: 30 }, (_, index) => index - 10), cobertura_inicio: null, completa: true },
    visao_vara: { escopo: 'etapas_concluidas_trilha', labels: days30, atividades: Array(30).fill(1), total: 30, periodo_anterior_total: 25, cobertura_inicio: null, completa: true },
    envelhecimento_pendencias: { faixas: [
      { key: 'ate_7', label: 'Até 7 dias', count: 4 }, { key: '8_15', label: 'De 8 a 15 dias', count: 3 },
      { key: '16_30', label: 'De 16 a 30 dias', count: 2 }, { key: 'mais_30', label: 'Mais de 30 dias', count: 1 },
    ], rastreadas: 10, total_pendencias: 10, sem_data: 0, completa: true },
  }, setor: {}, alertas: [] });
  const liveWidgets = completeWidgets.elements;
  const liveCharts = completeWidgets.renderedCharts;
  assert.equal(liveWidgets.get('d2-flow-demo-stages').hidden, true, 'fluxo real substitui a faixa sem contagens demo');
  assert.equal(liveWidgets.get('d2-flow-real').hidden, false);
  assert.deepEqual(liveWidgets.get('d2-flow-real-stages').children.filter(item => item.className === 'dashboard2-flow-stage').map(item => item.children[1].textContent), ['10', '4', '3', '2', '1']);
  assert.equal(liveWidgets.get('d2-flow-real-progress').children.length, 5, 'fluxo completo distribui as cinco situações atuais');
  assert.match(liveWidgets.get('d2-flow-real-progress').getAttribute('aria-label'), /distribuição atual completa/i);
  assert.equal(liveWidgets.get('d2-queue-real').hidden, false);
  assert.equal(liveWidgets.get('d2-queue-note').hidden, false, 'a legenda explica que saldo acumulado não é estoque total da fila');
  assert.match(liveWidgets.get('d2-queue-note').textContent, /não representa o tamanho absoluto da fila/);
  assert.equal(liveCharts.find(chart => chart.canvas.id === 'd2-queue-evolution-real-chart').spec.type, 'barline');
  assert.equal(liveWidgets.get('d2-unit-vision-total').textContent, '30');
  assert.match(liveWidgets.get('d2-unit-vision-compare').textContent, /\+20%/);
  assert.equal(liveCharts.find(chart => chart.canvas.id === 'd2-unit-vision-real-chart').spec.type, 'area');
  assert.equal(liveWidgets.get('d2-ageing-list').children.length, 4);
  assert.equal(liveWidgets.get('d2-ageing-note').hidden, true);
  assert.match(liveWidgets.get('d2-flow-note').textContent, /Posição atual de Guias/);

  const partialWidgets = await executeDashboard({ periodo_dias: 30, geral: {
    fluxo_operacional: { disponivel: true, escopo: 'posicao_atual', fluxos: [{ chave: 'guias', titulo: 'Guias', cobertura: 'parcial', etapas: [
      { key: 'cadastradas', label: 'Cadastradas', count: 10 }, { key: 'aguardando_expedicao', label: 'Aguardando expedição', count: null },
      { key: 'expedidas', label: 'Expedidas', count: 3 }, { key: 'enviadas', label: 'Enviadas', count: 2 }, { key: 'cumpridas', label: 'Cumpridas', count: null },
    ] }] },
    evolucao_fila: { escopo: 'tarefas_com_trilha', interpretacao: 'variacao_acumulada_sem_estoque_inicial', labels: days30, entradas: Array.from({ length: 30 }, (_, index) => index < 6 ? 2 : null), conclusoes: Array.from({ length: 30 }, (_, index) => index < 6 ? 1 : null), saldo: Array.from({ length: 30 }, (_, index) => index < 6 ? index : null), cobertura_inicio: '2026-11-01T00:00:00-03:00', completa: false },
    visao_vara: { escopo: 'etapas_concluidas_trilha', labels: days30, atividades: Array.from({ length: 30 }, (_, index) => index < 6 ? 2 : null), total: 12, periodo_anterior_total: null, cobertura_inicio: '2026-11-01T00:00:00-03:00', completa: false },
    envelhecimento_pendencias: { faixas: [
      { key: 'ate_7', label: 'Até 7 dias', count: 2 }, { key: '8_15', label: 'De 8 a 15 dias', count: null },
      { key: '16_30', label: 'De 16 a 30 dias', count: null }, { key: 'mais_30', label: 'Mais de 30 dias', count: null },
    ], rastreadas: 2, total_pendencias: 5, sem_data: 3, completa: false },
  }, setor: {}, alertas: [] });
  const partialUi = partialWidgets.elements;
  assert.equal(partialUi.get('d2-flow-real-progress').hidden, true, 'cobertura parcial não inventa distribuição percentual');
  assert.match(partialUi.get('d2-flow-note').textContent, /cobertura parcial/i);
  assert.equal(partialUi.get('d2-flow-real-stages').children.filter(item => item.className === 'dashboard2-flow-stage')[1].children[1].textContent, 'Indisponível');
  assert.equal(partialUi.get('d2-queue-real').hidden, false, 'séries parciais exibem faixas conhecidas');
  assert.match(partialUi.get('d2-queue-note').textContent, /faixas sem cobertura aparecem vazias/i);
  assert.equal(partialUi.get('d2-unit-vision-total').textContent, '≥ 12');
  assert.match(partialUi.get('d2-unit-vision-note').textContent, /não são estimados/);
  assert.equal(partialUi.get('d2-ageing-list').children[0].children[2].textContent, '≥ 2');
  assert.equal(partialUi.get('d2-ageing-list').children[1].children[2].textContent, 'Indisponível');
  assert.match(partialUi.get('d2-ageing-note').textContent, /3 sem data real de entrada/);

  const badComplete = await executeDashboard({ periodo_dias: 30, geral: {
    fluxo_operacional: { disponivel: true, escopo: 'posicao_atual', fluxos: [{ chave: 'guias', titulo: 'Guias', cobertura: 'completa', etapas: [
      { key: 'cadastradas', label: 'Cadastradas', count: 0 }, { key: 'aguardando_expedicao', label: 'Aguardando expedição', count: 0 },
      { key: 'expedidas', label: 'Expedidas', count: 0 }, { key: 'enviadas', label: 'Enviadas', count: 0 }, { key: 'cumpridas', label: 'Cumpridas', count: 0 },
    ] }] },
    evolucao_fila: { escopo: 'tarefas_com_trilha', interpretacao: 'variacao_acumulada_sem_estoque_inicial', labels: days30, entradas: [null, ...Array(29).fill(0)], conclusoes: Array(30).fill(0), saldo: Array(30).fill(0), completa: true },
  }, setor: {}, alertas: [] });
  assert.equal(badComplete.elements.get('d2-queue-real').hidden, true, 'não aceita lacuna rotulada como cobertura completa');
  assert.equal(badComplete.elements.get('d2-flow-real-progress').hidden, true, 'zero total não desenha uma barra vazia');
  assert.match(badComplete.elements.get('d2-flow-note').textContent, /Nenhuma etapa atual de guias/);

  const { elements: urgencyPending } = await executeDashboard({ pendencias_cartorio: {
    escopo: 'cartorio', itens: { cartas_prazos_vencidos: 1, cartas_expedidas_envio: 3, guias_expedicao: 5, guias_envio: 7, editais_publicacao: 10 },
    detalhes: {
      cartas_prazos_vencidos: { responsaveis: [{ nome: 'Pessoa Exemplo Vencidas', proprio: true }] },
      cartas_expedidas_envio: { tempo_fila_dias: 7, tempo_fila_cobertura: 'completa', prazo_dias: 16, responsaveis: [{ nome: '  Moacir Bastos Facundo de Almeida  ', proprio: true, vinculo: 'regra_envio' }, { nome: '  Ana   Maria Silva ', proprio: false }, { nome: '  João  ', proprio: false }] },
      guias_expedicao: { tempo_fila_dias: 3, tempo_fila_cobertura: 'completa', prazo_dias: 2, responsaveis: [{ nome: 'Maria Nome Expedição', proprio: true }] },
      guias_envio: { tempo_fila_dias: 30, tempo_fila_cobertura: 'completa', prazo_dias: 20, responsaveis: [{ nome: 'Maria Nome Expedição', proprio: true }, { nome: 'Pedro Nome Envio', proprio: false }] },
    },
  }, setor: {}, alertas: [] });
  const urgencyRows = urgencyPending.get('d2-pending-list').children;
  const badge = row => row.children[0].children[0].children[1].children[1];
  assert.equal(badge(urgencyRows[2]).textContent, 'Atenção', 'maior urgência considera tempo na fila');
  assert.equal(badge(urgencyRows[3]).textContent, 'Alto', 'maior urgência considera prazo');
  assert.equal(badge(urgencyRows[4]).textContent, 'Crítico', 'trinta dias na fila é vermelho');
  assert.match(badge(urgencyRows[5]).textContent, /^Crítico/, 'dez pendências são vermelhas');
  assert.equal(urgencyRows[0].children[1].children[0].textContent, '1', 'total confiável de expedidas e recebidas é exibido');
  assert.match(urgencyRows[0].children[1].children[0].className, /dashboard2-pending-table-count--vermelho/, 'quantidade acompanha a cor do nível de urgência');
  assert.equal(badge(urgencyRows[0]).textContent, 'Crítico', 'carta vencida permanece em nível crítico');
  assert.equal(urgencyRows[0].children[3].children[0].children[1].textContent, 'Pessoa Vencidas');
  assert.equal(urgencyRows[0].children[3].children[0].children[2].textContent, 'Você');
  assert.equal(urgencyRows[3].children[3].children[0].children[1].textContent, 'Maria Expedição');
  assert.equal(urgencyRows[3].children[3].children[0].children[2].textContent, 'Você');
  assert.equal(urgencyRows[4].children[3].children[0].children[1].textContent, 'Maria Expedição');
  assert.equal(urgencyRows[4].children[3].children[0].children[2].textContent, 'Você');
  assert.equal(urgencyRows[4].children[3].children[2].children[1].textContent, 'Pedro Envio');
  assert.equal(urgencyRows[4].children[3].children[2].children.length, 2, 'não marca outro usuário como Você');
  assert.equal(urgencyRows[2].children[3].children[0].children[1].textContent, 'Moacir Almeida');
  assert.equal(urgencyRows[2].children[3].children[0].children[2].textContent, 'Você');
  assert.equal(urgencyRows[2].children[3].children[0].children[0].textContent, 'MA');
  assert.equal(urgencyRows[2].children[3].children[0].children[0]['aria-hidden'], 'true');
  assert.equal(urgencyRows[2].children[3].children[2].children[1].textContent, 'Ana Silva');
  assert.equal(urgencyRows[2].children[3].children[4].children[1].textContent, 'João');
  for (const [count, age, deadline, expected] of [
    [2, 0, 16, 'Baixo'], [3, 0, 16, 'Normal'], [5, 0, 16, 'Atenção'], [7, 0, 16, 'Alto'], [10, 0, 16, 'Crítico'],
    [1, 3, 16, 'Normal'], [1, 7, 16, 'Atenção'], [1, 15, 16, 'Alto'], [1, 30, 16, 'Crítico'],
    [1, 0, 15, 'Normal'], [1, 0, 7, 'Atenção'], [1, 0, 3, 'Alto'], [1, 0, -1, 'Crítico'],
  ]) {
    const { elements } = await executeDashboard({ pendencias_cartorio: { escopo: 'cartorio', itens: { guias_envio: count }, detalhes: { guias_envio: { tempo_fila_dias: age, tempo_fila_cobertura: 'completa', prazo_dias: deadline } } }, setor: {}, alertas: [] });
    assert.equal(badge(elements.get('d2-pending-list').children[4]).textContent, expected, `faixas de urgência: quantidade ${count}, idade ${age}, prazo ${deadline}`);
  }

  const realAgendaDays = Array.from({ length: 7 }, (_, index) => ({
    data: new Date(Date.UTC(2026, 10, 28 + index)).toISOString().slice(0, 10),
    eventos: index === 0 ? [{ time: '09:30', title: 'Audiência de instrução', detail: 'Sala 01', tag: 'designada', tone: 'purple' }] : [],
  }));
  const { elements: agendaElements } = await executeDashboard({ agenda: {
    disponivel: true, escopo: 'audiencias_ativas_na_unidade', inicio: '2026-11-28', fim: '2026-12-04', total: 1, dias: realAgendaDays,
  }, setor: {}, alertas: [] });
  assert.equal(agendaElements.get('d2-agenda').hidden, true, 'agenda indisponível oculta quando fonte real completa existe');
  assert.equal(agendaElements.get('d2-agenda-demo').hidden, false, 'agenda real mostra os sete dias');

  for (const invalidRadar of [
    { disponivel: false, escopo: 'cartas_expedidas_e_recebidas', vencidos: 4, vence_hoje: 2, proximas_48_horas: 3, apos_48_horas_ate_7_dias: 4, proximos_7_dias: 9, total_monitorado: 13 },
    { disponivel: true, escopo: 'unidade_completa', vencidos: 4, vence_hoje: 2, proximas_48_horas: 3, apos_48_horas_ate_7_dias: 4, proximos_7_dias: 9, total_monitorado: 13 },
    { disponivel: true, escopo: 'cartas_expedidas_e_recebidas', vencidos: 4, vence_hoje: 2, proximas_48_horas: 3, apos_48_horas_ate_7_dias: 4, proximos_7_dias: 10, total_monitorado: 13 },
    { disponivel: true, escopo: 'cartas_expedidas_e_recebidas', vencidos: 4, vence_hoje: 2, proximas_48_horas: 3, apos_48_horas_ate_7_dias: 4, proximos_7_dias: 9, total_monitorado: 14 },
  ]) {
    const { elements: unavailable, renderedCharts: hiddenCharts } = await executeDashboard({ geral: { radar_prazos_cartas: invalidRadar }, setor: {}, alertas: [] });
    assert.equal(unavailable.get('d2-radar-real').hidden, true, 'fonte incompleta, escopo diferente ou total inconsistente não exibe radar');
    assert.equal(unavailable.get('d2-radar-unavailable').hidden, false);
    assert.equal(hiddenCharts.length, 0);
  }

  const guideLabels = Array.from({length: 30}, (_, index) => `D${index + 1}`);
  const guideValues = [...Array(20).fill(null), ...Array(10).fill(0)];
  guideValues[25] = 2;
  const { elements: guideElements, renderedCharts: guideCharts } = await executeDashboard({ periodo_dias: 30, geral: { guias_expedidas: { periodo: {
    labels: guideLabels, values: guideValues, total: 2, coverage_started_at: '2026-11-28T10:00:00-03:00', complete: false,
  } } }, setor: {}, alertas: [] });
  assert.equal(guideElements.get('d2-unit-guides-value').textContent, '2');
  assert.equal(guideElements.get('d2-unit-guides-delta').textContent, 'Variação indisponível');
  assert.match(guideElements.get('d2-unit-guides-delta').title, /desde/);
  const guideChart = guideCharts.find(chart => chart.canvas.id === 'd2-unit-guides-chart');
  assert.equal(guideChart.spec.type, 'area');
  assert.equal(guideChart.spec.datasets[0].data[0], null, 'days before tracking remain uncovered, never zero');

  const identified = { labels: ['D1','D2','D3','D4','D5','D6','D7'], values: [null,2,null,null,null,1,null], total: 3, coverage_started_at: null, complete: false, identified_partial: true };
  const { elements: identifiedElements, renderedCharts: identifiedCharts } = await executeDashboard({ periodo_dias: 7, geral: { guias_expedidas: { periodo: identified } }, usuario: { dashboard2: { periodo_dias: 7, metricas: { guias_expedidas: identified, pessoas_cadastradas: identified } } }, setor: {}, alertas: [] });
  assert.equal(identifiedElements.get('d2-unit-guides-value').textContent, '≥ 3');
  assert.match(identifiedElements.get('d2-unit-guides-delta').title, /histórico incompleto/i);
  assert.match(identifiedElements.get('d2-unit-guides-chart')['aria-label'], /pelo menos 3 movimentações/);
  assert.equal(identifiedCharts.find(chart => chart.canvas.id === 'd2-unit-guides-chart').spec.datasets[0].data[0], null);
  assert.equal(identifiedCharts.find(chart => chart.canvas.id === 'd2-unit-guides-chart').spec.datasets[0].data[1], 2);
  assert.equal(identifiedElements.get('d2-work-real').children[5].children[1].textContent, '≥ 3');
  assert.match(identifiedElements.get('d2-work-real').children[6]['aria-label'], /Pelo menos 3.*histórico incompleto/);
  assert.match(identifiedElements.get('d2-work-real').children[6]['aria-label'], /sem autoria e registros excluídos não são contabilizados/);
  assert.equal(identifiedElements.get('d2-work-footnote').hidden, true, 'não exibe a explicação longa abaixo do comparativo');
  assert.equal(identifiedElements.get('d2-work-footnote').textContent, '');
  const malformedStart = { ...identified, coverage_started_at: 'não é data' };
  const { elements: malformedElements } = await executeDashboard({ periodo_dias: 7, usuario: { dashboard2: { periodo_dias: 7, metricas: { pessoas_cadastradas: malformedStart } } }, setor: {}, alertas: [] });
  assert.match(malformedElements.get('d2-work-real').children[6]['aria-label'], /Pelo menos 3.*histórico incompleto/);

  const personalLabels = Array.from({length: 30}, (_, index) => `D${index + 1}`);
  const unavailablePersonalSeries = { labels: personalLabels, values: Array(30).fill(null), total: null };
  const partialPersonalGuides = {
    labels: guideLabels, values: guideValues, total: 2,
    coverage_started_at: '2026-11-28T10:00:00-03:00', complete: false,
  };
  const { elements: partialWork } = await executeDashboard({ periodo_dias: 30, usuario: { dashboard2: {
    periodo_dias: 30,
    metricas: {
      cartas_expedidas: unavailablePersonalSeries,
      oficios_expedidos: unavailablePersonalSeries,
      editais_cadastrados: unavailablePersonalSeries,
      medidas_cejusc_cadastradas: unavailablePersonalSeries,
      guias_expedidas: partialPersonalGuides,
      pessoas_cadastradas: {
        labels: guideLabels, values: guideValues, total: 2,
        coverage_started_at: '2026-11-28T10:00:00-03:00', complete: false,
      },
      audiencias_cadastradas: unavailablePersonalSeries,
      consultas_realizadas: {
        labels: guideLabels, values: guideValues, total: 2,
        coverage_started_at: '2026-11-28T10:00:00-03:00', complete: false,
      },
    },
  } }, setor: {}, alertas: [] });
  const workRows = partialWork.get('d2-work-real').children;
  assert.equal(workRows[8].children[1].textContent, '≥ 2', 'partial work history is identified as a minimum');
  assert.equal(partialWork.get('d2-work-footnote').hidden, true);
  const guideWorkRow = workRows[5];
  assert.equal(guideWorkRow.children[1].textContent, '≥ 2', 'partial real guide history shows its covered event count as a minimum');
  assert.equal(guideWorkRow.children[1].children[0].textContent, 'registro desde 28/11/2026');
  assert.match(guideWorkRow['aria-label'], /nos últimos 30 dias; registro parcial, cobertura iniciada em 28\/11\/2026/);
  const peopleWorkRow = workRows[6];
  assert.equal(peopleWorkRow.children[1].textContent, '≥ 2', 'partial person history shows authenticated creations as a minimum');
  assert.equal(peopleWorkRow.children[1].children[0].textContent, 'registro desde 28/11/2026');
  assert.match(peopleWorkRow['aria-label'], /nos últimos 30 dias; registro parcial, cobertura iniciada em 28\/11\/2026/);
  assert.equal(partialWork.get('d2-work-footnote').textContent, '');

  const completeWorkSeries = { labels: Array.from({length: 7}, (_, index) => `D${index + 1}`), values: [0,0,0,0,0,0,4], total: 4, complete: true };
  const { elements: comparedWork } = await executeDashboard({ periodo_dias: 7, usuario: { dashboard2: {
    periodo_dias: 7,
    metricas: { cartas_expedidas: { ...completeWorkSeries, complete: true } },
    comparativo_unidade: { cartas_expedidas: { disponivel: true, percentual: 25 } },
  } }, setor: {}, alertas: [] });
  assert.equal(comparedWork.get('d2-work-real').children[1].children[2].textContent, '+25%', 'exibe a diferença percentual ante a média, sem mostrar os totais dos colegas');
  assert.match(comparedWork.get('d2-work-real').children[1]['aria-label'], /acima.*25 por cento/);
  assert.equal(comparedWork.get('d2-work-real').children[2].children[2].textContent, 'Indisponível', 'comparativo não comprovado permanece oculto');

  const pastValues = Array(30).fill(0); pastValues[29] = 2;
  const { elements: earlierCoverage } = await executeDashboard({ periodo_dias: 30, usuario: { dashboard2: {
    periodo_dias: 30, metricas: { consultas_realizadas: { labels: personalLabels, values: pastValues, total: 2, complete: false, coverage_started_at: '2020-01-01T12:00:00Z' } },
  } }, setor: {}, alertas: [] });
  const consultationRow = earlierCoverage.get('d2-work-real').children[8];
  assert.equal(consultationRow.children[1].children[0].textContent, 'registro desde 01/01/2020');
  assert.match(consultationRow['aria-label'], /2 nos últimos 30 dias; registro parcial, cobertura iniciada em 01\/01\/2020/);
  assert.equal(earlierCoverage.get('d2-work-footnote').hidden, true);

  const { elements: failed } = await executeDashboard({ error: 'falha sintética' }, false);
  assert.equal(failed.get('dashboard2-error').hidden, false);
  assert.equal(failed.get('d2-unit-letters-value').textContent, 'Indisponível');
  process.stdout.write('rei351-dashboard2: PASS\n');
})().catch(error => { console.error(error); process.exitCode = 1; });
