<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2).'/scripts/migrate-processo-djen-vinculo.php';

$dsn = (string) getenv('DATAJUD_TEST_DSN');
$user = (string) getenv('DATAJUD_TEST_USER');
$password = (string) getenv('DATAJUD_TEST_PASSWORD');
if ($dsn === '' || $user === '') {
    fwrite(STDERR, "Missing isolated MariaDB test connection\n");
    exit(1);
}
$server = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'djen_migration_'.bin2hex(random_bytes(6));
$quotedSchema = '`'.$schema.'`';
$server->exec("CREATE DATABASE $quotedSchema CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
try {
    $db = new PDO(str_replace('dbname=datajud_test', 'dbname='.$schema, $dsn), $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $db->exec("CREATE TABLE processos (
        id VARCHAR(80) NOT NULL PRIMARY KEY,
        classe_origem ENUM('manual','datajud') NULL DEFAULT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE processo_djen_vinculos (
        id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
        processo_id VARCHAR(80) NOT NULL,
        campo VARCHAR(16) NOT NULL,
        valor VARCHAR(180) NOT NULL,
        data_publicacao DATE NOT NULL,
        usuario_id VARCHAR(80) NOT NULL,
        created_at DATETIME NOT NULL,
        INDEX processo_djen_vinculos_processo_idx (processo_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $version = (string) $db->query('SELECT VERSION()')->fetchColumn();
    try {
        migrateProcessoDjenVinculo($db, $version);
        throw new RuntimeException('Incompatible table was accepted');
    } catch (RuntimeException $e) {
        if ($e->getMessage() !== 'DJEN_LINK_SCHEMA') throw $e;
    }
    $enumBefore = (string) $db->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='processos' AND COLUMN_NAME='classe_origem'")->fetchColumn();
    if ($enumBefore !== "enum('manual','datajud')") {
        throw new RuntimeException('Enum changed before incompatible table was rejected');
    }

    $db->exec('DROP TABLE processo_djen_vinculos');
    $db->exec("ALTER TABLE processos MODIFY COLUMN classe_origem
        ENUM('manual','datajud','djen') NULL DEFAULT NULL");
    $db->exec("CREATE TABLE processo_djen_vinculos (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        processo_id VARCHAR(80) NOT NULL,
        campo VARCHAR(16) NOT NULL,
        valor VARCHAR(180) NOT NULL,
        data_publicacao DATE NOT NULL,
        usuario_id VARCHAR(80) NOT NULL,
        created_at DATETIME NOT NULL,
        INDEX processo_djen_vinculos_processo_idx (processo_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    assertDjenLinkTableSchema($db, true);
    migrateProcessoDjenVinculo($db, $version);
    echo "DJEN migration schema guard on MariaDB: PASS\n";
} finally {
    $server->exec("DROP DATABASE IF EXISTS $quotedSchema");
}
