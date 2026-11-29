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

$table = $pdo->prepare(
    "SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'partes' LIMIT 1"
);
$table->execute();
if (strtolower((string) $table->fetchColumn()) !== 'innodb') {
    fwrite(STDERR, "Migration de autoria recusada: a tabela partes precisa existir em InnoDB.\n");
    exit(4);
}
$createdAt = $pdo->prepare(
    "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() "
    . "AND TABLE_NAME = 'partes' AND COLUMN_NAME = 'created_at'"
);
$createdAt->execute();
if ((int) $createdAt->fetchColumn() !== 1) {
    fwrite(STDERR, "Migration de autoria recusada: coluna partes.created_at indisponível.\n");
    exit(5);
}

$existingCreator = $pdo->prepare(
    "SELECT DATA_TYPE, CHARACTER_MAXIMUM_LENGTH, IS_NULLABLE FROM information_schema.COLUMNS "
    . "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'partes' AND COLUMN_NAME = 'criado_por' LIMIT 1"
);
$existingCreator->execute();
$creatorDefinition = $existingCreator->fetch(PDO::FETCH_ASSOC);
if (is_array($creatorDefinition)
    && !in_array(strtolower((string) ($creatorDefinition['DATA_TYPE'] ?? '')), ['char', 'varchar'], true)
    || is_array($creatorDefinition) && (int) ($creatorDefinition['CHARACTER_MAXIMUM_LENGTH'] ?? 0) < 30
    || is_array($creatorDefinition) && strtoupper((string) ($creatorDefinition['IS_NULLABLE'] ?? '')) !== 'YES') {
    fwrite(STDERR, "Migration de autoria recusada: partes.criado_por existente é incompatível.\n");
    exit(6);
}

foreach (explode(';', $sql) as $statement) {
    if (trim($statement) !== '') $pdo->exec($statement);
}

$indexRows = $pdo->prepare(
    "SELECT SEQ_IN_INDEX, COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() "
    . "AND TABLE_NAME = 'partes' AND INDEX_NAME = 'idx_partes_criador_created_at' ORDER BY SEQ_IN_INDEX"
);
$indexRows->execute();
$existingIndex = $indexRows->fetchAll(PDO::FETCH_ASSOC);
if ($existingIndex !== []
    && (array_column($existingIndex, 'COLUMN_NAME') !== ['criado_por', 'created_at'])) {
    fwrite(STDERR, "Migration de autoria recusada: índice de autoria existente é incompatível.\n");
    exit(7);
}

if (!is_array($creatorDefinition)) {
    $pdo->exec('ALTER TABLE partes ADD COLUMN criado_por CHAR(30) NULL');
}
if ($existingIndex === []) {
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
