<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
$root = realpath((string) getenv('DASHBOARD2_PROJECT_ROOT'));
$migrationPath = realpath((string) getenv('DASHBOARD2_MIGRATION_SQL'));
if ($root === false || $migrationPath === false || basename($migrationPath) !== '20261129_dashboard2_editais_fila.sql') {
    fwrite(STDERR, "Migration de fila de editais recusada: caminhos inválidos.\n"); exit(2);
}
require_once $root . '/app/helpers/Conection.php';
$pdo = Conection::getInstance()->getConnection();
$table = $pdo->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='editais_subtarefas'");
if (strtolower((string) $table->fetchColumn()) !== 'innodb') { fwrite(STDERR, "Tabela editais_subtarefas deve existir em InnoDB.\n"); exit(3); }
$readColumn = static fn() => $pdo->query("SELECT DATA_TYPE,IS_NULLABLE,COLUMN_DEFAULT,EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='editais_subtarefas' AND COLUMN_NAME='dashboard2_fila_entrada_utc'")->fetch(PDO::FETCH_ASSOC);
$compatible = static fn(array $column): bool => strtolower((string) $column['DATA_TYPE']) === 'datetime' && strtoupper((string) $column['IS_NULLABLE']) === 'YES' && $column['COLUMN_DEFAULT'] === null && (string) $column['EXTRA'] === '';
$column = $readColumn();
if (is_array($column)) {
    if (!$compatible($column)) {
        fwrite(STDERR, "Coluna de entrada existente é incompatível.\n"); exit(4);
    }
    echo "Coluna de entrada já existe; histórico preservado.\n";
    exit(0);
}
$sql = file_get_contents($migrationPath);
if (!is_string($sql) || trim($sql) === '') { fwrite(STDERR, "Migration de fila de editais indisponível.\n"); exit(5); }
$pdo->exec('SET SESSION lock_wait_timeout = 5');
$pdo->exec($sql);
$column = $readColumn();
if (!is_array($column) || !$compatible($column)) { fwrite(STDERR, "Migration de fila de editais incompleta após verificação.\n"); exit(6); }
echo "Coluna de entrada criada sem backfill.\n";
