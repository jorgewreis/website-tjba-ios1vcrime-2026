<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

$root = rtrim((string) (getenv('CARTORIO_PROJECT_ROOT') ?: dirname(__DIR__)), DIRECTORY_SEPARATOR);
$migrationPath = trim((string) getenv('CARTORIO_MIGRATION_SQL'));
require_once $root . '/app/helpers/Conection.php';
$sqlPath = $migrationPath !== '' ? $migrationPath : $root . '/database/migrations/20261129_create_cartorio_allocation_rules.sql';
if (!is_readable($sqlPath)) {
    fwrite(STDERR, "Migração de regras de alocação não encontrada.\n");
    exit(1);
}

$connection = Conection::getInstance()->getConnection();
$sql = preg_replace('/--[^\r\n]*/', '', (string) file_get_contents($sqlPath));
$statements = array_values(array_filter(array_map('trim', explode(';', (string) $sql))));
foreach ($statements as $statement) {
    if ($statement !== '') {
        $connection->exec($statement);
    }
}
fwrite(STDOUT, "Migração de regras de alocação aplicada.\n");
