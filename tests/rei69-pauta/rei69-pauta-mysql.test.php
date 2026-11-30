<?php
declare(strict_types=1);

$fixtureStage = 'setup';
set_exception_handler(static function (Throwable $exception) use (&$fixtureStage): void {
    $allowed = ['setup', 'setup_env', 'setup_connect', 'setup_database', 'setup_sentinel', 'setup_require', 'setup_mode', 'setup_ddl', 'setup_seed_classes', 'setup_seed_sectors', 'setup_seed_domain', 'setup_seed_links', 'setup_seed_part', 'setup_service', 'positive_update', 'positive_add', 'sector_denial', 'cross_link', 'defender', 'witness', 'pauta_transition_lock', 'pauta_allocation_lock', 'reu_principal_lock', 'pauta_atomic_derived', 'dashboard_strict_query', 'dashboard_strict_monthly', 'dashboard_strict_global_weekly', 'dashboard_strict_user_weekly', 'dashboard_strict_user_module', 'atas_csv', 'pauta_delete_atomic', 'oficios_sequence', 'feriados_cleanup', 'guias_readonly', 'polo_validacao', 'classe_prioridades', 'edital_replay', 'dashboard_responsaveis', 'alocacao_autorizada'];
    $code = in_array($fixtureStage, $allowed, true) ? $fixtureStage : 'unknown';
    fwrite(STDERR, "REI69_FIXTURE_FAILURE code=$code\n");
    if (in_array($code, ['atas_csv', 'pauta_delete_atomic', 'oficios_sequence', 'feriados_cleanup', 'guias_readonly', 'polo_validacao', 'classe_prioridades', 'edital_replay', 'dashboard_responsaveis', 'alocacao_autorizada'], true)) {
        $mysqlCode = $exception instanceof PDOException ? (int) ($exception->errorInfo[1] ?? 0) : 0;
        fwrite(STDERR, 'REI69_FIXTURE_DETAIL area=' . $code . ' line=' . $exception->getLine() . ' mysql=' . $mysqlCode . "\n");
        if ($code === 'edital_replay') {
            $message = preg_replace('/\s+/', ' ', trim($exception->getMessage()));
            fwrite(STDERR, 'REI69_FIXTURE_DETAIL area=edital_replay message=' . substr((string) $message, 0, 180) . "\n");
        }
        if ($code === 'alocacao_autorizada') {
            $message = preg_replace('/\s+/', ' ', trim($exception->getMessage()));
            fwrite(STDERR, 'REI69_FIXTURE_DETAIL area=alocacao_autorizada message=' . substr((string) $message, 0, 180) . "\n");
        }
    }
    exit(1);
});
// Fixture CI-only: no application configuration and no TCP fallback.
$fixtureStage = 'setup_env';
$dsn = 'mysql:unix_socket=/var/run/mysqld/mysqld.sock;dbname=rei69_pauta_test;charset=utf8mb4';
$marker = (string) getenv('REI69PAUTA_TEST_DISPOSABLE_MARKER');
if (getenv('REI69PAUTA_TEST_DISPOSABLE') !== '1' || getenv('REI69PAUTA_TEST_REPO_ROOT') !== '/repo'
    || getenv('REI69PAUTA_MYSQL_DSN') !== $dsn || !preg_match('/^[a-f0-9]{64}$/', $marker)) {
    throw new RuntimeException('Fixture requires the dedicated CI runner.');
}
$fixtureStage = 'setup_connect';
$pdo = new PDO($dsn, 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
$fixtureStage = 'setup_database';
if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'rei69_pauta_test'
    || !str_starts_with((string) $pdo->query('SELECT VERSION()')->fetchColumn(), '8.4.')
    || (string) $pdo->query('SELECT @@lower_case_table_names')->fetchColumn() !== getenv('REI69PAUTA_EXPECT_LOWER_CASE')
    || $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) !== ['rei69_pauta_test_guard']) {
    throw new RuntimeException('Unexpected database or schema.');
}
$fixtureStage = 'setup_sentinel';
$guards = $pdo->query('SELECT marker FROM rei69_pauta_test_guard')->fetchAll(PDO::FETCH_COLUMN);
if (count($guards) !== 1 || !hash_equals($marker, (string) $guards[0])) throw new RuntimeException('Sentinel mismatch.');
// DDL below is reached only after the dedicated runner and sentinel checks.
$fixtureStage = 'setup_require';
require_once '/repo/app/services/SalaAudienciasPautaService.php';
$fixtureStage = 'setup_mode';
$pdo->exec("SET SESSION sql_mode='STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
$pdo->exec("SET time_zone='+00:00'");
$ddl = [
    'classes' => 'id VARCHAR(40) PRIMARY KEY,nome VARCHAR(80)',
    'processos' => 'id VARCHAR(40) PRIMARY KEY,numero_processo VARCHAR(40),classe_id VARCHAR(40),data_fato DATE,sigiloso INT,created_at DATETIME,updated_at DATETIME,id_setor_responsavel VARCHAR(40)',
    'setores' => 'id_setor VARCHAR(40) PRIMARY KEY,ativo INT NOT NULL',
    'usuario_setor' => 'usuario VARCHAR(40) NOT NULL,setor VARCHAR(40) NOT NULL,PRIMARY KEY(usuario,setor)',
    'partes' => 'id VARCHAR(40) PRIMARY KEY,cpf VARCHAR(20),nome_completo VARCHAR(100),sexo VARCHAR(20),data_nascimento DATE,profissao VARCHAR(80),created_at DATETIME,updated_at DATETIME',
    'processos_partes' => 'id VARCHAR(40) PRIMARY KEY,processo_id VARCHAR(40),parte_id VARCHAR(40),tipo_parte VARCHAR(40),polo VARCHAR(40),prioridade_mulher INT DEFAULT 0,prioridade_crianca_adolescente INT DEFAULT 0,prioridade_idoso INT DEFAULT 0,prioridade_pessoa_deficiencia INT DEFAULT 0,created_at DATETIME,updated_at DATETIME',
    'sala_audiencias_pauta' => 'id_pauta VARCHAR(40) PRIMARY KEY,ativo INT,processo VARCHAR(40),numero_sequencial INT,ano INT,tipo_audiencia VARCHAR(80),data_audiencia DATE,hora_audiencia TIME,status VARCHAR(40),data_hora_designacao DATETIME,hora_inicio TIME,hora_fim TIME,duracao_estimada_minutos INT',
    'sala_audiencias_pauta_parte' => 'id_parte VARCHAR(40) PRIMARY KEY,pauta VARCHAR(40),parte_id_global VARCHAR(40),processo_parte_id VARCHAR(40),nome_parte VARCHAR(100),tipo_parte VARCHAR(40),tipo_defensor VARCHAR(40),defensor_publico_id VARCHAR(40),defensor_publico_outro VARCHAR(100),defensor_privado_id VARCHAR(40),defensor_privado_outro VARCHAR(100),maioridade VARCHAR(40),expedicao VARCHAR(40),cumprimento VARCHAR(40),id_documento_expedido VARCHAR(40),id_documento_cumprido VARCHAR(40),contatos TEXT,criado_por VARCHAR(40),atualizado_por VARCHAR(40),ativo INT,created_at DATETIME DEFAULT CURRENT_TIMESTAMP,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP',
    'sala_audiencias_pauta_alocados' => 'id VARCHAR(40) PRIMARY KEY,pauta_id VARCHAR(40),usuario_id VARCHAR(40),tipo VARCHAR(16),created_at DATETIME,UNIQUE KEY uq_pauta_usuario (pauta_id,usuario_id)',
    'usuarios' => 'id_usuario VARCHAR(40) PRIMARY KEY,nome VARCHAR(80),sobrenome VARCHAR(80)',
    'tarefa_movimentacoes' => 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,entidade_tipo VARCHAR(32) NOT NULL,entidade_id VARCHAR(64) NOT NULL,subtarefa_id VARCHAR(64) NULL,evento VARCHAR(24) NOT NULL,etapa VARCHAR(64) NULL,status_anterior VARCHAR(48) NULL,status_novo VARCHAR(48) NULL,usuario_id VARCHAR(128) NOT NULL,responsavel_usuario_id VARCHAR(128) NULL,responsavel_anterior_usuario_id VARCHAR(128) NULL,processo_id VARCHAR(128) NULL,origem_alocacao VARCHAR(16) NULL,regra_alocacao VARCHAR(120) NULL,ocorrido_em_utc DATETIME(6) NOT NULL,expires_at_utc DATETIME(6) NOT NULL,chave_idempotencia CHAR(64) NOT NULL UNIQUE',
    'processo_prioridades' => 'id VARCHAR(40) PRIMARY KEY,processo_id VARCHAR(40),codigo VARCHAR(80),origem VARCHAR(80),regra_detalhe TEXT,created_at DATETIME',
    'gabinete_reu_preso' => 'id VARCHAR(40) PRIMARY KEY,status VARCHAR(40)',
    'gabinete_reu_preso_processo' => 'id VARCHAR(40) PRIMARY KEY,processo_id VARCHAR(40),reu_preso_id VARCHAR(40),situacao VARCHAR(40)',
];
$fixtureStage = 'setup_ddl';
foreach ($ddl as $name => $columns) $pdo->exec("CREATE TABLE `$name` ($columns) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$fixtureStage = 'setup_seed_classes';
$pdo->exec("INSERT INTO classes VALUES ('C','Classe sintetica')");
$fixtureStage = 'setup_seed_sectors';
$pdo->exec("INSERT INTO setores VALUES ('SA',1),('SB',1),('SI',0); INSERT INTO usuario_setor VALUES ('synthetic','SA'),('synthetic-other','SB'),('synthetic-inactive','SI')");
$pdo->exec("INSERT INTO usuarios (id_usuario,nome,sobrenome) VALUES ('synthetic','Usuário','Sintético'),('synthetic-no-sector','Usuário','Sem Setor'),('U1','Usuário','1'),('U2','Usuário','2'),('U3','Usuário','3'),('U4','Usuário','4'),('U5','Usuário','5'),('U6','Usuário','6'),('U7','Usuário','7')");
$fixtureStage = 'setup_seed_domain';
foreach (['A', 'B'] as $key) {
    $pdo->prepare("INSERT INTO processos VALUES (?,?,'C',NULL,0,NOW(),NOW(),?)")->execute([$key, 'CNJ-SINTETICO-' . $key, 'S' . $key]);
    $pdo->prepare("INSERT INTO partes VALUES (?,NULL,?,'X','2000-01-01','Sintetica',NOW(),NOW())")->execute([$key, 'Pessoa Sintetica ' . $key]);
    $pdo->prepare("INSERT INTO sala_audiencias_pauta (id_pauta,ativo,processo,numero_sequencial,ano,tipo_audiencia,data_audiencia,hora_audiencia,status) VALUES (?,1,?,1,2026,'instrucao','2030-01-01','10:00:00','designada')")->execute(['P' . $key, $key]);
}
$fixtureStage = 'setup_seed_links';
foreach (['AA'=>['A','A'], 'AB'=>['A','B'], 'BA'=>['B','A'], 'BB'=>['B','B']] as $id => [$process, $person]) {
    $pdo->prepare("INSERT INTO processos_partes (id,processo_id,parte_id,tipo_parte,polo,created_at,updated_at) VALUES (?,?,?,'vitima','ativo',NOW(),NOW())")->execute([$id, $process, $person]);
}
$fixtureStage = 'setup_seed_part';
$pdo->exec("INSERT INTO sala_audiencias_pauta_parte (id_parte,pauta,parte_id_global,processo_parte_id,nome_parte,tipo_parte,maioridade,expedicao,cumprimento,ativo) VALUES ('PP-A','PA','A','AA','Pessoa Sintetica A','vitima','maior','Não expedido','pendente',1)");
function snapshot69p(PDO $pdo, array $tables): array {
    $out=[]; foreach ($tables as $table) { $rows=$pdo->query("SELECT * FROM `$table`")->fetchAll(PDO::FETCH_ASSOC); usort($rows, static fn($a,$b)=>strcmp(json_encode($a),json_encode($b))); $out[$table]=$rows; } return $out;
}
$fixtureStage = 'setup_service';
$service = new SalaAudienciasPautaService($pdo);
$tables = array_keys($ddl);
$payload = ['parte_id_global'=>'A','processo_parte_id'=>'AA','nome_parte'=>'Pessoa Sintetica A','tipo_parte'=>'vitima','maioridade'=>'maior','expedicao'=>'Não expedido','cumprimento'=>'pendente'];
$fixtureStage = 'positive_update';
$control = $service->updateParte('PP-A', $payload, 'synthetic');
$current = $pdo->query("SELECT processo_parte_id,parte_id_global FROM sala_audiencias_pauta_parte WHERE id_parte='PP-A'")->fetch(PDO::FETCH_ASSOC);
if (($control['ok'] ?? false) !== true || $current !== ['processo_parte_id'=>'AA','parte_id_global'=>'A'] || $pdo->inTransaction()) throw new RuntimeException('Positive update control failed.');
$fixtureStage = 'positive_add';
$controlAddId = $service->addParte('PA', $payload, 'synthetic');
$controlAddStmt = $pdo->prepare('SELECT pauta,processo_parte_id,parte_id_global FROM sala_audiencias_pauta_parte WHERE id_parte=? AND ativo=1');
$controlAddStmt->execute([$controlAddId]);
if ($controlAddStmt->fetch(PDO::FETCH_ASSOC) !== ['pauta'=>'PA','processo_parte_id'=>'AA','parte_id_global'=>'A'] || $pdo->inTransaction()) throw new RuntimeException('Positive add control failed.');
$fixtureStage = 'sector_denial';
$beforeDenied = snapshot69p($pdo, $tables);
try {
    $service->addParte('PA', $payload, 'synthetic-no-sector');
    throw new RuntimeException('Cross-sector link mutation was accepted.');
} catch (PautaVinculoSetorNegado $e) {
    if ($e->getMessage() !== 'Acesso setorial necessário para alterar vínculo do processo.') throw new RuntimeException('Unexpected authorization failure.', 0, $e);
}
if ($pdo->inTransaction() || snapshot69p($pdo, $tables) !== $beforeDenied) throw new RuntimeException('Denied sector request changed synthetic data.');
foreach ([['synthetic-other', 'SA'], ['synthetic', null], ['synthetic-inactive', 'SI']] as [$actor, $responsible]) {
    $st = $pdo->prepare("UPDATE processos SET id_setor_responsavel=? WHERE id='A'");
    $st->execute([$responsible]);
    $beforeDeniedUpdate = snapshot69p($pdo, $tables);
    try {
        $service->updateParte('PP-A', $payload, $actor);
        throw new RuntimeException('Unauthorized update was accepted.');
    } catch (PautaVinculoSetorNegado $e) {
        if ($e->getMessage() !== 'Acesso setorial necessário para alterar vínculo do processo.') throw new RuntimeException('Unexpected authorization failure.', 0, $e);
    }
    if ($pdo->inTransaction() || snapshot69p($pdo, $tables) !== $beforeDeniedUpdate) throw new RuntimeException('Denied update changed synthetic data.');
}
$pdo->exec("UPDATE processos SET id_setor_responsavel='SA' WHERE id='A'");
$fixtureStage = 'cross_link';
foreach (['AB', 'BA', 'BB'] as $badLink) {
    foreach (['add', 'update'] as $operation) {
        $case = array_replace($payload, ['processo_parte_id'=>$badLink, 'tipo_parte'=>'testemunha_defesa']);
        $before = snapshot69p($pdo, $tables);
        try {
            if ($operation === 'add') $service->addParte('PA', $case, 'synthetic');
            else $service->updateParte('PP-A', $case, 'synthetic');
            throw new RuntimeException('Cross-process or cross-person reference was accepted.');
        } catch (InvalidArgumentException $e) {
            if ($e->getMessage() !== 'Vínculo de processo e pessoa incompatível com a audiência.') throw new RuntimeException('Unexpected validation failure.', 0, $e);
        }
        if ($pdo->inTransaction() || snapshot69p($pdo, $tables) !== $before) throw new RuntimeException('Rejected request changed synthetic data or left a transaction.');
    }
}
$fixtureStage = 'defender';
$defenderCase = array_replace($payload, ['processo_parte_id'=>'BA', 'tipo_defensor'=>'publico', 'defensor_publico_id'=>'outro', 'defensor_publico_outro'=>'Defensor Sintetico Novo']);
$beforeDefender = snapshot69p($pdo, $tables);
try {
    $service->addParte('PA', $defenderCase, 'synthetic');
    throw new RuntimeException('Cross-process reference with defender was accepted.');
} catch (InvalidArgumentException $e) {
    if ($e->getMessage() !== 'Vínculo de processo e pessoa incompatível com a audiência.') throw new RuntimeException('Unexpected defender validation failure.', 0, $e);
}
if ($pdo->inTransaction() || snapshot69p($pdo, $tables) !== $beforeDefender) throw new RuntimeException('Rejected defender request changed synthetic data.');
$fixtureStage = 'witness';
$witness = array_replace($payload, ['parte_id_global'=>'', 'processo_parte_id'=>'', 'nome_parte'=>'Testemunha Sintetica Sem Cadastro', 'tipo_parte'=>'testemunha_defesa']);
$witnessId = $service->addParte('PA', $witness, 'synthetic-no-sector');
$witnessStmt = $pdo->prepare('SELECT parte_id_global,processo_parte_id FROM sala_audiencias_pauta_parte WHERE id_parte=?');
$witnessStmt->execute([$witnessId]);
$witnessRow = $witnessStmt->fetch(PDO::FETCH_ASSOC);
if (!$witnessRow || trim((string)$witnessRow['parte_id_global']) !== '' || trim((string)$witnessRow['processo_parte_id']) !== '') throw new RuntimeException('Witness without global identity was not preserved.');
$beforeWitness = snapshot69p($pdo, $tables);
$updatedWitness = $service->updateParte($witnessId, array_replace($witness, ['nome_parte'=>'Testemunha Sintetica Atualizada']), 'synthetic-no-sector');
$afterWitness = snapshot69p($pdo, $tables);
$witnessStmt->execute([$witnessId]);
$updatedWitnessRow = $witnessStmt->fetch(PDO::FETCH_ASSOC);
$witnessNameStmt = $pdo->prepare('SELECT nome_parte FROM sala_audiencias_pauta_parte WHERE id_parte=?');
$witnessNameStmt->execute([$witnessId]);
if (($updatedWitness['ok'] ?? false) !== true || $pdo->inTransaction() || !$updatedWitnessRow
    || trim((string)$updatedWitnessRow['parte_id_global']) !== '' || trim((string)$updatedWitnessRow['processo_parte_id']) !== ''
    || $witnessNameStmt->fetchColumn() !== 'Testemunha Sintetica Atualizada'
    || $beforeWitness['processos_partes'] !== $afterWitness['processos_partes'] || $beforeWitness['partes'] !== $afterWitness['partes']) {
    throw new RuntimeException('Pure witness update failed or changed process links or people.');
}
foreach (['classes','processos','setores','usuario_setor'] as $unchangedTable) {
    if ($beforeWitness[$unchangedTable] !== $afterWitness[$unchangedTable]) throw new RuntimeException('Pure witness update changed an unrelated table.');
}

// A second connection to the same sentinel-checked disposable schema.
$fixtureStage = 'pauta_transition_lock';
$peer = new PDO($dsn, 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
$peer->exec('SET SESSION innodb_lock_wait_timeout=1');
$peerPauta = new SalaAudienciasPautaService($peer);
$pdo->exec('ALTER TABLE sala_audiencias_pauta ADD data_hora_inicio_efetivo DATETIME, ADD data_hora_fim_efetivo DATETIME, ADD atualizado_por VARCHAR(40)');
$pdo->prepare("UPDATE sala_audiencias_pauta SET data_audiencia=?, hora_audiencia='09:00:00' WHERE id_pauta='PA'")
    ->execute([date('Y-m-d')]);
$agenda = new SalaAudienciasPautaSequenceLock($pdo);
$agenda->acquire((int) date('Y'), 5, true);
try {
    try {
        $peerPauta->setStatusPainel('PA', 'iniciar', 'synthetic');
        throw new RuntimeException('Uma segunda conexão ignorou o lock compartilhado da pauta.');
    } catch (SalaAudienciasPautaSequenceLockException) {
        // Expected: no change until the active schedule operation releases the lock.
    }
    if ($pdo->query("SELECT status FROM sala_audiencias_pauta WHERE id_pauta='PA'")->fetchColumn() !== 'designada') {
        throw new RuntimeException('A pauta foi alterada apesar do lock.');
    }
} finally {
    $agenda->release();
}
$peerPauta->setStatusPainel('PA', 'iniciar', 'synthetic');
if ($pdo->query("SELECT status FROM sala_audiencias_pauta WHERE id_pauta='PA'")->fetchColumn() !== 'em_andamento') {
    throw new RuntimeException('A pauta não progrediu depois de liberar o lock.');
}

$fixtureStage = 'pauta_allocation_lock';
$pautaAloc = new SalaAudienciasPautaAlocadosRepository($pdo);
$first = $pautaAloc->addAlocado('PA', 'U1', SalaAudienciasPautaAlocadosRepository::TIPO_ALL);
foreach (['U2', 'U3', 'U4'] as $uid) $service->addAlocadoUsuario('PA', $uid, 'synthetic');
$pdo->beginTransaction();
try {
    $pautaAloc->addAlocado('PA', 'U5');
    try {
        $peerPauta->addAlocadoUsuario('PA', 'U6', 'synthetic');
        throw new RuntimeException('A escrita não esperou a transação da alocação anterior.');
    } catch (PDOException $exception) {
        if ((int) ($exception->errorInfo[1] ?? 0) !== 1205 || $peer->inTransaction()) {
            throw $exception;
        }
    }
    $pdo->commit();
} finally {
    if ($pdo->inTransaction()) $pdo->rollBack();
}
try {
    $peerPauta->addAlocadoUsuario('PA', 'U6', 'synthetic');
    throw new RuntimeException('A sexta alocação foi aceita após a primeira transação.');
} catch (InvalidArgumentException $exception) {
    if (!str_contains($exception->getMessage(), 'Limite de 5')) throw $exception;
}
if ((new SalaAudienciasPautaAlocadosRepository($peer))->addAlocado('PA', 'U1') !== $first
    || $pautaAloc->countByPautaId('PA') !== 5 || $peer->inTransaction()) {
    throw new RuntimeException('Repetição idempotente ou capacidade da pauta não foi preservada.');
}

$fixtureStage = 'reu_principal_lock';
require_once '/repo/app/services/GabineteReusPresosService.php';
$pdo->exec("ALTER TABLE gabinete_reu_preso ADD controle_tipo VARCHAR(16), ADD proxima_revisao DATE, ADD updated_at DATETIME");
$pdo->exec("ALTER TABLE gabinete_reu_preso_processo ADD principal INT, ADD data_prisao DATE, ADD created_at DATETIME, ADD updated_at DATETIME");
$pdo->exec('CREATE TABLE gabinete_reu_preso_movimentacao (reu_preso_id VARCHAR(40), processo_id VARCHAR(40), data_movimentacao DATE, tipo_codigo VARCHAR(80)) ENGINE=InnoDB');
$pdo->exec("INSERT INTO gabinete_reu_preso (id,status,controle_tipo) VALUES ('R','ativo','principal')");
$pdo->exec("INSERT INTO gabinete_reu_preso_processo (id,processo_id,reu_preso_id,situacao,principal,data_prisao) VALUES
    ('L1','A','R','solto',1,'2026-01-01'),('L2','B','R','solto',0,'2026-02-01')");
$peerGabinete = new GabineteReusPresosService($peer);
$pdo->beginTransaction();
try {
    (new GabineteReuPresoRepository($pdo))->findById('R', true);
    try {
        $peerGabinete->setPrincipal('R', 'L2');
        throw new RuntimeException('A troca não esperou o bloqueio do réu.');
    } catch (PDOException $exception) {
        if ((int) ($exception->errorInfo[1] ?? 0) !== 1205 || $peer->inTransaction()) throw $exception;
    }
} finally {
    $pdo->rollBack();
}
$peerGabinete->setPrincipal('R', 'L2');
if ($pdo->query("SELECT id FROM gabinete_reu_preso_processo WHERE reu_preso_id='R' AND principal=1")->fetchAll(PDO::FETCH_COLUMN) !== ['L2']
    || $pdo->query("SELECT proxima_revisao FROM gabinete_reu_preso WHERE id='R'")->fetchColumn() !== '2026-05-02') {
    throw new RuntimeException('A troca não deixou um único principal com o prazo correspondente.');
}

$fixtureStage = 'pauta_atomic_derived';
$pdo->exec("CREATE TRIGGER fixture_pauta_timing BEFORE UPDATE ON sala_audiencias_pauta FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture_timings'");
foreach (['add', 'update'] as $operation) {
    $before = snapshot69p($pdo, $tables);
    try {
        if ($operation === 'add') {
            $service->addParte('PA', array_replace($witness, ['nome_parte'=>'Outra testemunha sintética']), 'synthetic');
        } else {
            $service->updateParte($witnessId, array_replace($witness, ['nome_parte'=>'Edição sintética']), 'synthetic');
        }
        throw new RuntimeException('A falha da etapa derivada não foi propagada.');
    } catch (PDOException $exception) {
        if ((string) $exception->getCode() !== '45000' || !str_contains($exception->getMessage(), 'fixture_timings')) {
            throw $exception;
        }
    }
    if ($pdo->inTransaction() || snapshot69p($pdo, $tables) !== $before) {
        throw new RuntimeException('A falha de duração não reverteu parte, vínculo e demais dados.');
    }
}
$pdo->exec('DROP TRIGGER fixture_pauta_timing');

$fixtureStage = 'dashboard_strict_query';
require_once '/repo/app/services/DashboardResumoService.php';
$pdo->exec("SET SESSION sql_mode=CONCAT(@@sql_mode,',ONLY_FULL_GROUP_BY')");
$pdo->exec('CREATE TABLE guias (id VARCHAR(40) PRIMARY KEY, status VARCHAR(40), created_at DATETIME) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE guias_subtarefas (id VARCHAR(40) PRIMARY KEY, guia_id VARCHAR(40), ordem INT, tipo VARCHAR(40), status VARCHAR(40), updated_at DATETIME) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE dashboard_conclusoes (usuario_id VARCHAR(40), modulo VARCHAR(40), concluido_em DATETIME) ENGINE=InnoDB');
$pdo->exec("INSERT INTO guias VALUES ('G1','concluída',CURDATE()),('G2','concluída',CURDATE()),('G3','concluída',DATE_SUB(DATE_FORMAT(CURDATE(),'%Y-%m-01'),INTERVAL 1 DAY))");
$pdo->exec("INSERT INTO guias_subtarefas (id,guia_id,ordem,tipo,status,updated_at) VALUES
    ('G1-EXP','G1',3,'expedicao_guia','concluida',NOW()),('G1-SEND','G1',7,'envio_guia','concluida',NOW()),
    ('G2-EXP','G2',3,'expedicao_guia','concluida',NOW()),('G2-SEND','G2',7,'envio_guia','concluida',NOW()),
    ('G3-EXP','G3',3,'expedicao_guia','concluida',NOW()),('G3-SEND','G3',7,'envio_guia','concluida',NOW())");
$pdo->exec("INSERT INTO dashboard_conclusoes VALUES
    ('U','oficios',CURDATE()),('U','oficios',CURDATE()),('U','cartas_recebidas',DATE_SUB(CURDATE(),INTERVAL 1 DAY)),
    ('outro','oficios',CURDATE())");
$d = (new DashboardResumoService($pdo))->resumo('U',['CARTORIO'],'CARTORIO');
$fixtureStage = 'dashboard_strict_monthly';
$monthlyValues = array_map(static fn($value): string => is_int($value) ? (string)$value : 'null', $d['geral']['cadastros_mensais']['values'] ?? []);
if (($monthlyValues[4] ?? null) !== '1' || ($monthlyValues[5] ?? null) !== '2') {
    fwrite(STDERR, 'REI69_FIXTURE_DETAIL area=dashboard_monthly values=' . implode(',', $monthlyValues) . "\n");
    throw new RuntimeException('Agrupamento mensal incorreto.');
}
$fixtureStage = 'dashboard_strict_global_weekly';
if ($d['geral']['conclusoes_semanais'][5] !== 1 || $d['geral']['conclusoes_semanais'][6] !== 3) throw new RuntimeException('Agrupamento semanal global incorreto.');
$fixtureStage = 'dashboard_strict_user_weekly';
if ($d['usuario']['weekly'][5] !== 1 || $d['usuario']['weekly'][6] !== 2) throw new RuntimeException('Agrupamento semanal por usuário incorreto.');
$fixtureStage = 'dashboard_strict_user_module';
if ($d['usuario']['weekly_by_module']['oficios'][6] !== 2) throw new RuntimeException('Agrupamento semanal por módulo incorreto.');

$fixtureStage = 'atas_csv';
require_once '/repo/app/helpers/InternalListExportHandlers.php';
require_once '/repo/app/helpers/ListExportHelper.php';
$pdo->exec("ALTER TABLE sala_audiencias_pauta ADD localizacao VARCHAR(120), ADD created_at DATETIME, ADD updated_at DATETIME, ADD criado_por VARCHAR(40)");
$pdo->exec('CREATE TABLE sala_audiencias_ata (id_ata VARCHAR(40) PRIMARY KEY, pauta VARCHAR(40), expires_at DATETIME,
    nome_original VARCHAR(80), uploaded_at DATETIME, arquivo_relativo VARCHAR(120), uploaded_by VARCHAR(40)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
$pdo->exec("UPDATE sala_audiencias_pauta SET status='finalizada',data_audiencia=CURDATE() WHERE id_pauta IN ('PA','PB')");
$pdo->exec("UPDATE processos SET sigiloso=1 WHERE id='B'");
$pdo->exec("INSERT INTO sala_audiencias_ata (id_ata,pauta,expires_at,uploaded_at,arquivo_relativo) VALUES
    ('ATA_A','PA',DATE_ADD(NOW(),INTERVAL 1 DAY),'2026-11-20 14:35:21','ata-publica.pdf'),
    ('ATA_B','PB',DATE_ADD(NOW(),INTERVAL 1 DAY),'2026-11-20 12:30:00','ata-sigilosa.pdf')");
$a = InternalListExportHandlers::dispatch('salaata',$pdo,'synthetic',[]);
if (count($a['rows']) !== 1 || $a['rows'][0]['uploaded_at'] !== '20/11/2026 14:35') {
    throw new RuntimeException('Data de envio incorreta ou política de seleção da exportação não preservada.');
}
ob_start();
ListExportHelper::streamCsv($a['slug'],$a['title'],'',$a['columns'],$a['rows']);
$csv = ob_get_clean();
if (!str_contains($csv,'20/11/2026 14:35') || !str_contains($csv,'ata-publica.pdf')
    || str_contains($csv,'ata-sigilosa.pdf') || str_contains($csv,'Deprecated')) {
    throw new RuntimeException('O CSV não preservou a data de envio ou a exclusão de atas sigilosas.');
}

// Integridade operacional: mesmos schema e sentinela descartáveis.
$fixtureStage = 'pauta_delete_atomic';
$pdo->exec("INSERT INTO sala_audiencias_pauta_alocados VALUES ('FIX-PB','PB','U7','specific',NOW())");
$before = snapshot69p($peer, ['sala_audiencias_pauta', 'sala_audiencias_pauta_alocados']);
$pdo->exec("CREATE TRIGGER fixture_pauta_delete BEFORE DELETE ON sala_audiencias_pauta_alocados FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture_delete'");
try {
    $service->delete('PA', 'synthetic');
    throw new RuntimeException('Falha sintética de persistência não propagada.');
} catch (PDOException $exception) {
    if ((string) $exception->getCode() !== '45000') throw $exception;
}
if ($pdo->inTransaction() || snapshot69p($peer, array_keys($before)) !== $before) {
    throw new RuntimeException('Pauta ou alocações alteradas sem confirmação.');
}
$pdo->exec('DROP TRIGGER fixture_pauta_delete');
if (!$service->delete('PA', 'synthetic') || $service->delete('PA', 'synthetic')
    || (int) $peer->query("SELECT ativo FROM sala_audiencias_pauta WHERE id_pauta='PA'")->fetchColumn() !== 0
    || $peer->query('SELECT pauta_id FROM sala_audiencias_pauta_alocados')->fetchAll(PDO::FETCH_COLUMN) !== ['PB']) {
    throw new RuntimeException('Exclusão da pauta não foi seletiva ou repetível.');
}

$fixtureStage = 'oficios_sequence';
require_once '/repo/app/services/OficiosGabineteService.php';
$pdo->exec('CREATE TABLE oficios_gabinete (
    id VARCHAR(40) PRIMARY KEY, processo_id VARCHAR(40), numero_processo VARCHAR(40),
    ano INT NOT NULL, numero_sequencial INT NOT NULL, tipo_oficio VARCHAR(100), status VARCHAR(30),
    criado_por VARCHAR(40), atualizado_por VARCHAR(40), created_at DATETIME, updated_at DATETIME,
    UNIQUE (ano,numero_sequencial)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
$ano = (int) date('Y');
$old = $pdo->prepare("INSERT INTO oficios_gabinete (id,ano,numero_sequencial) VALUES ('OFG-OUTRO-ANO',?,10)");
$old->execute([$ano - 1]);
$issuer = new OficiosGabineteService($pdo);
$anotherIssuer = new OficiosGabineteService($peer);
$oficio = ['tipo_oficio' => 'Outros'];
$first = $issuer->create($oficio, 'synthetic');
$lockName = 'fokus_ofg_' . substr(hash('sha256', 'rei69_pauta_test:' . $ano), 0, 48);
$controlLock = $pdo->prepare('SELECT GET_LOCK(?,0)');
$controlLock->execute([$lockName]);
if ((int) $controlLock->fetchColumn() !== 1) throw new RuntimeException('Lock de controle indisponível.');
$controlLock->closeCursor();
try {
    foreach ([fn () => $anotherIssuer->create($oficio, 'synthetic'), fn () => $anotherIssuer->delete($first, 'synthetic')] as $op) {
        try {
            $op();
            throw new LogicException('Mutação não esperou a reserva anual.');
        } catch (RuntimeException $exception) {
            if (!str_contains($exception->getMessage(), 'sequencial de ofícios está ocupado') || $peer->inTransaction()) throw $exception;
        }
    }
} finally {
    $unlock = $pdo->prepare('SELECT RELEASE_LOCK(?)');
    $unlock->execute([$lockName]);
    $unlock->closeCursor();
}
$second = $anotherIssuer->create($oficio, 'synthetic');
try {
    $issuer->delete($first, 'synthetic');
    throw new RuntimeException('O penúltimo ofício foi removido.');
} catch (InvalidArgumentException) {
}
if (!$issuer->delete($second, 'synthetic')['deleted'] || !$issuer->delete($first, 'synthetic')['deleted']) {
    throw new RuntimeException('Exclusão em ordem inversa ao cadastro não foi confirmada.');
}
$replacement = $anotherIssuer->create($oficio, 'synthetic');
if ((int) $peer->query("SELECT numero_sequencial FROM oficios_gabinete WHERE ano=$ano")->fetchColumn() !== 1
    || $peer->query("SELECT id FROM oficios_gabinete WHERE ano< $ano")->fetchAll(PDO::FETCH_COLUMN) !== ['OFG-OUTRO-ANO']
    || $replacement === $first) {
    throw new RuntimeException('Sequencial pós-exclusão ou outro exercício mudou indevidamente.');
}

$fixtureStage = 'feriados_cleanup';
require_once '/repo/app/services/FeriadosService.php';
$pdo->exec('CREATE TABLE feriados (
    id VARCHAR(64) PRIMARY KEY, tipo_feriado VARCHAR(32), data_inicio DATE, data_fim DATE,
    regra_data VARCHAR(32), descricao VARCHAR(255), ativo INT, created_at DATETIME, updated_at DATETIME) ENGINE=InnoDB');
$calendarConnection = new class($dsn, 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]) extends PDO {
    public string $fixtureFailure = '';
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        if ($this->fixtureFailure === '' || !str_contains($query, 'RELEASE_LOCK(')) {
            return parent::query($query, $fetchMode, ...$fetchModeArgs);
        }
        $at = $this->fixtureFailure;
        $this->fixtureFailure = '';
        if ($at === 'after') parent::query($query, $fetchMode, ...$fetchModeArgs)->closeCursor();
        throw new PDOException('Falha artificial no encerramento do bloqueio.');
    }
};
$calendar = new FeriadosService($calendarConnection);
foreach (['before','after'] as $pos) {
    $calendarConnection->fixtureFailure = $pos;
    $holiday = $calendar->create(['tipo_feriado'=>'municipal', 'data_inicio'=>'2040-05-01',
        'data_fim'=>'2040-05-01', 'regra_data'=>'unica', 'ativo'=>0, 'descricao'=>'Sintético']);
    $found = $peer->prepare('SELECT id FROM feriados WHERE id=?');
    $found->execute([$holiday['id']]);
    if ($found->fetchColumn() !== $holiday['id'] || (int) $peer->query("SELECT IS_FREE_LOCK('fokus-law-feriados-recalc')")->fetchColumn() !== 1) {
        throw new RuntimeException('O resultado confirmado ou a liberação do feriado não foi preservado.');
    }
}
$calendarConnection->fixtureFailure = 'before';
try {
    $calendar->delete('FER-' . str_repeat('1', 26));
    throw new RuntimeException('Erro de operação ausente.');
} catch (InvalidArgumentException) {
}
if ((int) $peer->query('SELECT COUNT(*) FROM feriados')->fetchColumn() !== 2
    || (int) $peer->query("SELECT IS_FREE_LOCK('fokus-law-feriados-recalc')")->fetchColumn() !== 1) {
    throw new RuntimeException('Rollback ou liberação após erro não confirmados.');
}

$fixtureStage = 'guias_readonly';
require_once '/repo/app/services/GuiasService.php';
$pdo->exec('ALTER TABLE guias DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci,
    MODIFY id VARCHAR(40) COLLATE utf8mb4_unicode_ci, MODIFY status VARCHAR(40) COLLATE utf8mb4_unicode_ci,
    ADD numero_processo VARCHAR(40), ADD processo_id VARCHAR(40), ADD parte_id VARCHAR(40), ADD denunciado VARCHAR(120),
    ADD tipo VARCHAR(40), ADD etapa VARCHAR(40), ADD data_fato DATE, ADD dias_multa INT, ADD valor_multa DECIMAL(10,2),
    ADD updated_at DATETIME, ADD criado_por VARCHAR(40), ADD atualizado_por VARCHAR(40)');
$pdo->exec('ALTER TABLE guias_subtarefas ADD dados_especificos TEXT, ADD created_at DATETIME');
$pdo->exec('CREATE TABLE guias_alocados (id VARCHAR(40), guia_id VARCHAR(40), usuario_id VARCHAR(40), tipo VARCHAR(40), created_at DATETIME)
    ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
$pdo->exec('CREATE TABLE salario_minimo (vigencia_inicio DATE, valor DECIMAL(10,2)) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE alocacoes_regras (
    id CHAR(30) NOT NULL PRIMARY KEY,
    regra VARCHAR(120) NOT NULL,
    descricao VARCHAR(255) NOT NULL,
    usuario_id CHAR(30) NOT NULL,
    usuario_atualiza_id CHAR(30) DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_alocacoes_regras_regra (regra),
    KEY idx_alocacoes_regras_usuario (usuario_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci');
$pdo->exec("INSERT INTO alocacoes_regras (id,regra,descricao,usuario_id) VALUES
    ('RULE-GUIAS','ALLOCATE-GUIAS','Regra sintética de guias','synthetic')");
$pdo->exec("INSERT INTO salario_minimo VALUES ('2020-01-01',1500)");
$pdo->exec("INSERT INTO guias (id,status,numero_processo,denunciado,tipo,data_fato,dias_multa,valor_multa,updated_at) VALUES
    ('LEG-NULL','pendente','fixture-focus','Pessoa; Sintética','definitiva','2020-06-01',60,NULL,'2026-11-01'),
    ('LEG-VAL','pendente','fixture-focus-2','Pessoa Sintética','definitiva','2020-06-01',60,999,'2026-11-01'),
    ('FORA','pendente','outro','Fora do filtro','definitiva','2020-06-01',60,NULL,'2026-11-01')");
$guideTables = ['guias', 'guias_subtarefas', 'guias_alocados'];
$beforeGuides = snapshot69p($peer, $guideTables);
$guides = new GuiasService($pdo);
foreach ([0, 1] as $round) {
    $list = $guides->listGuias(['processo'=>'fixture-focus'],15,0);
    $map = array_column($list['rows'], null, 'IdGuia');
    if ($list['total'] !== 2 || count($map) !== 2 || (float) ($map['LEG-NULL']['valor_multa'] ?? 0) !== 3000.0
        || (float) ($map['LEG-VAL']['valor_multa'] ?? 0) !== 999.0 || $map['LEG-NULL']['SubtarefasAll'] !== []
        || (float) $guides->find('LEG-NULL')['valor_multa'] !== 3000.0) {
        throw new RuntimeException('Leitura de guias legadas ou filtros não preservados.');
    }
    $export = InternalListExportHandlers::dispatch('guias',$pdo,'synthetic',['processo'=>'fixture-focus']);
    ob_start();
    ListExportHelper::streamCsv($export['slug'],$export['title'],'',$export['columns'],$export['rows']);
    $csv = ob_get_clean();
    if (count($export['rows']) !== 2 || !str_contains($csv, '"Pessoa; Sintética"')
        || str_contains($csv, 'Fora do filtro') || str_contains($csv, 'Deprecated')
        || snapshot69p($peer, $guideTables) !== $beforeGuides) {
        throw new RuntimeException('CSV, filtros ou invariância dos registros não confirmados.');
    }
}
$guides->criarPrimeiraSubtarefa('LEG-NULL', 'synthetic');
if ((int) $peer->query("SELECT COUNT(*) FROM guias_subtarefas WHERE guia_id='LEG-NULL'")->fetchColumn() !== 8
    || (float) $peer->query("SELECT valor_multa FROM guias WHERE id='LEG-NULL'")->fetchColumn() !== 3000.0
    || $peer->query("SELECT valor_multa FROM guias WHERE id='FORA'")->fetchColumn() !== null) {
    throw new RuntimeException('Inicialização explícita não gravou apenas a guia selecionada.');
}

$fixtureStage = 'polo_validacao';
$pp = new ProcessosPartesRepository($pdo);
$before = snapshot69p($peer, ['processos_partes']);
try {
    $pp->update('AA', ['polo'=>'inválido', 'prioridade_mulher'=>true]);
    throw new LogicException('Polo inválido aceito.');
} catch (InvalidArgumentException) {}
if (snapshot69p($peer, ['processos_partes']) !== $before || !$pp->update('AA', ['polo'=>'terceiros'])
    || $peer->query("SELECT polo FROM processos_partes WHERE id='AA'")->fetchColumn() !== 'terceiros') {
    throw new RuntimeException('Validação ou isolamento de edição de polo incorretos.');
}

$fixtureStage = 'classe_prioridades';
$pdo->exec('ALTER TABLE processos ADD COLUMN classe_origem VARCHAR(10) NULL');
require_once '/repo/app/services/ProcessoClasseSyncService.php';
$pdo->exec('ALTER TABLE classes ADD codigo VARCHAR(40), ADD created_at DATETIME, ADD updated_at DATETIME');
$pdo->exec("UPDATE classes SET codigo='1' WHERE id='C'");
$pdo->exec("INSERT INTO classes (id,codigo,nome) VALUES ('C1268','1268','Medida sintética')");
$pdo->exec("INSERT INTO processos (id,numero_processo,classe_id,sigiloso) VALUES
    ('CLASS-CASE','00000016920208050001','C',0)");
$pdo->exec("INSERT INTO processo_prioridades (id,processo_id,codigo,origem) VALUES ('MANUAL-KEEP','CLASS-CASE','violencia_domestica','manual')");
$pdo->exec("CREATE TRIGGER fixture_priority_fail BEFORE INSERT ON processo_prioridades FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture_priority_fail'");
$svcClasse = new ProcessoClasseSyncService($pdo);
try {
    $svcClasse->syncFromDataJud('00000016920208050001', '1268', 'Medida sintética', true);
    throw new LogicException('Falha depois da troca de classe não propagada.');
} catch (PDOException $error) {
    if ((string) $error->getCode() !== '45000') throw $error;
}
if ($pdo->inTransaction() || $peer->query("SELECT classe_id,classe_origem FROM processos WHERE id='CLASS-CASE'")->fetch(PDO::FETCH_ASSOC)
        !== ['classe_id' => 'C', 'classe_origem' => null]
    || (int) $peer->query("SELECT COUNT(*) FROM processo_prioridades WHERE processo_id='CLASS-CASE'")->fetchColumn() !== 1) {
    throw new RuntimeException('Rollback da troca de classe não ocorreu.');
}
$pdo->exec('DROP TRIGGER fixture_priority_fail');
$pdo->exec("UPDATE processos SET classe_id='C1268' WHERE id='CLASS-CASE'");
foreach (['updated', 'noop'] as $expectedAction) {
    if ($svcClasse->syncFromDataJud('00000016920208050001','1268','Medida sintética',true)['action'] !== $expectedAction
        || $peer->query("SELECT classe_id,classe_origem FROM processos WHERE id='CLASS-CASE'")->fetch(PDO::FETCH_ASSOC)
            !== ['classe_id' => 'C1268', 'classe_origem' => 'datajud']) {
        throw new RuntimeException('Reparação de prioridade alterou indevidamente a classe ou sua origem.');
    }
}
$priorities = $peer->query("SELECT codigo,origem FROM processo_prioridades WHERE processo_id='CLASS-CASE' ORDER BY codigo")->fetchAll(PDO::FETCH_KEY_PAIR);
if (count($priorities) !== 2 || ($priorities['violencia_domestica'] ?? null) !== 'manual'
    || ($priorities['sigiloso'] ?? null) !== ProcessoPrioridadeOrigem::REGRA_DERIVADA_MENOR_OU_VD) {
    throw new RuntimeException('Prioridade ausente não conciliada ou origem manual substituída.');
}

$fixtureStage = 'edital_replay';
require_once '/repo/app/services/EditaisService.php';
$pdo->exec('CREATE TABLE editais (id VARCHAR(40) PRIMARY KEY, processo_id VARCHAR(40), tipo_edital VARCHAR(40),
    prazo_dias INTEGER, data_publicacao DATE, data_inicio_contagem DATE, data_decurso_prazo DATE,
    status VARCHAR(40), observacoes TEXT, updated_at DATETIME) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
$pdo->exec('CREATE TABLE editais_subtarefas (id VARCHAR(40) PRIMARY KEY, edital_id VARCHAR(40), tipo VARCHAR(50),
    ordem INT, status VARCHAR(40), dados_especificos TEXT, created_at DATETIME, updated_at DATETIME) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE editais_alocados (id VARCHAR(40) PRIMARY KEY, edital_id VARCHAR(40), usuario_id VARCHAR(40),
    tipo VARCHAR(40), created_at DATETIME) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
$pdo->exec("INSERT INTO editais (id,tipo_edital,prazo_dias,status) VALUES ('ED-SINT','edital',5,'aguardando publicação')");
$pdo->exec("INSERT INTO editais_subtarefas (id,edital_id,tipo,ordem,status) VALUES
    ('PUB','ED-SINT','certificacao_publicacao',1,'em_andamento'),('DEC','ED-SINT','certificacao_decurso_prazo',2,'pendente')");
$edition = new EditaisService($pdo);
$otherEdition = new EditaisService($peer);
$payload = '{"data_publicacao":"2099-11-01"}';
$pdo->beginTransaction();
try {
    $pdo->query("SELECT id FROM editais WHERE id='ED-SINT' FOR UPDATE")->closeCursor();
    try {
        $otherEdition->concluirSubtarefa('PUB', $payload, 'synthetic');
        throw new LogicException('Certificação ignorou lock do edital.');
    } catch (PDOException $error) {
        if ((int) ($error->errorInfo[1] ?? 0) !== 1205 || $peer->inTransaction()) throw $error;
    }
    $edition->concluirSubtarefa('PUB', $payload, 'synthetic');
    $pdo->commit();
} finally {
    if ($pdo->inTransaction()) $pdo->rollBack();
}
$editalTables = ['editais','editais_subtarefas'];
$initial = snapshot69p($peer, $editalTables);
if (($otherEdition->concluirSubtarefa('PUB', $payload, 'synthetic')['replayed'] ?? false) !== true
    || snapshot69p($peer, $editalTables) !== $initial) throw new RuntimeException('Replay idêntico não foi sem efeito.');
foreach (['aguardando decurso', 'concluída', 'cancelada'] as $status) {
    $pdo->prepare("UPDATE editais SET status=? WHERE id='ED-SINT'")->execute([$status]);
    $snapshot = snapshot69p($peer, $editalTables);
    try {
        $otherEdition->concluirSubtarefa('PUB', '{"data_publicacao":"2099-12-01"}', 'synthetic');
        throw new LogicException('Replay com divergência aceito.');
    } catch (InvalidArgumentException) {}
    if (snapshot69p($peer, $editalTables) !== $snapshot || $peer->inTransaction()) {
        throw new RuntimeException('Replay mudou datas, dados ou estados.');
    }
}

$fixtureStage = 'dashboard_responsaveis';
$pdo->exec("INSERT INTO usuarios VALUES ('OWNER-318','Lia','Teste'),('OTHER-318','Davi','Exemplo')");
$pdo->exec("UPDATE alocacoes_regras SET usuario_id='OWNER-318' WHERE id='RULE-GUIAS';
    INSERT INTO alocacoes_regras (id,regra,descricao,usuario_id)
    VALUES ('RULE-OFICIOS','ALLOCATE-CARTORIOOFICIOS','Regra sintética de ofícios','OTHER-318')");
$dash318 = new DashboardResumoService($peer);
$owner318 = $dash318->resumo('OWNER-318',['CARTORIO'],'CARTORIO')['setor'];
if ($owner318['responsaveis_regras'] !== ['guias'=>'Lia Teste','oficios'=>'Davi Exemplo']
    || $owner318['responsaveis_proprios'] !== ['guias'=>true,'oficios'=>false]) {
    throw new RuntimeException('Responsável por regra ou vínculo com usuário logado incorreto.');
}
$pdo->exec("UPDATE alocacoes_regras SET usuario_id='OTHER-318' WHERE regra='ALLOCATE-GUIAS'");
$pdo->exec("DELETE FROM alocacoes_regras WHERE regra='ALLOCATE-CARTORIOOFICIOS'");
$changed318 = $dash318->resumo('OTHER-318',['CARTORIO'],'CARTORIO')['setor'];
$outside318 = $dash318->resumo('OTHER-318',['GABINETE'],'GABINETE')['setor'];
if ($changed318['responsaveis_regras'] !== ['guias'=>'Davi Exemplo'] || $changed318['responsaveis_proprios'] !== ['guias'=>true]
    || $outside318['responsaveis_regras'] !== [] || $outside318['responsaveis_proprios'] !== []) {
    throw new RuntimeException('Troca/ausência da regra ou fronteira de setor não aplicada.');
}
try {
    $dash318->resumo('OTHER-318',['GABINETE'],'CARTORIO');
    throw new LogicException('Setor não autorizado aceito.');
} catch (InvalidArgumentException) {}
$fixtureStage = 'alocacao_autorizada';
require_once '/repo/app/services/OficiosCartorioService.php';
$pdo->exec('CREATE TABLE oficios_cartorio (id VARCHAR(40) PRIMARY KEY, processo_id VARCHAR(40), criado_por VARCHAR(40) NULL) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE oficios_cartorio_subtarefas (id VARCHAR(40) PRIMARY KEY, oficio_cartorio_id VARCHAR(40), tipo VARCHAR(40), ordem INT, status VARCHAR(40), created_at DATETIME, updated_at DATETIME) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE cartorio_oficios_alocados (id VARCHAR(40) PRIMARY KEY, oficio_id VARCHAR(40),
    usuario_id VARCHAR(40), tipo VARCHAR(40), created_at DATETIME) ENGINE=InnoDB');
$pdo->exec("ALTER TABLE guias_alocados ADD PRIMARY KEY (id)");
$pdo->exec("INSERT INTO usuarios (id_usuario,nome,sobrenome) VALUES
    ('owner','Fixture','Owner'),('peer','Fixture','Peer'),('gestor','Fixture','Gestor')");
$allocationModules = [
    [new GuiasService($peer), 'guias_alocados', 'guia_id'],
    [new OficiosCartorioService($peer), 'cartorio_oficios_alocados', 'oficio_id'],
    [new SalaAudienciasPautaService($peer), 'sala_audiencias_pauta_alocados', 'pauta_id'],
];
foreach ($allocationModules as [$domain,$table,$parent]) {
    $ins = $pdo->prepare("INSERT INTO `$table` (id,`$parent`,usuario_id,tipo,created_at) VALUES (?,?,?,?,NOW())");
    foreach ([['Own321','owner','specific'],['Other321','peer','specific'],['Rule321','owner','rule'],
              ['All321','owner','all'],['Unknown321','owner','legacy']] as [$id,$who,$kind]) {
        $parentId = 'FIXTURE-321-' . $id;
        if ($table === 'guias_alocados') {
            $parentInsert = $pdo->prepare("INSERT INTO guias (id,status,processo_id,created_at) VALUES (?, 'ativa', 'A', NOW())");
            $parentInsert->execute([$parentId]);
        } elseif ($table === 'cartorio_oficios_alocados') {
            $parentInsert = $pdo->prepare("INSERT INTO oficios_cartorio (id,processo_id) VALUES (?, 'A')");
            $parentInsert->execute([$parentId]);
        } else {
            $parentInsert = $pdo->prepare("INSERT INTO sala_audiencias_pauta (id_pauta,ativo,processo,status) VALUES (?,1,'A','designada')");
            $parentInsert->execute([$parentId]);
        }
        $ins->execute([$id,$parentId,$who,$kind]);
    }
    foreach (['Other321','Rule321','All321','Unknown321','Missing321'] as $nonOwned) {
        if ($domain->removeAlocado($nonOwned,'owner',false)) throw new RuntimeException('Alocação fora do escopo foi removida.');
    }
    if (!$domain->removeAlocado('Own321','owner',false) || $domain->removeAlocado('Own321','owner',false)
        || !$domain->removeAlocado('Other321','gestor',true) || !$domain->removeAlocado('Rule321','gestor',true)
        || !$domain->removeAlocado('All321','gestor',true) || $domain->removeAlocado('Unknown321','gestor',true)) {
        throw new RuntimeException('Remoções permitidas ou tratamento de tipo desconhecido incorretos.');
    }
    if ($table === 'sala_audiencias_pauta_alocados') {
        $movement = $pdo->prepare("SELECT usuario_id,responsavel_usuario_id,responsavel_anterior_usuario_id,processo_id,origem_alocacao,regra_alocacao FROM tarefa_movimentacoes WHERE entidade_tipo='audiencia' AND entidade_id=? AND evento='assigned' ORDER BY id DESC LIMIT 1");
        $movement->execute(['FIXTURE-321-Rule321']);
        if ($movement->fetch(PDO::FETCH_ASSOC) !== [
            'usuario_id'=>'gestor','responsavel_usuario_id'=>null,'responsavel_anterior_usuario_id'=>'owner',
            'processo_id'=>'A','origem_alocacao'=>'automatic','regra_alocacao'=>null,
        ]) throw new RuntimeException('Remoção de regra legada precisa registrar ator, processo e responsável anterior sem inventar código.');
    }
    if ($table === 'guias_alocados') {
        $pdo->exec("INSERT INTO guias (id,status,processo_id,created_at) VALUES ('FIXTURE-321','ativa','A',NOW())");
    } elseif ($table === 'cartorio_oficios_alocados') {
        $pdo->exec("INSERT INTO oficios_cartorio (id,processo_id) VALUES ('FIXTURE-321','A')");
    } else {
        $pdo->exec("INSERT INTO sala_audiencias_pauta (id_pauta,ativo,processo,status) VALUES ('FIXTURE-321',1,'A','designada')");
    }
    $ins->execute(['Concurrent321','FIXTURE-321','owner','specific']);
    $pdo->beginTransaction();
    try {
        $pdo->exec("UPDATE `$table` SET tipo='rule' WHERE id='Concurrent321'");
        try {
            $domain->removeAlocado('Concurrent321','owner',false);
            throw new LogicException('A exclusão não aguardou o registro persistido.');
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) !== 1205) throw $e;
        }
        $pdo->commit();
    } finally {
        if ($pdo->inTransaction()) $pdo->rollBack();
    }
    if ($domain->removeAlocado('Concurrent321','owner',false) || !$domain->removeAlocado('Concurrent321','gestor',true)) {
        throw new RuntimeException('A nova versão persistida não foi respeitada.');
    }
}

require_once '/repo/tests/processos/vara-migration-contract.php';
testVaraMigrationContract($pdo, 'A');
testNivelSigiloMigrationContract($pdo, 'A');
echo "PASS REI69 pauta cross-process synthetic service regression\n";
