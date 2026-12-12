<?php
declare(strict_types=1);

// Só executar num container descartável cuja rede, montagens e destino foram verificados pelo runner.
if (getenv('DATAJUD_DATE_FIXTURE') !== 'disposable-internal-network' || !is_file('/.dockerenv')
    || !preg_match('/^[a-f0-9]{12}$/D', (string) getenv('DATAJUD_DATE_FIXTURE_HOSTNAME'))) {
    throw new RuntimeException('Fixture isolada não comprovada.');
}
require_once __DIR__ . '/../../scripts/migrate-processo-djen-vinculo.php';
require_once __DIR__ . '/../../app/services/ProcessoDjenVinculoService.php';

$db = new PDO('mysql:host=djen-db;dbname=datajud_test;charset=utf8mb4', 'root', 'fixture-only-password', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
if ($db->query('SELECT @@hostname')->fetchColumn() !== getenv('DATAJUD_DATE_FIXTURE_HOSTNAME')
    || $db->query('SELECT DATABASE()')->fetchColumn() !== 'datajud_test') {
    throw new RuntimeException('Destino da fixture não confirmado.');
}
$count = (int) $db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()")->fetchColumn();
if ($count !== 0) throw new RuntimeException('Fixture não está vazia.');
$check = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$db->exec("CREATE TABLE processos (id VARCHAR(80) PRIMARY KEY, numero_processo VARCHAR(30), sigiloso INT, classe_id VARCHAR(80), classe_origem ENUM('manual','datajud','djen') NULL, vara_nome VARCHAR(180), vara_nome_datajud VARCHAR(180), updated_at DATETIME) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$db->exec("CREATE TABLE classes (id VARCHAR(80) PRIMARY KEY, codigo VARCHAR(20), nome VARCHAR(180), created_at DATETIME, updated_at DATETIME) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$db->exec("CREATE TABLE processo_djen_vinculos (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, processo_id VARCHAR(80) NOT NULL, campo VARCHAR(16) NOT NULL, valor VARCHAR(180) NOT NULL, data_publicacao DATE NOT NULL, usuario_id VARCHAR(80) NOT NULL, created_at DATETIME NOT NULL, INDEX processo_djen_vinculos_processo_idx (processo_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$db->exec("INSERT INTO processo_djen_vinculos (processo_id,campo,valor,data_publicacao,usuario_id,created_at) VALUES ('legado','vara','exemplo','2026-11-18','U1',CURRENT_TIMESTAMP)");
$version = (string) $db->query('SELECT VERSION()')->fetchColumn();
migrateProcessoDjenVinculo($db, $version);
migrateProcessoDjenVinculo($db, $version);
$row = $db->query("SELECT data_publicacao, data_disponibilizacao FROM processo_djen_vinculos WHERE processo_id='legado'")->fetch();
$check($row['data_publicacao'] === '2026-11-18' && $row['data_disponibilizacao'] === null, 'Registro anterior foi alterado.');
$db->exec("INSERT INTO processos (id,numero_processo,sigiloso) VALUES ('novo','0000001-69.2020.8.05.0001',0),('falha','0000001-69.2020.8.05.0001',0)");
$publicacao = ['data'=>'2026-11-18', 'tribunal'=>'TJBA', 'codigo_classe'=>null, 'orgao'=>'Vara sintética'];
$service = new ProcessoDjenVinculoService($db);
$db->beginTransaction();
$service->vincular('novo', '0000001-69.2020.8.05.0001', 'U1', $publicacao, ['vara']);
$db->commit();
$row = $db->query("SELECT data_publicacao, data_disponibilizacao FROM processo_djen_vinculos WHERE processo_id='novo'")->fetch();
$check($row['data_publicacao'] === '2026-11-18' && $row['data_disponibilizacao'] === '2026-11-18', 'Escrita dupla incorreta.');
$db->exec("INSERT INTO processo_djen_vinculos (processo_id,campo,valor,data_publicacao,usuario_id,created_at) VALUES ('versao-antiga','vara','exemplo','2026-11-18','U1',CURRENT_TIMESTAMP)");
$check($db->query("SELECT data_disponibilizacao FROM processo_djen_vinculos WHERE processo_id='versao-antiga'")->fetchColumn() === null, 'Escritor anterior não foi preservado.');
$db->exec("CREATE TRIGGER djen_fixture_recusa BEFORE INSERT ON processo_djen_vinculos FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture rollback'");
$db->beginTransaction();
try {
    $service->vincular('falha', '0000001-69.2020.8.05.0001', 'U1', $publicacao, ['vara']);
    throw new LogicException('Falha de inserção não ocorreu.');
} catch (PDOException $error) {
    $check(str_contains($error->getMessage(), 'fixture rollback'), 'Erro esperado não identificado.');
    $db->rollBack();
}
$check($db->query("SELECT vara_nome FROM processos WHERE id='falha'")->fetchColumn() === null, 'Falha não reverteu a alteração.');
$db->exec('ALTER TABLE processo_djen_vinculos ALTER COLUMN data_disponibilizacao SET DEFAULT \'2000-01-01\'');
try { migrateProcessoDjenVinculo($db, $version); throw new LogicException('Default incompatível aceito.'); }
catch (RuntimeException $error) { $check($error->getMessage() === 'DJEN_LINK_SCHEMA', 'Esquema incompatível não foi recusado.'); }
$check($db->query("SELECT data_publicacao FROM processo_djen_vinculos WHERE processo_id='legado'")->fetchColumn() === '2026-11-18', 'Erro modificou o histórico.');
echo "PASS: MySQL isolado preserva histórico, versões mistas, idempotência, rollback e validação de esquema.\n";
