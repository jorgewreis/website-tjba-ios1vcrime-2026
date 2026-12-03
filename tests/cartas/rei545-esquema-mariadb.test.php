<?php

declare(strict_types=1);

$dsn = getenv('DATAJUD_TEST_DSN') ?: '';
if ($dsn !== 'mysql:host=127.0.0.1;port=3306;dbname=datajud_test;charset=utf8mb4') {
    throw new RuntimeException('Este teste só pode rodar no MariaDB isolado do CI.');
}
$user = getenv('DATAJUD_TEST_USER') ?: 'root';
$password = getenv('DATAJUD_TEST_PASSWORD') ?: '';
$opcoes = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
$admin = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', $user, $password, $opcoes);
$schema = 'rei545_' . bin2hex(random_bytes(6));
$admin->exec("CREATE DATABASE `{$schema}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
require_once dirname(__DIR__, 2) . '/scripts/migrate-cartas-recebidas-quatro-etapas.php';

$conferir = static function (bool $condicao, string $mensagem): void {
    if (!$condicao) {
        throw new RuntimeException($mensagem);
    }
};
$termo = 'aguardando juntada do termo de devolução';

try {
    $db = new PDO("mysql:host=127.0.0.1;port=3306;dbname={$schema};charset=utf8mb4", $user, $password, $opcoes);
    $db->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES'");

    // Esquema do fluxo antigo, de duas etapas: ENUM e coluna curta.
    $db->exec("CREATE TABLE cartas_recebidas (id VARCHAR(30) PRIMARY KEY, status VARCHAR(32) NOT NULL DEFAULT 'aguardando cumprimento')");
    $db->exec("CREATE TABLE cartas_recebidas_subtarefas (id VARCHAR(30) PRIMARY KEY, tipo ENUM('cumprimento','devolucao') NOT NULL, status VARCHAR(32) NOT NULL DEFAULT 'pendente')");
    $db->exec("INSERT INTO cartas_recebidas VALUES ('C1', 'aguardando devolução')");
    $db->exec("INSERT INTO cartas_recebidas_subtarefas VALUES ('S1', 'devolucao', 'em_andamento')");

    try {
        $db->prepare('UPDATE cartas_recebidas SET status = ? WHERE id = ?')->execute([$termo, 'C1']);
        $conferir(false, 'O esquema antigo deveria recusar o novo status.');
    } catch (PDOException) {
    }

    $conferir(
        cartasRecebidasAjustarEsquema($db) === ['cartas_recebidas.status', 'cartas_recebidas_subtarefas.tipo'],
        'Colunas ajustadas diferentes do esperado.'
    );
    $conferir($db->query('SELECT status FROM cartas_recebidas')->fetchColumn() === 'aguardando devolução', 'Dado alterado em cartas.');
    $conferir($db->query('SELECT tipo FROM cartas_recebidas_subtarefas')->fetchColumn() === 'devolucao', 'Dado alterado em etapas.');

    $db->prepare('UPDATE cartas_recebidas SET status = ? WHERE id = ?')->execute([$termo, 'C1']);
    $db->exec("INSERT INTO cartas_recebidas_subtarefas (id, tipo) VALUES ('S2', 'juntada_termo_devolucao'), ('S3', 'baixa')");
    $db->exec("INSERT INTO cartas_recebidas (id) VALUES ('C2')");
    $conferir($db->query("SELECT status FROM cartas_recebidas WHERE id = 'C2'")->fetchColumn() === 'aguardando cumprimento', 'Valor padrão perdido.');
    $conferir(cartasRecebidasAjustarEsquema($db) === [], 'A reaplicação não deve alterar nada.');

    echo "PASS REI-545: esquema aceita as quatro etapas das cartas recebidas\n";
} finally {
    $admin->exec("DROP DATABASE IF EXISTS `{$schema}`");
}
