#!/usr/bin/env python3
"""Exercita o handler HTTP real com dependências e processos sintéticos isolados."""
import json
import http.cookiejar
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
with tempfile.TemporaryDirectory(prefix='datajud-registros-http-') as tmp:
    base = Path(tmp)

    def put(path, content):
        target = base / path
        target.parent.mkdir(parents=True, exist_ok=True)
        target.write_text(content, encoding='utf-8')

    for path in ('public/api/processos/datajud-registros.php', 'public/api/processos/datajud-ficha.php',
                 'public/api/processos/djen-vincular.php', 'app/helpers/ProcessoDataJudSessao.php',
                 'app/helpers/ProcessoFicha.php', 'app/helpers/OrigemCnjCatalogo.php',
                 'app/helpers/CnjValidator.php', 'app/helpers/ProcessoNivelSigilo.php',
                 'app/DataJud/DataJudTribunalResolver.php', 'app/DataJud/catalogo-origem-cnj.php',
                 'app/DataJud/DataJudUpstreamException.php'):
        target = base / path
        target.parent.mkdir(parents=True, exist_ok=True)
        shutil.copyfile(ROOT / path, target)
    put('app/helpers/ApiAccessGuard.php', '''<?php
class ApiErrorReporter { static function register($x) {} static function logUnexpected($a,$b) {} }
class ApiAccessGuard { static function requireAccess($pages,$write) {
 if ($pages !== ['consultaprocessosedit'] || !$write || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
 || ($_SERVER['HTTP_ORIGIN'] ?? '') !== 'https://trusted.example' || ($_SERVER['HTTP_X_FIXTURE_AUTH'] ?? '') !== 'ok') {
 http_response_code(403); exit; } session_start(); $_SESSION['id_usuario']='U1'; $_SESSION['csrf_token']='csrf-sintetico'; $_SERVER['HTTP_X_CSRF_TOKEN']='csrf-sintetico';
} }
class FixtureDb { function beginTransaction() {} function commit() {} function rollBack() {} function inTransaction() { return false; } }
class Conection { static function getInstance() { return new self; } function getConnection() { return new FixtureDb; } }
''')
    put('app/helpers/ProcessoSetorAuthorization.php', '''<?php
class ProcessoSetorAuthorization { static int $checks=0; static function canAccessProcess($db,$user,$id,$lock=true) {
 self::$checks++; $s=$_SERVER['HTTP_X_FIXTURE_CASE'] ?? '';
 return $user==='U1' && $id==='SYNTHETIC' && $lock===false && $s!=='denied' && !($s==='revoked' && self::$checks===2);
} static function canModifyProcess($db,$user,$id,$lock=true) { return true; } }
''')
    put('app/repositories/ProcessosRepository.php', '''<?php
class ProcessosRepository { private int $reads=0; function __construct($db) {} function findById($id,$lock=false) {
 $this->reads++; $s=$_SERVER['HTTP_X_FIXTURE_CASE'] ?? '';
 if ($s==='missing' || ($s==='deleted' && $this->reads===2)) return null;
 return ['numero_processo'=>($s==='changed' && $this->reads===2) ? 'changed' : 'synthetic',
 'sigiloso'=>$s==='unknown' ? null : (int)($s==='secret' || ($s==='became-secret' && $this->reads===2))];
} }
''')
    put('app/services/DataJudService.php', '''<?php
require_once __DIR__ . '/../DataJud/DataJudUpstreamException.php';
class DataJudAmbiguousResponseException extends RuntimeException {}
class DataJudService { function __construct($config) {} function consultarFichaPublica($numero) {
 throw new DataJudAmbiguousResponseException('PRIVATE_SENTINEL');
} function consultarRegistrosPublicos($numero) {
 $s=$_SERVER['HTTP_X_FIXTURE_CASE'] ?? '';
 if (in_array($s,['restricted','indeterminate','incomplete'],true)) throw new DataJudUpstreamException('incomplete');
 if ($s==='ambiguous') throw new DataJudAmbiguousResponseException('PRIVATE_SENTINEL');
 if ($s==='empty') return ['estado'=>'indisponivel','registros'=>[]];
 $r=['identificador'=>str_repeat('a',64), 'tribunal'=>'TJBA', 'grau'=>'G1', 'orgao'=>'Vara fictícia',
 'classe'=>'Classe fictícia', 'ultima_atualizacao'=>null, 'movimentos_disponiveis'=>true,
 'movimentos'=>[['codigo'=>1,'nome'=>'Ato fictício','data'=>null,'orgao'=>null,'partes'=>'PRIVATE_SENTINEL']],
 'partes'=>'PRIVATE_SENTINEL'];
 if ($s==='malformed') $r['movimentos']='PRIVATE_SENTINEL';
 return ['estado'=>'disponivel','registros'=>[$r, $r], 'partes'=>'PRIVATE_SENTINEL'];
} }
''')
    put('public/api/datajud/config.php', "<?php return ['api_key'=>'fixture'];")
    put('app/services/DjenService.php', '<?php class DjenService {}')
    put('app/services/ProcessoDjenVinculoService.php', '<?php class ProcessoDjenVinculoService {}')
    with socket.socket() as sock:
        sock.bind(('127.0.0.1', 0))
        port = sock.getsockname()[1]
    env = {k: os.environ[k] for k in ('PATH', 'SYSTEMROOT', 'WINDIR', 'TEMP', 'TMP') if k in os.environ}
    server = subprocess.Popen(['php', '-S', f'127.0.0.1:{port}', '-t', str(base / 'public')],
                              env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)

    opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))

    def request(case='', auth='ok', origin='https://trusted.example', method='POST', payload=None,
                endpoint='datajud-registros.php'):
        data = json.dumps({'processo_id': 'SYNTHETIC'} if payload is None else payload).encode()
        req = urllib.request.Request(f'http://127.0.0.1:{port}/api/processos/{endpoint}',
            data=data if method == 'POST' else None, method=method,
            headers={'Content-Type':'application/json', 'Origin':origin, 'X-Fixture-Auth':auth, 'X-Fixture-Case':case})
        try:
            response = opener.open(req, timeout=4)
        except urllib.error.HTTPError as exc:
            response = exc
        with response:
            raw = response.read()
            assert b'PRIVATE_SENTINEL' not in raw
            if endpoint == 'datajud-registros.php': assert response.headers.get('Cache-Control') == 'no-store'
            return response.status, json.loads(raw or b'{}')

    try:
        for _ in range(60):
            try:
                with socket.create_connection(('127.0.0.1', port), timeout=0.2): break
            except OSError: time.sleep(0.05)
        else: raise RuntimeError('Servidor de fixture não iniciou')
        status, body = request()
        assert status == 200 and body['estado'] == 'disponivel' and len(body['registros']) == 2
        assert set(body['registros'][0]) == {'identificador','tribunal','grau','orgao','classe','ultima_atualizacao','movimentos_disponiveis','movimentos'}
        assert set(body['registros'][0]['movimentos'][0]) == {'codigo','nome','data','orgao'}
        assert request(auth='no')[0] == 403
        assert request(origin='https://evil.example')[0] == 403
        assert request(method='GET')[0] == 403
        assert request(payload={'processo_id':'../x'})[0] == 400
        assert request('missing')[0] == 404
        assert request('denied')[0] == 403
        for case in ('secret','unknown','changed','deleted','became-secret','revoked','empty'):
            assert request(case) == (200, {'estado':'indisponivel','registros':[]}), case
        for case in ('restricted','indeterminate','incomplete'):
            status, body = request(case)
            assert status == 503 and body['estado'] == 'indisponivel' and body['registros'] == [] and body['code'] == 'datajud_incomplete', case
        assert request('ambiguous')[0] == 409
        assert request('malformed')[0] == 502
        # Uma sessão nova que chama diretamente múltiplos também bloqueia o vínculo.
        opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        assert request()[1]['estado'] == 'disponivel'
        status, body = request(endpoint='djen-vincular.php', payload={'processo_id':'SYNTHETIC',
            'campos':['classe'], 'publicacao':{'data':'2026-01-01', 'codigo_classe':None, 'orgao':None}})
        assert status == 409 and body['code'] == 'processo_restrito'
        # Ambiguidade ou conjunto incompleto em chamada direta impede vínculo.
        for scenario in ('ambiguous', 'incomplete'):
            opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
            assert request(scenario)[1]['estado'] == 'indisponivel'
            status, body = request(endpoint='djen-vincular.php', payload={'processo_id':'SYNTHETIC',
                'campos':['classe'], 'publicacao':{'data':'2026-01-01', 'codigo_classe':None, 'orgao':None}})
            assert status == 409 and body['code'] == 'processo_restrito', scenario
        # A ficha ambígua bloqueia DJEN, e consultar múltiplos não remove esse bloqueio.
        opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        assert request(endpoint='datajud-ficha.php')[0] == 409
        assert request()[1]['estado'] == 'disponivel'
        status, body = request(endpoint='djen-vincular.php', payload={'processo_id':'SYNTHETIC',
            'campos':['classe'], 'publicacao':{'data':'2026-01-01', 'codigo_classe':None, 'orgao':None}})
        assert status == 409 and body['code'] == 'processo_restrito'
        print('PASS: handler HTTP isolado, contrato filtrado, sigilo e revalidação de autorização.')
    finally:
        server.terminate()
        server.wait(timeout=5)
