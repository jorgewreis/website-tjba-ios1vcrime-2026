<?php
declare(strict_types=1);
require_once __DIR__ . '/../../app/services/ProcessoDjenVinculoService.php';
$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec("CREATE TABLE processos (id TEXT PRIMARY KEY, numero_processo TEXT, sigiloso INTEGER, classe_id TEXT, classe_origem TEXT, vara_nome TEXT, vara_nome_datajud TEXT, updated_at TEXT);");
$db->exec("CREATE TABLE classes (id TEXT PRIMARY KEY, codigo TEXT, nome TEXT, created_at TEXT, updated_at TEXT);");
$db->exec("CREATE TABLE processo_djen_vinculos (processo_id TEXT, campo TEXT, valor TEXT, data_publicacao TEXT, usuario_id TEXT, created_at TEXT);");
$db->exec("INSERT INTO classes (id,codigo,nome) VALUES ('C300','300','Procedimento Especial da Lei Antitóxicos'), ('C1268','1268','Medidas Protetivas');");
$number = '8007726-45.2026.8.05.0103';
$insert = $db->prepare('INSERT INTO processos (id,numero_processo,sigiloso,classe_id,classe_origem,vara_nome,vara_nome_datajud) VALUES (?,?,?,?,?,?,?)');
$insert->execute(['P1',$number,0,null,null,null,null]);
$insert->execute(['P2',$number,0,'MANUAL','manual','Vara cadastrada',null]);
$insert->execute(['P3',$number,1,null,null,null,null]);
$insert->execute(['P4',$number,0,null,null,null,'Vara oficial']);
$insert->execute(['P6',$number,0,null,'datajud',null,null]);
$pub = ['data'=>'2026-11-18','tribunal'=>'TJBA','codigo_classe'=>'300','orgao'=>'1ª VARA CRIMINAL DA COMARCA DE ILHÉUS'];
$service = new ProcessoDjenVinculoService($db);
$check = static function ($ok, $message): void { if (!$ok) throw new RuntimeException($message); };
$db->beginTransaction();
$result = $service->vincular('P1',$number,'U1',$pub,['classe','vara']);
$check($result['alterados'] === ['classe','vara'], 'preencher vazios');
$check($result['classe'] === 'Procedimento Especial da Lei Antitóxicos', 'classe canônica');
$check($result['vara'] === '1ª Vara Criminal da Comarca de Ilhéus', 'formatação');
$check((int)$db->query('SELECT count(*) FROM processo_djen_vinculos')->fetchColumn() === 2, 'proveniência registrada');
$db->commit();
$db->beginTransaction();
$check($service->vincular('P1',$number,'U1',$pub,['classe','vara'])['alterados'] === [], 'idempotência');
$check($service->vincular('P2',$number,'U1',$pub,['classe','vara'])['alterados'] === [], 'preservar cadastrados');
$check($service->vincular('P4',$number,'U1',$pub,['classe','vara'])['alterados'] === ['classe'], 'preservar DataJud');
$check($service->vincular('P6',$number,'U1',$pub,['classe'])['alterados'] === [], 'origem DataJud vazia protegida');
try { $service->vincular('P3',$number,'U1',$pub,['classe','vara']); throw new RuntimeException('sigilo aceito'); }
catch (DomainException $e) {}
try { $service->vincular('P1','8007957-48.2021.8.05.0103','U1',$pub,['classe','vara']); throw new RuntimeException('número alterado aceito'); }
catch (DomainException $e) {}
$db->rollBack();
$db->exec("INSERT INTO processos (id,numero_processo,sigiloso) VALUES ('P5','$number',0)");
// Simula a mudança após a leitura inicial do endpoint e antes do lock de escrita.
$check((int)$db->query("SELECT sigiloso FROM processos WHERE id='P5'")->fetchColumn() === 0, 'sigilo inicial público');
$db->exec("UPDATE processos SET sigiloso=NULL WHERE id='P5'");
$vinculosAntes = (int)$db->query('SELECT COUNT(*) FROM processo_djen_vinculos')->fetchColumn();
foreach (['P5', 'INEXISTENTE'] as $idIndisponivel) {
    $db->beginTransaction();
    try {
        $service->vincular($idIndisponivel,$number,'U1',$pub,['classe','vara']);
        throw new RuntimeException('sigilo desconhecido ou processo ausente aceito');
    } catch (DomainException $e) {
        $db->rollBack();
    }
    $check(!$db->inTransaction() && (int)$db->query('SELECT COUNT(*) FROM processo_djen_vinculos')->fetchColumn() === $vinculosAntes, 'recusa sem vínculo e rollback');
}
$check($db->query("SELECT classe_id FROM processos WHERE id='P5'")->fetchColumn() === null
    && $db->query("SELECT vara_nome FROM processos WHERE id='P5'")->fetchColumn() === null, 'recusa não alterou campos');
$db->exec("UPDATE processos SET sigiloso=0 WHERE id='P5'");
$db->beginTransaction();
$pub['codigo_classe']='1268';
$check($service->vincular('P5',$number,'U1',$pub,['classe','vara'])['alterados'] === ['vara'], 'classe protegida não inferida');
$db->rollBack();
$pub['codigo_classe']='300';
$db->beginTransaction();
$check($service->vincular('P5',$number,'U1',$pub,['vara'])['alterados'] === ['vara'], 'somente campos solicitados');
$db->rollBack();
echo "DJEN vínculo sintético: PASS\n";
