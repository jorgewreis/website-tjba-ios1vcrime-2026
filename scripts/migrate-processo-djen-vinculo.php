<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

function verifyDjenBackup(string $home, string $id, string $sha256): void
{
    if (!preg_match('/^vara-[0-9]{8}T[0-9]{6}Z-[a-f0-9]{12}$/D', $id)
        || !preg_match('/^[a-f0-9]{64}$/D', $sha256)) {
        throw new RuntimeException('BACKUP_REFERENCE');
    }
    $dir = rtrim($home, '/').'/.vara-db-backups';
    $file = $dir.'/'.$id.'.sql.gz';
    if (!is_dir($dir) || is_link($dir) || (fileperms($dir) & 0777) !== 0700
        || !is_file($file) || is_link($file) || (fileperms($file) & 0777) !== 0600
        || fileowner($file) !== fileowner($dir) || fileowner($dir) !== fileowner($home)) {
        throw new RuntimeException('BACKUP_PRIVATE_ARTIFACT');
    }
    $modified = filemtime($file);
    if ($modified === false || $modified > time() || $modified < time() - 86400) {
        throw new RuntimeException('BACKUP_FRESHNESS');
    }
    $actual = hash_file('sha256', $file);
    if ($actual === false || !hash_equals($sha256, $actual)) {
        throw new RuntimeException('BACKUP_DIGEST');
    }
}

function djenGrantsAllowSchemaDdl(array $grants, string $database): bool
{
    $targetSchema = strtoupper(str_replace('`', '', $database)).'.*';
    $hasCreate = false;
    $hasAlter = false;
    $hasAll = false;
    $deniedDdl = false;
    foreach ($grants as $grant) {
        $statement = trim((string) $grant);
        if (preg_match('/^REVOKE\s+(.+?)\s+ON\s+(.+?)\s+FROM\s+/i', $statement, $denial)) {
            $scope = strtoupper(str_replace(['`', ' '], '', $denial[2]));
            if ($scope === '*.*' || $scope === $targetSchema) {
                $denied = array_map('trim', explode(',', strtoupper($denial[1])));
                if (in_array('ALL', $denied, true) || in_array('ALL PRIVILEGES', $denied, true)
                    || in_array('CREATE', $denied, true) || in_array('ALTER', $denied, true)) {
                    $deniedDdl = true;
                }
            }
            continue;
        }
        if (!preg_match('/^GRANT\s+(.+?)\s+ON\s+(.+?)\s+TO\s+/i', $statement, $match)) continue;
        $scope = strtoupper(str_replace(['`', ' '], '', $match[2]));
        if ($scope !== '*.*' && $scope !== $targetSchema) continue;
        $privileges = array_map('trim', explode(',', strtoupper($match[1])));
        if (in_array('ALL', $privileges, true) || in_array('ALL PRIVILEGES', $privileges, true)) {
            $hasAll = true;
            continue;
        }
        $hasCreate = $hasCreate || in_array('CREATE', $privileges, true);
        $hasAlter = $hasAlter || in_array('ALTER', $privileges, true);
    }
    return !$deniedDdl && ($hasAll || ($hasCreate && $hasAlter));
}

function assertDjenMigrationPrivileges(PDO $db): void
{
    $database = (string) $db->query('SELECT DATABASE()')->fetchColumn();
    if ($database === '') throw new RuntimeException('MIGRATION_DATABASE');
    $grants = $db->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN);
    if (!djenGrantsAllowSchemaDdl($grants, $database)) {
        throw new RuntimeException('MIGRATION_PRIVILEGES');
    }
}

