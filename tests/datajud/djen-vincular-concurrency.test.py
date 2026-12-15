#!/usr/bin/env python3
"""Dois processos PHP compartilham sessão e disputam vínculo com fontes sintéticas."""
from concurrent.futures import ThreadPoolExecutor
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
with tempfile.TemporaryDirectory(prefix='djen-race-') as tmp:
    base = Path(tmp)
    def put(path, content):
        p = base / path
        p.parent.mkdir(parents=True, exist_ok=True)
        p.write_text(content, encoding='utf-8')
    for name in ('public/api/processos/djen-vincular.php', 'app/helpers/ProcessoDataJudSessao.php'):
        dest = base / name
        dest.parent.mkdir(parents=True, exist_ok=True)
        shutil.copyfile(ROOT / name, dest)
    put('app/helpers/ApiAccessGuard.php', '''<?php
class ApiErrorReporter { static function register($x) {} static function logUnexpected($a,$b) {} }
class ApiAccessGuard { static function requireAccess($a,$b) { session_start(); $_SESSION['id_usuario']='U1'; $_SESSION['csrf_token']='csrf-sintetico'; $_SERVER['HTTP_X_CSRF_TOKEN']='csrf-sintetico'; } }
class DB { private bool $tx=false; function beginTransaction() { $this->tx=true; } function commit() { $this->tx=false; }
function rollBack() { $this->tx=false; } function inTransaction() { return $this->tx; } }
class Conection { static function getInstance() { return new self; } function getConnection() { return new DB; } }
''')
    put('app/helpers/ProcessoSetorAuthorization.php', '<?php class ProcessoSetorAuthorization { static function canModifyProcess($a,$b,$c,$d) { return true; } }')
    put('app/repositories/ProcessosRepository.php', "<?php class ProcessosRepository { function __construct($db) {} function findById($id,$lock=false) { return ['numero_processo'=>'00000016920208050001','sigiloso'=>0]; } }")
    put('app/services/DataJudService.php', '''<?php
class DataJudUpstreamException extends RuntimeException { public $reason='local_throttled'; }
class DataJudAmbiguousResponseException extends RuntimeException {}
class DataJudService { function __construct($c) {} function consultarRegistrosPublicos($n) {
 $dir=getenv('RACE_DIR'); file_put_contents($dir.'/entered','1');
 for ($i=0;$i<200 && !file_exists($dir.'/release');$i++) usleep(25000);
 if (!file_exists($dir.'/release')) throw new RuntimeException('timeout');
 return ['estado'=>'disponivel','registros'=>[[],[]]];
} }
''')
    put('app/services/DjenService.php', "<?php class DjenUpstreamException extends RuntimeException {} class DjenService { function consultar($n) { return ['estado'=>'encontrado','publicacao'=>['data'=>'2026-01-01','codigo_classe'=>null,'orgao'=>null]]; } }")
    put('app/services/ProcessoDjenVinculoService.php', "<?php class ProcessoDjenVinculoService { function __construct($db) {} function vincular(...$args) { file_put_contents(getenv('RACE_DIR').'/WRITTEN','1'); return ['estado'=>'vinculado']; } }")
    put('public/api/datajud/config.php', "<?php return ['api_key'=>'fixture'];")
    sessions = base / 'sessions'; sessions.mkdir()
    env = {k: os.environ[k] for k in ('PATH','SYSTEMROOT','WINDIR','TEMP','TMP') if k in os.environ}
    env['RACE_DIR'] = str(base)
    ports = []
    for _ in range(2):
        with socket.socket() as s:
            s.bind(('127.0.0.1',0)); ports.append(s.getsockname()[1])
    servers = [subprocess.Popen(['php','-d','session.save_path='+str(sessions),'-S',f'127.0.0.1:{p}',
        '-t',str(base/'public')], env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL) for p in ports]
    def request(port):
        payload = {'processo_id':'P1','campos':['classe'],'publicacao':{'data':'2026-01-01','codigo_classe':None,'orgao':None}}
        req = urllib.request.Request(f'http://127.0.0.1:{port}/api/processos/djen-vincular.php',
            data=json.dumps(payload).encode(), headers={'Content-Type':'application/json','Cookie':'PHPSESSID=syntheticrace123'})
        try: response=urllib.request.urlopen(req,timeout=8)
        except urllib.error.HTTPError as e: response=e
        with response: return response.status, json.loads(response.read())
    try:
        for p in ports:
            for _ in range(100):
                try:
                    with socket.create_connection(('127.0.0.1',p),timeout=.1): break
                except OSError: time.sleep(.03)
            else: raise RuntimeError('Servidor indisponível')
        with ThreadPoolExecutor(max_workers=2) as pool:
            first=pool.submit(request,ports[0])
            for _ in range(100):
                if (base/'entered').exists(): break
                time.sleep(.03)
            else: raise AssertionError('Primeira consulta não iniciou')
            status, body = pool.submit(request,ports[1]).result(timeout=4)
            assert status==409 and body['code']=='processo_restrito', (status,body)
            (base/'release').write_text('1')
            status, body=first.result(timeout=4)
            assert status==409 and body['code']=='processo_restrito', (status,body)
        assert not (base/'WRITTEN').exists()
        print('PASS: consultas HTTP concorrentes na mesma sessão não gravam durante ambiguidade.')
    finally:
        (base/'release').write_text('1')
        for s in servers: s.terminate()
        for s in servers: s.wait(timeout=5)
