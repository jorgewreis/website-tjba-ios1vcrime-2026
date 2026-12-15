from pathlib import Path
import os
import re
import shutil
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[2]


class EndpointTest(unittest.TestCase):
    def test_authorization_csrf_and_single_use(self):
        php = shutil.which('php')
        self.assertIsNotNone(php)
        with tempfile.TemporaryDirectory(prefix='d2-consultas-http-') as temp:
            root = Path(temp)
            sources = {
                'public/api/dashboard/registrar-consulta.php': (ROOT / 'public/api/dashboard/registrar-consulta.php').read_text(encoding='utf-8'),
                'app/helpers/ApiAccessGuard.php': (ROOT / 'app/helpers/ApiAccessGuard.php').read_text(encoding='utf-8'),
                'app/views/internal/_dashboard-consulta-evento.php': (ROOT / 'app/views/internal/_dashboard-consulta-evento.php').read_text(encoding='utf-8'),
                'app/helpers/DashboardConsultaSearchTokenHelper.php': (ROOT / 'app/helpers/DashboardConsultaSearchTokenHelper.php').read_text(encoding='utf-8'),
                'config/config.php': '<?php',
                'config/security.php': '''<?php
class Security { static function isAuthenticated() { return getenv('AUTH') === 'yes'; }
static function verifyCSRFToken($value) { return $value === 'csrf-sintetico'; }
static function generateCSRFToken() { return 'csrf-sintetico'; } }
''',
                'app/helpers/BootstrapHelper.php': '''<?php
function bootstrapRequireTrustedPostRequest() { return getenv('TRUSTED') === 'yes' && $_SERVER['REQUEST_METHOD'] === 'POST'; }
''',
                'app/helpers/ApiErrorReporter.php': '<?php class ApiErrorReporter { static function register($x) {} static function logUnexpected($e,$x) {} }',
                'app/helpers/UsuarioPerfisAutorizacao.php': "<?php class UsuarioPerfisAutorizacao { static function perfisDoUsuario($id) { return [getenv('PROFILE')]; } }",
                'app/access/AccessEvaluator.php': "<?php class AccessEvaluator { static function canAccessPage($page,$profiles) { return in_array($page,$profiles,true); } }",
                'app/helpers/Conection.php': '<?php class Conection { static function getInstance() { return new self; } function getConnection() { return null; } }',
                'app/services/DashboardConsultaEventService.php': '''<?php
class DashboardConsultaEventService { function __construct($connection) {} function registrar($user, $type, $origin, $nonce) {
if (getenv('FAIL') === 'yes') throw new RuntimeException('synthetic');
file_put_contents(getenv('EVENT_LOG'), $user . ':' . $type . ':' . $origin . "\\n", FILE_APPEND); } }
''',
            }
            for name, content in sources.items():
                target = root / name
                target.parent.mkdir(parents=True, exist_ok=True)
                target.write_text(content, encoding='utf-8')
            runner = root / 'run.php'
            runner.write_text('''<?php
session_save_path(getenv('SESSION_DIR')); session_id('synthetic'); session_start();
if (getenv('SEED') === 'yes') {
    $routes = ['processo'=>['visualizacao_ficha'=>'consultaprocessosedit','busca_listagem'=>'consultaprocessos'],
        'parte'=>['visualizacao_ficha'=>'consultapartesedit','busca_listagem'=>'consultapartes'],
        'instituicao'=>['visualizacao_ficha'=>'instituicoespublicasedit','busca_listagem'=>'instituicoespublicas']];
    $type=getenv('TYPE'); $origin=getenv('ORIGIN');
    $_SERVER['HTTP_X_CSRF_TOKEN']='csrf-sintetico'; $_SESSION = ['csrf_token'=>'csrf-sintetico', 'id_usuario'=>'synthetic-user', 'dashboard_consulta_tokens'=>[str_repeat('a',48)=>['tipo'=>$type,'origem'=>$origin,'rota'=>$routes[$type][$origin],'expira'=>time()+300]]];
}
$_SERVER['REQUEST_METHOD'] = getenv('METHOD'); $_POST = ['nonce'=>getenv('NONCE'), 'csrf_token'=>getenv('CSRF')];
register_shutdown_function(function () { file_put_contents(getenv('STATUS_LOG'), (string) http_response_code()); });
require __DIR__ . '/public/api/dashboard/registrar-consulta.php';
''', encoding='utf-8')
            base = {**os.environ, 'SESSION_DIR': str(root), 'EVENT_LOG': str(root / 'events'), 'STATUS_LOG': str(root / 'status'),
                    'METHOD': 'POST', 'AUTH': 'yes', 'TRUSTED': 'yes', 'PROFILE': 'consultapartesedit',
                    'NONCE': 'a' * 48, 'CSRF': 'csrf-sintetico', 'SEED': 'yes', 'TYPE': 'parte', 'ORIGIN': 'visualizacao_ficha'}
            def request(**overrides):
                result = subprocess.run([php, str(runner)], env={**base, **overrides}, capture_output=True, text=True, timeout=10)
                self.assertEqual(result.returncode, 0, result.stderr)
                return (root / 'status').read_text(), result.stdout
            for override, expected in [({'AUTH': 'no'}, '401'), ({'TRUSTED': 'no'}, '403'),
                                       ({'METHOD': 'GET'}, '403'), ({'CSRF': 'errado'}, '403'),
                                       ({'PROFILE': 'consultaprocessos'}, '403'), ({'NONCE': 'bad'}, '403')]:
                self.assertEqual(request(**override)[0], expected)
                self.assertFalse((root / 'events').exists())
            self.assertEqual(request(FAIL='yes')[0], '503')
            status, body = request(SEED='no')
            self.assertIn(status, ('', '200'))
            self.assertIn('"ok":true', body)
            self.assertEqual(request(SEED='no')[0], '403')
            for kind, profile in [('processo', 'consultaprocessosedit'), ('instituicao', 'instituicoespublicasedit')]:
                status, body = request(TYPE=kind, PROFILE=profile)
                self.assertIn(status, ('', '200'))
                self.assertIn('"ok":true', body)
                self.assertEqual(request(SEED='no', TYPE=kind, PROFILE=profile)[0], '403')
            self.assertEqual((root / 'events').read_text().splitlines(), ['synthetic-user:parte:visualizacao_ficha', 'synthetic-user:processo:visualizacao_ficha', 'synthetic-user:instituicao:visualizacao_ficha'])
            token_script = root / 'search-token.php'
            token_script.write_text('''<?php
session_save_path(getenv('SESSION_DIR')); session_id('search-token'); session_start();
$_SESSION['id_usuario'] = 'synthetic-user'; $_SESSION['csrf_token']='csrf-sintetico'; $_SERVER['HTTP_X_CSRF_TOKEN']='csrf-sintetico';
require __DIR__ . '/app/helpers/DashboardConsultaSearchTokenHelper.php';
if (getenv('ACTION') === 'issue') { echo DashboardConsultaSearchTokenHelper::issue(getenv('TYPE')); exit; }
$nonce = getenv('NONCE'); $type = getenv('TYPE');
if (getenv('ACTION') === 'wrong-type') { echo DashboardConsultaSearchTokenHelper::consume($type === 'processo' ? 'parte' : 'processo', $nonce) ? 'accepted' : 'rejected'; exit; }
echo DashboardConsultaSearchTokenHelper::consume($type, $nonce) ? 'accepted' : 'rejected';
''', encoding='utf-8')
            for kind in ['processo', 'parte', 'instituicao']:
                issue = subprocess.run([php, str(token_script)], env={**base, 'TYPE': kind, 'ACTION': 'issue'}, capture_output=True, text=True, timeout=10)
                self.assertEqual(issue.returncode, 0, issue.stderr)
                nonce = issue.stdout.strip()
                self.assertRegex(nonce, r'^[a-f0-9]{48}$')
                wrong_type = subprocess.run([php, str(token_script)], env={**base, 'TYPE': kind, 'ACTION': 'wrong-type', 'NONCE': nonce}, capture_output=True, text=True, timeout=10)
                self.assertEqual(wrong_type.stdout, 'rejected', 'token não pode ser reutilizado entre categorias')
                consume = subprocess.run([php, str(token_script)], env={**base, 'TYPE': kind, 'ACTION': 'consume', 'NONCE': nonce}, capture_output=True, text=True, timeout=10)
                self.assertEqual(consume.stdout, 'accepted')
                replay = subprocess.run([php, str(token_script)], env={**base, 'TYPE': kind, 'ACTION': 'consume', 'NONCE': nonce}, capture_output=True, text=True, timeout=10)
                self.assertEqual(replay.stdout, 'rejected', 'token de busca deve ser de uso único')


if __name__ == '__main__':
    unittest.main()
