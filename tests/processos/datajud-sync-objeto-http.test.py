#!/usr/bin/env python3
"""HTTP local: política de perfil, existência local e confiança na fonte DataJud."""
import json
import os
from pathlib import Path
import shutil
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.request

ROOT = Path(__file__).resolve().parents[2]
with tempfile.TemporaryDirectory(prefix='rei76-datajud-') as tmp:
    base = Path(tmp)
    for directory in ('public/api/processos', 'public/api/datajud', 'public/api/cartorio-cartas-expedidas', 'app/helpers', 'app/access', 'app/repositories', 'app/services'):
        (base / directory).mkdir(parents=True, exist_ok=True)
    shutil.copyfile(ROOT / 'public/api/processos/datajud-sync.php', base / 'public/api/processos/datajud-sync.php')
    shutil.copyfile(ROOT / 'app/helpers/ApiErrorReporter.php', base / 'app/helpers/ApiErrorReporter.php')
    shutil.copyfile(ROOT / 'public/api/cartorio-cartas-expedidas/sync-processo-datajud.php', base / 'public/api/cartorio-cartas-expedidas/sync-processo-datajud.php')
    shutil.copyfile(ROOT / 'public/api/processos/assunto-sync.php', base / 'public/api/processos/assunto-sync.php')
    (base / 'app/helpers/ApiAccessGuard.php').write_text('''<?php
class ApiAccessGuard { static function requireAccess($pages, $write) {
  if (!in_array($pages, [['consultaprocessos'], ['cartasexpedidasedit']], true) || !$write || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
      || ($_SERVER['HTTP_X_TEST_ORIGIN'] ?? '') !== 'ok'
      || ($_SERVER['HTTP_X_TEST_PROFILE'] ?? '') !== 'internal') { http_response_code(403); exit; }
  $_SERVER['HTTP_X_CSRF_TOKEN']='csrf-sintetico'; $_SESSION = ['csrf_token'=>'csrf-sintetico', 'id_usuario' => 'synthetic'];
} }''', encoding='utf-8')
    (base / 'app/helpers/CnjValidator.php').write_text('''<?php class CnjValidator {
  static function digits20OrThrow(string $number): string { if ($number !== '12345678901234567890') throw new InvalidArgumentException('CNJ inválido'); return $number; }
}''', encoding='utf-8')
    (base / 'app/helpers/Conection.php').write_text('''<?php class Conection {
  static function getInstance() { return new self; }
  function getConnection() { return new stdClass; }
}''', encoding='utf-8')
    (base / 'app/helpers/BootstrapHelper.php').write_text('<?php', encoding='utf-8')
    (base / 'app/helpers/ProcessoSetorAuthorization.php').write_text('''<?php class ProcessoSetorAuthorization {
  static function canAccessProcess($connection, string $userId, string $processId, bool $lock=false): bool { return ($_SERVER['HTTP_X_TEST_SECTOR'] ?? 'allowed') !== 'denied'; }
  static function canModifyProcess($connection, string $userId, string $processId, bool $lock=true): bool { return ($_SERVER['HTTP_X_TEST_SECTOR'] ?? 'allowed') !== 'denied'; }
}''', encoding='utf-8')
    (base / 'app/repositories/ProcessosRepository.php').write_text('''<?php class ProcessosRepository {
  function __construct($connection) {}
  function findByNumero(string $numero): ?array { return ($_SERVER['HTTP_X_TEST_PROCESS'] ?? 'exists') === 'missing' ? null : ['id'=>'P1','numero_processo'=>$numero,'sigiloso'=>($_SERVER['HTTP_X_TEST_PROCESS'] ?? '') === 'secret']; }
}''', encoding='utf-8')
    (base / 'public/api/datajud/config.php').write_text("<?php return ['api_key'=>'synthetic'];", encoding='utf-8')
    (base / 'app/DataJud').mkdir(exist_ok=True)
    shutil.copyfile(ROOT / 'app/DataJud/DataJudUpstreamException.php', base / 'app/DataJud/DataJudUpstreamException.php')
    shutil.copyfile(ROOT / 'app/DataJud/DataJudLocalSigiloException.php', base / 'app/DataJud/DataJudLocalSigiloException.php')
    shutil.copyfile(ROOT / 'app/DataJud/DataJudOrgaoMetadata.php', base / 'app/DataJud/DataJudOrgaoMetadata.php')
    (base / 'app/services/DataJudService.php').write_text('''<?php
require_once __DIR__ . '/../DataJud/DataJudUpstreamException.php';
require_once __DIR__ . '/../DataJud/DataJudLocalSigiloException.php';
class DataJudService {
  function __construct(array $config) {}
  function searchProcesso(string $numero, bool $forSync = false, bool $withOrgao = false): array {
    file_put_contents(__DIR__.'/source-called', $withOrgao ? 'ficha;' : 'other;', FILE_APPEND);
    return match ($_SERVER['HTTP_X_TEST_RESULT'] ?? 'ok') {
      'throttled' => throw new DataJudUpstreamException('throttled'),
      'incomplete' => throw new DataJudUpstreamException('incomplete'),
      'ambiguous' => ['resultado_unico_verificado'=>false, 'sigilo_ausencia_verificada'=>true, 'fonte_confirmada_para_sincronizacao'=>true, 'assuntos_estado'=>'vazio', 'assuntos'=>[], 'classe'=>['codigo'=>42,'descricao'=>'Classe']],
      'restricted' => ['resultado_unico_verificado'=>true, 'sigilo_ausencia_verificada'=>true, 'fonte_confirmada_para_sincronizacao'=>true, 'sigilo_restrito'=>true, 'assuntos_estado'=>'vazio', 'assuntos'=>[], 'classe'=>['codigo'=>42,'descricao'=>'Classe']],
      'missing-sigilo' => ['resultado_unico_verificado'=>true, 'sigilo_restrito'=>false, 'sigilo_ausencia_verificada'=>false, 'fonte_confirmada_para_sincronizacao'=>true, 'assuntos_estado'=>'vazio', 'assuntos'=>[], 'classe'=>['codigo'=>42,'descricao'=>'Classe']],
      'subjects' => ['resultado_unico_verificado'=>true, 'sigilo_restrito'=>false, 'sigilo_ausencia_verificada'=>true, 'fonte_confirmada_para_sincronizacao'=>true, 'assuntos_completos'=>true, 'assuntos_estado'=>'presente', 'assuntos'=>[['codigo'=>7,'descricao'=>'Fonte']], 'classe'=>['codigo'=>null,'descricao'=>null]],
      'partial-class' => ['resultado_unico_verificado'=>true, 'sigilo_restrito'=>false, 'sigilo_ausencia_verificada'=>true, 'fonte_confirmada_para_sincronizacao'=>true, 'assuntos_completos'=>true, 'assuntos_estado'=>'presente', 'assuntos'=>[['codigo'=>7,'descricao'=>'Fonte']], 'classe'=>['codigo'=>42,'descricao'=>null]],
      'malformed-class' => ['resultado_unico_verificado'=>true, 'sigilo_restrito'=>false, 'sigilo_ausencia_verificada'=>true, 'fonte_confirmada_para_sincronizacao'=>true, 'assuntos_completos'=>true, 'assuntos_estado'=>'presente', 'assuntos'=>[['codigo'=>7,'descricao'=>'Fonte']], 'classe'=>['unexpected'=>'x']],
      'orgao-only', 'orgao-missing-sigilo' => ['resultado_unico_verificado'=>true, 'sigilo_restrito'=>false,
        'sigilo_ausencia_verificada'=>($_SERVER['HTTP_X_TEST_RESULT'] ?? '') === 'orgao-only',
        'fonte_confirmada_para_sincronizacao'=>true,'assuntos_estado'=>'vazio','assuntos'=>[],
        'classe'=>['codigo'=>null,'descricao'=>null],
        'orgao_julgador'=>['nome'=>'Vara sintética','codigoMunicipioIBGE'=>9999999]],
      'no-class-empty' => ['resultado_unico_verificado'=>true, 'sigilo_restrito'=>false, 'sigilo_ausencia_verificada'=>true, 'fonte_confirmada_para_sincronizacao'=>true, 'assuntos_completos'=>false, 'assuntos_estado'=>'vazio', 'assuntos'=>[], 'classe'=>['codigo'=>null,'descricao'=>null]],
      'absent-subjects' => ['resultado_unico_verificado'=>true, 'sigilo_restrito'=>false, 'sigilo_ausencia_verificada'=>true, 'fonte_confirmada_para_sincronizacao'=>true, 'assuntos_completos'=>false, 'assuntos_estado'=>'ausente', 'assuntos'=>[], 'classe'=>['codigo'=>42,'descricao'=>'Classe']],
      default => ['resultado_unico_verificado'=>true, 'sigilo_restrito'=>false, 'sigilo_ausencia_verificada'=>true, 'fonte_confirmada_para_sincronizacao'=>true, 'assuntos_estado'=>'vazio', 'assuntos'=>[], 'classe'=>['codigo'=>42,'descricao'=>'Classe']],
    };
  }
}''', encoding='utf-8')
    (base / 'app/services/ProcessoDataJudSyncService.php').write_text('''<?php class ProcessoDataJudSyncService {
  function __construct($connection, bool $onlyChangedFields=false) {}
    function sync(string $numero, ?array $classe, ?array $assuntos, bool $verifiedEmptySubjects=false,
      ?callable $beforeWrite = null, array $orgao = []): array {
    $payload = [$numero,$classe,$assuntos,$verifiedEmptySubjects];
    if ($orgao !== []) $payload[] = $orgao;
    file_put_contents(__DIR__.'/write-called', json_encode($payload));
    return ['classe'=>$classe === null ? null : ['action'=>'updated'], 'assuntos'=>$assuntos === null ? null : ['action'=>'updated'],
      'orgao'=>$orgao === [] ? null : ['action'=>'updated']];
  }
}''', encoding='utf-8')

    with socket.socket() as sock:
        sock.bind(('127.0.0.1', 0))
        port = sock.getsockname()[1]
    env = {key: os.environ[key] for key in ('PATH', 'SYSTEMROOT', 'WINDIR', 'TEMP', 'TMP') if key in os.environ}
    server = subprocess.Popen(['php', '-S', f'127.0.0.1:{port}', '-t', str(base / 'public')], env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    read_marker = base / 'app/services/source-called'
    write_marker = base / 'app/services/write-called'

    def request(endpoint='processos/datajud-sync.php', result='ok', process='exists', profile='internal', origin='ok', number='12345678901234567890', sector='allowed', ficha_id=None):
        read_marker.unlink(missing_ok=True)
        write_marker.unlink(missing_ok=True)
        body = {'numero': number, 'codigo':'999', 'descricao':'client spoof', 'assuntos':[{'codigo':'999','descricao':'client spoof'}]}
        if ficha_id is not None:
            body.update(origem='ficha', processo_id=ficha_id)
        data = json.dumps(body).encode()
        url = f'http://127.0.0.1:{port}/api/{endpoint}'
        req = urllib.request.Request(url, data=data, headers={'Content-Type':'application/json','X-Test-Result':result,'X-Test-Process':process,'X-Test-Profile':profile,'X-Test-Origin':origin,'X-Test-Sector':sector})
        try:
            with urllib.request.urlopen(req, timeout=3) as response:
                return response.status, json.loads(response.read())
        except urllib.error.HTTPError as error:
            raw = error.read()
            try: body = json.loads(raw)
            except json.JSONDecodeError: body = {}
            return error.code, body

    try:
        for _ in range(60):
            try:
                with socket.create_connection(('127.0.0.1', port), timeout=0.2): break
            except OSError:
                if server.poll() is not None: raise RuntimeError('Servidor sintético encerrou.')
                time.sleep(0.05)
        else: raise RuntimeError('Servidor sintético indisponível.')

        assert request(number='invalid')[0] == 400 and not read_marker.exists() and not write_marker.exists()
        assert request(process='missing')[0] == 404 and not read_marker.exists() and not write_marker.exists()
        assert request(profile='external')[0] == 403 and not read_marker.exists() and not write_marker.exists()
        assert request(origin='bad')[0] == 403 and not read_marker.exists() and not write_marker.exists()
        code, body = request(sector='denied')
        assert code == 403 and body.get('code') == 'acesso_setorial_obrigatorio' and not read_marker.exists() and not write_marker.exists()
        assert request(result='ambiguous')[0] == 422 and read_marker.exists() and not write_marker.exists()
        assert request(result='restricted')[0] == 422 and read_marker.exists() and not write_marker.exists()
        assert request(result='missing-sigilo')[0] == 422 and read_marker.exists() and not write_marker.exists()
        assert request(result='partial-class')[0] == 422 and read_marker.exists() and not write_marker.exists()
        assert request(result='malformed-class')[0] == 422 and read_marker.exists() and not write_marker.exists()
        assert request(result='no-class-empty')[0] == 422 and read_marker.exists() and not write_marker.exists()
        assert request(result='absent-subjects')[0] == 422 and read_marker.exists() and not write_marker.exists()
        code, _ = request(result='subjects')
        assert code == 200 and write_marker.exists()
        assert json.loads(write_marker.read_text(encoding='utf-8')) == ['12345678901234567890', None, [{'codigo':7,'descricao':'Fonte'}], False]
        code, body = request()
        assert code == 200 and body['success'] is True and write_marker.exists()
        payload = json.loads(write_marker.read_text(encoding='utf-8'))
        assert payload == ['12345678901234567890', {'codigo':'42','descricao':'Classe'}, [], True]

        assert request(ficha_id='STALE', sector='denied')[0] == 403 and not read_marker.exists() and not write_marker.exists()
        assert request(ficha_id='STALE')[0] == 409 and not read_marker.exists() and not write_marker.exists()
        assert request(ficha_id='P1', process='secret')[0] == 422 and not read_marker.exists() and not write_marker.exists()
        assert request(ficha_id='P1')[0] == 200 and write_marker.exists()
        assert json.loads(write_marker.read_text(encoding='utf-8')) == ['12345678901234567890', {'codigo':'42','descricao':'Classe'}, None, False]

        code, body = request(result='orgao-only', ficha_id='P1')
        assert code == 200 and body.get('orgao') == {'action':'updated'}
        assert read_marker.read_text(encoding='utf-8') == 'ficha;', 'Deve consultar uma única vez.'
        assert json.loads(write_marker.read_text(encoding='utf-8'))[4] == {'nome':'Vara sintética','municipio_ibge':'9999999'}
        assert request(result='orgao-only')[0] == 422 and not write_marker.exists()
        assert read_marker.read_text(encoding='utf-8') == 'other;'
        assert request(result='orgao-missing-sigilo', ficha_id='P1')[0] == 422 and not write_marker.exists()

        cartorio = 'cartorio-cartas-expedidas/sync-processo-datajud.php'
        for endpoint in ('processos/datajud-sync.php', cartorio):
            status, body = request(endpoint=endpoint, process='secret')
            assert status == 422 and body['code'] == 'datajud_sigilo_local', (status, body)
            assert not read_marker.exists() and not write_marker.exists(), 'Número sigiloso local não deve ir ao DataJud.'

            for mode in ('throttled', 'incomplete'):
                status, body = request(endpoint=endpoint, result=mode)
                assert status == 503 and body['code'] == f'datajud_{mode}', (status, body)
                assert read_marker.exists() and not write_marker.exists(), 'Falha externa não pode iniciar gravação.'

        assert request(endpoint=cartorio, process='missing')[0] == 404 and not read_marker.exists() and not write_marker.exists()
        code, body = request(endpoint=cartorio, sector='denied')
        assert code == 403 and body.get('code') == 'acesso_setorial_obrigatorio' and not read_marker.exists() and not write_marker.exists()
        assert request(endpoint=cartorio, result='ambiguous')[0] == 422 and read_marker.exists() and not write_marker.exists()
        assert request(endpoint=cartorio, result='restricted')[0] == 422 and read_marker.exists() and not write_marker.exists()
        assert request(endpoint=cartorio, result='missing-sigilo')[0] == 422 and read_marker.exists() and not write_marker.exists()
        assert request(endpoint=cartorio, result='partial-class')[0] == 422 and read_marker.exists() and not write_marker.exists()
        assert request(endpoint=cartorio, result='malformed-class')[0] == 422 and read_marker.exists() and not write_marker.exists()
        assert request(endpoint=cartorio, result='no-class-empty')[0] == 422 and read_marker.exists() and not write_marker.exists()
        assert request(endpoint=cartorio, result='absent-subjects')[0] == 422 and read_marker.exists() and not write_marker.exists()
        code, _ = request(endpoint=cartorio, result='subjects')
        assert code == 200 and write_marker.exists()
        assert json.loads(write_marker.read_text(encoding='utf-8')) == ['12345678901234567890', None, [{'codigo':7,'descricao':'Fonte'}], False]
        code, body = request(endpoint=cartorio)
        assert code == 200 and body['success'] is True and write_marker.exists()
        assert json.loads(write_marker.read_text(encoding='utf-8')) == ['12345678901234567890', {'codigo':'42','descricao':'Classe'}, [], True]

        assunto = 'processos/assunto-sync.php'
        assert request(endpoint=assunto, process='missing')[0] == 404 and not read_marker.exists() and not write_marker.exists()
        assert request(endpoint=assunto, result='ambiguous')[0] == 422 and read_marker.exists() and not write_marker.exists()
        assert request(endpoint=assunto, result='restricted')[0] == 422 and read_marker.exists() and not write_marker.exists()
        assert request(endpoint=assunto, result='missing-sigilo')[0] == 422 and read_marker.exists() and not write_marker.exists()
        code, _ = request(endpoint=assunto, result='subjects')
        assert code == 200 and write_marker.exists()
        assert json.loads(write_marker.read_text(encoding='utf-8')) == ['12345678901234567890', None, [{'codigo':7,'descricao':'Fonte'}], False]
    finally:
        server.terminate()
        server.wait(timeout=5)

print('PASS HTTP DataJud: APIs principal e Cartório exigem perfil trusted POST, processo local e resposta verificável')
