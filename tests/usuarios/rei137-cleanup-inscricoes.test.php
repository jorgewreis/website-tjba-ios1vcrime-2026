<?php

declare(strict_types=1);

require_once __DIR__ . '/../../app/services/ExternalUsersCleanupService.php';

$dsn = trim((string) getenv('DATAJUD_TEST_DSN'));
if ($dsn === '') {
    throw new RuntimeException('DATAJUD_TEST_DSN é obrigatório para o MariaDB isolado.');
}

$db = new PDO($dsn, (string) getenv('DATAJUD_TEST_USER'), (string) getenv('DATAJUD_TEST_PASSWORD'), [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

foreach ([
    'sala_audiencias_estudante_inscricao',
    'sala_audiencias_ata',
    'usuario_setor',
    'usuario_perfil',
    'recuperacao_senha',
    'usuarios',
] as $table) {
    $db->exec('DROP TABLE IF EXISTS `' . $table . '`');
}

$db->exec('CREATE TABLE usuarios (
    id_usuario VARCHAR(64) NOT NULL PRIMARY KEY,
    cpf VARCHAR(14) NULL,
    ultimo_acesso DATETIME NULL,
    created_at DATETIME NOT NULL
) ENGINE=InnoDB');
$db->exec('CREATE TABLE usuario_perfil (
    usuario VARCHAR(64) NOT NULL,
    perfil VARCHAR(40) NOT NULL
) ENGINE=InnoDB');
$db->exec('CREATE TABLE usuario_setor (
    usuario VARCHAR(64) NOT NULL,
    setor VARCHAR(64) NOT NULL
) ENGINE=InnoDB');
$db->exec('CREATE TABLE recuperacao_senha (
    usuario VARCHAR(64) NOT NULL
) ENGINE=InnoDB');
$db->exec('CREATE TABLE sala_audiencias_estudante_inscricao (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    pauta VARCHAR(64) NOT NULL,
    usuario VARCHAR(64) NOT NULL
) ENGINE=InnoDB');
$db->exec('CREATE TABLE sala_audiencias_ata (
    id_ata VARCHAR(64) NOT NULL PRIMARY KEY,
    pauta VARCHAR(64) NOT NULL,
    uploaded_by VARCHAR(64) NULL
) ENGINE=InnoDB');

$insertUser = $db->prepare('INSERT INTO usuarios (id_usuario, cpf, ultimo_acesso, created_at) VALUES (?, ?, ?, NOW())');
$insertProfile = $db->prepare('INSERT INTO usuario_perfil (usuario, perfil) VALUES (?, ?)');
$insertEnrollment = $db->prepare('INSERT INTO sala_audiencias_estudante_inscricao (id, pauta, usuario) VALUES (?, ?, ?)');

$insertUser->execute(['EXT-INATIVO', '00000000000', '2020-01-01 00:00:00']);
$insertProfile->execute(['EXT-INATIVO', 'ESTUDANTE']);
$insertEnrollment->execute(['INS-1', 'PAUTA-1', 'EXT-INATIVO']);
$insertEnrollment->execute(['INS-OUTRO', 'PAUTA-1', 'EXT-ATIVO']);
$db->exec("INSERT INTO sala_audiencias_ata (id_ata, pauta, uploaded_by) VALUES ('ATA-1', 'PAUTA-1', 'EXT-INATIVO')");

$insertUser->execute(['EXT-MISTO', '00000000001', '2020-01-01 00:00:00']);
$insertProfile->execute(['EXT-MISTO', 'ESTUDANTE']);
$insertProfile->execute(['EXT-MISTO', 'GABINETE']);
$insertEnrollment->execute(['INS-MISTO', 'PAUTA-2', 'EXT-MISTO']);

$insertUser->execute(['EXT-SEM', '00000000002', '2020-01-01 00:00:00']);
$insertProfile->execute(['EXT-SEM', 'CONSULTOR']);

$insertUser->execute(['EXT-ATIVO', '00000000003', date('Y-m-d H:i:s')]);
$insertProfile->execute(['EXT-ATIVO', 'ESTUDANTE']);

$service = new ExternalUsersCleanupService($db);
$first = $service->purgeInactiveStudents();
if ($first !== ['deleted_users' => 2, 'failed_users' => 0]) {
    throw new RuntimeException('Limpeza inesperada: ' . json_encode($first));
}
if ((int) $db->query("SELECT COUNT(*) FROM usuarios WHERE id_usuario IN ('EXT-INATIVO','EXT-SEM')")->fetchColumn() !== 0) {
    throw new RuntimeException('Conta externa inativa permaneceu.');
}
if ((int) $db->query("SELECT COUNT(*) FROM sala_audiencias_estudante_inscricao WHERE usuario = 'EXT-INATIVO'")->fetchColumn() !== 0) {
    throw new RuntimeException('Inscrição da conta excluída continuou ocupando vaga.');
}
if ((int) $db->query("SELECT COUNT(*) FROM sala_audiencias_estudante_inscricao WHERE id = 'INS-OUTRO'")->fetchColumn() !== 1) {
    throw new RuntimeException('Inscrição de outra conta foi removida.');
}
if ((int) $db->query("SELECT COUNT(*) FROM sala_audiencias_ata WHERE id_ata = 'ATA-1'")->fetchColumn() !== 1) {
    throw new RuntimeException('A ata da audiência não deveria ser apagada com a conta.');
}
if ((int) $db->query("SELECT COUNT(*) FROM usuarios WHERE id_usuario = 'EXT-MISTO'")->fetchColumn() !== 1
    || (int) $db->query("SELECT COUNT(*) FROM sala_audiencias_estudante_inscricao WHERE id = 'INS-MISTO'")->fetchColumn() !== 1) {
    throw new RuntimeException('Perfil misto não deveria ser excluído nem perder a inscrição.');
}
if ((int) $db->query("SELECT COUNT(*) FROM usuarios WHERE id_usuario = 'EXT-ATIVO'")->fetchColumn() !== 1) {
    throw new RuntimeException('Conta externa ativa foi excluída.');
}

$second = $service->purgeInactiveStudents();
if ($second !== ['deleted_users' => 0, 'failed_users' => 0]) {
    throw new RuntimeException('A segunda passagem não foi idempotente: ' . json_encode($second));
}

echo "PASS REI-137: inscrição liberada, ata preservada, perfil misto e tabela auxiliar ausente.\n";
