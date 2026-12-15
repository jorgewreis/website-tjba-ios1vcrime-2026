#!/usr/bin/env python3
"""Route and guard in synthetic isolation; the upstream implementation is inert."""
import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile

source = Path(__file__).resolve().parents[2]
files = [
    'public/api/datajud/search-processo.php',
    'app/helpers/ApiErrorReporter.php',
    'app/helpers/ApiAccessGuard.php',
    'app/helpers/BootstrapHelper.php',
    'app/helpers/UserAccessHelper.php',
    'app/helpers/CnjValidator.php',
    'app/access/AccessEvaluator.php',
    'app/access/ProfileNormalizer.php',
    'app/access/PageAccessRegistry.php',
    'app/access/AccessAreas.php',
    'app/access/AccessPolicyVersion.php',
]
with tempfile.TemporaryDirectory(prefix='rei92-guard-') as temp:
    root = Path(temp)

    def write(name, content):
        path = root / name
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text(content, encoding='utf-8')

    for file in files:
        write(file, (source / file).read_text(encoding='utf-8'))
    write('app/helpers/AutoloadHelper.php', '<?php')
    write('app/helpers/Conection.php', '<?php function appIsHttpsRequest(): bool {return false;}')
    write('config/security.php', '<?php class Security { static function isAuthenticated():bool {return getenv("AUTH")==="yes";} }')
    write('app/helpers/UsuarioPerfisAutorizacao.php', '<?php class UsuarioPerfisAutorizacao { static function perfisDoUsuario(string $id):array {return explode(",",getenv("PROFILE"));} }')
    write('public/api/datajud/config.php', '<?php fwrite(STDERR,"|CONFIG_LOADED"); return ["api_key"=>"synthetic"];')
    write('app/services/DataJudService.php', '''<?php
class DataJudService {
  function __construct(array $config) {}
  function searchProcesso(string $number): array {
    fwrite(STDERR,'|UPSTREAM_CALLED');
    $case = getenv('CASE') ?: 'public';
    $body = ['sintetico'=>true, 'classe'=>'MARCADOR-CLASSE', 'assuntos'=>['MARCADOR-ASSUNTO'],
      'polo_passivo'=>['MARCADOR-POLO'], 'movimentos'=>['MARCADOR-MOVIMENTO'],
      'sigilo_restrito'=>false, 'sigilo_ausencia_verificada'=>true,
      'resultado_unico_verificado'=>true,
      'indisponivel_na_base_publica'=>false];
    if ($case === 'restricted') { $body['sigilo_restrito'] = true; $body['nivel_sigilo'] = 3; }
    if ($case === 'unknown') $body['sigilo_ausencia_verificada'] = false;
    if ($case === 'invalid_flags') $body['sigilo_restrito'] = 'false';
    if ($case === 'ambiguous_level') { $body['sigilo_restrito'] = true; $body['sigilo_ausencia_verificada'] = false; $body['nivel_sigilo'] = 'não está sem sigilo'; }
    if ($case === 'fractional_level') { $body['sigilo_restrito'] = true; $body['sigilo_ausencia_verificada'] = false; $body['nivel_sigilo'] = 0.5; }
    if ($case === 'incomplete') $body['resultado_unico_verificado'] = false;
    if ($case === 'missing_completeness') unset($body['resultado_unico_verificado']);
    if ($case === 'empty') { $body['indisponivel_na_base_publica'] = true; $body['sigilo_ausencia_verificada'] = false; }
    return $body;
  }
}''')
    write('driver.php', '''<?php
$_SERVER['REQUEST_METHOD']=getenv('METHOD');
$_SERVER['HTTP_HOST']='example.invalid';
$_SERVER['HTTP_ORIGIN']=getenv('ORIGIN');
$_SERVER['HTTP_X_CSRF_TOKEN']='csrf-sintetico'; $_SESSION=['csrf_token'=>'csrf-sintetico', 'id_usuario'=>'synthetic'];
$_POST=['numero'=>'0000001-69.2020.8.05.0001'];
register_shutdown_function(fn()=>fwrite(STDERR,'|STATUS:'.http_response_code()));
require __DIR__.'/public/api/datajud/search-processo.php';
''')

    def invoke(profile, *, auth='yes', method='POST', origin='http://example.invalid', case='public'):
        run = subprocess.run(['php', str(root/'driver.php')],
                             env=os.environ | dict(PROFILE=profile, AUTH=auth, METHOD=method, ORIGIN=origin, CASE=case),
                             text=True, capture_output=True, timeout=10, check=True)
        return int(run.stderr.rsplit('|STATUS:', 1)[-1] or 200), json.loads(run.stdout), run.stderr

    for profile in ['ADMIN', 'SERVIDOR', 'ESTAGIARIO', 'SERVIDOR-CARTORIO', 'ESTAGIARIO-GABINETE',
                    'SERVIDOR-AUDIENCIAS', 'CONSULTOR,SERVIDOR-CARTORIO']:
        code, body, evidence = invoke(profile)
        assert code == 200 and body['data']['sintetico'] and '|UPSTREAM_CALLED' in evidence, (code, profile, body)

    for case in ['unknown', 'invalid_flags', 'ambiguous_level', 'fractional_level', 'incomplete', 'missing_completeness', 'restricted', 'empty']:
        code, body, evidence = invoke('SERVIDOR', case=case)
        assert '|UPSTREAM_CALLED' in evidence
        assert not any(marker in json.dumps(body) for marker in ['MARCADOR-CLASSE', 'MARCADOR-ASSUNTO', 'MARCADOR-POLO', 'MARCADOR-MOVIMENTO'])
        if case in ['unknown', 'invalid_flags', 'ambiguous_level', 'fractional_level']:
            assert code == 503 and body['code'] == 'datajud_sigilo_indeterminado' and 'data' not in body
        elif case in ['incomplete', 'missing_completeness']:
            assert code == 503 and body['code'] == 'datajud_incomplete' and 'data' not in body
        elif case == 'restricted':
            assert code == 200 and body['sigilo_restrito'] is True and not body['data'] and body['indisponivel_na_base_publica'] is False
        else:
            assert code == 200 and body['sigilo_restrito'] is False and body['indisponivel_na_base_publica'] is True
            assert body['data']['numero'] == '00000016920208050001' and body['data']['classe']['codigo'] is None

    for profile, opts, expected in [
        ('SERVIDOR', {'auth':'no'}, 401), ('ESTUDANTE', {}, 403), ('CONSULTOR', {}, 403),
        ('', {}, 403), ('SERVIDOR', {'method':'GET'}, 403),
        ('SERVIDOR', {'origin':'http://outside.invalid'}, 403),
    ]:
        code, body, evidence = invoke(profile, **opts)
        assert code == expected and 'error' in body and 'data' not in body
        assert '|CONFIG_LOADED' not in evidence and '|UPSTREAM_CALLED' not in evidence
print('PASS REI-92: perfis internos e limite de sessão/origem; sem serviço externo.')
