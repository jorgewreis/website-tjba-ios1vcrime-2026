<?php

declare(strict_types=1);

$dsn = getenv('DATAJUD_TEST_DSN') ?: '';
if ($dsn !== 'mysql:host=127.0.0.1;port=3306;dbname=datajud_test;charset=utf8mb4') {
    throw new RuntimeException('Este teste só pode rodar no MariaDB isolado do CI.');
}

$pdo = new PDO(
    $dsn,
    getenv('DATAJUD_TEST_USER') ?: 'root',
    getenv('DATAJUD_TEST_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
require_once dirname(__DIR__, 2) . '/scripts/migrate-gestao-expedicoes.php';

$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach ([
    'gestao_expedicoes_tarefas',
    'gestao_expedicoes',
    'gestao_expedicoes_historico',
    'gestao_expedicoes_regra_etapas',
    'gestao_expedicoes_regras_tarefas',
    'gestao_expedicoes_verbos',
    'gestao_expedicoes_tipos_tarefa',
    'gestao_expedicoes_categorias',
    'gestao_expedicoes_destinos',
    'gestao_expedicoes_meios',
] as $tabela) {
    $pdo->exec('DROP TABLE IF EXISTS `' . $tabela . '`');
}
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

$pdo->exec('CREATE TABLE IF NOT EXISTS `usuarios` (`id_usuario` CHAR(30) NOT NULL PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
$pdo->exec('CREATE TABLE IF NOT EXISTS `processos` (`id` CHAR(30) NOT NULL PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
$pdo->exec('CREATE TABLE IF NOT EXISTS `alocacoes_regras` (`id` CHAR(30) NOT NULL PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

gestaoExpedicoesApplyMigrations($pdo);
gestaoExpedicoesApplyMigrations($pdo);

$tabelas = [
    'gestao_expedicoes_verbos',
    'gestao_expedicoes_categorias',
    'gestao_expedicoes_tipos_tarefa',
    'gestao_expedicoes_destinos',
    'gestao_expedicoes_meios',
    'gestao_expedicoes_regras_tarefas',
    'gestao_expedicoes_regra_etapas',
    'gestao_expedicoes',
    'gestao_expedicoes_tarefas',
    'gestao_expedicoes_historico',
];
foreach ($tabelas as $tabela) {
    if (!gestaoExpedicoesSchemaHasTable($pdo, $tabela)) {
        throw new RuntimeException('Tabela ausente após a migração: ' . $tabela);
    }
}

$destinos = (int) $pdo->query('SELECT COUNT(*) FROM gestao_expedicoes_destinos')->fetchColumn();
$meios = (int) $pdo->query('SELECT COUNT(*) FROM gestao_expedicoes_meios')->fetchColumn();
$verbos = (int) $pdo->query('SELECT COUNT(*) FROM gestao_expedicoes_verbos')->fetchColumn();
if ($destinos !== 6 || $meios !== 6 || $verbos !== 4) {
    throw new RuntimeException('Seeds determinísticos ausentes após a migração.');
}
if ((int) $pdo->query("SELECT COUNT(*) FROM gestao_expedicoes_destinos WHERE nome = 'Outro'")->fetchColumn() !== 0) {
    throw new RuntimeException('Outro não pode ser semeado no catálogo de destinos.');
}

$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach (array_reverse($tabelas) as $tabela) {
    $pdo->exec('DROP TABLE IF EXISTS `' . $tabela . '`');
}
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

echo "PASS migração da Gestão de Expedições aplicada e idempotente no MariaDB\n";
