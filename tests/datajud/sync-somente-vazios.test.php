<?php
declare(strict_types=1);
require_once __DIR__ . '/../../app/services/ProcessoDataJudSyncService.php';

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('CREATE TABLE processos (id TEXT PRIMARY KEY, numero_processo TEXT, classe_id TEXT, classe_origem TEXT, data_fato TEXT, sigiloso INTEGER, vara_nome TEXT, vara_nome_datajud TEXT, orgao_municipio_ibge_datajud TEXT, created_at TEXT, updated_at TEXT)');
$db->exec('CREATE TABLE classes (id TEXT PRIMARY KEY, codigo TEXT, nome TEXT, created_at TEXT, updated_at TEXT)');
$db->exec('CREATE TABLE assuntos (id TEXT PRIMARY KEY, codigo TEXT, descricao TEXT)');
$db->exec('CREATE TABLE processo_assuntos (id TEXT PRIMARY KEY, processo_id TEXT, assunto_id TEXT, origem TEXT)');
$db->exec("INSERT INTO processos (id,numero_processo,sigiloso) VALUES ('P1','80077264520268050103',0)");
$db->exec("INSERT INTO classes (id,codigo,nome) VALUES ('C1','300','Classe canônica'),('C2','400','Classe local')");
$db->exec("INSERT INTO assuntos VALUES ('A1','11','Assunto remoto'),('A2','12','Assunto local')");
$calls = [];
$classeWriter = static function () use ($db, &$calls): array {
    $calls[] = 'classe'; $db->exec("UPDATE processos SET classe_id='C1',classe_origem='datajud' WHERE id='P1'");
    return ['action'=>'updated'];
};
$assuntoWriter = static function () use ($db, &$calls): array {
    $calls[] = 'assuntos'; $db->exec("INSERT INTO processo_assuntos VALUES ('V1','P1','A1','datajud')");
    return ['action'=>'updated'];
};
$service = new ProcessoDataJudSyncService($db, $classeWriter, $assuntoWriter, true);
$classe = ['codigo'=>'300','descricao'=>'Classe canônica'];
$assuntos = [['codigo'=>'11','descricao'=>'Assunto remoto']];
$orgao = ['nome'=>'Vara de teste'];
$check = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$run = static fn(array $fields, ?callable $before=null) => $service->sync('80077264520268050103', $classe, $assuntos, false, $before, $orgao, true, $fields);
$result = $run(['classe','vara','assuntos']);
$check($calls === ['classe','assuntos'] && $result['efetivos'] === ['classe'=>'Classe canônica','vara'=>'Vara de teste','assuntos'=>['Assunto remoto']], 'campos vazios vinculados');
$calls = [];
$result = $run(['classe','vara','assuntos']);
$check($calls === [] && $result['classe'] === null && $result['assuntos'] === null && !isset($result['orgao']), 'campos já preenchidos preservados');
$db->exec("UPDATE processos SET classe_id='C2',classe_origem='manual',vara_nome='Vara local',vara_nome_datajud=NULL WHERE id='P1'; DELETE FROM processo_assuntos; INSERT INTO processo_assuntos VALUES ('V2','P1','A2','manual')");
$result = $run(['classe','vara','assuntos']);
$check($calls === [] && $result['efetivos'] === ['classe'=>'Classe local','vara'=>'Vara local','assuntos'=>['Assunto local']], 'cadastro manual preservado');
$db->exec("UPDATE processos SET classe_id=NULL,classe_origem='datajud',vara_nome=NULL WHERE id='P1'; DELETE FROM processo_assuntos; INSERT INTO processo_assuntos VALUES ('ORFAO','P1','AUSENTE','manual')");
$run(['classe','assuntos']);
$check($calls === [], 'origem protegida e assunto órfão preservados');
$db->exec("UPDATE processos SET vara_nome=NULL,vara_nome_datajud=NULL,orgao_municipio_ibge_datajud='2913606' WHERE id='P1'");
$service->sync('80077264520268050103', null, null, false, null, ['nome'=>'Vara fonte','municipio_ibge'=>'1234567'], true, ['vara']);
$check($db->query("SELECT orgao_municipio_ibge_datajud FROM processos WHERE id='P1'")->fetchColumn() === '2913606', 'município já existente preservado');
$db->exec("UPDATE processos SET classe_id=NULL,classe_origem=NULL,vara_nome=NULL,vara_nome_datajud=NULL WHERE id='P1'; DELETE FROM processo_assuntos");
$calls = [];
$run(['classe'], static function (PDO $db): bool { $db->exec("UPDATE processos SET classe_id='C2',classe_origem='manual' WHERE id='P1'"); return true; });
$check($calls === [] && $db->query("SELECT classe_id FROM processos WHERE id='P1'")->fetchColumn() === 'C2', 'mudança concorrente preservada sob lock');
try { $run([]); throw new LogicException('lista vazia aceita'); } catch (InvalidArgumentException) {}
$db->exec("UPDATE processos SET sigiloso=1 WHERE id='P1'");
try { $run(['classe']); throw new LogicException('sigilo aceito'); } catch (DataJudLocalSigiloException) {}
echo "DataJud somente vazios sintético: PASS\n";
