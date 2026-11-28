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
assert.match(home, /appendDashboard2TestLink\(\);[\s\S]*appendLogoutItem\(\);/);
assert.match(home, /link\.dataset\.target\s*=\s*'dashboard2'/);
assert.match(home, /Dashboard 2 \(teste\)/);
assert.match(view, /Produtividade geral da unidade[\s\S]*data-unit-chart="offices"[\s\S]*data-unit-chart="letters"[\s\S]*data-unit-chart="edicts"[\s\S]*data-unit-chart="protection"[\s\S]*data-unit-chart="guides"[\s\S]*data-unit-chart="hearings"[\s\S]*Meu trabalho[\s\S]*Fluxo operacional/);
assert.match(view, /vendor-chart\.umd\.js[\s\S]*dashboard-2-charts\.js[\s\S]*dashboard-2\.js/);
assert.match(view, /dashboard2-radar[\s\S]*Radar de prazos[\s\S]*Evolução da fila de trabalho[\s\S]*Pendências da unidade[\s\S]*Visão da Vara[\s\S]*Envelhecimento das pendências[\s\S]*Prontidão das audiências/);
assert.match(view, /Agenda da unidade[\s\S]*d2-agenda-prev[\s\S]*d2-agenda-next/);
assert.match(view, /dashboard2-unit-footer[\s\S]*dashboard2-unit-period[\s\S]*Últimos 30 dias/);
assert.match(view, /d2-period-toggle[\s\S]*d2-filter-toggle[\s\S]*d2-layout-toggle[\s\S]*d2-customize-toggle[\s\S]*d2-add-widget/);
assert.match(view, /Fluxo operacional de expedientes[\s\S]*dashboard2-flow-stage-icon/);
assert.match(oldView, /dashboard-interno\.js/);

class Element {
  constructor(id = '') { this.id = id; this.textContent = ''; this.hidden = false; this.children = []; this.dataset = {}; }
  setAttribute(name, value) { this[name] = value; }
  append(...children) { this.children.push(...children); }
  replaceChildren(...children) { this.children = children; }
}

async function executeDashboard(payload, responseOk = true) {
  const elements = new Map();
  const renderedCharts = [];
  const getElementById = id => {
    if (!elements.has(id)) elements.set(id, new Element(id));
    return elements.get(id);
  };
  getElementById('d2-agenda').textContent = 'Agenda de compromissos não disponível neste resumo.';
  let onReady;
  const document = { getElementById, createElement: () => new Element(), addEventListener: (_name, callback) => { onReady = callback; } };
  const sandbox = {
    document,
    window: { Dashboard2Charts: { render: (canvas, spec) => renderedCharts.push({ canvas, spec }), destroyAll: () => {} } },
    Intl,
    fetch: async () => ({ ok: responseOk, json: async () => payload }),
    console,
  };
  vm.runInNewContext(fs.readFileSync(path.join(root, 'public/assets/js/dashboard-2.js'), 'utf8'), sandbox);
  await onReady();
  return { elements, renderedCharts };
}

(async () => {
  const { elements: data, renderedCharts } = await executeDashboard({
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
  const { elements: valid, renderedCharts: realCharts } = await executeDashboard({ geral: { cartas_cadastradas: { expedidas: 30, recebidas: 60, ultimos_30_dias: complete } }, setor: {}, alertas: [] });
  assert.equal(valid.get('d2-unit-letters-value').textContent, '30 / 60');
  assert.equal(realCharts.length, 1);
  const { elements: mismatched, renderedCharts: invalidCharts } = await executeDashboard({ geral: { cartas_cadastradas: { expedidas: 31, recebidas: 60, ultimos_30_dias: complete } }, setor: {}, alertas: [] });
  assert.equal(mismatched.get('d2-unit-letters-value').textContent, 'Indisponível');
  assert.equal(invalidCharts.length, 0);

  const { elements: failed } = await executeDashboard({ error: 'falha sintética' }, false);
  assert.equal(failed.get('dashboard2-error').hidden, false);
  assert.equal(failed.get('d2-unit-letters-value').textContent, 'Indisponível');
  process.stdout.write('rei351-dashboard2: PASS\n');
})().catch(error => { console.error(error); process.exitCode = 1; });
