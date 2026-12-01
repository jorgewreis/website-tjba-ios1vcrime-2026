<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(1);
}

$manifest = require __DIR__ . '/schema-migrate-manifest.php';
$deployed = $manifest['deployed'] ?? [];
if (!is_array($deployed) || $deployed === [] || !in_array('--apply-deployed', $argv, true) || count($argv) !== 2) {
    fwrite(STDERR, "Uso: php scripts/schema-migrate.php --apply-deployed\n");
    exit(2);
}

require_once __DIR__ . '/../app/helpers/Conection.php';
$pdo = Conection::getInstance()->getConnection();
$pdo->exec(
    'CREATE TABLE IF NOT EXISTS schema_migrations (
        filename VARCHAR(180) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        checksum CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        applied_at_utc DATETIME(6) NOT NULL,
        PRIMARY KEY (filename, checksum)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
);

$select = $pdo->prepare('SELECT 1 FROM schema_migrations WHERE filename = ? AND checksum = ?');
$insert = $pdo->prepare('INSERT INTO schema_migrations (filename, checksum, applied_at_utc) VALUES (?, ?, UTC_TIMESTAMP(6))');

foreach ($deployed as $filename) {
    if (!is_string($filename) || preg_match('/^migrate-[a-z0-9-]+\.php$/', $filename) !== 1) {
        fwrite(STDERR, "Nome de migração recusado.\n");
        exit(1);
    }
    $path = __DIR__ . '/' . $filename;
    if (!is_file($path)) {
        continue;
    }
    $checksum = hash_file('sha256', $path);
    if (!is_string($checksum) || preg_match('/^[a-f0-9]{64}$/', $checksum) !== 1) {
        fwrite(STDERR, "Checksum inválido para {$filename}.\n");
        exit(1);
    }
    $select->execute([$filename, $checksum]);
    if ($select->fetchColumn() !== false) {
        echo "Migração já registrada: {$filename}\n";
        continue;
    }
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($path);
    passthru($command, $exitCode);
    if ($exitCode !== 0) {
        fwrite(STDERR, "Migração falhou: {$filename}\n");
        exit(1);
    }
    $insert->execute([$filename, $checksum]);
    echo "Migração registrada: {$filename}\n";
}
