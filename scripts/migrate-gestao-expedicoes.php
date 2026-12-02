<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

/**
 * Aplica as migrações SQL da Gestão de Expedições (REI-407 a REI-416)
 * na ordem exigida pelas FKs. Idempotente para o runner de produção.
 */
function gestaoExpedicoesMigrationFiles(): array
{
    $root = dirname(__DIR__) . '/database/migrations';

    return [
        $root . '/20261201_408_create_gestao_expedicoes_categorias_tipos.sql',
        $root . '/20261201_411_create_gestao_expedicoes_verbos.sql',
        $root . '/20261201_409_create_gestao_expedicoes_destinos_meios.sql',
        $root . '/20261201_415_create_gestao_expedicoes_historico.sql',
        $root . '/20261201_407_create_gestao_expedicoes_regra_etapas.sql',
        $root . '/20261201_410_create_gestao_expedicoes_regras_tarefas.sql',
        $root . '/20261201_413_create_gestao_expedicoes.sql',
        $root . '/20261201_414_create_gestao_expedicoes_tarefas.sql',
        $root . '/20261201_416_add_gestao_expedicoes_query_indexes.sql',
    ];
}

function gestaoExpedicoesApplyMigrations(PDO $pdo): void
{
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver !== 'mysql') {
        throw new RuntimeException('A migração da Gestão de Expedições exige MySQL/MariaDB.');
    }

    foreach (['alocacoes_regras', 'processos', 'usuarios'] as $dependencia) {
        if (!gestaoExpedicoesSchemaHasTable($pdo, $dependencia)) {
            throw new RuntimeException('Dependência ausente para a Gestão de Expedições: ' . $dependencia);
        }
    }

    foreach (gestaoExpedicoesMigrationFiles() as $path) {
        if (!is_readable($path)) {
            throw new RuntimeException('Arquivo de migração ausente: ' . basename($path));
        }
        foreach (gestaoExpedicoesSqlStatements((string) file_get_contents($path)) as $statement) {
            gestaoExpedicoesExecIgnorandoDuplicidade($pdo, $statement);
        }
    }
}

/** @return list<string> */
function gestaoExpedicoesSqlStatements(string $sql): array
{
    $sql = preg_replace('/--[^\r\n]*/', '', $sql) ?? $sql;
    $sql = preg_replace('/\/\*.*?\*\//s', '', $sql) ?? $sql;
    $parts = preg_split('/;\s*(?:\r\n|\n|$)/', $sql) ?: [];
    $statements = [];
    foreach ($parts as $part) {
        $part = trim($part);
        if ($part !== '') {
            $statements[] = $part;
        }
    }

    return $statements;
}

function gestaoExpedicoesExecIgnorandoDuplicidade(PDO $pdo, string $statement): void
{
    try {
        $pdo->exec($statement);
    } catch (PDOException $exception) {
        $code = (int) ($exception->errorInfo[1] ?? 0);
        if (in_array($code, [1050, 1060, 1061, 1062, 1022, 1826, 1359], true)) {
            return;
        }
        // MariaDB empacota FK duplicada em ALTER como 1005 + errno 121.
        if (
            $code === 1005
            && str_contains($exception->getMessage(), 'errno: 121')
            && preg_match('/^\s*ALTER\s+TABLE\b/i', $statement) === 1
        ) {
            return;
        }
        throw $exception;
    }
}

function gestaoExpedicoesSchemaHasTable(PDO $pdo, string $table): bool
{
    $statement = $pdo->prepare(
        'SELECT 1 FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :tabela LIMIT 1'
    );
    $statement->execute([':tabela' => $table]);

    return $statement->fetchColumn() !== false;
}

$executed = isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__);
if ($executed) {
    require_once dirname(__DIR__) . '/app/helpers/Conection.php';
    gestaoExpedicoesApplyMigrations(Conection::getInstance()->getConnection());
    fwrite(STDOUT, "Migração da Gestão de Expedições aplicada.\n");
}
