<?php

declare(strict_types=1);

$dsn = getenv('DATAJUD_TEST_DSN') ?: '';
if ($dsn !== 'mysql:host=127.0.0.1;port=3306;dbname=datajud_test;charset=utf8mb4') {
    throw new RuntimeException('Este teste só pode rodar no MariaDB isolado do CI.');
}

$user = getenv('DATAJUD_TEST_USER') ?: 'root';
$password = getenv('DATAJUD_TEST_PASSWORD') ?: '';
$opcoes = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
$admin = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', $user, $password, $opcoes);
$schema = 'pfl_quar_' . bin2hex(random_bytes(6));
$admin->exec('CREATE DATABASE `' . $schema . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');

require_once dirname(__DIR__, 2) . '/scripts/migrate-paginas-fokus-law-quarentena.php';

$conferir = static function (bool $condicao, string $mensagem): void {
    if (!$condicao) {
        throw new RuntimeException($mensagem);
    }
};

try {
    $pdo = new PDO('mysql:host=127.0.0.1;port=3306;dbname=' . $schema . ';charset=utf8mb4', $user, $password, $opcoes);
    $listar = static fn (): array => $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);

    $conferir(paginasFokusLawQuarentena($pdo) === 0, 'Banco sem o módulo não deve renomear nada.');

    foreach (paginasFokusLawQuarentenaTabelas() as $tabela) {
        $pdo->exec("CREATE TABLE `{$tabela}` (id INT PRIMARY KEY) ENGINE=InnoDB");
        $pdo->exec("INSERT INTO `{$tabela}` VALUES (1)");
    }
    $pdo->exec('CREATE TABLE filha (categoria INT, FOREIGN KEY (categoria) REFERENCES editais (id)) ENGINE=InnoDB');

    $conferir(paginasFokusLawQuarentena($pdo) === 11, 'Deveria renomear as 11 tabelas.');
    $conferir(paginasFokusLawQuarentena($pdo) === 0, 'A reaplicação não deve alterar nada.');
    foreach (paginasFokusLawQuarentenaTabelas() as $tabela) {
        $conferir(!in_array($tabela, $listar(), true), "Nome antigo permanece: {$tabela}");
        $conferir((int) $pdo->query("SELECT COUNT(*) FROM `quarentena_{$tabela}`")->fetchColumn() === 1, "Dados perdidos: {$tabela}");
    }

    $conferir(paginasFokusLawQuarentena($pdo, true) === 11, 'A reversão deveria restaurar as 11 tabelas.');
    foreach (paginasFokusLawQuarentenaTabelas() as $tabela) {
        $conferir((int) $pdo->query("SELECT COUNT(*) FROM `{$tabela}`")->fetchColumn() === 1, "Reversão incompleta: {$tabela}");
    }

    $pdo->exec('CREATE TABLE quarentena_editais (id INT) ENGINE=InnoDB');
    $antes = $listar();
    try {
        paginasFokusLawQuarentena($pdo);
        $conferir(false, 'Conflito de nomes deveria falhar.');
    } catch (RuntimeException $exception) {
        $conferir(str_contains($exception->getMessage(), 'Origem e destino'), $exception->getMessage());
    }
    $conferir($listar() === $antes, 'Conflito não pode alterar o banco.');

    echo "PASS quarentena das tabelas de Editais, Cartas Recebidas e Ofícios\n";
} finally {
    $admin->exec('DROP DATABASE IF EXISTS `' . $schema . '`');
}
