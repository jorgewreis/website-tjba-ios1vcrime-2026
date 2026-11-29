<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

$projectRoot = getenv('TASK_MOVEMENTS_PROJECT_ROOT') ?: dirname(__DIR__);
$migrationPath = getenv('TASK_MOVEMENTS_MIGRATION_SQL')
    ?: $projectRoot . '/database/migrations/20261129_create_tarefa_movimentacoes.sql';
require_once $projectRoot . '/app/helpers/Conection.php';
$sql = file_get_contents($migrationPath);
if ($sql === false || trim($sql) === '') {
    fwrite(STDERR, "Migration da trilha de movimentações indisponível.\n");
    exit(1);
}

try {
    $pdo = Conection::getInstance()->getConnection();
    $pdo->exec($sql);
    $requiredColumns = [
        'id', 'entidade_tipo', 'entidade_id', 'subtarefa_id', 'evento', 'etapa',
        'status_anterior', 'status_novo', 'usuario_id', 'responsavel_usuario_id',
        'processo_id', 'ocorrido_em_utc', 'expires_at_utc', 'chave_idempotencia',
    ];
    $columnQuery = $pdo->prepare(
        'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
    );
    $columnQuery->execute(['tarefa_movimentacoes']);
    $columns = $columnQuery->fetchAll(PDO::FETCH_COLUMN);
    $missingColumns = array_diff($requiredColumns, $columns);
    if ($missingColumns !== []) {
        throw new RuntimeException('Schema da trilha de movimentações incompleto.');
    }
    $table = $pdo->prepare(
        'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
    );
    $table->execute(['tarefa_movimentacoes']);
    if (strtoupper((string) $table->fetchColumn()) !== 'INNODB') {
        throw new RuntimeException('A trilha de movimentações precisa usar InnoDB.');
    }
    $indexQuery = $pdo->prepare(
        'SELECT DISTINCT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
    );
    $indexQuery->execute(['tarefa_movimentacoes']);
    $indexes = $indexQuery->fetchAll(PDO::FETCH_COLUMN);
    foreach ([
        'uq_tarefa_movimentacoes_idempotencia', 'idx_tarefa_movimentacoes_entidade',
        'idx_tarefa_movimentacoes_evento_etapa', 'idx_tarefa_movimentacoes_usuario',
        'idx_tarefa_movimentacoes_responsavel', 'idx_tarefa_movimentacoes_processo',
        'idx_tarefa_movimentacoes_expira',
    ] as $requiredIndex) {
        if (!in_array($requiredIndex, $indexes, true)) {
            throw new RuntimeException('Índice da trilha de movimentações ausente.');
        }
    }
    if (getenv('TASK_MOVEMENTS_SKIP_COVERAGE') !== '1') {
        $coverage = $pdo->prepare(
            'INSERT IGNORE INTO dashboard2_metric_coverage (metric_key, coverage_started_at_utc) VALUES (?, UTC_TIMESTAMP(6))'
        );
        $coverage->execute(['tarefa_movimentacoes']);
        $coverageCheck = $pdo->prepare(
            'SELECT coverage_started_at_utc FROM dashboard2_metric_coverage WHERE metric_key = ? LIMIT 1'
        );
        $coverageCheck->execute(['tarefa_movimentacoes']);
        if ($coverageCheck->fetchColumn() === false) {
            throw new RuntimeException('Marco de cobertura da trilha não foi registrado.');
        }
    }
    echo "Trilha de movimentações de tarefas disponível (sem carga retroativa).\n";
} catch (Throwable $exception) {
    error_log('Falha ao preparar a trilha de movimentações de tarefas: ' . $exception->getMessage());
    fwrite(STDERR, "Falha ao preparar a trilha de movimentações de tarefas.\n");
    exit(1);
}
