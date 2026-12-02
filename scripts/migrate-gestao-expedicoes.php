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
        $root . '/20261202_417_gestao_expedicoes_estados_iniciais.sql',
        $root . '/20261202_418_gestao_expedicoes_titular_etapa.sql',
        $root . '/20261202_419_gestao_expedicoes_estado_inicial_tarefa_pai.sql',
        $root . '/20261202_420_gestao_expedicoes_default_a_fazer_tarefa_pai.sql',
        $root . '/20261202_421_gestao_expedicoes_tipos_tarefa_categorias.sql',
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
    if (preg_match('/^\s*ALTER\s+TABLE\s*`([A-Za-z0-9_]+)`/i', $statement, $tabela) === 1
        && preg_match_all(
            '/FOREIGN KEY\s*\(`([A-Za-z0-9_]+)`\)\s*REFERENCES\s*`([A-Za-z0-9_]+)`\s*\(`([A-Za-z0-9_]+)`\)/i',
            $statement,
            $fks,
            PREG_SET_ORDER
        ) > 0
    ) {
        foreach ($fks as $fk) {
            gestaoExpedicoesAlinharColunaFk($pdo, $tabela[1], $fk[1], $fk[2], $fk[3]);
        }
    }

    try {
        $pdo->exec($statement);
    } catch (PDOException $exception) {
        $code = (int) ($exception->errorInfo[1] ?? 0);
        if (in_array($code, [1050, 1060, 1061, 1062, 1022, 1826, 1359], true)) {
            return;
        }
        $isAlter = preg_match('/^\s*ALTER\s+TABLE\b/i', $statement) === 1;
        // MariaDB empacota FK duplicada em ALTER como 1005 + errno 121.
        if (
            $isAlter
            && $code === 1005
            && str_contains($exception->getMessage(), 'errno: 121')
        ) {
            return;
        }
        // Produção: alocacoes_regras.id pode ser VARCHAR/collation diferente do CHAR(30) do módulo.
        if ($isAlter && $code === 3780) {
            return;
        }
        throw $exception;
    }
}

function gestaoExpedicoesAlinharColunaFk(
    PDO $pdo,
    string $tabelaFilha,
    string $colunaFilha,
    string $tabelaPai,
    string $colunaPai
): void {
    $pai = gestaoExpedicoesColumnMeta($pdo, $tabelaPai, $colunaPai);
    $filha = gestaoExpedicoesColumnMeta($pdo, $tabelaFilha, $colunaFilha);
    if ($pai === null || $filha === null) {
        return;
    }
    if (!gestaoExpedicoesColunaEhTexto($pai['COLUMN_TYPE']) || !gestaoExpedicoesColunaEhTexto($filha['COLUMN_TYPE'])) {
        return;
    }
    if (
        $pai['COLUMN_TYPE'] === $filha['COLUMN_TYPE']
        && $pai['CHARACTER_SET_NAME'] === $filha['CHARACTER_SET_NAME']
        && $pai['COLLATION_NAME'] === $filha['COLLATION_NAME']
    ) {
        return;
    }

    $charset = is_string($pai['CHARACTER_SET_NAME']) && $pai['CHARACTER_SET_NAME'] !== ''
        ? ' CHARACTER SET `' . str_replace('`', '', $pai['CHARACTER_SET_NAME']) . '`'
        : '';
    $collate = is_string($pai['COLLATION_NAME']) && $pai['COLLATION_NAME'] !== ''
        ? ' COLLATE `' . str_replace('`', '', $pai['COLLATION_NAME']) . '`'
        : '';
    $nulo = $filha['IS_NULLABLE'] === 'YES' ? 'NULL' : 'NOT NULL';
    $pdo->exec(
        'ALTER TABLE `' . $tabelaFilha . '` MODIFY `' . $colunaFilha . '` '
        . $pai['COLUMN_TYPE'] . $charset . $collate . ' ' . $nulo
    );
}

function gestaoExpedicoesColunaEhTexto(string $columnType): bool
{
    $tipo = strtolower($columnType);

    return str_contains($tipo, 'char') || str_contains($tipo, 'text') || str_contains($tipo, 'enum');
}

/** @return array{COLUMN_TYPE:string,CHARACTER_SET_NAME:?string,COLLATION_NAME:?string,IS_NULLABLE:string}|null */
function gestaoExpedicoesColumnMeta(PDO $pdo, string $table, string $column): ?array
{
    $statement = $pdo->prepare(
        'SELECT COLUMN_TYPE, CHARACTER_SET_NAME, COLLATION_NAME, IS_NULLABLE
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :tabela AND COLUMN_NAME = :coluna
         LIMIT 1'
    );
    $statement->execute([':tabela' => $table, ':coluna' => $column]);
    $row = $statement->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row) || !isset($row['COLUMN_TYPE'])) {
        return null;
    }

    return [
        'COLUMN_TYPE' => (string) $row['COLUMN_TYPE'],
        'CHARACTER_SET_NAME' => $row['CHARACTER_SET_NAME'] === null ? null : (string) $row['CHARACTER_SET_NAME'],
        'COLLATION_NAME' => $row['COLLATION_NAME'] === null ? null : (string) $row['COLLATION_NAME'],
        'IS_NULLABLE' => (string) $row['IS_NULLABLE'],
    ];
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
