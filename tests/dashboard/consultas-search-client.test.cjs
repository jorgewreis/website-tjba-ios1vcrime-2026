const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.resolve(__dirname, '../..');
const source = fs.readFileSync(path.join(root, 'public/assets/js/shared/auto-submit-filters.js'), 'utf8');

function makeForm(withNonce = true) {
  const listeners = new Map();
  const field = { addEventListener: (name, callback) => listeners.set(name, callback) };
  const nonce = withNonce ? { value: 'a'.repeat(48) } : null;
  let submits = 0;
  return {
    listeners,
    nonce,
    get submits() { return submits; },
    querySelector: selector => selector === 'input[name="dashboard_search_nonce"]' ? nonce : null,
    querySelectorAll: selector => selector.includes('input[type="text"]') ? [field] : [],
    requestSubmit: () => { submits += 1; },
    submit: () => { submits += 1; },
  };
}

function initialize(form, crypto = true) {
  const timers = [];
  let randomCall = 0;
  const sandbox = {
    Uint8Array,
    Array,
    String,
    document: { readyState: 'complete', querySelectorAll: () => [form] },
    setTimeout: callback => { timers.push(callback); return timers.length; },
    clearTimeout: () => {},
    crypto: crypto ? { getRandomValues: bytes => { bytes.fill(++randomCall); return bytes; } } : undefined,
  };
  sandbox.window = sandbox;
  vm.runInNewContext(source, sandbox);
  return timers;
}

const form = makeForm();
const timers = initialize(form);
form.listeners.get('input')();
assert.equal(timers.length, 1);
timers.shift()();
assert.equal(form.submits, 1);
assert.match(form.nonce.value, /^[a-f0-9]{48}$/);
const first = form.nonce.value;
form.listeners.get('keydown')({ key: 'Enter', preventDefault() {} });
assert.equal(form.submits, 2);
assert.match(form.nonce.value, /^[a-f0-9]{48}$/);
assert.equal(form.nonce.value, first, 'a submissão preserva o token da sessão emitido pelo servidor');

const noCrypto = makeForm();
initialize(noCrypto, false);
noCrypto.listeners.get('keydown')({ key: 'Enter', preventDefault() {} });
assert.equal(noCrypto.submits, 1, 'a busca permanece funcional sem crypto do navegador');
assert.equal(noCrypto.nonce.value, 'a'.repeat(48), 'o registro da busca não depende de crypto no navegador');

const pagination = makeForm(false);
initialize(pagination).length;
pagination.listeners.get('keydown')({ key: 'Enter', preventDefault() {} });
assert.equal(pagination.submits, 1, 'formulários sem marcador de busca continuam sem evento analítico');

for (const [file, type] of [
  ['consulta-processos-list.php', 'processo'],
  ['consulta-partes-list.php', 'parte'],
  ['instituicoes-publicas-list.php', 'instituicao'],
]) {
  const php = fs.readFileSync(path.join(root, 'app/views/internal', file), 'utf8');
  assert.match(php, /name="dashboard_search_nonce" value="<\?php echo htmlspecialchars\(\$dashboardSearchNonce/);
  assert.match(php, /DashboardConsultaSearchTokenHelper::issue/);
  assert.ok(php.includes(`$dashboardConsultaTipo = '${type}'`));
  assert.match(php, /!array_key_exists\('page_number', \$_GET\)/, 'paginação não deve registrar nova busca');
  assert.match(php, /_dashboard-consulta-evento\.php/);
}
const tokenHelper = fs.readFileSync(path.join(root, 'app/helpers/DashboardConsultaSearchTokenHelper.php'), 'utf8');
assert.match(tokenHelper, /function issue\(string \$type\)/);
assert.match(tokenHelper, /function consume\(string \$type, mixed \$nonce\)/);

console.log('PASS: buscas geram nonce único, excluem paginação e preservam a navegação');