function migrateProcessoDjenVinculo(PDO $db, string $expectedVersion): void
{
    $version = (string) $db->query('SELECT VERSION()')->fetchColumn();
    if ($version !== $expectedVersion) {
        throw new RuntimeException('DATABASE_VERSION_MISMATCH');
    }
    assertDjenMigrationPrivileges($db);
    $db->exec('SET SESSION lock_wait_timeout = 5');
    $lockName = 'processo_djen_vinculo:'.substr(hash('sha256', (string) $db->query('SELECT DATABASE()')->fetchColumn()), 0, 36);
    $lock = $db->prepare('SELECT GET_LOCK(?, 5)');
    $lock->execute([$lockName]);
    if ((int) $lock->fetchColumn() !== 1) throw new RuntimeException('MIGRATION_LOCK');
    try {
        $processEngine = $db->query("SELECT ENGINE FROM information_schema.TABLES
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='processos' AND TABLE_TYPE='BASE TABLE'")->fetchColumn();
        if ($processEngine !== 'InnoDB') throw new RuntimeException('PROCESS_SCHEMA');
        $type = $db->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='processos' AND COLUMN_NAME='classe_origem'")->fetchColumn();
        if (!in_array($type, ["enum('manual','datajud')", "enum('manual','datajud','djen')"], true)) {
            throw new RuntimeException('CLASS_SOURCE_SCHEMA');
        }
        // Validate an existing table completely before the enum ALTER can run.
        assertDjenLinkTableSchema($db, false);

        if ($type === "enum('manual','datajud')") {
            $db->exec("ALTER TABLE processos MODIFY COLUMN classe_origem
                ENUM('manual','datajud','djen') NULL DEFAULT NULL, ALGORITHM=INSTANT");
        }

        $db->exec("CREATE TABLE IF NOT EXISTS processo_djen_vinculos (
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
        // A coluna legada permanece para compatibilidade com versões em execução.
        // Sem backfill: registros antigos não comprovam a semântica da data.
        $column = $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='processo_djen_vinculos'
              AND COLUMN_NAME='data_disponibilizacao'")->fetchColumn();
        if ((int) $column === 0) {
            $db->exec('ALTER TABLE processo_djen_vinculos ADD COLUMN data_disponibilizacao DATE NULL DEFAULT NULL, ALGORITHM=INSTANT');
        }
        assertDjenLinkTableSchema($db, true);
    } finally {
        $release = $db->prepare('SELECT RELEASE_LOCK(?)');
        $release->execute([$lockName]);
        if ((int) $release->fetchColumn() !== 1) throw new RuntimeException('MIGRATION_UNLOCK');
    }
}

function assertDjenLinkTableSchema(PDO $db, bool $required): void
{
    $table = $db->query("SELECT TABLE_TYPE, ENGINE, TABLE_COLLATION FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='processo_djen_vinculos'")->fetch(PDO::FETCH_ASSOC);
    if ($table === false && !$required) return;
    if (!is_array($table) || $table['TABLE_TYPE'] !== 'BASE TABLE' || $table['ENGINE'] !== 'InnoDB'
        || !str_starts_with((string) $table['TABLE_COLLATION'], 'utf8mb4_')) {
        throw new RuntimeException('DJEN_LINK_SCHEMA');
    }
    $columns = $db->query("SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, EXTRA, COLUMN_KEY, COLUMN_DEFAULT FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='processo_djen_vinculos'")->fetchAll(PDO::FETCH_ASSOC);
    $expected = [
        'id' => ['bigint unsigned', 'NO', 'auto_increment', 'PRI'],
        'processo_id' => ['varchar(80)', 'NO', '', 'MUL'],
        'campo' => ['varchar(16)', 'NO', '', ''], 'valor' => ['varchar(180)', 'NO', '', ''],
        'data_publicacao' => ['date', 'NO', '', ''], 'usuario_id' => ['varchar(80)', 'NO', '', ''],
        'created_at' => ['datetime', 'NO', '', ''],
    ];
    $optional = ['data_disponibilizacao' => ['date', 'YES', '', '']];
    foreach ($columns as $column) {
        $expectedColumn = $expected[$column['COLUMN_NAME']] ?? $optional[$column['COLUMN_NAME']] ?? null;
        $columnType = strtolower((string) $column['COLUMN_TYPE']);
        $columnType = preg_replace('/\b(bigint|int|mediumint|smallint|tinyint)\([0-9]+\)/', '$1', $columnType) ?? $columnType;
        if (!$expectedColumn || $columnType !== $expectedColumn[0]
            || $column['IS_NULLABLE'] !== $expectedColumn[1]
            || strtolower($column['EXTRA']) !== $expectedColumn[2]
            || $column['COLUMN_KEY'] !== $expectedColumn[3]) {
            throw new RuntimeException('DJEN_LINK_SCHEMA');
        }
        if ($column['COLUMN_NAME'] === 'data_disponibilizacao'
            && $column['COLUMN_DEFAULT'] !== null && strtoupper((string) $column['COLUMN_DEFAULT']) !== 'NULL') {
            throw new RuntimeException('DJEN_LINK_SCHEMA');
        }
        unset($expected[$column['COLUMN_NAME']]);
        unset($optional[$column['COLUMN_NAME']]);
    }
    if ($expected !== []) throw new RuntimeException('DJEN_LINK_SCHEMA');
    $indexes = $db->query("SELECT INDEX_NAME, NON_UNIQUE, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS COLUMNS_IN_INDEX
        FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='processo_djen_vinculos'
        GROUP BY INDEX_NAME, NON_UNIQUE")->fetchAll(PDO::FETCH_ASSOC);
    $actualIndexes = [];
    foreach ($indexes as $index) {
        $actualIndexes[$index['INDEX_NAME']] = [(int) $index['NON_UNIQUE'], $index['COLUMNS_IN_INDEX']];
    }
    $expectedIndexes = ['PRIMARY' => [0, 'id'], 'processo_djen_vinculos_processo_idx' => [1, 'processo_id']];
    ksort($actualIndexes);
    ksort($expectedIndexes);
    if ($actualIndexes !== $expectedIndexes) {
        throw new RuntimeException('DJEN_LINK_SCHEMA');
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    if (($argv[1] ?? '') === '--apply-isolated') {
        try {
            $socket = (string) ($argv[2] ?? '');
            $schema = (string) ($argv[3] ?? '');
            $version = (string) ($argv[4] ?? '');
            if (!preg_match('#^/tmp/vara-restore\.[A-Za-z0-9]+/m\.sock$#D', $socket)
                || !preg_match('/^[a-zA-Z0-9_][a-zA-Z0-9_-]{0,63}$/D', $schema)
                || !preg_match('/^[0-9]+\.[0-9]+\.[0-9]+(?:[-+][A-Za-z0-9._-]+)?$/D', $version)) {
                throw new RuntimeException('ISOLATED_ARGUMENTS');
            }
            $db = new PDO('mysql:unix_socket='.$socket.';dbname='.$schema.';charset=utf8mb4', 'root', '', [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
            migrateProcessoDjenVinculo($db, $version);
            fwrite(STDOUT, "MIGRACAO DJEN ISOLADA OK\n");
        } catch (Throwable $e) {
            fwrite(STDERR, "MIGRACAO DJEN ISOLADA NAO CONFIRMADA\n");
            exit(1);
        }
        exit(0);
    }
    if (($argv[1] ?? '') !== '--apply' || !is_file(getcwd().'/.env')
        || ($argv[5] ?? '') !== '--restore-confirmed') {
        fwrite(STDERR, "Use --apply ID SHA256 VERSION --restore-confirmed after an isolated restore of that backup.\n");
        exit(1);
    }
    try {
        $version = (string) ($argv[4] ?? '');
        if (!preg_match('/^[0-9]+\.[0-9]+\.[0-9]+(?:[-+][A-Za-z0-9._-]+)?$/D', $version)) {
            throw new RuntimeException('DATABASE_VERSION_REFERENCE');
        }
        $home = realpath((string) getenv('HOME'));
        $root = realpath((string) getcwd());
        if (!$home || !$root || $home === $root || str_starts_with($home.'/', $root.'/')) {
            throw new RuntimeException('HOME_PATH');
        }
        verifyDjenBackup($home, (string) ($argv[2] ?? ''), (string) ($argv[3] ?? ''));
        require_once $root.'/app/helpers/Conection.php';
        migrateProcessoDjenVinculo(Conection::getInstance()->getConnection(), $version);
        fwrite(STDOUT, "OK processo_djen_vinculos e classe_origem verificados.\n");
    } catch (Throwable $e) {
        $gate = str_starts_with($e->getMessage(), 'BACKUP_') || in_array($e->getMessage(), [
            'DATABASE_VERSION_REFERENCE', 'DATABASE_VERSION_MISMATCH', 'HOME_PATH', 'MIGRATION_PRIVILEGES',
        ], true);
        fwrite(STDERR, $gate ? 'Migração bloqueada antes do DDL: '.$e->getMessage()."\n"
            : "Migração DJEN não confirmada; validar esquema antes de repetir.\n");
        exit(1);
    }
}
