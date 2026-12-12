<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/services/ProcessoDjenVinculoService.php';

$check = static function (bool $value, string $message): void {
    if (!$value) throw new RuntimeException($message);
};
$makeDb = static function (string $extra = ''): PDO {
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('CREATE TABLE processos (id TEXT PRIMARY KEY, numero_processo TEXT, sigiloso INTEGER, classe_id TEXT, classe_origem TEXT, vara_nome TEXT, vara_nome_datajud TEXT, updated_at TEXT)');
    $db->exec('CREATE TABLE classes (id TEXT PRIMARY KEY, codigo TEXT, nome TEXT, created_at TEXT, updated_at TEXT)');
    $db->exec('CREATE TABLE processo_djen_vinculos (processo_id TEXT, campo TEXT, valor TEXT, data_publicacao TEXT, usuario_id TEXT, created_at TEXT' . $extra . ')');
    $stmt = $db->prepare('INSERT INTO processos (id,numero_processo,sigiloso) VALUES (?, ?, 0)');
    foreach (['legado', 'novo', 'invalido'] as $id) $stmt->execute([$id, '0000001-69.2020.8.05.0001']);
    return $db;
};
$publicacao = ['data' => '2026-11-18', 'tribunal' => 'TJBA', 'codigo_classe' => null, 'orgao' => 'Vara sintética'];
$db = $makeDb();
$service = new ProcessoDjenVinculoService($db);
$db->beginTransaction();
$service->vincular('legado', '0000001-69.2020.8.05.0001', 'U1', $publicacao, ['vara']);
$db->commit();
$db->exec('ALTER TABLE processo_djen_vinculos ADD COLUMN data_disponibilizacao DATE NULL DEFAULT NULL');
$historico = $db->query("SELECT data_publicacao, data_disponibilizacao FROM processo_djen_vinculos WHERE processo_id='legado'")->fetch(PDO::FETCH_ASSOC);
$check($historico['data_publicacao'] === '2026-11-18' && $historico['data_disponibilizacao'] === null, 'Linha anterior não deve receber backfill.');
$db->beginTransaction();
$service->vincular('novo', '0000001-69.2020.8.05.0001', 'U1', $publicacao, ['vara']);
$db->commit();
$novo = $db->query("SELECT data_publicacao, data_disponibilizacao FROM processo_djen_vinculos WHERE processo_id='novo'")->fetch(PDO::FETCH_ASSOC);
$check($novo['data_publicacao'] === '2026-11-18' && $novo['data_disponibilizacao'] === '2026-11-18', 'Escrita nova deve manter compatibilidade e proveniência explícita.');
$db->exec("INSERT INTO processo_djen_vinculos (processo_id,campo,valor,data_publicacao,usuario_id,created_at) VALUES ('versao-antiga','vara','exemplo','2026-11-18','U1',CURRENT_TIMESTAMP)");
$antiga = $db->query("SELECT data_disponibilizacao FROM processo_djen_vinculos WHERE processo_id='versao-antiga'")->fetchColumn();
$check($antiga === null, 'Versão antiga pode gravar após o DDL sem inventar proveniência.');

$invalido = $makeDb(', data_disponibilizacao TEXT NOT NULL');
$invalido->beginTransaction();
try {
    (new ProcessoDjenVinculoService($invalido))->vincular('invalido', '0000001-69.2020.8.05.0001', 'U1', $publicacao, ['vara']);
    throw new LogicException('Coluna incompatível foi aceita.');
} catch (RuntimeException $exception) {
    $check($exception->getMessage() === 'Schema indisponível.', 'Falha deve indicar esquema incompatível.');
}
$check($invalido->query("SELECT vara_nome FROM processos WHERE id='invalido'")->fetchColumn() === null, 'Nenhuma alteração antes da validação de esquema.');
$invalido->rollBack();
echo "PASS: datas DJEN aditivas, legadas e esquema incompatível (SQLite sintético).\n";
