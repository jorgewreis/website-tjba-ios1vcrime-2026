<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
$projectRoot = getenv('TASK_MOVEMENTS_PROJECT_ROOT') ?: dirname(__DIR__);
require_once $projectRoot . '/app/helpers/Conection.php';

try {
    $pdo = Conection::getInstance()->getConnection();
    $columnExists = static function (string $table, string $column) use ($pdo): bool {
        $stmt = $pdo->prepare('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=? LIMIT 1');
        $stmt->execute([$table, $column]);
        return $stmt->fetchColumn() !== false;
    };
    $tableExists = static function (string $table) use ($pdo): bool {
        $stmt = $pdo->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? LIMIT 1');
        $stmt->execute([$table]);
        return $stmt->fetchColumn() !== false;
    };
    if (!$tableExists('tarefa_movimentacoes')) throw new RuntimeException('A trilha base precisa ser instalada antes desta migração.');

    foreach ([
        'responsavel_anterior_usuario_id' => 'VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL AFTER responsavel_usuario_id',
        'origem_alocacao' => 'VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER processo_id',
        'regra_alocacao' => 'VARCHAR(120) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER origem_alocacao',
    ] as $name => $definition) {
        if (!$columnExists('tarefa_movimentacoes', $name)) $pdo->exec("ALTER TABLE tarefa_movimentacoes ADD COLUMN `{$name}` {$definition}, ALGORITHM=INSTANT");
    }

    $constraint = $pdo->prepare('SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_NAME=? LIMIT 1');
    $constraint->execute(['chk_tarefa_movimentacoes_entidade']);
    $existingClause = $constraint->fetchColumn();
    $clause = is_string($existingClause) ? strtolower($existingClause) : '';
    if ($existingClause === false) {
        $pdo->exec("ALTER TABLE tarefa_movimentacoes ADD CONSTRAINT chk_tarefa_movimentacoes_entidade CHECK (entidade_tipo IN ('carta_expedida','carta_recebida','guia','oficio_cartorio','oficio_gabinete','edital','audiencia','monitoramento_eletronico','cejusc_registro'))");
    } elseif (!str_contains($clause, 'cejusc_registro')) {
        $pdo->exec("ALTER TABLE tarefa_movimentacoes DROP CHECK chk_tarefa_movimentacoes_entidade, ADD CONSTRAINT chk_tarefa_movimentacoes_entidade CHECK (entidade_tipo IN ('carta_expedida','carta_recebida','guia','oficio_cartorio','oficio_gabinete','edital','audiencia','monitoramento_eletronico','cejusc_registro'))");
    }

    if ($tableExists('cejusc_registros') && !$columnExists('cejusc_registros', 'processo_id')) {
        $pdo->exec('ALTER TABLE cejusc_registros ADD COLUMN processo_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL AFTER numero_processo, ALGORITHM=INSTANT');
    }
    foreach (['responsavel_anterior_usuario_id','origem_alocacao','regra_alocacao'] as $column) {
        if (!$columnExists('tarefa_movimentacoes', $column)) throw new RuntimeException('Schema de contexto de alocação incompleto.');
    }
    echo "Contexto de alocação e vínculo CEJUSC disponíveis (sem backfill).\n";
} catch (Throwable $error) {
    error_log('Falha ao preparar contexto de alocação da trilha: ' . $error->getMessage());
    fwrite(STDERR, "Falha ao preparar contexto de alocação da trilha.\n");
    exit(1);
}
