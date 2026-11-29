const assert = require('node:assert/strict');
const { spawnSync } = require('node:child_process');
const path = require('node:path');
const vm = require('node:vm');

const include = path.resolve(__dirname, '../../app/views/internal/_dashboard-consulta-evento.php');
const php = spawnSync('php', ['-r', `session_start(); $_SESSION['id_usuario']='synthetic'; class Security { static function generateCSRFToken() { return 'csrf'; } } $dashboardConsultaTipo='parte'; require getenv('D2_INCLUDE');`], { env: { ...process.env, D2_INCLUDE: include }, encoding: 'utf8' });
assert.equal(php.status, 0, php.stderr);
const script = php.stdout.match(/<script>([\s\S]*?)<\/script>/)?.[1];
assert.ok(script, 'script de registro deve ser emitido');

async function scenario(outcomes, expected) {
  const calls = [];
  const sandbox = {
    URLSearchParams,
    setTimeout: callback => queueMicrotask(callback),
    fetch: async (url, options) => {
      calls.push({ url, options, body: options.body.toString() });
      const outcome = outcomes[Math.min(calls.length - 1, outcomes.length - 1)];
      if (outcome === 'network') throw new Error('falha sintética');
      return { status: outcome };
    },
  };
  vm.runInNewContext(script, sandbox);
  await new Promise(resolve => setTimeout(resolve, 30));
  assert.equal(calls.length, expected);
  assert.ok(calls.every(call => call.url === '/api/dashboard/registrar-consulta.php' && call.options.credentials === 'same-origin' && call.options.keepalive));
  assert.equal(new Set(calls.map(call => call.body)).size, 1, 'retries precisam usar o mesmo nonce');
}

(async () => {
  await scenario([200], 1);
  await scenario([503, 200], 2);
  await scenario(['network', 200], 2);
  await scenario([503, 503, 503], 3);
  await scenario([403], 1);
  console.log('PASS: tentativas limitadas e nonce estável em consultas');
})().catch(error => { console.error(error); process.exitCode = 1; });
