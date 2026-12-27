<?php

declare(strict_types=1);

if ((getenv('DATAJUD_TEST_DSN') ?: '') !== 'mysql:host=127.0.0.1;port=3306;dbname=datajud_test;charset=utf8mb4') {
    throw new RuntimeException('Este teste só pode rodar no MariaDB isolado do CI.');
}
$user = getenv('DATAJUD_TEST_USER') ?: 'root';
$password = getenv('DATAJUD_TEST_PASSWORD') ?: '';
$opcoes = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
$admin = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', $user, $password, $opcoes);
$schema = 'pfl_drop_' . bin2hex(random_bytes(6));
$admin->exec('CREATE DATABASE `' . $schema . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
require_once dirname(__DIR__, 2) . '/scripts/drop-paginas-fokus-law-tables.php';

$conferir = static function (bool $condicao, string $mensagem): void {
    if (!$condicao) {
        throw new RuntimeException($mensagem);
    }
};
$recusa = static function (callable $acao, string $trecho) use ($conferir): void {
    try {
        $acao();
    } catch (RuntimeException $falha) {
        $conferir(str_contains($falha->getMessage(), $trecho), $falha->getMessage());

        return;
    }
    throw new RuntimeException('Deveria recusar: ' . $trecho);
};
$copia = tempnam(sys_get_temp_dir(), 'copia');
$gravar = static function (array $tabelas) use ($copia): string {
    file_put_contents($copia, gzencode(implode('', array_map(static fn (string $t): string => "CREATE TABLE `{$t}` (\n", $tabelas))));
    touch($copia);
    clearstatcache();

    return (string) hash_file('sha256', $copia);
};

try {
    $pdo = new PDO('mysql:host=127.0.0.1;port=3306;dbname=' . $schema . ';charset=utf8mb4', $user, $password, $opcoes);
    $lista = paginasFokusLawTabelasEliminadas();
    $presentes = array_values(array_diff($lista, ['guia_criacao_idempotencia']));
    foreach ([...$presentes, 'cartas_expedidas', 'quarentena_gestao_expedicoes'] as $tabela) {
        $pdo->exec("CREATE TABLE `{$tabela}` (id INT PRIMARY KEY) ENGINE=InnoDB");
        $pdo->exec("INSERT INTO `{$tabela}` VALUES (1),(2)");
    }
    $total = static fn (): int => count($pdo->query('SHOW TABLES')->fetchAll());
    $antes = $total();

    $recusa(static fn () => paginasFokusLawConferirCopia($pdo, $copia, str_repeat('0', 64)), 'diferente');
    $sha = $gravar(array_slice($presentes, 1));
    $recusa(static fn () => paginasFokusLawConferirCopia($pdo, $copia, $sha), 'não contém: ' . $presentes[0]);
    $sha = $gravar($presentes);
    touch($copia, time() - 90000);
    clearstatcache();
    $recusa(static fn () => paginasFokusLawConferirCopia($pdo, $copia, $sha), '24 horas');
    $sha = $gravar($presentes);
    $conferidas = paginasFokusLawConferirCopia($pdo, $copia, $sha);
    $conferir($conferidas === $presentes, 'Só as tabelas existentes entram na lista.');

    $pdo->exec('CREATE TABLE filha (guia INT, FOREIGN KEY (guia) REFERENCES guias (id)) ENGINE=InnoDB');
    $recusa(static fn () => paginasFokusLawEliminar($pdo, $conferidas), 'filha');
    $pdo->exec('DROP TABLE filha');
    $pdo->exec('CREATE VIEW v_guias AS SELECT id FROM guias');
    $recusa(static fn () => paginasFokusLawEliminar($pdo, $conferidas), 'v_guias');
    $pdo->exec('DROP VIEW v_guias');
    $conferir($total() === $antes, 'As recusas não podem alterar o banco.');

    $conferir(paginasFokusLawEliminar($pdo, $conferidas) === array_fill_keys($presentes, 2), 'Contagem divergente.');
    $restantes = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    sort($restantes);
    $conferir($restantes === ['cartas_expedidas', 'quarentena_gestao_expedicoes'], 'Tabela alheia afetada: ' . implode(',', $restantes));
    $conferir(paginasFokusLawConferirCopia($pdo, $copia, $sha) === [] && paginasFokusLawEliminar($pdo, []) === [], 'Repetir não deve fazer nada.');
    echo "PASS eliminação das tabelas das páginas migradas\n";
} finally {
    $admin->exec('DROP DATABASE IF EXISTS `' . $schema . '`');
    unlink($copia);
}
