<?php

declare(strict_types=1);

$dsn = getenv('DATAJUD_TEST_DSN') ?: '';
if ($dsn !== 'mysql:host=127.0.0.1;port=3306;dbname=datajud_test;charset=utf8mb4') {
    throw new RuntimeException('Este teste só pode rodar no MariaDB isolado do CI.');
}

$user = getenv('DATAJUD_TEST_USER') ?: 'root';
$password = getenv('DATAJUD_TEST_PASSWORD') ?: '';
$admin = new PDO(
    'mysql:host=127.0.0.1;port=3306;charset=utf8mb4',
    $user,
    $password,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$schema = 'ge_mig_' . bin2hex(random_bytes(6));
$admin->exec('DROP DATABASE IF EXISTS `' . $schema . '`');
$admin->exec(
    'CREATE DATABASE `' . $schema . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
);

$pdo = new PDO(
    'mysql:host=127.0.0.1;port=3306;dbname=' . $schema . ';charset=utf8mb4',
    $user,
    $password,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
require_once dirname(__DIR__, 2) . '/scripts/migrate-gestao-expedicoes.php';

try {
    $pdo->exec('CREATE TABLE `usuarios` (`id_usuario` CHAR(30) NOT NULL PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    $pdo->exec('CREATE TABLE `processos` (`id` CHAR(30) NOT NULL PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    $pdo->exec(
        'CREATE TABLE `alocacoes_regras` (
            `id` VARCHAR(36) NOT NULL PRIMARY KEY
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci'
    );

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
    $fk = $pdo->prepare(
        'SELECT 1 FROM information_schema.TABLE_CONSTRAINTS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = :tabela
           AND CONSTRAINT_NAME = :fk
           AND CONSTRAINT_TYPE = \'FOREIGN KEY\'
         LIMIT 1'
    );
    $fk->execute([
        ':tabela' => 'gestao_expedicoes_regra_etapas',
        ':fk' => 'fk_gestao_expedicoes_regra_etapas_alocacao',
    ]);
    if ($fk->fetchColumn() === false) {
        throw new RuntimeException('A FK de alocação das etapas precisa existir após a migração.');
    }
    $fk->execute([
        ':tabela' => 'gestao_expedicoes_regra_etapas',
        ':fk' => 'fk_gestao_expedicoes_regra_etapas_responsavel',
    ]);
    if ($fk->fetchColumn() === false) {
        throw new RuntimeException('A FK do titular das etapas precisa existir após a migração.');
    }
    $coluna = $pdo->query("SHOW COLUMNS FROM `gestao_expedicoes_regra_etapas` LIKE 'responsavel_id'")->fetch(PDO::FETCH_ASSOC);
    if (!is_array($coluna)) {
        throw new RuntimeException('A coluna responsavel_id precisa existir nas etapas após a migração.');
    }
    $colunaEstadoPai = $pdo->query("SHOW COLUMNS FROM `gestao_expedicoes_regras_tarefas` LIKE 'estado_inicial_tarefa_principal'")->fetch(PDO::FETCH_ASSOC);
    if (!is_array($colunaEstadoPai)) {
        throw new RuntimeException('A coluna estado_inicial_tarefa_principal precisa existir nas regras após a migração.');
    }
    $colunaSituacao = $pdo->query("SHOW COLUMNS FROM `gestao_expedicoes` LIKE 'situacao'")->fetch(PDO::FETCH_ASSOC);
    $tipoSituacao = is_array($colunaSituacao) ? (string) ($colunaSituacao['Type'] ?? '') : '';
    if (!str_contains($tipoSituacao, 'planejada') || !str_contains($tipoSituacao, 'a_fazer') || !str_contains($tipoSituacao, 'pendente')) {
        throw new RuntimeException('A coluna gestao_expedicoes.situacao precisa aceitar planejada, a_fazer e pendente após a migração.');
    }

    $pdo->exec("INSERT INTO `usuarios` (`id_usuario`) VALUES ('USR-00000000000000000000000001')");
    $pdo->exec('DROP TABLE IF EXISTS `gestao_expedicoes_historico`');
    require_once dirname(__DIR__, 2) . '/app/services/GestaoExpedicoesCatalogosService.php';
    $catalogos = new GestaoExpedicoesCatalogosService($pdo);
    $destino = $catalogos->criarDestino('Destino sintético MariaDB', 'USR-00000000000000000000000001', ['ADMIN']);
    if (($destino['nome'] ?? '') !== 'Destino sintético MariaDB') {
        throw new RuntimeException('O cadastro de destino precisa persistir sem a tabela de histórico prévia.');
    }
    if (!gestaoExpedicoesSchemaHasTable($pdo, 'gestao_expedicoes_historico')) {
        throw new RuntimeException('O cadastro precisa recriar gestao_expedicoes_historico quando ela não existe.');
    }
    if ((int) $pdo->query("SELECT COUNT(*) FROM gestao_expedicoes_historico WHERE evento = 'destino_criado'")->fetchColumn() !== 1) {
        throw new RuntimeException('O cadastro de destino precisa auditar após recriar o histórico.');
    }
    gestaoExpedicoesApplyMigrations($pdo);
} finally {
    $admin->exec('DROP DATABASE IF EXISTS `' . $schema . '`');
}

echo "PASS migração da Gestão de Expedições aplicada e idempotente no MariaDB\n";
