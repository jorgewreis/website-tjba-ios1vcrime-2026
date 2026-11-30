<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

require_once dirname(__DIR__) . '/app/helpers/Conection.php';
$pdo = Conection::getInstance()->getConnection();
$sql = file_get_contents(dirname(__DIR__) . '/database/migrations/20261130_create_oficios_cartorio_fluxos.sql');
if (!is_string($sql) || trim($sql) === '') {
    throw new RuntimeException('Migração de fluxos de Ofícios não encontrada ou vazia.');
}
$pdo->exec($sql);
$check = $pdo->query("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'oficios_cartorio_fluxos'");
if ($check->fetchColumn() === false) {
    throw new RuntimeException('Não foi possível confirmar a tabela de exceções de fluxo dos Ofícios.');
}
fwrite(STDOUT, "Configuração de exceções de fluxo dos Ofícios disponível.\n");
