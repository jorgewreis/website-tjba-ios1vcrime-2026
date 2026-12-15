#!/usr/bin/env python3
"""Contrato HTTP isolado; somente dependências sintéticas, sem rede externa nem dados reais."""
import json, os, shutil, socket, subprocess, tempfile, time, urllib.error, urllib.request
from pathlib import Path

root = Path(__file__).resolve().parents[2]
with tempfile.TemporaryDirectory(prefix='datajud-vazios-http-') as directory:
    base = Path(directory)
    def put(path, content):
        target = base / path
        target.parent.mkdir(parents=True, exist_ok=True)
        target.write_text(content, encoding='utf-8')
    target = base / 'public/api/processos/datajud-sync.php'
    target.parent.mkdir(parents=True)
    shutil.copyfile(root / 'public/api/processos/datajud-sync.php', target)
    put('app/helpers/ApiErrorReporter.php', '<?php class ApiErrorReporter { static function register($x) {} static function genericMessage($e,$x) {return "erro";} }')
    put('app/helpers/ApiAccessGuard.php', '''<?php
class ApiAccessGuard { static function requireAccess($pages,$write) {
 if (!$write || ($_SERVER['HTTP_X_AUTH']??'') !== 'ok' || ($_SERVER['REQUEST_METHOD']??'') !== 'POST'
    || ($pages === ['consultaprocessosedit'] && ($_SERVER['HTTP_X_EDIT']??'') !== 'ok')) { http_response_code(403); exit; }
} }
''')
    put('app/helpers/Conection.php', '<?php class Conection { static function getInstance(){return new self;} function getConnection(){return new PDO("sqlite::memory:");} }')
    put('app/helpers/BootstrapHelper.php', '<?php')
    put('app/helpers/CnjValidator.php', '<?php class CnjValidator { static function digits20OrThrow($x){return preg_replace("/\\D/", "", $x);} }')
    put('app/helpers/ProcessoSetorAuthorization.php', '<?php class ProcessoSetorAuthorization {static function canAccessProcess(...$x){return true;} static function canModifyProcess(...$x){return true;}}')
    put('app/helpers/ProcessoFicha.php', '''<?php class ProcessoFicha {static function dataJudPublico($data){return ['estado'=>'disponivel','classe'=>'Classe da fonte','vara'=>'Vara da fonte','assuntos'=>['Assunto da fonte']];}}''')
    put('app/repositories/ProcessosRepository.php', '''<?php class ProcessosRepository {function __construct($db){} function findByNumero($n){return ['id'=>'P1','sigiloso'=>0];}}''')
    put('app/DataJud/DataJudOrgaoMetadata.php', '<?php class DataJudOrgaoMetadata {static function fromMapped($a){return ["nome"=>"Vara da fonte"];}}')
    put('app/services/DataJudService.php', '''<?php
class DataJudService {function __construct($config){} function searchProcesso($n,$a,$b){return [
 'resultado_unico_verificado'=>true,'sigilo_ausencia_verificada'=>true,'fonte_confirmada_para_sincronizacao'=>true,
 'sigilo_restrito'=>(($_SERVER['HTTP_X_CASE']??'')==='restricted'),'assuntos_estado'=>'presente','assuntos_completos'=>true,
 'classe'=>['codigo'=>'300','descricao'=>'Classe da fonte'],'assuntos'=>[['codigo'=>'11','descricao'=>'Assunto da fonte']],'orgao_julgador'=>[]];}}
''')
    put('app/services/ProcessoDataJudSyncService.php', '''<?php
class ProcessoDataJudSyncService {function __construct($db,...$args){} function sync($n,$c,$a,$empty,$callback,$o,$only,$fields){
 if (!$only || $fields !== ['classe']) throw new RuntimeException('contrato');
 return ['classe'=>['action'=>'updated'],'assuntos'=>null,'efetivos'=>['classe'=>'Classe canônica','vara'=>null,'assuntos'=>[]]];
}}
''')
    put('public/api/datajud/config.php', '<?php return ["api_key"=>"fixture"];')
    put('public/prepend.php', '<?php $_SERVER["HTTP_X_CSRF_TOKEN"]="csrf-sintetico"; $_SESSION=["csrf_token"=>"csrf-sintetico", "id_usuario"=>"U1"];')
    with socket.socket() as sock:
        sock.bind(('127.0.0.1',0)); port=sock.getsockname()[1]
    env={key:os.environ[key] for key in ('PATH','SYSTEMROOT','WINDIR','TEMP','TMP') if key in os.environ}
    server=subprocess.Popen(['php','-d','auto_prepend_file='+str(base/'public/prepend.php'),'-S',f'127.0.0.1:{port}','-t',str(base/'public')],env=env,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
    def request(body, auth='ok', edit='ok', case=''):
        req=urllib.request.Request(f'http://127.0.0.1:{port}/api/processos/datajud-sync.php',data=json.dumps(body).encode(),headers={'Content-Type':'application/json','X-Auth':auth,'X-Edit':edit,'X-Case':case})
        for _ in range(100):
            try:
                with urllib.request.urlopen(req,timeout=2) as r: return r.status,json.loads(r.read() or b'{}')
            except urllib.error.HTTPError as e: return e.code,json.loads(e.read() or b'{}')
            except urllib.error.URLError: time.sleep(.05)
        raise RuntimeError('servidor indisponível')
    payload={'origem':'ficha','somente_vazios':True,'processo_id':'P1','numero':'80077264520268050103','campos':['classe'],'snapshot':{'classe':'Classe da fonte'}}
    try:
        assert request(payload,auth='no')[0] == 403
        assert request(payload,edit='no')[0] == 403
        assert request(payload | {'campos':[]})[0] == 400
        assert request(payload | {'somente_vazios':'true'})[0] == 400
        assert request(payload | {'snapshot':{'classe':'Alterada'}})[0:2] == (409,{'error':'Os dados consultados mudaram. Consulte novamente.','code':'fonte_alterada'})
        assert request(payload,case='restricted')[0] == 422
        status,body=request(payload)
        assert status == 200 and body['alterados'] == ['classe'] and body['efetivos']['classe'] == 'Classe canônica', (status,body)
        print('DataJud somente vazios fronteira HTTP sintética: PASS')
    finally:
        server.terminate(); server.wait(timeout=10)
