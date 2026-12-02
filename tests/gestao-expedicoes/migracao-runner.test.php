<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
require_once $root . '/scripts/migrate-gestao-expedicoes.php';

$manifest = require $root . '/scripts/schema-migrate-manifest.php';
if (!in_array('migrate-gestao-expedicoes.php', $manifest['deployed'], true)) {
    throw new RuntimeException('A migração da Gestão de Expedições precisa estar no grupo deployed.');
}

$files = gestaoExpedicoesMigrationFiles();
$expected = [
    '20261201_408_create_gestao_expedicoes_categorias_tipos.sql',
    '20261201_411_create_gestao_expedicoes_verbos.sql',
    '20261201_409_create_gestao_expedicoes_destinos_meios.sql',
    '20261201_407_create_gestao_expedicoes_regra_etapas.sql',
    '20261201_410_create_gestao_expedicoes_regras_tarefas.sql',
    '20261201_415_create_gestao_expedicoes_historico.sql',
    '20261201_413_create_gestao_expedicoes.sql',
    '20261201_414_create_gestao_expedicoes_tarefas.sql',
    '20261201_416_add_gestao_expedicoes_query_indexes.sql',
];
$actual = array_map('basename', $files);
if ($actual !== $expected) {
    throw new RuntimeException('Ordem das migrações da Gestão de Expedições divergente.');
}
foreach ($files as $path) {
    if (!is_readable($path)) {
        throw new RuntimeException('Arquivo ausente: ' . basename($path));
    }
}

$historico = (string) file_get_contents($root . '/database/migrations/20261201_415_create_gestao_expedicoes_historico.sql');
$statements = gestaoExpedicoesSqlStatements($historico);
if (count($statements) < 3) {
    throw new RuntimeException('O histórico precisa aplicar tabela e os dois gatilhos append-only.');
}

$etapas = gestaoExpedicoesSqlStatements(
    (string) file_get_contents($root . '/database/migrations/20261201_407_create_gestao_expedicoes_regra_etapas.sql')
);
if (count($etapas) < 2 || !str_starts_with($etapas[1], 'ALTER TABLE')) {
    throw new RuntimeException('REI-407 precisa criar a tabela e só depois a FK de alocação.');
}
$runner = (string) file_get_contents($root . '/scripts/migrate-gestao-expedicoes.php');
if (!str_contains($runner, 'errno: 121') || !str_contains($runner, '1005') || !str_contains($runner, 'ALTER\\s+TABLE')) {
    throw new RuntimeException('O runner precisa ignorar 1005/121 na reaplicação de ALTER TABLE.');
}

echo "PASS runner classifica e ordena as migrações da Gestão de Expedições\n";
