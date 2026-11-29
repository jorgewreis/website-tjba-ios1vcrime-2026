<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

$projectRoot = realpath((string) getenv('DASHBOARD2_PROJECT_ROOT'));
$migrationPath = realpath((string) getenv('DASHBOARD2_MIGRATION_SQL'));
$expectedName = '20261128_dashboard2_guias_expedicao_historico.sql';
if ($projectRoot === false || $migrationPath === false || basename($migrationPath) !== $expectedName) {
    fwrite(STDERR, "Migration Dashboard 2 recusada: caminhos não correspondem ao projeto esperado.\n");
    exit(2);
}

require_once $projectRoot . '/app/helpers/Conection.php';
$pdo = Conection::getInstance()->getConnection();
$sql = file_get_contents($migrationPath);
if (!is_string($sql) || trim($sql) === '') {
    fwrite(STDERR, "Migration Dashboard 2 indisponível.\n");
    exit(3);
}

// DDL MySQL commits implicitly; each statement is idempotent so a retry can
// safely finish a partially applied migration without removing collected data.
foreach (explode(';', $sql) as $statement) {
    if (trim($statement) !== '') $pdo->exec($statement);
}
$verify = $pdo->prepare(
    "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() "
    . "AND table_name IN ('guias_expedicao_historico','dashboard2_metric_coverage')"
);
$verify->execute();
$coverage = $pdo->prepare(
    "SELECT COUNT(*) FROM dashboard2_metric_coverage WHERE metric_key = 'guias_expedidas'"
);
$coverage->execute();
if ((int) $verify->fetchColumn() !== 2 || (int) $coverage->fetchColumn() > 1) {
    fwrite(STDERR, "Migration Dashboard 2 incompleta após verificação.\n");
    exit(4);
}
echo "Schema de histórico de expedição de guias disponível; a cobertura começará no primeiro evento registrado.\n";
