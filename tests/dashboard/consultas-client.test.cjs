const assert = require('node:assert/strict');
const { spawnSync } = require('node:child_process');
const path = require('node:path');

const helper = path.resolve(__dirname, '../../app/helpers/DashboardConsultaSearchTokenHelper.php');
const include = path.resolve(__dirname, '../../app/views/internal/_dashboard-consulta-evento.php');
const php = spawnSync('php', ['-r', `
session_start();
$_SESSION['id_usuario'] = 'synthetic-user';
require getenv('D2_TOKEN_HELPER');
$nonce = DashboardConsultaSearchTokenHelper::issue('processo');
if (!preg_match('/^[a-f0-9]{48}$/D', $nonce)) { fwrite(STDERR, 'token inválido'); exit(1); }
if (DashboardConsultaSearchTokenHelper::consume('parte', $nonce)) { fwrite(STDERR, 'token aceito para tipo errado'); exit(1); }
if (!DashboardConsultaSearchTokenHelper::consume('processo', $nonce)) { fwrite(STDERR, 'token válido recusado'); exit(1); }
if (DashboardConsultaSearchTokenHelper::consume('processo', $nonce)) { fwrite(STDERR, 'token reutilizado'); exit(1); }
echo $nonce;
`], { env: { ...process.env, D2_TOKEN_HELPER: helper }, encoding: 'utf8' });
assert.equal(php.status, 0, php.stderr);
assert.match(php.stdout, /^[a-f0-9]{48}$/);

const source = require('node:fs').readFileSync(include, 'utf8');
assert.match(source, /DashboardConsultaSearchTokenHelper::consume/);
assert.match(source, /->registrar\(/);
assert.ok(source.includes("fetch('/api/dashboard/registrar-consulta.php'"));
assert.match(source, /if \(!\$dashboardConsultaRegistrado\)/);
console.log('PASS: tokens de busca são de sessão, tipados e de uso único; o registro ocorre no servidor com tentativa de contingência');
