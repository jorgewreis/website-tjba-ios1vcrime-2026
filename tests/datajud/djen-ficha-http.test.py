#!/usr/bin/env python3
"""Exercita a fronteira HTTP com dependências e processos sintéticos."""
import json
import os
from pathlib import Path
import shutil
import socket
import subprocess
import tempfile
import urllib.error
import urllib.request

ROOT = Path(__file__).resolve().parents[2]
with tempfile.TemporaryDirectory(prefix='djen-ficha-http-') as tmp:
    base = Path(tmp)
    def put(path, content):
        target = base / path
        target.parent.mkdir(parents=True, exist_ok=True)
        target.write_text(content, encoding='utf-8')
    target = base / 'public/api/processos/djen-ficha.php'
    target.parent.mkdir(parents=True)
    shutil.copyfile(ROOT / 'public/api/processos/djen-ficha.php', target)
    target = base / 'app/helpers/ProcessoDataJudSessao.php'
    target.parent.mkdir(parents=True)
    shutil.copyfile(ROOT / 'app/helpers/ProcessoDataJudSessao.php', target)
    put('app/helpers/ApiAccessGuard.php', '''<?php
class ApiErrorReporter { static function register($x) {} static function logUnexpected($a,$b) {} }
class ApiAccessGuard { static function requireAccess($pages,$write) {
 if ($pages !== ['consultaprocessosedit'] || !$write || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
 || ($_SERVER['HTTP_X_FIXTURE_AUTH'] ?? '') !== 'ok') { http_response_code(403); exit; }
 session_start(); $_SESSION['id_usuario']='U1'; $_SESSION['csrf_token']='csrf-sintetico'; $_SERVER['HTTP_X_CSRF_TOKEN']='csrf-sintetico';
} }
class Conection { static function getInstance() { return new self; } function getConnection() { return null; } }
''')
    put('app/helpers/ProcessoSetorAuthorization.php', '''<?php
class ProcessoSetorAuthorization { static int $checks=0; static function canAccessProcess($db,$user,$id,$lock=true) {
 self::$checks++; $case=$_SERVER['HTTP_X_FIXTURE_CASE'] ?? '';
 return $user==='U1' && $id==='SYNTHETIC' && $lock===false && $case!=='denied'
   && !($case==='revoked' && self::$checks===2);
} }
''')
    put('app/repositories/ProcessosRepository.php', '''<?php
class ProcessosRepository {
 private int $reads = 0;
 function __construct($db) {}
 function findById($id) {
  $this->reads++; $case = $_SERVER['HTTP_X_FIXTURE_CASE'] ?? '';
  if ($case === 'missing' || ($case === 'deleted' && $this->reads === 2)) return null;
  return ['numero_processo'=>$case === 'changed' && $this->reads === 2 ? 'other' : 'synthetic',
   'sigiloso'=>$case === 'unknown' ? null : ($case === 'secret' || ($case === 'became-secret' && $this->reads === 2))];
 }
}
''')
    put('app/services/DjenService.php', '''<?php
class DjenUpstreamException extends RuntimeException { public string $reason; public ?int $retryAfter; }
class DjenService { function consultar($numero) {
 if (in_array($_SERVER['HTTP_X_FIXTURE_CASE'] ?? '', ['secret','unknown','denied'], true)) throw new RuntimeException('consulta indevida');
 return ['estado'=>'encontrado','publicacao'=>['classe'=>'Classe fictícia','orgao'=>'Vara fictícia','tribunal'=>'TJBA','data'=>'2026-01-01']];
} }
''')
    with socket.socket() as sock:
        sock.bind(('127.0.0.1', 0))
        port = sock.getsockname()[1]
    env = {key: os.environ[key] for key in ('PATH','SYSTEMROOT','WINDIR','TEMP','TMP') if key in os.environ}
    server = subprocess.Popen(['php','-S',f'127.0.0.1:{port}','-t',str(base / 'public')], env=env,
                              stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    def request(case='', auth='ok'):
        req = urllib.request.Request(f'http://127.0.0.1:{port}/api/processos/djen-ficha.php',
            data=json.dumps({'processo_id':'SYNTHETIC'}).encode(),
            headers={'Content-Type':'application/json','X-Fixture-Auth':auth,'X-Fixture-Case':case})
        for _ in range(100):
            try:
                with urllib.request.urlopen(req,timeout=2) as res:
                    assert res.headers.get('Cache-Control') == 'no-store'
                    return res.status, json.loads(res.read())
            except urllib.error.HTTPError as e:
                return e.code, json.loads(e.read() or b'{}')
            except urllib.error.URLError:
                import time
                time.sleep(0.05)
        raise RuntimeError('servidor de teste indisponível')
    try:
        assert request(auth='denied')[0] == 403
        assert request('missing')[0] == 404
        assert request('denied') == (403, {'estado':'indisponivel'})
        assert request('secret')[1]['estado'] == 'restrito'
        assert request('unknown')[1]['estado'] == 'restrito'
        for case in ('deleted','changed','became-secret','revoked'):
            assert request(case)[1]['estado'] == 'indisponivel', case
        status, result = request()
        assert status == 200 and result['publicacao']['classe'] == 'Classe fictícia'
        print('DJEN HTTP boundary: PASS')
    finally:
        server.terminate()
        server.wait(timeout=10)
