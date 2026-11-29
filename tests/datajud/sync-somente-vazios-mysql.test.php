<?php
declare(strict_types=1);
// Só executar dentro de contêiner sem rede, com socket de MySQL descartável e schema sintético dedicado.
if (getenv('DATAJUD_TEST_ISOLATED') !== 'codex-disposable-network-none' || !is_file('/.dockerenv')) {
    fwrite(STDERR, "Isolamento obrigatório.\n"); exit(2);
}
require_once __DIR__ . '/../../app/services/ProcessoDataJudSyncService.php';
$connect = static function (bool $schema = true): PDO {
    $dsn = 'mysql:unix_socket=/var/run/mysqld/mysqld.sock;charset=utf8mb4' . ($schema ? ';dbname=datajud_synthetic_only' : '');
    return new PDO($dsn, 'root', 'isolated-fixture-only', [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
};
$db=$connect(false);
$db->exec('CREATE DATABASE datajud_synthetic_only CHARACTER SET utf8mb4');
$db->exec('USE datajud_synthetic_only');
$db->exec('CREATE TABLE processos (id VARCHAR(30) PRIMARY KEY, numero_processo VARCHAR(30), classe_id VARCHAR(30), classe_origem VARCHAR(20), data_fato DATE NULL, sigiloso INT, vara_nome VARCHAR(180), vara_nome_datajud VARCHAR(180), orgao_municipio_ibge_datajud VARCHAR(7), created_at DATETIME NULL, updated_at DATETIME NULL) ENGINE=InnoDB');
$db->exec('CREATE TABLE classes (id VARCHAR(30) PRIMARY KEY, codigo VARCHAR(20), nome VARCHAR(180)) ENGINE=InnoDB');
$db->exec('CREATE TABLE assuntos (id VARCHAR(30) PRIMARY KEY, codigo VARCHAR(20), descricao VARCHAR(180)) ENGINE=InnoDB');
$db->exec('CREATE TABLE processo_assuntos (id VARCHAR(30) PRIMARY KEY, processo_id VARCHAR(30), assunto_id VARCHAR(30), origem VARCHAR(20), INDEX(processo_id)) ENGINE=InnoDB');
$db->exec("INSERT INTO processos (id,numero_processo,sigiloso) VALUES ('P1','80077264520268050103',0)");
$db->exec("INSERT INTO classes VALUES ('C1','300','Classe fonte'),('C2','400','Classe local')");
$db->exec("INSERT INTO assuntos VALUES ('A1','11','Assunto fonte'),('A2','12','Assunto local')");
$db = null;
$pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
$pid = pcntl_fork();
if ($pid === 0) {
    fclose($pair[0]);
    try {
        if (fread($pair[1],1) !== 'G') throw new RuntimeException('sincronização ausente');
        $db=$connect();
        $classe = static function () { throw new RuntimeException('classe local substituída'); };
        $assunto = static function () { throw new RuntimeException('assunto local substituído'); };
        $service = new ProcessoDataJudSyncService($db,$classe,$assunto,true);
        fwrite($pair[1], 'S');
        $result = $service->sync('80077264520268050103',['codigo'=>'300','descricao'=>'Classe fonte'],[['codigo'=>'11','descricao'=>'Assunto fonte']],false,null,['nome'=>'Vara fonte'],true,['classe','vara','assuntos']);
        if ($result['efetivos'] !== ['classe'=>'Classe local','vara'=>'Vara local','assuntos'=>['Assunto local']] || $result['classe'] !== null || $result['assuntos'] !== null || isset($result['orgao'])) throw new RuntimeException('concorrência não preservada');
        fwrite($pair[1], 'PASS');
        exit(0);
    } catch (Throwable $e) { fwrite($pair[1], 'ERRO:'.$e->getMessage()); exit(1); }
}
if ($pid < 0) throw new RuntimeException('fork indisponível');
fclose($pair[1]);
$db=$connect();
$db->beginTransaction();
$db->query("SELECT id FROM processos WHERE id='P1' FOR UPDATE")->fetchColumn();
fwrite($pair[0], 'G');
if (fread($pair[0],1) !== 'S') throw new RuntimeException('filho não iniciou');
usleep(1000000);
$db->exec("UPDATE processos SET classe_id='C2',classe_origem='manual',vara_nome='Vara local' WHERE id='P1'");
$db->exec("INSERT INTO processo_assuntos VALUES ('V2','P1','A2','manual')");
$db->commit();
$reply=stream_get_contents($pair[0]);
pcntl_waitpid($pid,$status);
if ($reply !== 'PASS' || !pcntl_wifexited($status) || pcntl_wexitstatus($status)!==0) throw new RuntimeException('concorrência: '.$reply);

$db->exec("UPDATE processos SET classe_id=NULL,classe_origem=NULL,vara_nome=NULL,vara_nome_datajud=NULL WHERE id='P1'; DELETE FROM processo_assuntos");
$service = new ProcessoDataJudSyncService($db,
    static function () use ($db): array { $db->exec("UPDATE processos SET classe_id='C1',classe_origem='datajud' WHERE id='P1'"); return ['action'=>'updated']; },
    static function () { throw new RuntimeException('falha sintética'); }, true);
try {
    $service->sync('80077264520268050103',['codigo'=>'300','descricao'=>'Classe fonte'],[['codigo'=>'11','descricao'=>'Assunto fonte']],false,null,['nome'=>'Vara fonte'],true,['classe','vara','assuntos']);
    throw new LogicException('rollback não acionado');
} catch (RuntimeException $e) { if ($e->getMessage() !== 'falha sintética') throw $e; }
$row=$db->query("SELECT classe_id,vara_nome_datajud FROM processos WHERE id='P1'")->fetch(PDO::FETCH_ASSOC);
if ($row !== ['classe_id'=>null,'vara_nome_datajud'=>null]) throw new RuntimeException('rollback incompleto');
echo "DataJud MySQL descartável: concorrência e rollback PASS\n";
