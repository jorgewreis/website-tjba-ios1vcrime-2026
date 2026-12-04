<?php
declare(strict_types=1);

if (getenv('REI170_TEST_ISOLATION') !== 'disposable-rei170-mysql'
    || !preg_match('/^[a-f0-9]{32}$/D', (string) getenv('REI170_TEST_RUN_ID'))
    || !preg_match('/^[a-f0-9]{64}$/D', (string) getenv('REI170_TEST_MARKER'))
    || !str_starts_with((string) getenv('REI170_TEST_DSN'), 'mysql:unix_socket=')) {
    throw new RuntimeException('Teste recusado fora do runner MySQL descartável REI-170.');
}

require_once __DIR__ . '/../../app/services/CartasReinicioService.php';
require_once __DIR__ . '/../../app/services/CartasExpedidasService.php';
require_once __DIR__ . '/../../app/services/CartasRecebidasService.php';
$db = new PDO((string) getenv('REI170_TEST_DSN'), (string) getenv('REI170_TEST_USER'), (string) getenv('REI170_TEST_PASSWORD'), [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$guard = $db->prepare('SELECT COUNT(*) FROM rei170_disposable_guard WHERE run_id=? AND marker=?');
$guard->execute([(string) getenv('REI170_TEST_RUN_ID'), (string) getenv('REI170_TEST_MARKER')]);
if ((int) $guard->fetchColumn() !== 1 || (string) $db->query('SELECT DATABASE()')->fetchColumn() !== 'rei170_test') {
    throw new RuntimeException('Banco descartável REI-170 não foi confirmado.');
}

$db->exec('CREATE TABLE processos (id VARCHAR(64) PRIMARY KEY) ENGINE=InnoDB');
$db->exec("INSERT INTO processos VALUES ('PROC-1')");
$db->exec('CREATE TABLE tarefa_movimentacoes (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,entidade_tipo VARCHAR(32) NOT NULL,entidade_id VARCHAR(64) NOT NULL,subtarefa_id VARCHAR(64) NULL,evento VARCHAR(24) NOT NULL,etapa VARCHAR(64) NULL,status_anterior VARCHAR(48) NULL,status_novo VARCHAR(48) NULL,usuario_id VARCHAR(128) NOT NULL,responsavel_usuario_id VARCHAR(128) NULL, responsavel_anterior_usuario_id VARCHAR(128) NULL,processo_id VARCHAR(128) NULL, origem_alocacao VARCHAR(16) NULL, regra_alocacao VARCHAR(120) NULL,ocorrido_em_utc DATETIME(6) NOT NULL,expires_at_utc DATETIME(6) NOT NULL,chave_idempotencia CHAR(64) NOT NULL UNIQUE) ENGINE=InnoDB');
$db->exec('CREATE TABLE cartas_expedidas (id VARCHAR(64) PRIMARY KEY,processo_origem_id VARCHAR(64),status VARCHAR(64),atualizado_por VARCHAR(64),updated_at DATETIME NULL) ENGINE=InnoDB');
$db->exec('CREATE TABLE cartas_recebidas (id VARCHAR(64) PRIMARY KEY,processo_origem_id VARCHAR(64),status VARCHAR(64),atualizado_por VARCHAR(64),updated_at DATETIME NULL) ENGINE=InnoDB');
$db->exec('CREATE TABLE cartas_expedidas_subtarefas (id VARCHAR(64) PRIMARY KEY,carta_expedida_id VARCHAR(64),tipo VARCHAR(32),ordem INT,status VARCHAR(32),dados_especificos JSON NULL,created_at DATETIME NULL,updated_at DATETIME NULL,KEY carta_ordem(carta_expedida_id,ordem)) ENGINE=InnoDB');
$db->exec('CREATE TABLE cartas_recebidas_subtarefas (id VARCHAR(64) PRIMARY KEY,carta_recebida_id VARCHAR(64),tipo VARCHAR(32),ordem INT,status VARCHAR(32),dados_especificos JSON NULL,created_at DATETIME NULL,updated_at DATETIME NULL,KEY carta_ordem(carta_recebida_id,ordem)) ENGINE=InnoDB');
$db->exec('CREATE TABLE cartas_expedidas_alocados (id VARCHAR(64) PRIMARY KEY,carta_expedida_id VARCHAR(64),usuario_id VARCHAR(64),tipo VARCHAR(16),created_at DATETIME NULL) ENGINE=InnoDB');
$db->exec('CREATE TABLE cartas_recebidas_alocados (id VARCHAR(64) PRIMARY KEY,carta_recebida_id VARCHAR(64),usuario_id VARCHAR(64),tipo VARCHAR(16),created_at DATETIME NULL) ENGINE=InnoDB');
$db->exec('CREATE TABLE usuarios (id_usuario VARCHAR(64) PRIMARY KEY,nome VARCHAR(100),sobrenome VARCHAR(100)) ENGINE=InnoDB');
$db->exec("INSERT INTO usuarios VALUES ('USER-RESTART','Pessoa','Sintética'),('USER-1','Usuário','Teste')");
$db->exec('CREATE TABLE cartas_reinicio_historico (id CHAR(36) NOT NULL PRIMARY KEY,carta_id VARCHAR(64) NOT NULL,modulo VARCHAR(16) NOT NULL,reiniciada_por VARCHAR(64) NOT NULL,dados_json JSON NOT NULL,reiniciada_em DATETIME NOT NULL,KEY idx_cartas_reinicio_historico_carta(modulo,carta_id,reiniciada_em)) ENGINE=InnoDB');

$seed = static function (PDO $db, string $module, string $id, string $first, string $second, string $status): void {
    $parent = $module === 'expedidas' ? 'cartas_expedidas' : 'cartas_recebidas';
    $table = $module === 'expedidas' ? 'cartas_expedidas_subtarefas' : 'cartas_recebidas_subtarefas';
    $fk = $module === 'expedidas' ? 'carta_expedida_id' : 'carta_recebida_id';
    $processField = 'processo_origem_id';
    $st = $db->prepare("INSERT INTO `$parent` (id,`$processField`,status,atualizado_por) VALUES (?,?,?,?)"); $st->execute([$id,'PROC-1',$status,'CREATOR']);
    $st = $db->prepare("INSERT INTO `$table` (id,`$fk`,tipo,ordem,status,dados_especificos) VALUES (?,?,?,?,?,?)");
    $st->execute(['FIRST-'.$id,$id,$first,1,'concluida','{"resultado":"dados preservados","referencia":"sintetica"}']);
    $st->execute(['SECOND-'.$id,$id,$second,2,'em_andamento','{"observacao":"rodada em curso"}']);
};
$seed($db,'expedidas','EXP-1','aguardando_envio','aguardando_devolucao','aguardando devolução');
$seed($db,'recebidas','REC-1','cumprimento','devolucao','aguardando devolução');

// A falha após gravar o histórico deve reverter snapshot, status e dados em conjunto.
$db->exec("CREATE TRIGGER rei170_force_failure BEFORE UPDATE ON cartas_expedidas FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic failure'");
try {
    CartasReinicioService::reiniciar($db,'expedidas','EXP-1','USER-1');
    throw new RuntimeException('Falha sintética não foi propagada.');
} catch (PDOException $expected) {
    if ($db->inTransaction()) throw new RuntimeException('Transação da falha não foi revertida.');
}
if ((int) $db->query("SELECT COUNT(*) FROM cartas_reinicio_historico WHERE carta_id='EXP-1'")->fetchColumn() !== 0
    || (int) $db->query("SELECT COUNT(*) FROM tarefa_movimentacoes WHERE entidade_id='EXP-1'")->fetchColumn() !== 0
    || $db->query("SELECT status FROM cartas_expedidas WHERE id='EXP-1'")->fetchColumn() !== 'aguardando devolução'
    || $db->query("SELECT dados_especificos FROM cartas_expedidas_subtarefas WHERE id='FIRST-EXP-1'")->fetchColumn() === null) {
    throw new RuntimeException('Falha ao reiniciar deixou gravação parcial ou removeu os dados originais.');
}
$db->exec('DROP TRIGGER rei170_force_failure');

foreach ([['expedidas','EXP-1'],['recebidas','REC-1']] as [$module,$id]) {
    CartasReinicioService::reiniciar($db,$module,$id,'USER-RESTART');
    $history = CartasReinicioService::historico($db,$module,$id);
    if (count($history) !== 1 || $history[0]['reiniciada_por_nome'] !== 'Pessoa Sintética' || array_key_exists('reiniciada_por', $history[0])) throw new RuntimeException('Autoria legível ou minimização de identificador não persistiu.');
    $snap = $history[0]['dados']['subtasks'] ?? [];
    $expectedStages = $module === 'expedidas' ? 3 : 4;
    if (count($snap) !== $expectedStages || ($snap[0]['status'] ?? null) !== 'concluida' || !str_contains((string) $snap[0]['dados_especificos'], 'dados preservados')) throw new RuntimeException('Snapshot não preservou status e dados da rodada anterior.');
    $parent = $module === 'expedidas' ? 'cartas_expedidas' : 'cartas_recebidas';
    $table = $module === 'expedidas' ? 'cartas_expedidas_subtarefas' : 'cartas_recebidas_subtarefas';
    $fk = $module === 'expedidas' ? 'carta_expedida_id' : 'carta_recebida_id';
    $expectedTypes = $module === 'expedidas' ? ['aguardando_envio','juntada_termo_envio','aguardando_devolucao'] : ['cumprimento','devolucao','juntada_termo_devolucao','baixa'];
    $parentStatus = $db->prepare("SELECT status FROM `$parent` WHERE id=?"); $parentStatus->execute([$id]);
    if ($parentStatus->fetchColumn() !== ($module === 'expedidas' ? 'em_andamento' : 'aguardando cumprimento')) throw new RuntimeException('Carta não retornou ao estado inicial esperado.');
    $eventCount = $db->prepare('SELECT COUNT(*) FROM tarefa_movimentacoes WHERE entidade_tipo=? AND entidade_id=? AND usuario_id=? AND processo_id=?');
    $eventCount->execute([$module === 'expedidas' ? 'carta_expedida' : 'carta_recebida',$id,'USER-RESTART','PROC-1']);
    $actualEventCount = (int) $eventCount->fetchColumn();
    if ($actualEventCount !== 3) throw new RuntimeException('Reinício não registrou etapa inicial, redefinição e mudança do parent com IDs opacos: ' . $module . ' (' . $actualEventCount . ').');
    $current = $db->prepare("SELECT tipo,status,dados_especificos FROM `$table` WHERE `$fk`=? ORDER BY ordem"); $current->execute([$id]); $currentRows = $current->fetchAll();
    if (count($currentRows) !== count($expectedTypes)) throw new RuntimeException('Nova rodada não criou todas as etapas.');
    foreach ($currentRows as $index => $currentRow) {
        $expectedStatus = $index === 0 ? 'em_andamento' : 'pendente';
        if (($currentRow['tipo'] ?? null) !== $expectedTypes[$index] || ($currentRow['status'] ?? null) !== $expectedStatus || ($currentRow['dados_especificos'] ?? null) !== null) throw new RuntimeException('Nova rodada não ficou vazia e na ordem inicial.');
    }
    try { CartasReinicioService::reiniciar($db,$module,$id,'USER-RESTART'); throw new RuntimeException('Repetição indevida do reinício foi aceita.'); }
    catch (InvalidArgumentException $expected) {}
    if (count(CartasReinicioService::historico($db,$module,$id)) !== 1) throw new RuntimeException('Retry idempotente criou rodada histórica duplicada.');
}

// Cartas novas têm uma etapa explícita Cadastro/Expedição na ordem zero e
// devem reiniciar com a regra própria dessa etapa.
$db->exec("INSERT INTO cartas_expedidas (id,processo_origem_id,status,atualizado_por) VALUES ('EXP-NEW','PROC-1','aguardando juntada do termo de envio','CREATOR')");
$newStages = $db->prepare('INSERT INTO cartas_expedidas_subtarefas (id,carta_expedida_id,tipo,ordem,status,dados_especificos) VALUES (?,?,?,?,?,?)');
foreach ([
    ['CADASTRO-NEW','cadastro_expedicao',0,'concluida'],
    ['ENVIO-NEW','aguardando_envio',1,'concluida'],
    ['TERMO-NEW','juntada_termo_envio',2,'em_andamento'],
    ['DEVOLUCAO-NEW','aguardando_devolucao',3,'pendente'],
] as [$id,$type,$order,$stageStatus]) $newStages->execute([$id,'EXP-NEW',$type,$order,$stageStatus,null]);
CartasReinicioService::reiniciar($db,'expedidas','EXP-NEW','USER-RESTART');
$newCurrent = $db->query("SELECT tipo,ordem,status FROM cartas_expedidas_subtarefas WHERE carta_expedida_id='EXP-NEW' ORDER BY ordem")->fetchAll();
if (array_column($newCurrent,'tipo') !== ['cadastro_expedicao','aguardando_assinatura','aguardando_envio','juntada_termo_envio','aguardando_devolucao']
    || array_column($newCurrent,'ordem') !== [0,1,2,3,4]
    || array_column($newCurrent,'status') !== ['em_andamento','pendente','pendente','pendente','pendente']) {
    throw new RuntimeException('Reinício de carta nova não restabeleceu Cadastro/Expedição, assinatura, ordem e responsável por etapa.');
}
$newHistory = CartasReinicioService::historico($db,'expedidas','EXP-NEW');
if (count($newHistory)!==1 || count($newHistory[0]['dados']['subtasks']??[])!==5) throw new RuntimeException('Snapshot de carta nova não preservou as cinco etapas.');

foreach ([['expedidas','EXP-DELETE'],['recebidas','REC-DELETE']] as [$module,$id]) {
    $seed($db,$module,$id,$module === 'expedidas' ? 'aguardando_envio' : 'cumprimento',$module === 'expedidas' ? 'aguardando_devolucao' : 'devolucao',$module === 'expedidas' ? 'aguardando devolução' : 'aguardando devolução');
    CartasReinicioService::reiniciar($db,$module,$id,'USER-RESTART');
    $parent = $module === 'expedidas' ? 'cartas_expedidas' : 'cartas_recebidas';
    $service = $module === 'expedidas' ? new CartasExpedidasService($db) : new CartasRecebidasService($db);
    $trigger = 'rei170_block_delete_' . $module;
    $db->exec("CREATE TRIGGER `$trigger` BEFORE DELETE ON `$parent` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic delete failure'");
    try { $service->delete($id, 'USER-1'); throw new RuntimeException('Falha sintética de exclusão não foi propagada.'); }
    catch (PDOException $expected) {}
    if (count(CartasReinicioService::historico($db,$module,$id)) !== 1) throw new RuntimeException('Falha na exclusão removeu o histórico protegido.');
    $db->exec("DROP TRIGGER `$trigger`");
    $service->delete($id, 'USER-1');
    if (count(CartasReinicioService::historico($db,$module,$id)) !== 0) throw new RuntimeException('Exclusão definitiva deixou histórico órfão.');
}

$db->beginTransaction();
CartasReinicioService::excluirHistorico($db,'expedidas','EXP-1');
$db->rollBack();
if (count(CartasReinicioService::historico($db,'expedidas','EXP-1')) !== 1) throw new RuntimeException('Operação externa alterou inesperadamente o histórico durante rollback.');

$seed($db,'expedidas','EXP-RESP','aguardando_envio','aguardando_devolucao','aguardando devolução');
$db->exec("INSERT INTO cartas_expedidas_alocados (id,carta_expedida_id,usuario_id,tipo,created_at) VALUES ('ALOC-RESP','EXP-RESP','USER-1','manual',NOW())");
CartasReinicioService::reiniciar($db,'expedidas','EXP-RESP','USER-RESTART');
$missingResponsible = (int) $db->query("SELECT COUNT(*) FROM tarefa_movimentacoes WHERE entidade_id='EXP-RESP' AND evento IN ('stage_started','status_changed') AND (responsavel_usuario_id IS NULL OR responsavel_usuario_id <> 'USER-1')")->fetchColumn();
if ($missingResponsible !== 0) {
    throw new RuntimeException('Reinício gravou movimentação de etapa sem o responsável já alocado na carta.');
}

echo "PASS REI-170: histórico, autoria, nova rodada vazia, falha atômica, idempotência, responsável e rollback no MySQL/InnoDB descartável.\n";
