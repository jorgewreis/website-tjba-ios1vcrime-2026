<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/access/GestaoExpedicoesScope.php';

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('CREATE TABLE setores (id_setor TEXT PRIMARY KEY, codigo_area TEXT, ativo INTEGER)');
$db->exec('CREATE TABLE usuario_setor (usuario TEXT, setor TEXT)');
$db->exec('CREATE TABLE processos (id TEXT PRIMARY KEY, id_setor_responsavel TEXT NULL, sigiloso INTEGER NULL)');
$db->exec("INSERT INTO setores VALUES ('SEC-CART','CARTORIO',1),('SEC-GAB','GABINETE',1),('SEC-OLD','CARTORIO',0)");
$db->exec("INSERT INTO usuario_setor VALUES ('USR-1','SEC-CART'),('USR-1','SEC-GAB')");
$db->exec("INSERT INTO processos VALUES ('PRC-CART','SEC-CART',0),('PRC-GAB','SEC-GAB',0),('PRC-DEFAULT',NULL,0),('PRC-SECRET','SEC-CART',1),('PRC-UNKNOWN','SEC-CART',NULL),('PRC-OTHER','SEC-OTHER',0)");

$scope = GestaoExpedicoesScope::processPredicate($db, 'USR-1');
$query = $db->prepare('SELECT id FROM processos p WHERE ' . $scope['sql'] . ' ORDER BY id');
$query->execute($scope['params']);
$visible = $query->fetchAll(PDO::FETCH_COLUMN);
$expected = ['PRC-CART', 'PRC-DEFAULT', 'PRC-GAB'];
if ($visible !== $expected) {
    throw new RuntimeException('Escopo incorreto: ' . json_encode($visible));
}

$denied = GestaoExpedicoesScope::processPredicate($db, 'USR-NONE');
$query = $db->prepare('SELECT id FROM processos p WHERE ' . $denied['sql']);
$query->execute($denied['params']);
if ($query->fetchAll(PDO::FETCH_COLUMN) !== []) {
    throw new RuntimeException('Usuário sem setor não deve ver processos.');
}

echo "Escopo REI-389: setores ativos permitidos; sigilo, setor inativo e ausência de lotação negados.\n";
