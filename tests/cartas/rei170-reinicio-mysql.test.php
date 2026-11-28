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

$db->exec('CREATE TABLE cartas_expedidas (id VARCHAR(64) PRIMARY KEY,status VARCHAR(64),atualizado_por VARCHAR(64),updated_at DATETIME NULL) ENGINE=InnoDB');
$db->exec('CREATE TABLE cartas_recebidas (id VARCHAR(64) PRIMARY KEY,status VARCHAR(64),atualizado_por VARCHAR(64),updated_at DATETIME NULL) ENGINE=InnoDB');
$db->exec('CREATE TABLE cartas_expedidas_subtarefas (id VARCHAR(64) PRIMARY KEY,carta_expedida_id VARCHAR(64),tipo VARCHAR(32),ordem INT,status VARCHAR(32),dados_especificos JSON NULL,created_at DATETIME NULL,updated_at DATETIME NULL,KEY carta_ordem(carta_expedida_id,ordem)) ENGINE=InnoDB');
$db->exec('CREATE TABLE cartas_recebidas_subtarefas (id VARCHAR(64) PRIMARY KEY,carta_recebida_id VARCHAR(64),tipo VARCHAR(32),ordem INT,status VARCHAR(32),dados_especificos JSON NULL,created_at DATETIME NULL,updated_at DATETIME NULL,KEY carta_ordem(carta_recebida_id,ordem)) ENGINE=InnoDB');
$db->exec('CREATE TABLE cartas_expedidas_alocados (id VARCHAR(64) PRIMARY KEY,carta_expedida_id VARCHAR(64),usuario_id VARCHAR(64),tipo VARCHAR(16),created_at DATETIME NULL) ENGINE=InnoDB');
$db->exec('CREATE TABLE cartas_recebidas_alocados (id VARCHAR(64) PRIMARY KEY,carta_recebida_id VARCHAR(64),usuario_id VARCHAR(64),tipo VARCHAR(16),created_at DATETIME NULL) ENGINE=InnoDB');
$db->exec('CREATE TABLE usuarios (id_usuario VARCHAR(64) PRIMARY KEY,nome VARCHAR(100),sobrenome VARCHAR(100)) ENGINE=InnoDB');
$db->exec("INSERT INTO usuarios VALUES ('USER-RESTART','Pessoa','Sintética')");
$db->exec('CREATE TABLE cartas_reinicio_historico (id CHAR(36) NOT NULL PRIMARY KEY,carta_id VARCHAR(64) NOT NULL,modulo VARCHAR(16) NOT NULL,reiniciada_por VARCHAR(64) NOT NULL,dados_json JSON NOT NULL,reiniciada_em DATETIME NOT NULL,KEY idx_cartas_reinicio_historico_carta(modulo,carta_id,reiniciada_em)) ENGINE=InnoDB');

$seed = static function (PDO $db, string $module, string $id, string $first, string $second, string $status): void {
    $parent = $module === 'expedidas' ? 'cartas_expedidas' : 'cartas_recebidas';
    $table = $module === 'expedidas' ? 'cartas_expedidas_subtarefas' : 'cartas_recebidas_subtarefas';
    $fk = $module === 'expedidas' ? 'carta_expedida_id' : 'carta_recebida_id';
    $st = $db->prepare("INSERT INTO `$parent` (id,status,atualizado_por) VALUES (?,?,?)"); $st->execute([$id,$status,'CREATOR']);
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
    if (count($snap) !== 2 || ($snap[0]['status'] ?? null) !== 'concluida' || !str_contains((string) $snap[0]['dados_especificos'], 'dados preservados')) throw new RuntimeException('Snapshot não preservou status e dados da rodada anterior.');
    $parent = $module === 'expedidas' ? 'cartas_expedidas' : 'cartas_recebidas';
    $table = $module === 'expedidas' ? 'cartas_expedidas_subtarefas' : 'cartas_recebidas_subtarefas';
    $fk = $module === 'expedidas' ? 'carta_expedida_id' : 'carta_recebida_id';
    $first = $module === 'expedidas' ? 'aguardando_envio' : 'cumprimento';
    $second = $module === 'expedidas' ? 'aguardando_devolucao' : 'devolucao';
    $parentStatus = $db->prepare("SELECT status FROM `$parent` WHERE id=?"); $parentStatus->execute([$id]);
    if ($parentStatus->fetchColumn() !== ($module === 'expedidas' ? 'em_andamento' : 'aguardando cumprimento')) throw new RuntimeException('Carta não retornou ao estado inicial esperado.');
    $current = $db->prepare("SELECT tipo,status,dados_especificos FROM `$table` WHERE `$fk`=? ORDER BY ordem"); $current->execute([$id]); $currentRows = $current->fetchAll();
    if (count($currentRows) !== 2 || $currentRows[0]['tipo'] !== $first || $currentRows[0]['status'] !== 'em_andamento' || $currentRows[0]['dados_especificos'] !== null || $currentRows[1]['tipo'] !== $second || $currentRows[1]['status'] !== 'pendente' || $currentRows[1]['dados_especificos'] !== null) throw new RuntimeException('Nova rodada não ficou vazia e na ordem inicial.');
    try { CartasReinicioService::reiniciar($db,$module,$id,'USER-RESTART'); throw new RuntimeException('Repetição indevida do reinício foi aceita.'); }
    catch (InvalidArgumentException $expected) {}
    if (count(CartasReinicioService::historico($db,$module,$id)) !== 1) throw new RuntimeException('Retry idempotente criou rodada histórica duplicada.');
}

foreach ([['expedidas','EXP-DELETE'],['recebidas','REC-DELETE']] as [$module,$id]) {
    $seed($db,$module,$id,$module === 'expedidas' ? 'aguardando_envio' : 'cumprimento',$module === 'expedidas' ? 'aguardando_devolucao' : 'devolucao',$module === 'expedidas' ? 'aguardando devolução' : 'aguardando devolução');
    CartasReinicioService::reiniciar($db,$module,$id,'USER-RESTART');
    $parent = $module === 'expedidas' ? 'cartas_expedidas' : 'cartas_recebidas';
    $service = $module === 'expedidas' ? new CartasExpedidasService($db) : new CartasRecebidasService($db);
    $trigger = 'rei170_block_delete_' . $module;
    $db->exec("CREATE TRIGGER `$trigger` BEFORE DELETE ON `$parent` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic delete failure'");
    try { $service->delete($id); throw new RuntimeException('Falha sintética de exclusão não foi propagada.'); }
    catch (PDOException $expected) {}
    if (count(CartasReinicioService::historico($db,$module,$id)) !== 1) throw new RuntimeException('Falha na exclusão removeu o histórico protegido.');
    $db->exec("DROP TRIGGER `$trigger`");
    $service->delete($id);
    if (count(CartasReinicioService::historico($db,$module,$id)) !== 0) throw new RuntimeException('Exclusão definitiva deixou histórico órfão.');
}

$db->beginTransaction();
CartasReinicioService::excluirHistorico($db,'expedidas','EXP-1');
$db->rollBack();
if (count(CartasReinicioService::historico($db,'expedidas','EXP-1')) !== 1) throw new RuntimeException('Operação externa alterou inesperadamente o histórico durante rollback.');

echo "PASS REI-170: histórico, autoria, nova rodada vazia, falha atômica, idempotência e rollback no MySQL/InnoDB descartável.\n";
