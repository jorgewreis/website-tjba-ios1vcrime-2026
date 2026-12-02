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
    '20261201_415_create_gestao_expedicoes_historico.sql',
    '20261201_407_create_gestao_expedicoes_regra_etapas.sql',
    '20261201_410_create_gestao_expedicoes_regras_tarefas.sql',
    '20261201_413_create_gestao_expedicoes.sql',
    '20261201_414_create_gestao_expedicoes_tarefas.sql',
    '20261201_416_add_gestao_expedicoes_query_indexes.sql',
    '20261202_417_gestao_expedicoes_estados_iniciais.sql',
    '20261202_418_gestao_expedicoes_titular_etapa.sql',
    '20261202_419_gestao_expedicoes_estado_inicial_tarefa_pai.sql',
    '20261202_420_gestao_expedicoes_default_a_fazer_tarefa_pai.sql',
    '20261202_421_gestao_expedicoes_tipos_tarefa_categorias.sql',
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

foreach ([
    '20261201_407_create_gestao_expedicoes_regra_etapas.sql',
    '20261201_410_create_gestao_expedicoes_regras_tarefas.sql',
    '20261201_413_create_gestao_expedicoes.sql',
    '20261201_414_create_gestao_expedicoes_tarefas.sql',
    '20261201_415_create_gestao_expedicoes_historico.sql',
] as $file) {
    $statements = gestaoExpedicoesSqlStatements((string) file_get_contents($root . '/database/migrations/' . $file));
    $temCreate = false;
    $temAlterFk = false;
    foreach ($statements as $statement) {
        if (str_starts_with($statement, 'CREATE TABLE')) {
            $temCreate = true;
            if (str_contains($statement, 'CONSTRAINT')) {
                throw new RuntimeException($file . ' não pode declarar CONSTRAINT no CREATE TABLE.');
            }
        }
        if (str_starts_with($statement, 'ALTER TABLE') && str_contains($statement, 'FOREIGN KEY')) {
            $temAlterFk = true;
        }
    }
    if (!$temCreate || !$temAlterFk) {
        throw new RuntimeException($file . ' precisa criar a tabela e só depois as FKs.');
    }
}
$bootstrap = (string) file_get_contents($root . '/public/api/gestao-expedicoes/_bootstrap.php');
if (
    !str_contains($bootstrap, '1146')
    || !str_contains($bootstrap, 'GestaoExpedicoesHistoricoSchema::MENSAGEM_INDISPONIVEL')
    || !str_contains($bootstrap, 'RuntimeException')
) {
    throw new RuntimeException('A API precisa explicar quando a tabela da Gestão de Expedições ainda não existe.');
}
$runner = (string) file_get_contents($root . '/scripts/migrate-gestao-expedicoes.php');
if (
    !str_contains($runner, 'errno: 121')
    || !str_contains($runner, '1005')
    || !str_contains($runner, '3780')
    || !str_contains($runner, 'gestaoExpedicoesAlinharColunaFk')
) {
    throw new RuntimeException('O runner precisa alinhar FKs e ignorar 1005/121 e 3780 no ALTER TABLE.');
}

echo "PASS runner classifica e ordena as migrações da Gestão de Expedições\n";
