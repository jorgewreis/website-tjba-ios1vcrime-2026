'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');

const root = path.resolve(__dirname, '../..');
const view = fs.readFileSync(path.join(root, 'app/views/internal/dashboard.php'), 'utf8');
const source = fs.readFileSync(path.join(root, 'public/assets/js/dashboard-interno.js'), 'utf8');
const summary = fs.readFileSync(path.join(root, 'app/services/DashboardResumoService.php'), 'utf8');
assert.doesNotMatch(view + source, /guias|Guias/, 'as páginas de guias saíram: o painel não pode citá-las');
assert.match(view, /<strong>Cadastro de Expedição de Cartas<\/strong><span>Últimos 30 dias<\/span>/);
assert.match(summary, /INTERVAL 29 DAY/, 'registration series must query a 30-day window including today');
assert.match(summary, /\$lettersRegistered\[\$kind\]\s*\+=\s*\$count/, 'letter headline must sum the 30 daily counts');
assert.match(view, /<section[^>]*id="dash-sector-column"[^>]*hidden/,
  'outer sector column starts hidden until an indicator is available');

class Element {
  constructor(id = '') {
    this.id = id; this.hidden = false; this.textContent = ''; this.dataset = {}; this.children = [];
    this.className = ''; this.classes = new Set();
    this.classList = {
      add: (...values) => values.forEach(value => this.classes.add(value)),
      remove: (...values) => values.forEach(value => this.classes.delete(value)),
      contains: value => this.classes.has(value)
    };
  }
  append(...elements) { this.children.push(...elements); }
  replaceChildren(...elements) { this.textContent = ''; this.children = [...elements]; }
  querySelectorAll(selector) { return selector === ':scope > .dash-sector-metric' ? this.children.filter(e => e.className.includes('dash-sector-metric')) : []; }
  querySelector(selector) { return selector === 'strong' ? this.strong || null : null; }
}

const ids = [...view.matchAll(/id="([^"]+)"/g)].map(match => match[1]);
const elements = new Map(ids.map(id => [id, new Element(id)]));
for (const id of ['dash-queue-expedidas-row','dash-overdue-expedidas-row']) {
  const row = elements.get(id); if (row) { row.className = 'dash-sector-metric'; row.strong = elements.get(id.replace(/-row$/, '').replace('row','')); }
}
for (const [rowId, strongId] of [
  ['dash-queue-expedidas-row','dash-queue-expedidas'],
  ['dash-overdue-expedidas-row','dash-overdue-expedidas']
]) if (elements.has(rowId)) elements.get(rowId).strong = elements.get(strongId);

let responseQueue = [];
const document = {
  getElementById: id => elements.get(id) || null,
  createElement: tag => { const el = new Element(); el.tagName = tag.toUpperCase(); return el; },
  addEventListener: (event, callback) => { if (event === 'DOMContentLoaded') document.ready = callback; }
};
const chartInstances = [];
class Chart {
  static defaults = {font:{}};
  constructor(element, config) { this.element=element; this.config=config; chartInstances.push(this); }
  destroy() { this.destroyed=true; }
}
const window = {Chart};
const sandbox = { window, document, Chart, fetch: async () => responseQueue.shift(), console, Number, Date, Math, Promise };
vm.runInNewContext(source, sandbox, { filename: 'dashboard-interno.js' });
const permitted = (filas, sector = {conectado:true,areas:['CARTORIO']}) => ({
  ok: true, json: async () => ({
    geral: {filas:sector.generalFilas||filas,cartas_cadastradas:{expedidas:12,ultimos_30_dias:{labels:Array.from({length:30},(_,i)=>`D${i+1}`),expedidas:Array.from({length:30},(_,i)=>i)}}},
    setor: {...sector,filas,prazos_vencidos:{expedidas:0},prazos_vencidos_dias:{}},
    usuario:{modules:[],medidas_protetivas_expedidas_30d:0}, alertas:[]
  })
});
const denied = {ok:false,json:async()=>({error:'Acesso negado'})};
async function refresh(filasOrResponse, sector) {
  const response = Array.isArray(filasOrResponse) ? permitted(filasOrResponse, sector) : filasOrResponse;
  responseQueue.push(response);
  await document.ready();
  await new Promise(resolve => setImmediate(resolve));
  assert.equal(elements.get('dash-sector-column').hidden, elements.get('dash-cartorio-queue').hidden,
    'outer sector column must follow actual queue visibility on every refresh');
}
function value(id) { const el=elements.get(id); return el ? el.textContent + el.children.map(child => typeof child === 'string' ? child : child.textContent).join('') : undefined; }

