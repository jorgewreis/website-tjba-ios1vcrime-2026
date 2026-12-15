<?php
declare(strict_types=1);
require_once __DIR__ . '/../../app/services/ProcessoDataJudSyncService.php';

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('CREATE TABLE processos (id TEXT PRIMARY KEY, numero_processo TEXT, classe_id TEXT, data_fato TEXT, sigiloso INTEGER, created_at TEXT, updated_at TEXT)');
$db->exec("INSERT INTO processos VALUES ('p1', '00008323520184013202', NULL, NULL, 0, NULL, NULL)");
$db->exec('CREATE TABLE estado (id INTEGER PRIMARY KEY, valor TEXT NOT NULL)');
$db->exec("INSERT INTO estado VALUES (1, 'classe anterior'), (2, 'assunto manual')");
$numero = '00008323520184013202';
$classe = ['codigo' => '123', 'descricao' => 'Classe'];
$assuntos = [['codigo' => '456', 'descricao' => 'Assunto']];
$syncClasse = function () use ($db): array {
    $db->exec("UPDATE estado SET valor='classe nova' WHERE id=1");
    return ['action' => 'updated'];
};
$syncAssuntos = function (string $numero, array $itens) use ($db): array {
    if ($itens === []) {
        $db->exec("DELETE FROM estado WHERE id=3");
        return ['action' => 'updated'];
    }
    $db->exec("INSERT INTO estado VALUES (3, 'assunto datajud')");
    return ['action' => 'updated'];
};
$service = new ProcessoDataJudSyncService($db, $syncClasse, $syncAssuntos);
$result = $service->sync($numero, $classe, $assuntos);
if (($result['classe']['action'] ?? '') !== 'updated' || (int) $db->query('SELECT COUNT(*) FROM estado')->fetchColumn() !== 3) throw new RuntimeException('Sucesso não persistiu.');
if ($db->query('SELECT valor FROM estado WHERE id=2')->fetchColumn() !== 'assunto manual') throw new RuntimeException('Dado manual foi alterado.');

$db->exec("DELETE FROM estado WHERE id=3; UPDATE estado SET valor='classe anterior' WHERE id=1");
$beforeDenied = $db->query('SELECT valor FROM estado ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
$callbackUnderTransaction = false;
try {
    $service->sync($numero, $classe, $assuntos, false, static function (PDO $connection) use (&$callbackUnderTransaction): bool {
        $callbackUnderTransaction = $connection->inTransaction();
        return false;
    });
    throw new LogicException('Esperava negação da autorização sob transação.');
} catch (RuntimeException $e) {
    if ($e->getMessage() !== 'A autorização para sincronizar o processo foi recusada.') throw $e;
}
if (!$callbackUnderTransaction || $db->query('SELECT valor FROM estado ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) !== $beforeDenied) {
    throw new RuntimeException('A autorização não foi verificada em transação antes de qualquer escrita.');
}
$failure = new ProcessoDataJudSyncService($db, $syncClasse, function () use ($db): array {
    $db->exec("INSERT INTO estado VALUES (3, 'transitório')");
    throw new RuntimeException('falha sintética');
});
try { $failure->sync($numero, $classe, $assuntos); throw new LogicException('Esperava falha.'); }
catch (RuntimeException $e) { if ($e->getMessage() !== 'falha sintética') throw $e; }
if ($db->query('SELECT valor FROM estado WHERE id=1')->fetchColumn() !== 'classe anterior' || (int) $db->query('SELECT COUNT(*) FROM estado')->fetchColumn() !== 2) throw new RuntimeException('Rollback incompleto.');
$db->exec("INSERT INTO estado VALUES (3, 'assunto datajud')");
$snapshotBeforeUnverifiedEmpty = (int) $db->query('SELECT COUNT(*) FROM estado')->fetchColumn();
try { $service->sync($numero, null, []); throw new LogicException('Lista vazia sem confirmação explícita deveria ser rejeitada.'); }
catch (InvalidArgumentException $e) {}
if ((int) $db->query('SELECT COUNT(*) FROM estado')->fetchColumn() !== $snapshotBeforeUnverifiedEmpty) throw new RuntimeException('Lista vazia não verificada alterou estado.');
$emptyResult = $service->sync($numero, null, [], true);
if (($emptyResult['assuntos']['action'] ?? '') !== 'updated' || (int) $db->query('SELECT COUNT(*) FROM estado')->fetchColumn() !== 2) throw new RuntimeException('Lista vazia completa não reconciliou assuntos DataJud.');
if ($db->query('SELECT valor FROM estado WHERE id=2')->fetchColumn() !== 'assunto manual') throw new RuntimeException('Lista vazia removeu assunto manual.');
foreach ([null, [['codigo' => null]], [['codigo' => '456'], ['codigo' => '']]] as $payload) {
    try { $service->sync($numero, null, $payload); throw new LogicException('Esperava rejeição.'); }
    catch (InvalidArgumentException $e) {}
}
$beforeSigilo = $db->query('SELECT * FROM estado ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$db->exec("UPDATE processos SET sigiloso=1 WHERE id='p1'");
try {
    $service->sync($numero, $classe, $assuntos);
    throw new LogicException('Esperava bloqueio pelo sigilo vigente no cadastro.');
} catch (DataJudLocalSigiloException) {
    if ($db->inTransaction() || $db->query('SELECT * FROM estado ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) !== $beforeSigilo) {
        throw new RuntimeException('Sincronização restrita alterou dados locais.');
    }
}
$db->exec("UPDATE processos SET sigiloso=0 WHERE id='p1'");
$observouTransicao = false;
try {
    $service->sync($numero, $classe, $assuntos, beforeWrite: static function (PDO $connection) use (&$observouTransicao): bool {
        // Simula alteração após a leitura inicial, imediatamente antes da releitura protegida.
        $connection->exec("UPDATE processos SET sigiloso=1 WHERE id='p1'");
        $observouTransicao = true;
        return true;
    });
    throw new LogicException('A transição para sigilo permitiu sincronização.');
} catch (DataJudLocalSigiloException) {
    if (!$observouTransicao || $db->inTransaction()
        || $db->query('SELECT * FROM estado ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) !== $beforeSigilo) {
        throw new RuntimeException('A transição para sigilo alterou dados ou deixou transação aberta.');
    }
}
$db->beginTransaction();
try { $service->sync($numero, $classe, null); throw new LogicException('Transação externa foi aceita.'); }
catch (RuntimeException $e) { if (!$db->inTransaction()) throw $e; }
$db->rollBack();
echo "PASS: sincronização sintética, preservação e rollback\n";
