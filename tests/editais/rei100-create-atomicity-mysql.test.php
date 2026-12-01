<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/services/EditaisService.php';
require_once __DIR__ . '/../../app/helpers/CnjValidator.php';

function rei100MysqlAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function rei100MysqlConnection(): PDO
{
    $runId = (string) getenv('REI100_RUN_ID');
    $marker = (string) getenv('REI100_MARKER');
    $dsn = (string) getenv('REI100_MYSQL_DSN');
    if (getenv('REI100_TEST_ISOLATION') !== 'disposable-rei100-mysql'
        || !preg_match('/^[a-f0-9]{32}$/D', $runId)
        || !preg_match('/^[a-f0-9]{64}$/D', $marker)
        || $dsn !== 'mysql:host=mysql;port=3306;dbname=rei100_test;charset=utf8mb4') {
        throw new RuntimeException('FAIL CLOSED: REI-100 MySQL fixture not proved');
    }
    $pdo = new PDO($dsn, 'root', (string) getenv('REI100_MYSQL_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $guard = $pdo->prepare('SELECT COUNT(*) FROM rei100_disposable_guard WHERE run_id = ? AND marker = ?');
    $guard->execute([$runId, $marker]);
    rei100MysqlAssert((int) $guard->fetchColumn() === 1, 'REI-100 database guard failed');
    rei100MysqlAssert((string) $pdo->query('SELECT DATABASE()')->fetchColumn() === 'rei100_test', 'Unexpected REI-100 database');
    return $pdo;
}

function rei100CreatePayload(string $key, string $process, string $notes): array
{
    return [
        'processo' => $process,
        'tipo_edital' => 'intimacao',
        'prazo_dias' => 5,
        'observacoes' => $notes,
        'idempotency_key' => $key,
        'usuario_cadastro_id' => 'synthetic-user',
    ];
}

function rei100ValidCnj(string $sequence): string
{
    $base = $sequence . '20248100001';
    for ($checkDigits = 0; $checkDigits < 100; $checkDigits++) {
        $digits = substr($base, 0, 7) . str_pad((string) $checkDigits, 2, '0', STR_PAD_LEFT) . substr($base, 7);
        if (CnjValidator::isValid($digits)) {
            return sprintf('%s-%s.%s.%s.%s.%s', substr($digits, 0, 7), substr($digits, 7, 2), substr($digits, 9, 4), substr($digits, 13, 1), substr($digits, 14, 2), substr($digits, 16, 4));
        }
    }
    throw new RuntimeException('Could not create a valid synthetic CNJ');
}

if (($argv[1] ?? '') === '--worker') {
    $pdo = rei100MysqlConnection();
    fwrite(STDOUT, "READY\n");
    fflush(STDOUT);
    if (fgets(STDIN) !== "GO\n") {
        throw new RuntimeException('REI-100 worker did not receive the start signal');
    }
    $payload = rei100CreatePayload('123e4567-e89b-42d3-a456-426614174001', 'SINTETICO-CONCORRENTE', 'Worker concorrente');
    $id = (new EditaisService($pdo))->create($payload);
    fwrite(STDOUT, 'PASS|' . $id . "\n");
    exit(0);
}

$pdo = rei100MysqlConnection();
$schema = [
    'CREATE TABLE classes (id VARCHAR(40) PRIMARY KEY, codigo VARCHAR(40), nome VARCHAR(255), created_at DATETIME NULL, updated_at DATETIME NULL) ENGINE=InnoDB',
    'CREATE TABLE processos (id VARCHAR(40) PRIMARY KEY, numero_processo VARCHAR(40), classe_id VARCHAR(40) NULL, data_fato DATE NULL, sigiloso TINYINT NULL, created_at DATETIME NULL, updated_at DATETIME NULL, INDEX idx_rei100_processo_numero (numero_processo)) ENGINE=InnoDB',
    'CREATE TABLE feriados (id VARCHAR(40) PRIMARY KEY, tipo_feriado VARCHAR(40), data_inicio DATE, data_fim DATE, regra_data VARCHAR(20), descricao VARCHAR(255) NULL, ativo TINYINT NOT NULL DEFAULT 1, created_at DATETIME NULL, updated_at DATETIME NULL) ENGINE=InnoDB',
    'CREATE TABLE editais (id VARCHAR(40) PRIMARY KEY, processo_id VARCHAR(40) NULL, status VARCHAR(50), tipo_edital VARCHAR(100), prazo_dias INT, data_publicacao DATE NULL, data_inicio_contagem DATE NULL, data_decurso_prazo DATE NULL, observacoes TEXT NULL, criado_por VARCHAR(40) NULL, atualizado_por VARCHAR(40) NULL, created_at DATETIME NULL, updated_at DATETIME NULL) ENGINE=InnoDB',
    'CREATE TABLE editais_subtarefas (id VARCHAR(40) PRIMARY KEY, edital_id VARCHAR(40) NOT NULL, tipo VARCHAR(60), ordem INT, status VARCHAR(40), dados_especificos TEXT NULL, created_at DATETIME NULL, updated_at DATETIME NULL, INDEX idx_rei100_sub_edital_ordem (edital_id, ordem)) ENGINE=InnoDB',
    'CREATE TABLE usuarios (id_usuario VARCHAR(128) PRIMARY KEY, nome VARCHAR(120) NOT NULL, sobrenome VARCHAR(120) NULL) ENGINE=InnoDB',
    'CREATE TABLE tarefa_movimentacoes (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, entidade_tipo VARCHAR(32) NOT NULL, entidade_id VARCHAR(64) NOT NULL, subtarefa_id VARCHAR(64) NULL, evento VARCHAR(24) NOT NULL, etapa VARCHAR(64) NULL, status_anterior VARCHAR(48) NULL, status_novo VARCHAR(48) NULL, usuario_id VARCHAR(128) NOT NULL, responsavel_usuario_id VARCHAR(128) NULL, responsavel_anterior_usuario_id VARCHAR(128) NULL, processo_id VARCHAR(128) NULL, origem_alocacao VARCHAR(16) NULL, regra_alocacao VARCHAR(120) NULL, ocorrido_em_utc DATETIME(6) NOT NULL, expires_at_utc DATETIME(6) NOT NULL, chave_idempotencia CHAR(64) NOT NULL UNIQUE) ENGINE=InnoDB',
    'CREATE TABLE editais_alocados (id VARCHAR(40) PRIMARY KEY, edital_id VARCHAR(40) NOT NULL, usuario_id VARCHAR(128) NOT NULL, tipo VARCHAR(32) NOT NULL, created_at DATETIME NULL) ENGINE=InnoDB',
];
foreach ($schema as $sql) {
    $pdo->exec($sql);
}
$pdo->exec("INSERT INTO usuarios (id_usuario,nome) VALUES ('synthetic-user','Usuário sintético')");
$fixtureRoot = sys_get_temp_dir() . '/rei100-migration-' . bin2hex(random_bytes(8));
mkdir($fixtureRoot . '/app/helpers', 0700, true);
file_put_contents($fixtureRoot . '/app/helpers/Conection.php', <<<'PHP'
<?php
final class Conection {
    public static function getInstance(): self { return new self(); }
    public function getConnection(): PDO {
        if (getenv('REI100_TEST_ISOLATION') !== 'disposable-rei100-mysql' || getenv('REI100_MYSQL_DSN') !== 'mysql:host=mysql;port=3306;dbname=rei100_test;charset=utf8mb4') throw new RuntimeException('FAIL CLOSED');
        $pdo = new PDO(getenv('REI100_MYSQL_DSN'), 'root', getenv('REI100_MYSQL_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $guard = $pdo->prepare('SELECT COUNT(*) FROM rei100_disposable_guard WHERE run_id = ? AND marker = ?');
        $guard->execute([getenv('REI100_RUN_ID'), getenv('REI100_MARKER')]);
        if ((int) $guard->fetchColumn() !== 1) throw new RuntimeException('FAIL CLOSED');
        return $pdo;
    }
}
PHP);
putenv('DASHBOARD2_PROJECT_ROOT=' . $fixtureRoot);
putenv('DASHBOARD2_MIGRATION_SQL=/workspace/20261129_dashboard2_editais_fila.sql');
$runMigration = static function (): array {
    $process = proc_open([PHP_BINARY, '/workspace/migrate-dashboard2-editais-fila.php'], [1=>['pipe','w'],2=>['pipe','w']], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Não foi possível executar migração sintética.');
    $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    return [proc_close($process), $out, $err];
};
$pdo->exec("INSERT INTO editais_subtarefas (id,edital_id,tipo,ordem,status) VALUES ('migration-legacy','old-edict','certificacao_publicacao',1,'em_andamento')");
$pdo->exec("ALTER TABLE editais_subtarefas ADD COLUMN dashboard2_fila_entrada_utc DATETIME NOT NULL DEFAULT '2000-01-01 00:00:00'");
[$code] = $runMigration();
rei100MysqlAssert($code === 4, 'Migração deve recusar coluna incompatível.');
rei100MysqlAssert($pdo->query("SELECT dashboard2_fila_entrada_utc FROM editais_subtarefas WHERE id='migration-legacy'")->fetchColumn() === '2000-01-01 00:00:00', 'Recusa não deve alterar dado existente.');
$pdo->exec('ALTER TABLE editais_subtarefas DROP COLUMN dashboard2_fila_entrada_utc');
$pdo->beginTransaction();
$pdo->query('SELECT COUNT(*) FROM editais_subtarefas')->fetchColumn();
$lockStart = microtime(true);
[$code] = $runMigration();
$lockElapsed = microtime(true) - $lockStart;
$pdo->rollBack();
rei100MysqlAssert($code !== 0 && $lockElapsed < 15, 'Bloqueio de metadados deve interromper a migração rapidamente.');
rei100MysqlAssert((int) $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='editais_subtarefas' AND COLUMN_NAME='dashboard2_fila_entrada_utc'")->fetchColumn() === 0, 'Migração bloqueada não deve criar coluna parcialmente.');
[$code, , $error] = $runMigration();
rei100MysqlAssert($code === 0, 'Primeira migração falhou: ' . $error);
rei100MysqlAssert($pdo->query("SELECT dashboard2_fila_entrada_utc FROM editais_subtarefas WHERE id='migration-legacy'")->fetchColumn() === null, 'Migração não pode criar histórico retroativo.');
[$code, , $error] = $runMigration();
rei100MysqlAssert($code === 0, 'Repetição da migração falhou: ' . $error);
rei100MysqlAssert($pdo->query("SELECT dashboard2_fila_entrada_utc FROM editais_subtarefas WHERE id='migration-legacy'")->fetchColumn() === null, 'Repetição deve preservar histórico.');
$pdo->exec("DELETE FROM editais_subtarefas WHERE id='migration-legacy'");
$pdo->beginTransaction();
$pdo->exec("INSERT INTO editais_subtarefas (id,edital_id,tipo,ordem,status) VALUES ('ddl-commit-probe','synthetic','certificacao_publicacao',1,'em_andamento')");
$pdo->exec('ALTER TABLE editais_subtarefas ADD COLUMN rei100_ddl_probe INT NULL');
rei100MysqlAssert(!$pdo->inTransaction() && (int) $pdo->query("SELECT COUNT(*) FROM editais_subtarefas WHERE id='ddl-commit-probe'")->fetchColumn() === 1, 'DDL MySQL deve ser tratado como commit implícito.');
$pdo->exec('ALTER TABLE editais_subtarefas DROP COLUMN rei100_ddl_probe');
$pdo->exec("DELETE FROM editais_subtarefas WHERE id='ddl-commit-probe'");
unlink($fixtureRoot . '/app/helpers/Conection.php'); rmdir($fixtureRoot . '/app/helpers'); rmdir($fixtureRoot . '/app'); rmdir($fixtureRoot);
putenv('DASHBOARD2_PROJECT_ROOT'); putenv('DASHBOARD2_MIGRATION_SQL');
echo "PASS: migration CLI first run, retry, incompatible schema, historical preservation and MySQL DDL implicit commit\n";

$rollbackKey = '123e4567-e89b-42d3-a456-426614174002';
$rollbackId = 'EDI-' . strtoupper(substr(hash('sha256', $rollbackKey), 0, 26));
$pdo->exec("CREATE TRIGGER rei100_fail_second_stage BEFORE INSERT ON editais_subtarefas FOR EACH ROW BEGIN IF NEW.edital_id = '{$rollbackId}' AND NEW.ordem = 2 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'rei100 synthetic second stage failure'; END IF; END");
try {
    (new EditaisService($pdo))->create(rei100CreatePayload($rollbackKey, 'SINTETICO-ROLLBACK', 'Falha injetada'));
    throw new RuntimeException('REI-100 synthetic failure did not occur');
} catch (PDOException $exception) {
    rei100MysqlAssert(str_contains($exception->getMessage(), 'rei100 synthetic second stage failure'), 'Unexpected REI-100 injected failure: ' . $exception->getMessage());
}
rei100MysqlAssert((int) $pdo->query("SELECT COUNT(*) FROM editais WHERE id = '{$rollbackId}'")->fetchColumn() === 0, 'MySQL rollback retained the main edital');
rei100MysqlAssert((int) $pdo->query("SELECT COUNT(*) FROM editais_subtarefas WHERE edital_id = '{$rollbackId}'")->fetchColumn() === 0, 'MySQL rollback retained a workflow stage');
$pdo->exec('DROP TRIGGER rei100_fail_second_stage');
$entryFailureKey = '123e4567-e89b-42d3-a456-426614174005';
$entryFailureId = 'EDI-' . strtoupper(substr(hash('sha256', $entryFailureKey), 0, 26));
$pdo->exec("CREATE TRIGGER rei100_fail_queue_entry BEFORE UPDATE ON editais_subtarefas FOR EACH ROW BEGIN IF NEW.edital_id = '{$entryFailureId}' AND NEW.dashboard2_fila_entrada_utc IS NOT NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'synthetic queue entry failure'; END IF; END");
try {
    (new EditaisService($pdo))->create(rei100CreatePayload($entryFailureKey, 'SINTETICO-ENTRADA', 'Falha de entrada'));
    throw new RuntimeException('Falha sintética ao registrar fila não ocorreu.');
} catch (PDOException $exception) {
    rei100MysqlAssert(str_contains($exception->getMessage(), 'synthetic queue entry failure'), 'Falha inesperada na entrada da fila: ' . $exception->getMessage());
}
rei100MysqlAssert((int) $pdo->query("SELECT COUNT(*) FROM editais WHERE id = '{$entryFailureId}'")->fetchColumn() === 0, 'Falha no registro da fila deve reverter edital.');
rei100MysqlAssert((int) $pdo->query("SELECT COUNT(*) FROM editais_subtarefas WHERE edital_id = '{$entryFailureId}'")->fetchColumn() === 0, 'Falha no registro da fila deve reverter etapas.');
$pdo->exec('DROP TRIGGER rei100_fail_queue_entry');

// Recover a committed, partially persisted edital through the same idempotency
// key used by the original create request. This models a legacy/partial record
// whose first stage survived independently of the retry request.
$partialKey = '123e4567-e89b-42d3-a456-426614174004';
$partialId = 'EDI-' . strtoupper(substr(hash('sha256', strtolower($partialKey)), 0, 26));
$partialPayload = rei100CreatePayload($partialKey, 'SINTETICO-PARCIAL', 'Recuperar etapas parciais');
$pdo->prepare("INSERT INTO editais (id, processo_id, status, tipo_edital, prazo_dias, observacoes) VALUES (?, NULL, 'pendente', 'intimacao', 5, ?)")->execute([$partialId, $partialPayload['observacoes']]);
$pdo->prepare("INSERT INTO editais_subtarefas (id, edital_id, tipo, ordem, status) VALUES ('EDS-REI100-PARTIAL-1', ?, 'certificacao_publicacao', 1, 'em_andamento')")->execute([$partialId]);
$partialReplayId = (new EditaisService($pdo))->create($partialPayload);
rei100MysqlAssert($pdo->query("SELECT dashboard2_fila_entrada_utc FROM editais_subtarefas WHERE id='EDS-REI100-PARTIAL-1'")->fetchColumn() === null, 'Recuperação legada não deve inventar tempo de entrada.');
rei100MysqlAssert($partialReplayId === $partialId, 'Partial same-key replay returned a different edital ID');
$partialRows = $pdo->prepare('SELECT id, tipo, ordem, status FROM editais_subtarefas WHERE edital_id = ? ORDER BY ordem');
$partialRows->execute([$partialId]);
$partialRowsBeforeRetry = $partialRows->fetchAll(PDO::FETCH_ASSOC);
rei100MysqlAssert(count($partialRowsBeforeRetry) === 2, 'Partial same-key replay did not restore exactly two workflow stages');
rei100MysqlAssert($partialRowsBeforeRetry[0]['id'] === 'EDS-REI100-PARTIAL-1' && $partialRowsBeforeRetry[0]['status'] === 'em_andamento', 'Partial recovery replaced or changed the existing stage');
rei100MysqlAssert((int) $partialRowsBeforeRetry[0]['ordem'] === 1 && (int) $partialRowsBeforeRetry[1]['ordem'] === 2, 'Partial recovery left incorrect active stage order');
rei100MysqlAssert((string) $pdo->query("SELECT status FROM editais WHERE id = '{$partialId}'")->fetchColumn() === 'aguardando publicação', 'Partial same-key replay did not reconcile derived edital status');
$partialRetryId = (new EditaisService($pdo))->create($partialPayload);
$partialRows->execute([$partialId]);
$partialRowsAfterRetry = $partialRows->fetchAll(PDO::FETCH_ASSOC);
rei100MysqlAssert($partialRetryId === $partialId && $partialRowsAfterRetry === $partialRowsBeforeRetry, 'Repeated partial recovery duplicated or replaced workflow stages');

// An idempotent replay with a different class must conflict before ensureProcess
// can mutate the linked process row.
$classKey = '123e4567-e89b-42d3-a456-426614174003';
$classPayload = rei100CreatePayload($classKey, rei100ValidCnj('1234567'), 'Classe protegida');
$classPayload['classe_codigo'] = 'REI100-CLASS-A';
$classPayload['classe_descricao'] = 'Classe A';
$classEditalId = (new EditaisService($pdo))->create($classPayload);
$entryQuery = $pdo->prepare("SELECT dashboard2_fila_entrada_utc FROM editais_subtarefas WHERE edital_id=? AND tipo='certificacao_publicacao'");
$entryQuery->execute([$classEditalId]);
rei100MysqlAssert(is_string($entryQuery->fetchColumn()), 'Criação nova deve registrar entrada em UTC.');
$pdo->prepare("UPDATE editais_subtarefas SET dashboard2_fila_entrada_utc='2020-01-01 00:00:00' WHERE edital_id=? AND tipo='certificacao_publicacao'")->execute([$classEditalId]);
(new EditaisService($pdo))->create($classPayload);
$entryQuery->execute([$classEditalId]);
rei100MysqlAssert($entryQuery->fetchColumn() === '2020-01-01 00:00:00', 'Repetição idempotente não deve reiniciar idade da fila.');
$pdo->beginTransaction();
(new EditaisService($pdo))->update($classEditalId, ['status'=>'cancelada'], 'synthetic-user');
(new EditaisService($pdo))->update($classEditalId, ['status'=>'pendente'], 'synthetic-user');
$entryQuery->execute([$classEditalId]);
rei100MysqlAssert($entryQuery->fetchColumn() !== '2020-01-01 00:00:00', 'Reabertura deve registrar nova entrada.');
$pdo->rollBack();
$entryQuery->execute([$classEditalId]);
rei100MysqlAssert($entryQuery->fetchColumn() === '2020-01-01 00:00:00', 'Rollback deve restaurar entrada anterior.');
$classStateBefore = $pdo->query("SELECT p.classe_id FROM processos p JOIN editais e ON e.processo_id=p.id WHERE e.id=" . $pdo->quote($classEditalId))->fetchColumn();
$changedClassPayload = $classPayload;
$changedClassPayload['classe_codigo'] = 'REI100-CLASS-B';
$changedClassPayload['classe_descricao'] = 'Classe B';
try {
    (new EditaisService($pdo))->create($changedClassPayload);
    throw new RuntimeException('Changed class payload reused an existing idempotency key');
} catch (InvalidArgumentException $exception) {
    rei100MysqlAssert(str_contains($exception->getMessage(), 'Esta tentativa de criação já foi usada com outros dados.'), 'Unexpected class idempotency conflict');
}
$classStateAfter = $pdo->query("SELECT p.classe_id FROM processos p JOIN editais e ON e.processo_id=p.id WHERE e.id=" . $pdo->quote($classEditalId))->fetchColumn();
rei100MysqlAssert((string) $classStateAfter === (string) $classStateBefore, 'Changed idempotent replay mutated the existing process class');
rei100MysqlAssert((int) $pdo->query("SELECT COUNT(*) FROM classes WHERE codigo='REI100-CLASS-B'")->fetchColumn() === 0, 'Changed idempotent replay created the conflicting class');

$concurrentKey = '123e4567-e89b-42d3-a456-426614174001';
$concurrentId = 'EDI-' . strtoupper(substr(hash('sha256', $concurrentKey), 0, 26));
$pdo->beginTransaction();
$firstId = (new EditaisService($pdo))->create(rei100CreatePayload($concurrentKey, 'SINTETICO-CONCORRENTE', 'Worker concorrente'));
rei100MysqlAssert($firstId === $concurrentId, 'Stable ID differs for concurrent idempotency key');

$pipes = [];
$worker = proc_open([PHP_BINARY, __FILE__, '--worker'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
if (!is_resource($worker)) {
    $pdo->rollBack();
    throw new RuntimeException('Could not start REI-100 concurrent worker');
}
try {
    stream_set_blocking($pipes[1], true);
    $readyLine = fgets($pipes[1]);
    rei100MysqlAssert($readyLine === "READY\n", 'REI-100 concurrent worker did not signal readiness');
    fwrite($pipes[0], "GO\n");
    fflush($pipes[0]);
    usleep(500000);
    $workerStatus = proc_get_status($worker);
    rei100MysqlAssert($workerStatus['running'], 'Concurrent same-key create did not wait for the first transaction');
    fclose($pipes[0]);
    $pdo->commit();
    stream_set_blocking($pipes[1], true);
    $workerOutput = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $workerError = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $workerExit = proc_close($worker);
    rei100MysqlAssert($workerExit === 0 && str_contains((string) $workerOutput, 'PASS|' . $concurrentId), 'Concurrent retry failed: ' . trim((string) $workerError . ' ' . (string) $workerOutput));
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    foreach ([0, 1, 2] as $index) {
        if (isset($pipes[$index]) && is_resource($pipes[$index])) {
            fclose($pipes[$index]);
        }
    }
    if (is_resource($worker)) {
        proc_terminate($worker);
        proc_close($worker);
    }
    throw $exception;
}

$retryId = (new EditaisService($pdo))->create(rei100CreatePayload($concurrentKey, 'SINTETICO-CONCORRENTE', 'Worker concorrente'));
rei100MysqlAssert($retryId === $concurrentId, 'Same-key retry returned a different edital ID');
rei100MysqlAssert((int) $pdo->query("SELECT COUNT(*) FROM editais WHERE id = '{$concurrentId}'")->fetchColumn() === 1, 'Concurrent retry duplicated the main edital');
rei100MysqlAssert((int) $pdo->query("SELECT COUNT(*) FROM editais_subtarefas WHERE edital_id = '{$concurrentId}'")->fetchColumn() === 2, 'Concurrent retry duplicated or omitted workflow stages');
rei100MysqlAssert((string) $pdo->query("SELECT status FROM editais WHERE id = '{$concurrentId}'")->fetchColumn() === 'aguardando publicação', 'Concurrent create left inconsistent derived status');

echo "PASS REI-100 MySQL atomicity, retry and same-key concurrency\n";