(async () => {
  await refresh([]);
  assert.equal(value('dash-registered-expedidas'), '12');
  const lettersChart=chartInstances.find(chart=>chart.element.id==='dash-chart-cadastros-semana');
  assert.equal(lettersChart.config.data.labels.length, 30);
  assert.deepEqual(lettersChart.config.data.labels, Array.from({length:30},(_,i)=>`D${i+1}`));
  assert.deepEqual(lettersChart.config.data.datasets[0].data, Array.from({length:30},(_,i)=>i));
  await refresh([{key:'cartas_expedidas',type:'aguardando_envio',count:4}]);
  assert.equal(value('dash-queue-expedidas'), '4');
  assert.equal(elements.get('dash-cartorio-queue').hidden, false);
  // O servidor ainda devolve a fila de guias enquanto as tabelas existem; ela não abre o quadro.
  await refresh([{key:'guias',type:'expedicao_guia',count:2},{key:'guias',error:true,count:null}]);
  assert.equal(elements.get('dash-cartorio-queue').hidden, true);
  await refresh([], {conectado:false,areas:['CARTORIO','GABINETE'],selecionado:'GABINETE'});
  assert.equal(elements.get('dash-cartorio-queue').hidden, true);

  await refresh(denied);
  assert.equal(elements.get('dash-cartorio-queue').hidden, true);
  assert.equal(elements.get('dashboard-erro').hidden, false, 'request error stays visible outside hidden sector');
  for (const [key,type] of [['cartas_expedidas','aguardando_envio']]) {
    await refresh([{key,type,count:1}]);
    assert.equal(elements.get('dash-sector-column').hidden, false, `${key} keeps sector visible without guides`);
  }
  const overdueOnly = await permitted([]).json();
  overdueOnly.setor.prazos_vencidos.expedidas = 1;
  await refresh({ok:true,json:async()=>overdueOnly});
  assert.equal(elements.get('dash-sector-column').hidden, false, 'overdue indicator alone keeps sector visible');
  // The overdue card uses the same assignment even when the dispatch queue is empty.
  const assigned = await permitted([]).json();
  assigned.setor.prazos_vencidos = {expedidas:2};
  assigned.setor.prazos_vencidos_dias = {expedidas:9};
  assigned.setor.responsaveis_regras = {cartas_expedidas_envio:'Lia Teste',cartas_expedidas_vencidas:'Lia Teste',cartas_expedidas_devolucao:'Nina Etapa Seguinte'};
  const overdueExpedidasRow = elements.get('dash-overdue-expedidas-row');
  const ownColors = row => [...row.classes].filter(cls => cls.startsWith('dash-own-'));

  for (const [ownAssignment,label] of [[false,'Lia'],[true,'você']]) {
    assigned.setor.responsaveis_proprios = {cartas_expedidas_envio:ownAssignment,cartas_expedidas_vencidas:ownAssignment};
    await refresh({ok:true,json:async()=>assigned});
    assert.equal(value('dash-overdue-expedidas'), '2');
    assert.equal(elements.get('dash-overdue-expedidas-row').dataset.urgencyDays, '9');
    assert.deepEqual(ownColors(overdueExpedidasRow), ownAssignment ? ['dash-own-mint'] : []);

    for (const id of ['dash-queue-expedidas-responsaveis','dash-overdue-expedidas-responsaveis']) {
      const target = elements.get(id);
      assert.equal(target.hidden,false);
      assert.equal(target.children.at(-1).textContent,label);
    }
    assert.equal(elements.get('dash-queue-expedidas-row').hidden,true);
  }
  assigned.setor.prazos_vencidos.expedidas = 12;
  await refresh({ok:true,json:async()=>assigned});
  assert.equal(value('dash-overdue-expedidas'), '12');
  assert.deepEqual(ownColors(overdueExpedidasRow), ['dash-own-danger']);
  assigned.setor.prazos_vencidos.expedidas = 2;
  assigned.setor.responsaveis_regras = {};
  await refresh({ok:true,json:async()=>assigned});
  assert.equal(elements.get('dash-overdue-expedidas-responsaveis').hidden,true);
  assert.deepEqual(elements.get('dash-overdue-expedidas-responsaveis').children,[]);
  assert.deepEqual(ownColors(overdueExpedidasRow), []);
  assert.equal(value('dash-overdue-expedidas'), '2');
  assigned.setor.areas = ['GABINETE'];
  assigned.setor.responsaveis_regras = {cartas_expedidas_envio:'Lia Teste'};
  await refresh({ok:true,json:async()=>assigned});
  assert.equal(elements.get('dash-overdue-expedidas-responsaveis').hidden,true);

  assert.deepEqual(ownColors(overdueExpedidasRow), []);
  await refresh([]);
  assert.equal(elements.get('dash-sector-column').hidden, true, 'empty refresh hides outer sector again');

  console.log('PASS: painel sem guias, estados vazio e de erro, recusa e filas de cartas');
})().catch(error => { console.error(error); process.exitCode = 1; });
