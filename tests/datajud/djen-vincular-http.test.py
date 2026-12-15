#!/usr/bin/env python3
"""Exercita fronteira de escrita contra SQLite descartável e fornecedor simulado."""
import json
import os
from pathlib import Path
import shutil
import socket
import subprocess
import tempfile
import urllib.error
import urllib.request
import http.cookiejar

ROOT = Path(__file__).resolve().parents[2]
with tempfile.TemporaryDirectory(prefix='djen-vinculo-http-') as tmp:
    base = Path(tmp)
    def put(path, content):
        f = base / path
        f.parent.mkdir(parents=True, exist_ok=True)
        f.write_text(content, encoding='utf-8')
    def copy(path):
        f = base / path
        f.parent.mkdir(parents=True, exist_ok=True)
        shutil.copyfile(ROOT / path, f)
    for name in ('public/api/processos/djen-vincular.php','public/api/processos/datajud-ficha.php','app/services/ProcessoDjenVinculoService.php',
                 'app/helpers/CnjValidator.php','app/helpers/TextFormatter.php','app/helpers/IdGenerator.php','app/helpers/ProcessoDataJudSessao.php',
                 'app/helpers/ProcessoFicha.php','app/helpers/OrigemCnjCatalogo.php','app/helpers/ProcessoNivelSigilo.php','app/DataJud/DataJudTribunalResolver.php','app/DataJud/catalogo-origem-cnj.php',
                 'app/repositories/ClassesRepository.php'):
        copy(name)
    put('app/helpers/ApiAccessGuard.php', '''<?php
class ApiErrorReporter { static function register($x) {} static function logUnexpected($a,$b) {} }
class ApiAccessGuard { static function requireAccess($pages,$write) {
 if ($pages!==['consultaprocessosedit'] || !$write || ($_SERVER['REQUEST_METHOD']??'')!=='POST' || ($_SERVER['HTTP_X_AUTH']??'')!=='ok') { http_response_code(403); exit; }
 session_start(); $_SESSION['id_usuario']='U1'; $_SESSION['csrf_token']='csrf-sintetico'; $_SERVER['HTTP_X_CSRF_TOKEN']='csrf-sintetico';
} }
class Conection { private static $i; private PDO $db;
 private function __construct() { $this->db=new PDO('sqlite::memory:'); $this->db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
 $this->db->exec("CREATE TABLE processos(id TEXT, numero_processo TEXT, sigiloso INT, classe_id TEXT, classe_origem TEXT, vara_nome TEXT, vara_nome_datajud TEXT, updated_at TEXT); CREATE TABLE classes(id TEXT,codigo TEXT,nome TEXT,created_at TEXT,updated_at TEXT); CREATE TABLE processo_djen_vinculos(processo_id TEXT,campo TEXT,valor TEXT,data_publicacao TEXT,usuario_id TEXT,created_at TEXT);");
 $case=$_SERVER['HTTP_X_CASE']??''; if ($case!=='missing') $this->db->exec("INSERT INTO processos(id,numero_processo,sigiloso) VALUES ('P1','8007726-45.2026.8.05.0103',".($case==='secret'?'1':'0').")");
 $this->db->exec("INSERT INTO classes(id,codigo,nome) VALUES('C','300','Classe oficial')"); }
 static function getInstance(){return self::$i??=new self;} function getConnection(){return $this->db;}
}
''')
    put('app/helpers/ProcessoSetorAuthorization.php', '''<?php
class ProcessoSetorAuthorization { static function canModifyProcess($db,$actor,$id,$lock) { static $calls=0; $calls++;
 if (!$lock || !$db->inTransaction() || $actor!=='U1') return false;
 $case=$_SERVER['HTTP_X_CASE']??''; return $case!=='denied' && !($case==='revoked' && $calls===2);
} static function canAccessProcess($db,$actor,$id,$lock) { return $actor==='U1' && $id==='P1' && !$lock; } }
''')
    put('app/repositories/ProcessosRepository.php', '''<?php
class ProcessosRepository { function __construct(private PDO $db) {} function findById($id,$lock=false) {
 $s=$this->db->prepare('SELECT * FROM processos WHERE id=?'); $s->execute([$id]); return $s->fetch(PDO::FETCH_ASSOC) ?: null;
} }
''')
    put('app/services/DjenService.php', '''<?php
class DjenUpstreamException extends RuntimeException { public string $reason; public ?int $retryAfter; }
class DjenService { function consultar($numero) {
 $db=Conection::getInstance()->getConnection(); $case=$_SERVER['HTTP_X_CASE']??'';
 if ($case==='pending') { ProcessoDataJudSessao::abrir('U1'); ProcessoDataJudSessao::iniciar('P1',$numero); session_write_close(); }
 if ($case==='became-secret') $db->exec("UPDATE processos SET sigiloso=1");
 if ($case==='changed') $db->exec("UPDATE processos SET numero_processo='8007957-48.2021.8.05.0103'");
 if ($case==='deleted') $db->exec("DELETE FROM processos");
 return ['estado'=>'encontrado','publicacao'=>['data'=>'2026-11-18','tribunal'=>'TJBA','codigo_classe'=>'300','orgao'=>'1ª VARA CRIMINAL DA COMARCA DE ILHÉUS']];
} }
''')
    put('app/services/DataJudService.php', '''<?php
class DataJudUpstreamException extends RuntimeException { public string $reason; public ?int $retryAfter=60; function __construct($reason='throttled') { $this->reason=$reason; } function emitRetryHeader() {} function httpStatus(){return 503;} }
class DataJudAmbiguousResponseException extends RuntimeException {}
class DataJudService { function __construct($config) {} function consultarFichaPublica($numero) {
 $case=$_SERVER['HTTP_X_CASE']??'';
 if ($case==='throttled') throw new DataJudUpstreamException();
 if (in_array($case,['transport','authorization','unavailable','local_throttled','pace_unavailable','retry_unrepresentable','incomplete'],true)) throw new DataJudUpstreamException($case);
 if ($case==='ambiguous') throw new DataJudAmbiguousResponseException();
 if ($case==='unexpected') throw new RuntimeException('PRIVATE_SENTINEL');
 if ($case==='restricted') return ['sigilo_restrito'=>true];
 if ($case==='no-hits') return ['indisponivel_na_base_publica'=>true];
 if ($case==='indeterminate') return ['resultado_unico_verificado'=>true];
 return ['resultado_unico_verificado'=>true,'sigilo_ausencia_verificada'=>true,'classe'=>['descricao'=>'Classe fictícia'],'movimentos'=>[]];
} function consultarRegistrosPublicos($numero) {
 $case=$_SERVER['HTTP_X_CASE']??'';
 if (in_array($case,['throttled','transport','authorization','unavailable','local_throttled','pace_unavailable','retry_unrepresentable','incomplete','restricted','indeterminate','wrong-tribunal','missing-tribunal'],true)) {
   $reason=in_array($case,['restricted','indeterminate','wrong-tribunal','missing-tribunal'],true) ? 'incomplete' : $case;
   throw new DataJudUpstreamException($reason);
 }
 if ($case==='ambiguous') return ['estado'=>'disponivel','registros'=>[[],[]]];
 if ($case==='no-hits') return ['estado'=>'indisponivel','registros'=>[]];
 if ($case==='unexpected') throw new RuntimeException('PRIVATE_SENTINEL');
 return ['estado'=>'disponivel','registros'=>[[]]];
} }
''')
    put('public/api/datajud/config.php', "<?php $c=$_SERVER['HTTP_X_CASE']??''; if ($c==='invalid-config') return 'invalid'; if ($c==='invalid-key') return ['api_key'=>[]]; return ['api_key'=>$c==='no-config' ? '' : 'fixture'];")
    with socket.socket() as s:
        s.bind(('127.0.0.1',0)); port=s.getsockname()[1]
    env={k:os.environ[k] for k in ('PATH','SYSTEMROOT','WINDIR','TEMP','TMP') if k in os.environ}
    server=subprocess.Popen(['php','-S',f'127.0.0.1:{port}','-t',str(base/'public')],env=env,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
    opener=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
    def request(case='',auth='ok', snapshot=None, fields=None, endpoint='djen-vincular.php'):
        payload={'processo_id':'P1','campos':fields if fields is not None else ['classe','vara'], 'publicacao':snapshot if snapshot is not None else {'data':'2026-11-18','codigo_classe':'300','orgao':'1ª VARA CRIMINAL DA COMARCA DE ILHÉUS'}}
        req=urllib.request.Request(f'http://127.0.0.1:{port}/api/processos/{endpoint}',data=json.dumps(payload).encode(),headers={'Content-Type':'application/json','X-Auth':auth,'X-Case':case})
        for _ in range(100):
            try:
                with opener.open(req,timeout=2) as res: return res.status,json.loads(res.read())
            except urllib.error.HTTPError as e: return e.code,json.loads(e.read() or b'{}')
            except urllib.error.URLError:
                import time
                time.sleep(.05)
        raise RuntimeError('servidor indisponível')
    try:
        assert request(auth='no')[0]==403
        assert request('denied')[0]==403 and request('revoked')[0]==403
        assert request(fields=[])[0]==400 and request(fields=['classe','classe'])[0]==400
        status, body=request(snapshot={'data':'2026-11-17','codigo_classe':'300','orgao':'1ª VARA CRIMINAL DA COMARCA DE ILHÉUS'})
        assert status==409 and body['code']=='fonte_alterada'
        for case in ('missing','secret','became-secret','changed','deleted'):
            status, body=request(case)
            assert status==409 and body['estado']=='indisponivel', (case,status,body)
        status, body=request()
        assert status==200 and body['alterados']==['classe','vara'] and body['classe']=='Classe oficial' and body['datajud_verificacao']=='confirmado', (status,body)
        status, body=request(fields=['vara'])
        assert status==200 and body['alterados']==['vara'] and body['classe'] is None, (status,body)
        assert request('restricted',endpoint='datajud-ficha.php')[1]['estado']=='restrito'
        assert request()[1]['code']=='processo_restrito'
        assert request('throttled',endpoint='datajud-ficha.php')[0]==503
        assert request()[1]['code']=='processo_restrito'
        assert request(endpoint='datajud-ficha.php')[1]['estado']=='disponivel'
        assert request()[1]['estado']=='vinculado'
        assert request('pending')[1]['code']=='processo_restrito'
        for case in ('restricted','ambiguous','incomplete','no-hits','indeterminate','wrong-tribunal','missing-tribunal'):
            opener=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
            status, body = request(case)
            assert status==409 and body['code']=='processo_restrito', (case,status,body)
        for case in ('throttled','transport','authorization','unavailable','local_throttled','pace_unavailable','retry_unrepresentable','no-config'):
            opener=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
            status, body = request(case)
            assert status==200 and body['datajud_verificacao']=='indisponivel', (case,status,body)
        opener=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        for case in ('unexpected','invalid-config','invalid-key'):
            status, body = request(case)
            assert status==503 and body['code']=='vinculo_indisponivel' and 'PRIVATE_SENTINEL' not in json.dumps(body), case
        print('DJEN vínculo HTTP sintético: PASS')
    finally:
        server.terminate(); server.wait(timeout=10)
