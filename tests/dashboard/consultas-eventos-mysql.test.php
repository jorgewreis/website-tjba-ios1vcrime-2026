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
    for ($attempt = 0; $attempt < 2; $attempt++) {
        $process = proc_open([PHP_BINARY, $migrationScript], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) throw new RuntimeException('Executor indisponível.');
        $stdout = stream_get_contents($pipes[1]); $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        if (proc_close($process) !== 0 || !str_contains($stdout, 'Schema de eventos de consultas disponível')) {
            throw new RuntimeException('Migration falhou: ' . $stderr);
        }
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
} finally {
    unlink($testRoot . '/app/helpers/Conection.php');
    rmdir($testRoot . '/app/helpers'); rmdir($testRoot . '/app'); rmdir($testRoot);
}
require_once __DIR__ . '/../../app/services/DashboardConsultaEventService.php';
$service = new DashboardConsultaEventService($pdo);
foreach (['processo', 'parte', 'instituicao'] as $i => $type) $service->registrar('usuario-sintetico', $type, str_repeat((string) ($i + 1), 48));
$service->registrar('usuario-sintetico', 'processo', str_repeat('1', 48));
$rows = $pdo->query('SELECT usuario_id, tipo FROM dashboard2_consultas_eventos ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
if (array_column($rows, 'tipo') !== ['processo', 'parte', 'instituicao']
    || count(array_unique(array_column($rows, 'usuario_id'))) !== 1) throw new RuntimeException('Eventos incorretos.');
if ((int) $pdo->query('SELECT COUNT(*) FROM dashboard2_metric_coverage')->fetchColumn() !== 1) throw new RuntimeException('Cobertura incorreta.');
try { $service->registrar('outro-usuario', 'processo', str_repeat('1', 48)); throw new LogicException('Chave reutilizada por outro usuário foi aceita.'); }
catch (RuntimeException $expected) {}
require_once __DIR__ . '/../../app/services/DashboardResumoService.php';
$seriesMethod = new ReflectionMethod(DashboardResumoService::class, 'strictRecordedEventSeries');
$summary = new DashboardResumoService($pdo, true);
foreach ([7, 30, 90] as $days) {
    $series = $seriesMethod->invoke($summary, 'consultas_realizadas', $days, 'usuario-sintetico');
    if ($series['total'] !== 3 || count($series['values']) !== $days || $series['complete'] !== false
        || array_sum(array_filter($series['values'], static fn ($v): bool => $v !== null)) !== 3) {
        throw new RuntimeException('Agregação de consultas inválida.');
    }
    $other = $seriesMethod->invoke($summary, 'consultas_realizadas', $days, 'outro-usuario');
    if ($other['total'] !== 0) throw new RuntimeException('Consulta de outro usuário contaminou o total.');
}
try { $service->registrar('usuario-sintetico', 'invalido', str_repeat('4', 48)); throw new RuntimeException('Tipo inválido aceito.'); }
catch (InvalidArgumentException $expected) {}
if ((int) $pdo->query('SELECT COUNT(*) FROM dashboard2_consultas_eventos')->fetchColumn() !== 3) throw new RuntimeException('Evento inválido persistido.');
$pdo->exec('DROP TABLE dashboard2_metric_coverage');
try { $service->registrar('usuario-sintetico', 'parte', str_repeat('4', 48)); throw new RuntimeException('Falha de cobertura ignorada.'); }
catch (PDOException $expected) {}
if ((int) $pdo->query('SELECT COUNT(*) FROM dashboard2_consultas_eventos')->fetchColumn() !== 3) throw new RuntimeException('Rollback não reverteu o evento.');
echo "PASS: categorias, cobertura e rollback de eventos de consultas.\n";
