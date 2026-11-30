<?php
declare(strict_types=1);

// Este teste exige fixture descartável preparada pelo runner isolado.
$dsn = getenv('D2_CONSULTAS_TEST_DSN');
$user = getenv('D2_CONSULTAS_TEST_USER');
$password = getenv('D2_CONSULTAS_TEST_PASSWORD');
$runId = getenv('D2_CONSULTAS_TEST_RUN_ID');
$marker = getenv('D2_CONSULTAS_TEST_DISPOSABLE_MARKER');
if ($dsn !== 'mysql:unix_socket=/var/run/mysqld/mysqld.sock;dbname=d2_consultas_test;charset=utf8mb4'
    || getenv('D2_CONSULTAS_TEST_DISPOSABLE') !== 'yes'
    || !is_string($runId) || !preg_match('/^[a-f0-9]{32}$/D', $runId)
    || !is_string($marker) || !preg_match('/^[a-f0-9]{64}$/D', $marker)) {
    throw new RuntimeException('Fixture descartável de consultas não comprovada.');
}
$pdo = new PDO($dsn, (string) $user, (string) $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'd2_consultas_test'
    || !str_starts_with((string) $pdo->query('SELECT VERSION()')->fetchColumn(), '8.4.')) {
    throw new RuntimeException('Banco ou versão inesperada.');
}
$sentinel = $pdo->prepare('SELECT COUNT(*) FROM d2_consultas_disposable_guard WHERE run_id=? AND marker=?');
$sentinel->execute([$runId, $marker]);
$tables = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()")->fetchColumn();
if ((int) $sentinel->fetchColumn() !== 1 || $tables !== 1) throw new RuntimeException('Banco descartável não comprovado ou fixture não está vazia.');
$pdo->exec('CREATE TABLE dashboard2_metric_coverage (metric_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY, coverage_started_at_utc DATETIME(6) NOT NULL) ENGINE=InnoDB');
$testRoot = sys_get_temp_dir() . '/d2-migration-fixture-' . bin2hex(random_bytes(8));
if (!mkdir($testRoot . '/app/helpers', 0700, true)) throw new RuntimeException('Fixture indisponível.');
$connector = <<<'PHP'
<?php
final class Conection {
    public static function getInstance(): self { return new self(); }
    public function getConnection(): PDO {
        return new PDO(getenv('D2_CONSULTAS_TEST_DSN'), getenv('D2_CONSULTAS_TEST_USER'), getenv('D2_CONSULTAS_TEST_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }
}
PHP;
file_put_contents($testRoot . '/app/helpers/Conection.php', $connector);
$migration = realpath(__DIR__ . '/../../database/migrations/20261129_dashboard2_consultas.sql');
$migrationScript = realpath(__DIR__ . '/../../scripts/migrate-dashboard2-consultas.php');
if ($migration === false || $migrationScript === false) throw new RuntimeException('Migration ausente.');
try {
    putenv('DASHBOARD2_PROJECT_ROOT=' . $testRoot);
    putenv('DASHBOARD2_MIGRATION_SQL=' . $migration);
    $expectRefusal = static function (string $message) use ($migrationScript): void {
        $process = proc_open([PHP_BINARY, $migrationScript], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) throw new RuntimeException('Executor indisponível.');
        stream_get_contents($pipes[1]); $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        if (proc_close($process) === 0 || !str_contains($stderr, $message)) throw new RuntimeException('Schema incompatível não foi recusado: ' . $message);
    };
    $pdo->exec('ALTER TABLE dashboard2_metric_coverage MODIFY coverage_started_at_utc DATETIME NOT NULL');
    $expectRefusal('schema de cobertura incompatível');
    if ((int) $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='dashboard2_consultas_eventos'")->fetchColumn() !== 0) throw new RuntimeException('Migration criou tabela com cobertura incompatível.');
    $pdo->exec('ALTER TABLE dashboard2_metric_coverage MODIFY coverage_started_at_utc DATETIME(6) NOT NULL');
    $pdo->exec('ALTER TABLE dashboard2_metric_coverage DROP PRIMARY KEY');
    $expectRefusal('schema de cobertura incompatível');
    $pdo->exec('ALTER TABLE dashboard2_metric_coverage ADD PRIMARY KEY (metric_key)');
    for ($attempt = 0; $attempt < 2; $attempt++) {
        $process = proc_open([PHP_BINARY, $migrationScript], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) throw new RuntimeException('Executor indisponível.');
        $stdout = stream_get_contents($pipes[1]); $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        if (proc_close($process) !== 0 || !str_contains($stdout, 'Schema de eventos de consultas disponível')) {
            throw new RuntimeException('Migration falhou: ' . $stderr);
        }
    }
    $pdo->exec('ALTER TABLE dashboard2_consultas_eventos DROP COLUMN evento_origem');
    $process = proc_open([PHP_BINARY, $migrationScript], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Executor indisponível.');
    $stdout = stream_get_contents($pipes[1]); $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    if (proc_close($process) !== 0 || !str_contains($stdout, 'Schema de eventos de consultas disponível')) {
        throw new RuntimeException('Migração da origem de eventos não foi reaplicada: ' . $stderr);
    }
    $pdo->exec('ALTER TABLE dashboard2_consultas_eventos DROP INDEX idx_dashboard2_consultas_usuario_data');
    $process = proc_open([PHP_BINARY, $migrationScript], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Executor indisponível.');
    stream_get_contents($pipes[1]); $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    if (proc_close($process) === 0 || !str_contains($stderr, 'Índice de consultas incompatível')) {
        throw new RuntimeException('Índice incompatível não foi recusado.');
    }
    $pdo->exec('CREATE INDEX idx_dashboard2_consultas_usuario_data ON dashboard2_consultas_eventos (usuario_id, ocorrido_em_utc)');
    $pdo->exec('ALTER TABLE dashboard2_consultas_eventos DROP INDEX uq_dashboard2_consultas_evento');
    $process = proc_open([PHP_BINARY, $migrationScript], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Executor indisponível.');
    stream_get_contents($pipes[1]); $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    if (proc_close($process) === 0 || !str_contains($stderr, 'Chave de idempotência incompatível')) {
        throw new RuntimeException('Chave de idempotência ausente não foi recusada.');
    }
    $pdo->exec('CREATE UNIQUE INDEX uq_dashboard2_consultas_evento ON dashboard2_consultas_eventos (evento_chave)');
    $pdo->exec('ALTER TABLE dashboard2_consultas_eventos MODIFY ocorrido_em_utc DATETIME NOT NULL');
    $expectRefusal('Schema de consultas incompatível');
    $pdo->exec('ALTER TABLE dashboard2_consultas_eventos MODIFY ocorrido_em_utc DATETIME(6) NOT NULL');
    $pdo->exec('ALTER TABLE dashboard2_consultas_eventos MODIFY evento_chave CHAR(64) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL');
    $expectRefusal('Schema de consultas incompatível');
    $pdo->exec('ALTER TABLE dashboard2_consultas_eventos MODIFY evento_chave CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL');
    $pdo->exec('ALTER TABLE dashboard2_consultas_eventos MODIFY id BIGINT NOT NULL AUTO_INCREMENT');
    $expectRefusal('Schema de consultas incompatível');
    $pdo->exec('ALTER TABLE dashboard2_consultas_eventos MODIFY id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT');
} finally {
    unlink($testRoot . '/app/helpers/Conection.php');
    rmdir($testRoot . '/app/helpers'); rmdir($testRoot . '/app'); rmdir($testRoot);
}
require_once __DIR__ . '/../../app/services/DashboardConsultaEventService.php';
$barrier = sys_get_temp_dir() . '/d2-consultas-concurrency-' . bin2hex(random_bytes(8));
if (!mkdir($barrier, 0700)) throw new RuntimeException('Barreira concorrente indisponível.');
$workerCode = <<<'PHP'
require getenv('D2_SERVICE_PATH');
$pdo = new PDO(getenv('D2_CONSULTAS_TEST_DSN'), getenv('D2_CONSULTAS_TEST_USER'), getenv('D2_CONSULTAS_TEST_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$barrier = getenv('D2_BARRIER'); $id = getenv('D2_WORKER_ID');
file_put_contents($barrier . '/ready-' . $id, 'ready');
$limit = microtime(true) + 10;
while (!is_file($barrier . '/go')) { if (microtime(true) > $limit) throw new RuntimeException('Barreira expirou.'); usleep(10000); }
for ($attempt = 0; $attempt < 3; $attempt++) {
    try { (new DashboardConsultaEventService($pdo))->registrar('concurrent-' . $id, 'processo', 'busca_listagem', str_repeat($id, 48)); echo 'PASS'; exit(0); }
    catch (PDOException $e) { if (!in_array((int) ($e->errorInfo[1] ?? 0), [1205, 1213], true) || $attempt === 2) throw $e; usleep(100000); }
}
PHP;
$workers = [];
try {
    foreach (['a', 'b'] as $id) {
        $env = array_merge(getenv(), ['D2_BARRIER' => $barrier, 'D2_WORKER_ID' => $id, 'D2_SERVICE_PATH' => realpath(__DIR__ . '/../../app/services/DashboardConsultaEventService.php')]);
        $process = proc_open([PHP_BINARY, '-r', $workerCode], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        if (!is_resource($process)) throw new RuntimeException('Executor concorrente indisponível.');
        $workers[$id] = [$process, $pipes];
    }
    $limit = microtime(true) + 10;
    while (!is_file($barrier . '/ready-a') || !is_file($barrier . '/ready-b')) {
        if (microtime(true) > $limit) throw new RuntimeException('Workers não ficaram prontos.');
        usleep(10000);
    }
    file_put_contents($barrier . '/go', 'go');
    foreach ($workers as $id => [$process, $pipes]) {
        $stdout = stream_get_contents($pipes[1]); $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        $status = proc_close($process); unset($workers[$id]);
        if ($status !== 0 || $stdout !== 'PASS') throw new RuntimeException('Consulta concorrente falhou: ' . $stderr);
    }
    if ((int) $pdo->query("SELECT COUNT(*) FROM dashboard2_consultas_eventos WHERE usuario_id IN ('concurrent-a','concurrent-b')")->fetchColumn() !== 2) throw new RuntimeException('Primeira cobertura concorrente perdeu ou duplicou eventos.');
    if ((int) $pdo->query("SELECT COUNT(*) FROM dashboard2_metric_coverage WHERE metric_key='consultas_realizadas'")->fetchColumn() !== 1) throw new RuntimeException('Primeira cobertura concorrente ausente.');
    $pdo->exec("DELETE FROM dashboard2_consultas_eventos WHERE usuario_id IN ('concurrent-a','concurrent-b')");
    $pdo->exec("DELETE FROM dashboard2_metric_coverage WHERE metric_key='consultas_realizadas'");
} finally {
    foreach ($workers as [$process, $pipes]) {
        proc_terminate($process);
        fclose($pipes[1]); fclose($pipes[2]); proc_close($process);
    }
    foreach (['ready-a', 'ready-b', 'go'] as $file) if (is_file($barrier . '/' . $file)) unlink($barrier . '/' . $file);
    rmdir($barrier);
}
$service = new DashboardConsultaEventService($pdo);
foreach (['processo', 'parte', 'instituicao'] as $i => $type) $service->registrar('usuario-sintetico', $type, 'visualizacao_ficha', str_repeat((string) ($i + 1), 48));
$service->registrar('usuario-sintetico', 'processo', 'visualizacao_ficha', str_repeat('1', 48));
$service->registrar('usuario-sintetico', 'processo', 'busca_listagem', str_repeat('4', 48));
$rows = $pdo->query('SELECT usuario_id, tipo, evento_origem FROM dashboard2_consultas_eventos ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
if (array_column($rows, 'tipo') !== ['processo', 'parte', 'instituicao', 'processo']
    || array_column($rows, 'evento_origem') !== ['visualizacao_ficha', 'visualizacao_ficha', 'visualizacao_ficha', 'busca_listagem']
    || count(array_unique(array_column($rows, 'usuario_id'))) !== 1) throw new RuntimeException('Eventos incorretos.');
if ((int) $pdo->query('SELECT COUNT(*) FROM dashboard2_metric_coverage')->fetchColumn() !== 1) throw new RuntimeException('Cobertura incorreta.');
try { $service->registrar('outro-usuario', 'processo', 'visualizacao_ficha', str_repeat('1', 48)); throw new LogicException('Chave reutilizada por outro usuário foi aceita.'); }
catch (RuntimeException $expected) {}
require_once __DIR__ . '/../../app/services/DashboardResumoService.php';
$seriesMethod = new ReflectionMethod(DashboardResumoService::class, 'strictRecordedEventSeries');
$clockMethod = new ReflectionMethod(DashboardResumoService::class, 'clocksCompatible');
$bahia = new DateTimeZone('America/Bahia');
$justBeforeMidnight = new DateTimeImmutable('2026-12-01T02:59:50Z');
if ($clockMethod->invoke(null, new DateTimeImmutable('2026-12-01T03:00:10Z'), $justBeforeMidnight, $bahia)) throw new RuntimeException('Virada de dia com desvio menor que 60 s não foi recusada.');
if (!$clockMethod->invoke(null, new DateTimeImmutable('2026-12-01T02:59:30Z'), $justBeforeMidnight, $bahia)) throw new RuntimeException('Relógios compatíveis foram recusados.');
if ($clockMethod->invoke(null, new DateTimeImmutable('2026-12-01T02:58:00Z'), $justBeforeMidnight, $bahia)) throw new RuntimeException('Desvio de relógio superior a 60 s foi aceito.');
$summary = new DashboardResumoService($pdo, true);
foreach ([7, 30, 90] as $days) {
    $series = $seriesMethod->invoke($summary, 'consultas_realizadas', $days, 'usuario-sintetico');
    if ($series['total'] !== 4 || count($series['values']) !== $days || $series['complete'] !== false
        || array_sum(array_filter($series['values'], static fn ($v): bool => $v !== null)) !== 4) {
        throw new RuntimeException('Agregação combinada de visualizações e buscas inválida.');
    }
    $other = $seriesMethod->invoke($summary, 'consultas_realizadas', $days, 'outro-usuario');
    if ($other['total'] !== 0) throw new RuntimeException('Consulta de outro usuário contaminou o total.');
}
$pdo->exec('CREATE TABLE guias_expedicao_historico (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, usuario_id VARCHAR(64) NOT NULL, ocorrido_em_utc DATETIME(6) NOT NULL) ENGINE=InnoDB');
$pdo->exec("INSERT INTO dashboard2_metric_coverage (metric_key,coverage_started_at_utc) VALUES ('guias_expedidas', UTC_TIMESTAMP(6) + INTERVAL 1 DAY)");
$pdo->exec("UPDATE dashboard2_metric_coverage SET coverage_started_at_utc=UTC_TIMESTAMP(6) + INTERVAL 1 DAY WHERE metric_key='consultas_realizadas'");
foreach (['consultas_realizadas', 'guias_expedidas'] as $metric) {
    $series = $seriesMethod->invoke($summary, $metric, 30, 'usuario-sintetico');
    if ($series['total'] !== null || $series['coverage_started_at'] !== null || count(array_filter($series['values'], static fn ($v): bool => $v !== null)) !== 0) {
        throw new RuntimeException('Cobertura futura apresentada como válida: ' . $metric);
    }
}
$pdo->exec('UPDATE dashboard2_metric_coverage SET coverage_started_at_utc=UTC_TIMESTAMP(6) - INTERVAL 1 DAY');
$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
$endOfLocalDay = (new DateTimeImmutable('tomorrow', $bahia))->setTimezone(new DateTimeZone('UTC'));
$futureEvent = min($now->getTimestamp() + 30, $endOfLocalDay->getTimestamp() - 1);
if ($futureEvent <= $now->getTimestamp() + 1) throw new RuntimeException('Execute a fixture fora do último segundo do dia local.');
$futureText = gmdate('Y-m-d H:i:s', $futureEvent) . '.000000';
$pdo->prepare('INSERT INTO dashboard2_consultas_eventos (evento_chave,usuario_id,tipo,evento_origem,ocorrido_em_utc) VALUES (?,?,?,?,?)')->execute([str_repeat('f', 64), 'usuario-sintetico', 'processo', 'busca_listagem', $futureText]);
$pdo->prepare('INSERT INTO guias_expedicao_historico (usuario_id,ocorrido_em_utc) VALUES (?,?)')->execute(['usuario-sintetico', $futureText]);
foreach (['consultas_realizadas', 'guias_expedidas'] as $metric) {
    $series = $seriesMethod->invoke($summary, $metric, 30, 'usuario-sintetico');
    if ($series['total'] !== null || $series['coverage_started_at'] !== null) throw new RuntimeException('Evento futuro foi contabilizado: ' . $metric);
}
$pdo->prepare('DELETE FROM dashboard2_consultas_eventos WHERE evento_chave=?')->execute([str_repeat('f', 64)]);
$pdo->prepare('DELETE FROM guias_expedicao_historico WHERE usuario_id=?')->execute(['usuario-sintetico']);
$pdo->exec('SET timestamp = ' . (time() + 3600));
foreach (['consultas_realizadas', 'guias_expedidas'] as $metric) {
    $series = $seriesMethod->invoke($summary, $metric, 30, 'usuario-sintetico');
    if ($series['total'] !== null || $series['coverage_started_at'] !== null) throw new RuntimeException('Relógio divergente aceito: ' . $metric);
}
$pdo->exec('SET timestamp = 0');
$oldMode = $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
$pdo->exec("SET SESSION sql_mode = ''");
$pdo->exec("UPDATE dashboard2_metric_coverage SET coverage_started_at_utc='0000-00-00 00:00:00.000000'");
foreach (['consultas_realizadas', 'guias_expedidas'] as $metric) {
    $series = $seriesMethod->invoke($summary, $metric, 30, 'usuario-sintetico');
    if ($series['total'] !== null || $series['coverage_started_at'] !== null) throw new RuntimeException('Data inválida aceita: ' . $metric);
}
$pdo->prepare('SET SESSION sql_mode = ?')->execute([$oldMode]);
try { $service->registrar('usuario-sintetico', 'invalido', 'busca_listagem', str_repeat('5', 48)); throw new RuntimeException('Tipo inválido aceito.'); }
catch (InvalidArgumentException $expected) {}
if ((int) $pdo->query('SELECT COUNT(*) FROM dashboard2_consultas_eventos')->fetchColumn() !== 4) throw new RuntimeException('Evento inválido persistido.');
$pdo->exec("UPDATE dashboard2_metric_coverage SET coverage_started_at_utc=UTC_TIMESTAMP(6) - INTERVAL 1 DAY WHERE metric_key='consultas_realizadas'");
$coverage = $pdo->query("SELECT coverage_started_at_utc FROM dashboard2_metric_coverage WHERE metric_key='consultas_realizadas'")->fetchColumn();
$pdo->exec("DELETE FROM dashboard2_metric_coverage WHERE metric_key='consultas_realizadas'");
foreach ([str_repeat('1', 48), str_repeat('4', 48)] as $nonce) {
    try { $service->registrar('usuario-sintetico', 'processo', 'busca_listagem', $nonce); throw new LogicException('Evento aceito sem cobertura anterior.'); }
    catch (RuntimeException $expected) {
        if (!str_contains($expected->getMessage(), 'cobertura') && !str_contains($expected->getMessage(), 'Cobertura')) throw $expected;
    }
}
if ((int) $pdo->query('SELECT COUNT(*) FROM dashboard2_consultas_eventos')->fetchColumn() !== 4) throw new RuntimeException('Evento foi persistido com cobertura ausente.');
$pdo->prepare('INSERT INTO dashboard2_metric_coverage (metric_key,coverage_started_at_utc) VALUES (?,?)')->execute(['consultas_realizadas', $coverage]);
$pdo->exec('DROP TABLE dashboard2_metric_coverage');
try { $service->registrar('usuario-sintetico', 'parte', 'visualizacao_ficha', str_repeat('4', 48)); throw new RuntimeException('Falha de cobertura ignorada.'); }
catch (PDOException $expected) {}
if ((int) $pdo->query('SELECT COUNT(*) FROM dashboard2_consultas_eventos')->fetchColumn() !== 4) throw new RuntimeException('Rollback não reverteu o evento.');
$pdo->exec('CREATE TABLE dashboard2_metric_coverage (metric_key VARCHAR(64) PRIMARY KEY, coverage_started_at_utc DATETIME(6) NOT NULL) ENGINE=InnoDB');
$pdo->prepare('INSERT INTO dashboard2_metric_coverage (metric_key,coverage_started_at_utc) VALUES (?,?)')->execute(['consultas_realizadas', $coverage]);

if (session_status() !== PHP_SESSION_ACTIVE) session_start();
$_SESSION['id_usuario'] = 'usuario-sintetico';
require_once __DIR__ . '/../../app/helpers/DashboardConsultaSearchTokenHelper.php';
$serverSearchToken = DashboardConsultaSearchTokenHelper::issue('processo');
$_GET['dashboard_search_nonce'] = $serverSearchToken;
$dashboardConsultaTipo = 'processo';
$dashboardConsultaOrigem = 'busca_listagem';
$connection = $pdo;
ob_start();
require __DIR__ . '/../../app/views/internal/_dashboard-consulta-evento.php';
$serverCaptureFallback = ob_get_clean();
if ($serverCaptureFallback !== '') throw new RuntimeException('O registro síncrono deveria dispensar a chamada de contingência.');
if ((int) $pdo->query('SELECT COUNT(*) FROM dashboard2_consultas_eventos')->fetchColumn() !== 5) throw new RuntimeException('Busca concluída no servidor não foi persistida.');
ob_start();
require __DIR__ . '/../../app/views/internal/_dashboard-consulta-evento.php';
ob_end_clean();
if ((int) $pdo->query('SELECT COUNT(*) FROM dashboard2_consultas_eventos')->fetchColumn() !== 5) throw new RuntimeException('Reenvio do token consumido duplicou evento.');
$pdo->prepare('DELETE FROM dashboard2_consultas_eventos WHERE evento_chave=?')->execute([hash('sha256', $dashboardConsultaNonce)]);
$pdo->exec('DROP TABLE dashboard2_metric_coverage');
echo "PASS: categorias, cobertura e rollback de eventos de consultas.\n";
