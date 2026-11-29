<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

$projectRoot = realpath((string) getenv('DASHBOARD2_PROJECT_ROOT'));
$migrationPath = realpath((string) getenv('DASHBOARD2_MIGRATION_SQL'));
$expectedName = '20261128_dashboard2_pessoas_autoria.sql';
if ($projectRoot === false || $migrationPath === false || basename($migrationPath) !== $expectedName) {
    fwrite(STDERR, "Migration de autoria de pessoas recusada: caminhos inválidos.\n");
    exit(2);
}

require_once $projectRoot . '/app/helpers/Conection.php';
$pdo = Conection::getInstance()->getConnection();
$sql = file_get_contents($migrationPath);
if (!is_string($sql) || trim($sql) === '') {
    fwrite(STDERR, "Migration de autoria de pessoas indisponível.\n");
    exit(3);
}
foreach (explode(';', $sql) as $statement) {
    if (trim($statement) !== '') $pdo->exec($statement);
}

$column = $pdo->prepare(
    "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() "
    . "AND TABLE_NAME = 'partes' AND COLUMN_NAME = 'criado_por'"
);
$column->execute();
if ((int) $column->fetchColumn() === 0) {
    $pdo->exec('ALTER TABLE partes ADD COLUMN criado_por CHAR(30) NULL');
}
$index = $pdo->prepare(
    "SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() "
    . "AND TABLE_NAME = 'partes' AND INDEX_NAME = 'idx_partes_criador_created_at'"
);
$index->execute();
if ((int) $index->fetchColumn() === 0) {
    $pdo->exec('CREATE INDEX idx_partes_criador_created_at ON partes (criado_por, created_at)');
}

$verifyColumn = $pdo->prepare(
    "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() "
    . "AND TABLE_NAME = 'partes' AND COLUMN_NAME = 'criado_por' AND IS_NULLABLE = 'YES'"
);
$verifyColumn->execute();
$verifyIndex = $pdo->prepare(
    "SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() "
    . "AND TABLE_NAME = 'partes' AND INDEX_NAME = 'idx_partes_criador_created_at'"
);
$verifyIndex->execute();
if ((int) $verifyColumn->fetchColumn() !== 1 || (int) $verifyIndex->fetchColumn() < 1) {
    fwrite(STDERR, "Schema de autoria de pessoas incompleto após migration.\n");
    exit(4);
}
echo "Schema de autoria de partes disponível; cobertura inicia no primeiro cadastro autenticado.\n";
