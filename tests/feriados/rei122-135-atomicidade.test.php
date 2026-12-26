<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/services/FeriadosService.php';

function expect(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$dsn = getenv('FERIADOS_TEST_DSN');
$mysql = $dsn !== false;
if ($mysql && (getenv('FERIADOS_TEST_ISOLATION') !== 'isolated-feriados-test'
    || !preg_match('/^mysql:host=127\.0\.0\.1;dbname=feriados_[a-f0-9]{32};charset=utf8mb4$/', (string) $dsn)
    || getenv('FERIADOS_TEST_USER') !== 'root'
    || !preg_match('/^[a-f0-9]{32}$/', (string) getenv('FERIADOS_TEST_PASSWORD')))) {
    throw new RuntimeException('Modo MySQL permitido somente pelo runner descartável de feriados.');
}
$pdo = $mysql
    ? new PDO((string) $dsn, (string) getenv('FERIADOS_TEST_USER'), (string) getenv('FERIADOS_TEST_PASSWORD'))
    : new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$engine = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
if (!$mysql) {
    $pdo->sqliteCreateCollation('utf8mb4_unicode_ci', static fn (string $a, string $b): int => strcasecmp($a, $b));
    $pdo->sqliteCreateFunction('NOW', static fn (): string => date('Y-m-d H:i:s'));
}
$pdo->exec('CREATE TABLE feriados (id VARCHAR(64) PRIMARY KEY, tipo_feriado VARCHAR(32), data_inicio DATE, data_fim DATE, regra_data VARCHAR(32), descricao VARCHAR(255), ativo INTEGER, created_at DATETIME NULL, updated_at DATETIME NULL)' . $engine);

$service = new FeriadosService($pdo);
$payload = static fn (string $data, int $ativo = 1): array => [
    'tipo_feriado' => 'municipal', 'data_inicio' => $data, 'data_fim' => $data,
    'regra_data' => 'unica', 'descricao' => 'fixture', 'ativo' => $ativo,
];
$rows = static fn (): array => $pdo->query('SELECT data_inicio, ativo FROM feriados ORDER BY id')->fetchAll(PDO::FETCH_NUM);
$created = $service->create($payload('2026-11-17'));
expect(array_keys($created) === ['id'] && count($rows()) === 1, 'criação deve persistir o feriado');

$before = $rows();
$pdo->exec($mysql
    ? "CREATE TRIGGER fail_feriado BEFORE UPDATE ON feriados FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'injected failure'"
    : "CREATE TRIGGER fail_feriado BEFORE UPDATE ON feriados BEGIN SELECT RAISE(ABORT, 'injected failure'); END");
try {
    $service->update($created['id'], $payload('2026-11-18'));
    throw new RuntimeException('falha injetada não foi propagada');
} catch (PDOException $error) {
    expect(str_contains($error->getMessage(), 'injected failure'), 'erro injetado esperado');
}
expect($rows() == $before && !$pdo->inTransaction(), 'falha na atualização deve preservar o feriado e encerrar a transação');
$pdo->exec('DROP TRIGGER fail_feriado');

expect($service->update($created['id'], $payload('2026-11-18', 0)) === [], 'atualização não devolve dados');
expect($rows() == [['2026-11-18', 0]], 'atualização e desativação devem persistir');
expect($service->delete($created['id']) === [] && $rows() === [], 'exclusão deve persistir');
try {
    $service->delete($created['id']);
    throw new RuntimeException('exclusão repetida aceita');
} catch (InvalidArgumentException) {
    expect(!$pdo->inTransaction(), 'recusa deve encerrar a transação');
}

if ($mysql) {
    $secondConnection = new PDO((string) getenv('FERIADOS_TEST_DSN'), (string) getenv('FERIADOS_TEST_USER'), (string) getenv('FERIADOS_TEST_PASSWORD'));
    expect((int) $pdo->query("SELECT GET_LOCK('fokus-law-feriados-recalc', 0)")->fetchColumn() === 1, 'primeira conexão deve obter o mutex global');
    expect((int) $secondConnection->query("SELECT GET_LOCK('fokus-law-feriados-recalc', 1)")->fetchColumn() === 0, 'segunda conexão deve aguardar o mutex já mantido');
    expect((int) $pdo->query("SELECT RELEASE_LOCK('fokus-law-feriados-recalc')")->fetchColumn() === 1, 'mutex global deve ser liberado pela conexão proprietária');
}

echo 'REI-122/135: criação, atualização, exclusão, rollback e mutex de feriados ' . ($mysql ? 'verificados em MySQL/InnoDB' : 'verificados em SQLite') . " isolado.\n";
