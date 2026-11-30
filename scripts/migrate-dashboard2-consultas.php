<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
$root = realpath((string) getenv('DASHBOARD2_PROJECT_ROOT'));
$path = realpath((string) getenv('DASHBOARD2_MIGRATION_SQL'));
if ($root === false || $path === false || basename($path) !== '20261129_dashboard2_consultas.sql') {
    fwrite(STDERR, "Migration de consultas recusada: caminhos inválidos.\n"); exit(2);
}
require_once $root . '/app/helpers/Conection.php';
$pdo = Conection::getInstance()->getConnection();
$exists = $pdo->prepare("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?");
$exists->execute(['dashboard2_metric_coverage']);
if (strtolower((string) $exists->fetchColumn()) !== 'innodb') {
    fwrite(STDERR, "Migration de consultas recusada: cobertura indisponível.\n"); exit(3);
}
$coverageColumns = $pdo->query("SELECT COLUMN_NAME, DATA_TYPE, CHARACTER_MAXIMUM_LENGTH, COLLATION_NAME, DATETIME_PRECISION, IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='dashboard2_metric_coverage' ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_ASSOC);
$coverageKey = $pdo->query("SELECT COLUMN_NAME, NON_UNIQUE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='dashboard2_metric_coverage' AND INDEX_NAME='PRIMARY' ORDER BY SEQ_IN_INDEX")->fetchAll(PDO::FETCH_ASSOC);
if (array_column($coverageColumns, 'COLUMN_NAME') !== ['metric_key', 'coverage_started_at_utc']
    || strtolower((string) $coverageColumns[0]['DATA_TYPE']) !== 'varchar' || (int) $coverageColumns[0]['CHARACTER_MAXIMUM_LENGTH'] !== 64
    || strtolower((string) $coverageColumns[0]['COLLATION_NAME']) !== 'ascii_bin'
    || strtolower((string) $coverageColumns[1]['DATA_TYPE']) !== 'datetime' || (int) $coverageColumns[1]['DATETIME_PRECISION'] !== 6
    || array_filter($coverageColumns, static fn (array $column): bool => $column['IS_NULLABLE'] !== 'NO')
    || count($coverageKey) !== 1 || $coverageKey[0]['COLUMN_NAME'] !== 'metric_key' || (int) $coverageKey[0]['NON_UNIQUE'] !== 0) {
    fwrite(STDERR, "Migration de consultas recusada: schema de cobertura incompatível.\n"); exit(3);
}
$sql = file_get_contents($path);
if (!is_string($sql) || trim($sql) === '') { fwrite(STDERR, "Migration indisponível.\n"); exit(4); }
$pdo->exec('SET SESSION lock_wait_timeout = 5');
$pdo->exec($sql);
$exists->execute(['dashboard2_consultas_eventos']);
if (strtolower((string) $exists->fetchColumn()) !== 'innodb') { fwrite(STDERR, "Tabela incompatível.\n"); exit(5); }
$eventColumnsBefore = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='dashboard2_consultas_eventos' ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_COLUMN);
if ($eventColumnsBefore === ['id', 'evento_chave', 'usuario_id', 'tipo', 'ocorrido_em_utc']) {
    $pdo->exec('ALTER TABLE dashboard2_consultas_eventos ADD COLUMN evento_origem VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER tipo');
}
$columns = $pdo->query("SELECT COLUMN_NAME, COLUMN_TYPE, DATA_TYPE, CHARACTER_MAXIMUM_LENGTH, COLLATION_NAME, DATETIME_PRECISION, IS_NULLABLE, EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='dashboard2_consultas_eventos' ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_ASSOC);
if (array_column($columns, 'COLUMN_NAME') !== ['id', 'evento_chave', 'usuario_id', 'tipo', 'evento_origem', 'ocorrido_em_utc']
    || strtolower((string) $columns[0]['COLUMN_TYPE']) !== 'bigint unsigned' || strtolower((string) $columns[0]['EXTRA']) !== 'auto_increment'
    || strtolower((string) $columns[1]['DATA_TYPE']) !== 'char' || (int) $columns[1]['CHARACTER_MAXIMUM_LENGTH'] !== 64
    || strtolower((string) $columns[2]['DATA_TYPE']) !== 'varchar' || (int) $columns[2]['CHARACTER_MAXIMUM_LENGTH'] !== 64
    || strtolower((string) $columns[3]['DATA_TYPE']) !== 'varchar' || (int) $columns[3]['CHARACTER_MAXIMUM_LENGTH'] !== 16
    || strtolower((string) $columns[4]['DATA_TYPE']) !== 'varchar' || (int) $columns[4]['CHARACTER_MAXIMUM_LENGTH'] !== 24
    || strtolower((string) $columns[4]['COLLATION_NAME']) !== 'ascii_bin'
    || $columns[4]['IS_NULLABLE'] !== 'YES'
    || array_filter([$columns[1], $columns[2], $columns[3]], static fn (array $column): bool => strtolower((string) $column['COLLATION_NAME']) !== 'ascii_bin')
    || strtolower((string) $columns[5]['DATA_TYPE']) !== 'datetime' || (int) $columns[5]['DATETIME_PRECISION'] !== 6
    || array_filter(array_filter($columns, static fn (array $column): bool => $column['COLUMN_NAME'] !== 'evento_origem'), static fn (array $column): bool => $column['IS_NULLABLE'] !== 'NO')) {
    fwrite(STDERR, "Schema de consultas incompatível.\n"); exit(6);
}
$index = $pdo->query("SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='dashboard2_consultas_eventos' AND INDEX_NAME='idx_dashboard2_consultas_usuario_data' ORDER BY SEQ_IN_INDEX")->fetchAll(PDO::FETCH_COLUMN);
if ($index !== ['usuario_id', 'ocorrido_em_utc']) { fwrite(STDERR, "Índice de consultas incompatível.\n"); exit(7); }
$unique = $pdo->query("SELECT COLUMN_NAME, NON_UNIQUE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='dashboard2_consultas_eventos' AND INDEX_NAME='uq_dashboard2_consultas_evento' ORDER BY SEQ_IN_INDEX")->fetchAll(PDO::FETCH_ASSOC);
if (count($unique) !== 1 || $unique[0]['COLUMN_NAME'] !== 'evento_chave' || (int) $unique[0]['NON_UNIQUE'] !== 0) { fwrite(STDERR, "Chave de idempotência incompatível.\n"); exit(8); }
echo "Schema de eventos de consultas disponível.\n";
