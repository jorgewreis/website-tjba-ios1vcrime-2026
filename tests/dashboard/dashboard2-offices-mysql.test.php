<?php
declare(strict_types=1);

$runId = (string) getenv('D2OFFICES_TEST_RUN_ID');
$marker = (string) getenv('D2OFFICES_TEST_DISPOSABLE_MARKER');
$dsn = (string) getenv('D2OFFICES_MYSQL_DSN');
if (getenv('D2OFFICES_TEST_DISPOSABLE') !== '1'
    || !preg_match('/^[a-f0-9]{32}$/', $runId)
    || !preg_match('/^[a-f0-9]{64}$/', $marker)
    || $dsn !== 'mysql:unix_socket=/var/run/mysqld/mysqld.sock;dbname=d2offices_test;charset=utf8mb4'
    || getenv('D2OFFICES_MYSQL_USER') !== 'root') {
    fwrite(STDERR, "FAIL CLOSED: disposable MySQL fixture configuration invalid\n");
    exit(90);
}
require_once '/repo/app/services/DashboardResumoService.php';
require_once '/repo/app/helpers/Dashboard2Payload.php';
require_once '/repo/app/access/AccessEvaluator.php';
$pdo = new PDO($dsn, 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 20]);
$guard = $pdo->prepare('SELECT COUNT(*) FROM d2offices_disposable_guard WHERE run_id=:run_id AND marker=:marker');
$guard->execute([':run_id' => $runId, ':marker' => $marker]);
if ((int) $guard->fetchColumn() !== 1) throw new RuntimeException('Disposable MySQL marker mismatch.');
$pdo->exec("SET SESSION sql_mode='ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
$pdo->exec("SET SESSION time_zone='-03:00'");
date_default_timezone_set('America/Bahia');
$day = new DateTimeImmutable('today');
$pdo->exec("CREATE TABLE cartas_expedidas (id VARCHAR(40) PRIMARY KEY, status VARCHAR(40) NOT NULL DEFAULT 'concluida', prazo_dias INT NOT NULL DEFAULT 0, criado_por VARCHAR(64) NULL, created_at DATETIME NULL) ENGINE=InnoDB");
$pdo->exec('CREATE TABLE alocacoes_regras (id VARCHAR(40) PRIMARY KEY, regra VARCHAR(120) NOT NULL, descricao VARCHAR(255) NOT NULL, usuario_id VARCHAR(40) NULL, usuario_atualiza_id VARCHAR(40) NULL, created_at DATETIME NULL, updated_at DATETIME NULL) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE usuarios (id_usuario VARCHAR(40) PRIMARY KEY, nome VARCHAR(120) NOT NULL, sobrenome VARCHAR(120) NULL, instituicao VARCHAR(160) NULL, cadastro_ativo TINYINT(1) NULL) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE cartas_expedidas_alocados (id VARCHAR(40) PRIMARY KEY, carta_expedida_id VARCHAR(40) NOT NULL, usuario_id VARCHAR(40) NOT NULL, tipo VARCHAR(24) NOT NULL, created_at DATETIME NULL, KEY idx_test_alocados_carta (carta_expedida_id)) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE usuario_perfil (usuario VARCHAR(40) NOT NULL, perfil VARCHAR(40) NOT NULL) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE setores (id_setor VARCHAR(40) PRIMARY KEY, nome VARCHAR(120) NOT NULL, codigo_area VARCHAR(40) NULL, ativo TINYINT(1) NOT NULL DEFAULT 1) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE usuario_setor (usuario VARCHAR(40) NOT NULL, setor VARCHAR(40) NOT NULL) ENGINE=InnoDB');
$pdo->exec("CREATE TABLE cartas_recebidas (id VARCHAR(40) PRIMARY KEY, status VARCHAR(40) NOT NULL DEFAULT 'concluida', prazo_dias INT NOT NULL DEFAULT 0, data_recebimento DATE NULL, created_at DATETIME NULL) ENGINE=InnoDB");
$pdo->exec('CREATE TABLE cartas_expedidas_subtarefas (id VARCHAR(40) PRIMARY KEY, carta_expedida_id VARCHAR(40) NOT NULL, tipo VARCHAR(40) NOT NULL, ordem INT NULL, status VARCHAR(40) NULL, created_at DATETIME NULL, updated_at DATETIME NULL) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE cartas_recebidas_subtarefas (id VARCHAR(40) PRIMARY KEY, carta_recebida_id VARCHAR(40) NOT NULL, tipo VARCHAR(40) NOT NULL, ordem INT NULL, status VARCHAR(40) NULL, created_at DATETIME NULL, updated_at DATETIME NULL) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE guias (id VARCHAR(40) PRIMARY KEY, status VARCHAR(40) NULL, created_at DATETIME NULL) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE guias_subtarefas (id VARCHAR(40) PRIMARY KEY, guia_id VARCHAR(40) NOT NULL, tipo VARCHAR(40) NOT NULL, ordem INT NULL, status VARCHAR(40) NULL, updated_at DATETIME NULL) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE editais_subtarefas (id VARCHAR(40) PRIMARY KEY, edital_id VARCHAR(40) NOT NULL, tipo VARCHAR(40) NOT NULL, status VARCHAR(40) NULL, created_at DATETIME NULL, updated_at DATETIME NULL) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE oficios_cartorio_subtarefas (id VARCHAR(40) PRIMARY KEY, oficio_cartorio_id VARCHAR(40) NOT NULL, tipo VARCHAR(40) NOT NULL, ordem INT NULL, status VARCHAR(40) NULL, created_at DATETIME NULL, updated_at DATETIME NULL) ENGINE=InnoDB');
foreach (['oficios_cartorio', 'oficios_gabinete'] as $table) {
    $pdo->exec("CREATE TABLE `$table` (id VARCHAR(40) PRIMARY KEY, status VARCHAR(40) NULL, criado_por VARCHAR(64) NULL, created_at DATETIME NULL) ENGINE=InnoDB");
}
$pdo->exec('CREATE TABLE editais (id VARCHAR(40) PRIMARY KEY, status VARCHAR(40) NULL, criado_por VARCHAR(64) NULL, created_at DATETIME NULL) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE editais_alocados (id VARCHAR(40) PRIMARY KEY, edital_id VARCHAR(40) NOT NULL, usuario_id VARCHAR(40) NOT NULL, tipo VARCHAR(20) NOT NULL, created_at DATETIME NULL) ENGINE=InnoDB');
$pdo->exec("CREATE TABLE sala_audiencias_pauta (id VARCHAR(40) PRIMARY KEY, id_pauta VARCHAR(40) UNIQUE, data_audiencia DATE NULL, hora_audiencia TIME NULL, tipo_audiencia VARCHAR(120) NULL, localizacao VARCHAR(255) NULL, status VARCHAR(40) NULL, ativo TINYINT(1) NOT NULL DEFAULT 1, criado_por VARCHAR(64) NULL, created_at DATETIME NULL) ENGINE=InnoDB");
$pdo->exec('CREATE TABLE partes (id VARCHAR(40) PRIMARY KEY, cpf VARCHAR(14) NULL, nome_completo VARCHAR(255) NOT NULL, sexo VARCHAR(20) NULL, data_nascimento DATE NULL, profissao VARCHAR(120) NULL, criado_por CHAR(30) NULL, created_at DATETIME NULL, updated_at DATETIME NULL, KEY idx_partes_criador_created_at (criado_por, created_at)) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE cejusc_registros (id VARCHAR(40) PRIMARY KEY, criado_por VARCHAR(64) NULL, created_at DATETIME NULL) ENGINE=InnoDB');
$empty = (new DashboardResumoService($pdo, true))->resumo('synthetic-user', ['CARTORIO'])['geral']['oficios_cadastrados']['ultimos_30_dias'];
if ($empty['cartorio'] !== array_fill(0, 30, 0) || $empty['gabinete'] !== array_fill(0, 30, 0)
    || $empty['totais'] !== ['cartorio' => 0, 'gabinete' => 0]) {
    throw new RuntimeException('An empty, available source must return zero, not unavailable.');
}
$insert = $pdo->prepare('INSERT INTO oficios_cartorio (id,created_at) VALUES (?,?)');
foreach ([['before', -30, '23:59:59'], ['first', -29, '00:00:00'], ['last', 0, '23:59:59'], ['after', 1, '00:00:00']] as [$id, $offset, $time]) {
    $insert->execute([$id, $day->modify(sprintf('%+d days', $offset))->format('Y-m-d') . ' ' . $time]);
}
$insert = $pdo->prepare('INSERT INTO oficios_gabinete (id,created_at) VALUES (?,?)');
$insert->execute(['today', $day->format('Y-m-d') . ' 12:00:00']);
$get = static function (PDO $db): array {
    $payload = (new DashboardResumoService($db, true))->resumo('synthetic-user', ['CARTORIO']);
    return $payload['geral']['oficios_cadastrados']['ultimos_30_dias'];
};
$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };
$letters = static function (PDO $db): array {
    return (new DashboardResumoService($db, true))->resumo('synthetic-user', ['CARTORIO'])['geral']['cartas_cadastradas']['ultimos_30_dias'];
};
$letterSeries = $letters($pdo);
$assert($letterSeries['expedidas'] === array_fill(0, 30, 0) && $letterSeries['recebidas'] === array_fill(0, 30, 0), 'Empty letter sources must return zero series.');
$insert = $pdo->prepare('INSERT INTO cartas_expedidas (id,created_at) VALUES (?,?)');
foreach ([['before', -30, '23:59:59'], ['first', -29, '00:00:00'], ['last', 0, '23:59:59'], ['after', 1, '00:00:00']] as [$id, $offset, $time]) {
    $insert->execute([$id, $day->modify(sprintf('%+d days', $offset))->format('Y-m-d') . ' ' . $time]);
}
$letterSeries = $letters($pdo);
$assert(count($letterSeries['labels']) === 30 && $letterSeries['expedidas'][0] === 1 && $letterSeries['expedidas'][29] === 1 && array_sum($letterSeries['expedidas']) === 2, 'Letter registration boundaries or counts incorrect.');
foreach ([7 => 1, 30 => 2, 90 => 3] as $periodDays => $expected) {
    $summary = (new DashboardResumoService($pdo, true))->resumo('synthetic-user', ['CARTORIO'], null, $periodDays);
    $letterPeriod = $summary['geral']['cartas_cadastradas']['periodo'];
    $assert($summary['periodo_dias'] === $periodDays && count($letterPeriod['labels']) === $periodDays, 'Letter series length must match selected period.');
    $assert(array_sum($letterPeriod['expedidas']) === $expected && array_sum($letterPeriod['recebidas']) === 0, 'Letter selected-window totals do not reconcile at ' . $periodDays . ' days.');
}
$pdo->exec("INSERT INTO cartas_expedidas (id,created_at) VALUES ('unknown',NULL)");
$letterSeries = $letters($pdo);
$assert($letterSeries['expedidas'] === array_fill(0, 30, null), 'Letter registration with missing date must fail closed.');
$pdo->exec("DELETE FROM cartas_expedidas WHERE id='unknown'");
$pdo->exec("SET SESSION time_zone='+00:00'");
$letterSeries = $letters($pdo);
$assert($letterSeries['expedidas'] === array_fill(0, 30, null) && $letterSeries['recebidas'] === array_fill(0, 30, null), 'Letter timezone mismatch must fail closed.');
$pdo->exec("SET SESSION time_zone='-03:00'");

$result = $get($pdo);
$assert(count($result['labels']) === 30 && count($result['cartorio']) === 30 && count($result['gabinete']) === 30, 'Expected exactly 30 daily values.');
$assert($result['labels'][0] === $day->modify('-29 days')->format('d/m') && $result['labels'][29] === $day->format('d/m'), 'Incorrect date labels.');
$assert($result['cartorio'][0] === 1 && $result['cartorio'][29] === 1 && array_sum($result['cartorio']) === 2, 'Cartório period boundaries or counts incorrect.');
$assert($result['gabinete'][29] === 1 && array_sum($result['gabinete']) === 1, 'Gabinete series incorrect.');
$assert($result['totais'] === ['cartorio' => 2, 'gabinete' => 1], 'Series totals do not reconcile.');
$periodSummary = static function (PDO $db, int $days): array {
    return (new DashboardResumoService($db, true))->resumo('synthetic-user', ['CARTORIO'], null, $days);
};
foreach ([7, 30, 90] as $periodDays) {
    $summary = $periodSummary($pdo, $periodDays);
    $officePeriod = $summary['geral']['oficios_cadastrados']['periodo'];
    $expectedBoundaryCount = $periodDays === 7 ? 1 : ($periodDays === 30 ? 2 : 3);
    $assert($summary['periodo_dias'] === $periodDays, 'Summary must expose requested period.');
    $assert(count($officePeriod['labels']) === $periodDays && count($officePeriod['cartorio']) === $periodDays, 'Office series length must match selected period.');
    $assert(array_sum($officePeriod['cartorio']) === $expectedBoundaryCount && $officePeriod['totais']['cartorio'] === $expectedBoundaryCount, 'Office selected-window total must reconcile at ' . $periodDays . ' days.');
    $assert(array_sum($officePeriod['gabinete']) === 1 && $officePeriod['totais']['gabinete'] === 1, 'Gabinete selected-window total must reconcile at ' . $periodDays . ' days.');
}
$beforeComparisonWindow = $periodSummary($pdo, 7)['geral']['oficios_cadastrados']['periodo'];
$pdo->prepare('INSERT INTO oficios_cartorio (id,criado_por,created_at) VALUES (?,?,?)')
    ->execute(['previous-window-office', 'synthetic-user', $day->modify('-7 days')->format('Y-m-d') . ' 12:00:00']);
$afterComparisonWindow = $periodSummary($pdo, 7)['geral']['oficios_cadastrados']['periodo'];
$assert($afterComparisonWindow['totais']['cartorio'] === $beforeComparisonWindow['totais']['cartorio']
    && $afterComparisonWindow['previous_total'] === $beforeComparisonWindow['previous_total'] + 1,
    'Unit KPI variation must compare the selected period with the immediately preceding window of equal duration.');
$pdo->exec("CREATE TABLE tarefa_movimentacoes (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, entidade_tipo VARCHAR(32) NOT NULL, entidade_id VARCHAR(64) NOT NULL, subtarefa_id VARCHAR(64) NULL, evento VARCHAR(24) NOT NULL, etapa VARCHAR(64) NULL, usuario_id VARCHAR(128) NOT NULL, ocorrido_em_utc DATETIME(6) NOT NULL, KEY idx_event_stage_time (evento,etapa,ocorrido_em_utc)) ENGINE=InnoDB");
$pdo->exec('CREATE TABLE dashboard2_metric_coverage (metric_key VARCHAR(64) PRIMARY KEY, coverage_started_at_utc DATETIME(6) NOT NULL) ENGINE=InnoDB');
$pdo->prepare('INSERT INTO partes (id,nome_completo,criado_por,created_at) VALUES (?,?,?,?)')->execute(['legacy-attribution-unknown', 'Pessoa legada', 'synthetic-user', $day->modify('-3 days')->format('Y-m-d') . ' 12:00:00']);
$pdo->prepare('INSERT INTO partes (id,nome_completo,criado_por,created_at) VALUES (?,?,?,?)')->execute(['tracked-person-unattributed', 'Pessoa sem autoria', null, $day->format('Y-m-d') . ' 10:00:00']);
require_once '/repo/app/repositories/PartesRepository.php';
(new PartesRepository($pdo))->insert(['id' => 'tracked-person', 'nome_completo' => 'Pessoa Sintética'], 'synthetic-user');
$coverageInsert = $pdo->prepare('INSERT INTO dashboard2_metric_coverage (metric_key,coverage_started_at_utc) VALUES (?,?)');
$coverageInsert->execute(['tarefa_movimentacoes', $day->modify('-100 days')->setTime(0, 0)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u')]);
$guideInsert = $pdo->prepare("INSERT INTO tarefa_movimentacoes (entidade_tipo,entidade_id,evento,etapa,usuario_id,ocorrido_em_utc) VALUES ('guia',?,'stage_completed','expedicao_guia','synthetic-user',?)");
foreach ([['guide-before', -30], ['guide-first', -29], ['guide-last', 0], ['guide-after', 1]] as [$id, $offset]) {
    $occurredUtc = $day->modify(sprintf('%+d days', $offset))->setTime($offset === 0 ? 0 : 12, 0)->setTimezone(new DateTimeZone('UTC'));
    $guideInsert->execute([$id, $occurredUtc->format('Y-m-d H:i:s.u')]);
}
foreach ([7 => 1, 30 => 2, 90 => 3] as $periodDays => $expected) {
    $series = $periodSummary($pdo, $periodDays)['geral']['guias_expedidas']['periodo'];
    $assert(count($series['labels']) === $periodDays && count($series['values']) === $periodDays, 'Guide series length must match selected period.');
    $assert($series['complete'] === true && $series['total'] === $expected && array_sum($series['values']) === $expected, 'Guide selected-window total must reconcile at ' . $periodDays . ' days.');
    $assert($series['previous_complete'] === true && is_int($series['previous_total']), 'Guide comparison window must be available only when the event ledger covers it.');
}
$guide30 = $periodSummary($pdo, 30)['geral']['guias_expedidas']['periodo'];
$assert($guide30['previous_total'] === 1, 'Guide variation must use the complete immediately preceding 30-day event window.');

$editais = static function (PDO $db): array {
    return (new DashboardResumoService($db, true))->resumo('synthetic-user', ['CARTORIO'])['geral']['editais_cadastrados']['ultimos_30_dias'];
};
$result = $editais($pdo);
$assert($result['values'] === array_fill(0, 30, 0) && $result['total'] === 0, 'Empty editais source must return zero.');
$insert = $pdo->prepare('INSERT INTO editais (id,created_at) VALUES (?,?)');
foreach ([['before', -30, '23:59:59'], ['first', -29, '00:00:00'], ['last', 0, '23:59:59'], ['after', 1, '00:00:00']] as [$id, $offset, $time]) {
    $insert->execute([$id, $day->modify(sprintf('%+d days', $offset))->format('Y-m-d') . ' ' . $time]);
}
$result = $editais($pdo);
$assert(count($result['labels']) === 30 && $result['labels'][0] === $day->modify('-29 days')->format('d/m') && $result['labels'][29] === $day->format('d/m'), 'Incorrect edital labels.');
$assert($result['values'][0] === 1 && $result['values'][29] === 1 && array_sum($result['values']) === 2 && $result['total'] === 2, 'Edital boundaries or total incorrect.');
foreach ([7 => 1, 30 => 2, 90 => 3] as $periodDays => $expected) {
    $series = $periodSummary($pdo, $periodDays)['geral']['editais_cadastrados']['periodo'];
    $assert(count($series['labels']) === $periodDays && array_sum($series['values']) === $expected && $series['total'] === $expected, 'Edict selected-window total incorrect at ' . $periodDays . ' days.');
}
$pdo->exec("INSERT INTO editais (id,created_at) VALUES ('unknown',NULL)");
$result = $editais($pdo);
$assert($result['values'] === array_fill(0, 30, null) && $result['total'] === null, 'Edital with missing date must fail closed.');
$pdo->exec("DELETE FROM editais WHERE id='unknown'");
$pdo->exec("INSERT INTO oficios_cartorio (id,created_at) VALUES ('unknown',NULL)");
$result = $get($pdo);
$assert($result['cartorio'] === array_fill(0, 30, null) && $result['totais']['cartorio'] === null && $result['totais']['gabinete'] === 1, 'Unknown office date must affect only its own source.');
$pdo->exec("DELETE FROM oficios_cartorio WHERE id='unknown'");
$pdo->exec("SET SESSION sql_mode='ONLY_FULL_GROUP_BY'");
$pdo->exec("INSERT INTO oficios_cartorio (id,created_at) VALUES ('zero-date','0000-00-00 00:00:00')");
$pdo->exec("SET SESSION sql_mode='ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
$result = $get($pdo);
$assert($result['cartorio'] === array_fill(0, 30, null) && $result['totais']['cartorio'] === null, 'Invalid zero date must fail closed.');
$pdo->exec("DELETE FROM oficios_cartorio WHERE id='zero-date'");
$pdo->exec('DROP TABLE editais');
$result = $editais($pdo);
$assert($result['values'] === array_fill(0, 30, null) && $result['total'] === null, 'Missing editais table must be unavailable.');
$pdo->exec('CREATE TABLE editais (id VARCHAR(40) PRIMARY KEY) ENGINE=InnoDB');
$result = $editais($pdo);
$assert($result['values'] === array_fill(0, 30, null) && $result['total'] === null, 'Missing editais date column must be unavailable.');
$pdo->exec('DROP TABLE editais');
$pdo->exec('CREATE TABLE editais (id VARCHAR(40) PRIMARY KEY, status VARCHAR(40) NULL, criado_por VARCHAR(64) NULL, created_at DATETIME NULL) ENGINE=InnoDB');

$hearings = static function (PDO $db): array {
    return (new DashboardResumoService($db, true))->resumo('synthetic-user', ['CARTORIO'])['geral']['audiencias_cadastradas']['ultimos_30_dias'];
};
$result = $hearings($pdo);
$assert($result['values'] === array_fill(0, 30, 0) && $result['total'] === 0, 'Empty hearing source must return zero.');
$insert = $pdo->prepare('INSERT INTO sala_audiencias_pauta (id,created_at) VALUES (?,?)');
foreach ([['before', -30, '23:59:59'], ['first', -29, '00:00:00'], ['last', 0, '23:59:59'], ['after', 1, '00:00:00']] as [$id, $offset, $time]) {
    $insert->execute([$id, $day->modify(sprintf('%+d days', $offset))->format('Y-m-d') . ' ' . $time]);
}
$result = $hearings($pdo);
$assert(count($result['labels']) === 30 && $result['values'][0] === 1 && $result['values'][29] === 1 && $result['total'] === 2 && array_sum($result['values']) === 2, 'Hearing boundaries or total incorrect.');
foreach ([7 => 1, 30 => 2, 90 => 3] as $periodDays => $expected) {
    $series = $periodSummary($pdo, $periodDays)['geral']['audiencias_cadastradas']['periodo'];
    $assert(count($series['labels']) === $periodDays && array_sum($series['values']) === $expected && $series['total'] === $expected, 'Hearing selected-window total incorrect at ' . $periodDays . ' days.');
}
$agendaInsert = $pdo->prepare('INSERT INTO sala_audiencias_pauta (id,id_pauta,data_audiencia,hora_audiencia,tipo_audiencia,localizacao,status,ativo) VALUES (?,?,?,?,?,?,?,?)');
$agendaInsert->execute(['agenda-today', 'agenda-today', $day->format('Y-m-d'), '09:30:00', 'Instrução', 'Sala 01', 'designada', 1]);
$agendaInsert->execute(['agenda-last-day', 'agenda-last-day', $day->modify('+6 days')->format('Y-m-d'), '14:00:00', 'Custódia', 'Sala 02', 'designada', 1]);
$agendaInsert->execute(['agenda-cancelled', 'agenda-cancelled', $day->modify('+2 days')->format('Y-m-d'), '10:00:00', 'Cancelada', 'Sala 03', 'cancelada', 1]);
$agendaInsert->execute(['agenda-inactive', 'agenda-inactive', $day->format('Y-m-d'), '11:00:00', 'Inativa', 'Sala 03', 'designada', 0]);
$agenda = (new DashboardResumoService($pdo, true))->resumo('synthetic-user', ['CARTORIO', 'AUDIENCIAS'])['agenda'];
$assert($agenda['disponivel'] === true && $agenda['total'] === 2 && count($agenda['dias']) === 7, 'Agenda must expose only active, non-cancelled hearings in the Bahia D0..D+6 window.');
$assert(count($agenda['dias'][0]['eventos']) === 1 && $agenda['dias'][0]['eventos'][0]['time'] === '09:30', 'Agenda today event details are not mapped.');
$assert(count($agenda['dias'][6]['eventos']) === 1 && $agenda['dias'][6]['eventos'][0]['title'] === 'Custódia', 'Agenda must include D+6.');
$assert(!array_key_exists('processo', $agenda['dias'][0]['eventos'][0]) && !array_key_exists('id_pauta', $agenda['dias'][0]['eventos'][0]), 'Agenda must not expose process or internal schedule identifiers.');
$unauthorizedAgenda = (new DashboardResumoService($pdo, true))->resumo('synthetic-user', ['CARTORIO'])['agenda'];
$assert($unauthorizedAgenda['disponivel'] === false && $unauthorizedAgenda['total'] === null, 'Agenda must be unavailable to profiles without the hearings area.');
$pdo->exec('ALTER TABLE sala_audiencias_pauta ADD COLUMN processo VARCHAR(40) NULL');
$pdo->exec('CREATE TABLE processos (id VARCHAR(40) PRIMARY KEY, numero_processo VARCHAR(40), classe_id VARCHAR(40), sigiloso TINYINT NULL) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE classes (id VARCHAR(40) PRIMARY KEY, nome VARCHAR(120), codigo VARCHAR(40)) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE processos_partes (id VARCHAR(40) PRIMARY KEY, processo_id VARCHAR(40), parte_id VARCHAR(40), prioridade_crianca_adolescente TINYINT NULL) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE processo_prioridades (id VARCHAR(40) PRIMARY KEY, processo_id VARCHAR(40), codigo VARCHAR(80), origem VARCHAR(40), regra_detalhe TEXT NULL, created_at DATETIME NULL) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE assuntos (id VARCHAR(40) PRIMARY KEY, codigo VARCHAR(40), descricao VARCHAR(120)) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE processo_assuntos (id VARCHAR(40) PRIMARY KEY, processo_id VARCHAR(40), assunto_id VARCHAR(40), origem VARCHAR(40), created_at DATETIME NULL, updated_at DATETIME NULL) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE sala_audiencias_pauta_alocados (id VARCHAR(40) PRIMARY KEY, pauta_id VARCHAR(40), usuario_id VARCHAR(40), tipo VARCHAR(40), created_at DATETIME NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
$pdo->exec('CREATE TABLE sala_audiencias_pauta_parte (id_parte VARCHAR(40) PRIMARY KEY, pauta VARCHAR(40), nome_parte VARCHAR(120), tipo_parte VARCHAR(40), expedicao VARCHAR(40), cumprimento VARCHAR(40), ativo TINYINT, maioridade VARCHAR(20)) ENGINE=InnoDB');
$pdo->exec("INSERT INTO classes VALUES ('classe','Classe sintética','123')");
$pdo->exec("INSERT INTO processos VALUES ('publico','0000001-00.2026.8.05.0000','classe',0),('restrito','SEGREDO','classe',1),('incerto','INCERTO','classe',NULL)");
$pdo->exec("UPDATE sala_audiencias_pauta SET processo='publico' WHERE id_pauta='agenda-today'");
$pdo->exec("UPDATE sala_audiencias_pauta SET processo='restrito' WHERE id_pauta='agenda-last-day'");
$pdo->exec("INSERT INTO assuntos VALUES ('assunto','01','Assunto sintético')");
$pdo->exec("INSERT INTO processo_assuntos VALUES ('pa','publico','assunto','manual',NOW(),NULL)");
$pdo->exec("INSERT INTO usuarios (id_usuario,nome,sobrenome) VALUES ('alocado','Usuário','Sintético')");
$pdo->exec("INSERT INTO sala_audiencias_pauta_alocados VALUES ('alocacao','agenda-today','alocado','specific',NOW())");
$pdo->exec("INSERT INTO sala_audiencias_pauta_parte VALUES ('parte','agenda-today','Parte sintética','Réu','Expedido','Cumprido',1,'maior')");
$full = (new DashboardResumoService($pdo, true, true))->resumo('synthetic-user', ['AUDIENCIAS'])['agenda'];
$event = $full['dias'][0]['eventos'][0];
$assert($event['processo']['sigilo'] === 'publico' && $event['processo']['numero'] === '0000001-00.2026.8.05.0000' && $event['processo']['classe'] === 'Classe sintética', 'Public process details must be mapped.');
$assert($event['processo']['assuntos'] === ['Assunto sintético'] && $event['processo']['prioridades'] === [], 'Subjects and priorities must use real sources.');
$assert($event['detalhes']['alocados'][0]['nome'] === 'Usuário Sintético' && $event['detalhes']['partes'][0]['cumprimento'] === 'Cumprido', 'Whitelisted allocations and party status must be mapped.');
$assert($full['dias'][6]['eventos'][0]['processo']['sigilo'] === 'sigiloso' && $full['dias'][6]['eventos'][0]['processo']['numero'] === null && $full['dias'][6]['eventos'][0]['detalhes'] === null, 'Sensitive process details must be suppressed.');
$json = json_encode(Dashboard2Payload::fromResumo((new DashboardResumoService($pdo, true, true))->resumo('synthetic-user', ['AUDIENCIAS']), 30), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
$assert(str_contains($json, 'Parte sintética') && !str_contains($json, 'SEGREDO') && !str_contains($json, 'usuario_id'), 'Payload JSON must preserve authorized fields without leaks.');
$pdo->exec("UPDATE sala_audiencias_pauta SET processo='incerto' WHERE id_pauta='agenda-today'");
$unknown = (new DashboardResumoService($pdo, true, true))->resumo('synthetic-user', ['AUDIENCIAS'])['agenda']['dias'][0]['eventos'][0];
$assert($unknown['processo'] === null && $unknown['detalhes'] === null, 'Unknown secrecy must fail closed.');
$denied = (new DashboardResumoService($pdo, true, true))->resumo('synthetic-user', ['CARTORIO'])['agenda'];
$assert($denied['disponivel'] === false && $denied['total'] === null, 'No hearings area must never expose details.');
$filtered = (new DashboardResumoService($pdo, true, true))->resumo('synthetic-user', ['CARTORIO', 'AUDIENCIAS'], 'CARTORIO')['agenda'];
$assert($filtered['disponivel'] === false, 'Selected area must constrain agenda visibility.');
$plain = (new DashboardResumoService($pdo, true, false))->resumo('synthetic-user', ['AUDIENCIAS'])['agenda']['dias'][0]['eventos'][0];
$assert(!array_key_exists('processo', $plain) && !array_key_exists('detalhes', $plain), 'Missing salapauta authorization must never expose details.');
$assert(!AccessEvaluator::canAccessPage('salapauta', ['SERVIDOR-CARTORIO']) && AccessEvaluator::canAccessPage('salapauta', ['SERVIDOR-AUDIENCIAS']) && AccessEvaluator::canAccessPage('salapauta', ['ADMIN']), 'Hearing detail authorization must follow existing page profiles.');
$pdo->exec("UPDATE sala_audiencias_pauta SET processo='publico' WHERE id_pauta='agenda-today'");
$pdo->exec("INSERT INTO processo_prioridades VALUES ('sig','publico','sigiloso','manual',NULL,NOW())");
$restricted = (new DashboardResumoService($pdo, true, true))->resumo('synthetic-user', ['AUDIENCIAS'])['agenda']['dias'][0]['eventos'][0];
$assert($restricted['processo']['sigilo'] === 'sigiloso' && $restricted['detalhes'] === null, 'Secrecy priority must override public flag.');
$pdo->exec("UPDATE processo_prioridades SET codigo='crianca_adolescente' WHERE id='sig'");
$minorPriority = (new DashboardResumoService($pdo, true, true))->resumo('synthetic-user', ['AUDIENCIAS'])['agenda']['dias'][0]['eventos'][0];
$assert($minorPriority['processo']['sigilo'] === 'sigiloso' && $minorPriority['processo']['numero'] === null && $minorPriority['detalhes'] === null, 'Persisted minor priority must protect process and parties.');
$pdo->exec("DELETE FROM processo_prioridades WHERE id='sig'");
$pdo->exec("INSERT INTO partes (id,nome_completo,data_nascimento) VALUES ('menor','Menor sintético',DATE_SUB(CURDATE(), INTERVAL 10 YEAR))");
$pdo->exec("INSERT INTO processos_partes VALUES ('vinculo','publico','menor',0)");
$minorProjection = (new DashboardResumoService($pdo, true, true))->resumo('synthetic-user', ['AUDIENCIAS'])['agenda']['dias'][0]['eventos'][0];
$assert($minorProjection['processo']['sigilo'] === 'sigiloso' && $minorProjection['detalhes'] === null, 'Minor derived from age must protect without a persisted priority.');
$pdo->exec("UPDATE partes SET data_nascimento=NULL WHERE id='menor'");
$unknownAge = (new DashboardResumoService($pdo, true, true))->resumo('synthetic-user', ['AUDIENCIAS'])['agenda']['dias'][0]['eventos'][0];
$assert($unknownAge['processo'] === null && $unknownAge['detalhes'] === null, 'Missing age and minor flag must fail closed.');
$pdo->exec("UPDATE processos_partes SET prioridade_crianca_adolescente=1 WHERE id='vinculo'");
$minorFlag = (new DashboardResumoService($pdo, true, true))->resumo('synthetic-user', ['AUDIENCIAS'])['agenda']['dias'][0]['eventos'][0];
$assert($minorFlag['processo']['sigilo'] === 'sigiloso' && $minorFlag['detalhes'] === null, 'Minor flag must protect without a persisted priority.');
$pdo->exec("DELETE FROM processos_partes WHERE id='vinculo'");
$pdo->exec("UPDATE sala_audiencias_pauta_parte SET maioridade='menor' WHERE id_parte='parte'");
$minorHearing = (new DashboardResumoService($pdo, true, true))->resumo('synthetic-user', ['AUDIENCIAS'])['agenda']['dias'][0]['eventos'][0];
$assert($minorHearing['processo']['sigilo'] === 'sigiloso' && $minorHearing['detalhes'] === null, 'Minor in any active hearing must protect without a persisted priority.');
$pdo->exec("UPDATE sala_audiencias_pauta_parte SET maioridade='maior' WHERE id_parte='parte'");
$pdo->exec("UPDATE classes SET codigo='1268' WHERE id='classe'");
$secretClass = (new DashboardResumoService($pdo, true, true))->resumo('synthetic-user', ['AUDIENCIAS'])['agenda']['dias'][0]['eventos'][0];
$assert($secretClass['processo']['sigilo'] === 'sigiloso' && $secretClass['detalhes'] === null, 'Protective-measure class must not expose details.');
$pdo->exec("UPDATE classes SET codigo='123' WHERE id='classe'");
$pdo->exec('DROP TABLE processos_partes');
$missingMinorSource = (new DashboardResumoService($pdo, true, true))->resumo('synthetic-user', ['AUDIENCIAS'])['agenda']['dias'][0]['eventos'][0];
$assert($missingMinorSource['processo'] === null && $missingMinorSource['detalhes'] === null, 'Missing minor source must fail closed.');
$pdo->exec('DROP TABLE processo_prioridades');
$unknownPriority = (new DashboardResumoService($pdo, true, true))->resumo('synthetic-user', ['AUDIENCIAS'])['agenda']['dias'][0]['eventos'][0];
$assert($unknownPriority['processo'] === null && $unknownPriority['detalhes'] === null, 'Unavailable secrecy source must fail closed.');
$pdo->exec("INSERT INTO sala_audiencias_pauta (id,created_at) VALUES ('unknown',NULL)");
$result = $hearings($pdo);
$assert($result['values'] === array_fill(0, 30, null) && $result['total'] === null, 'Hearing with missing date must fail closed.');
$pdo->exec('DROP TABLE sala_audiencias_pauta');
$result = $hearings($pdo);
$assert($result['values'] === array_fill(0, 30, null) && $result['total'] === null, 'Missing hearing table must be unavailable.');
$pdo->exec('CREATE TABLE sala_audiencias_pauta (id VARCHAR(40) PRIMARY KEY) ENGINE=InnoDB');
$result = $hearings($pdo);
$assert($result['values'] === array_fill(0, 30, null) && $result['total'] === null, 'Missing hearing date column must be unavailable.');

$cejusc = static function (PDO $db): array {
    return (new DashboardResumoService($db, true))->resumo('synthetic-user', ['CARTORIO'])['geral']['medidas_cejusc_cadastradas']['ultimos_30_dias'];
};
$result = $cejusc($pdo);
$assert($result['values'] === array_fill(0, 30, 0) && $result['total'] === 0, 'Empty CEJUSC source must return zero.');
$cejuscMonths = static function (PDO $db): array {
    return (new DashboardResumoService($db, true))->resumo('synthetic-user', ['CARTORIO'])['geral']['medidas_cejusc_cadastradas']['ultimos_6_meses'];
};
$monthly = $cejuscMonths($pdo);
$assert(count($monthly['labels']) === 6 && $monthly['values'] === array_fill(0, 6, 0) && $monthly['total'] === 0, 'Empty six-month CEJUSC source must return six zero buckets.');
$insert = $pdo->prepare('INSERT INTO cejusc_registros (id,created_at) VALUES (?,?)');
$firstMonth = (new DateTimeImmutable('first day of this month'))->modify('-5 months');
$insert->execute(['six-month-boundary', $firstMonth->format('Y-m-d') . ' 12:00:00']);
foreach ([['before', -30, '23:59:59'], ['first', -29, '00:00:00'], ['last', 0, '23:59:59'], ['after', 1, '00:00:00']] as [$id, $offset, $time]) {
    $insert->execute([$id, $day->modify(sprintf('%+d days', $offset))->format('Y-m-d') . ' ' . $time]);
}
$insert->execute(['after-month', (new DateTimeImmutable('first day of next month'))->format('Y-m-d') . ' 00:00:00']);
$result = $cejusc($pdo);
$assert(count($result['labels']) === 30 && $result['values'][0] === 1 && $result['values'][29] === 1 && $result['total'] === 2 && array_sum($result['values']) === 2, 'CEJUSC boundaries or total incorrect.');
foreach ([7 => 1, 30 => 2, 90 => 3] as $periodDays => $expected) {
    $series = $periodSummary($pdo, $periodDays)['geral']['medidas_cejusc_cadastradas']['periodo'];
    $assert(count($series['labels']) === $periodDays && array_sum($series['values']) === $expected && $series['total'] === $expected, 'CEJUSC selected-window total incorrect at ' . $periodDays . ' days.');
}
$monthly = $cejuscMonths($pdo);
$expectedMonthlyTotal = 4 + ((int) $day->format('d') < (int) $day->format('t') ? 1 : 0);
$assert(count($monthly['labels']) === 6 && $monthly['values'][0] === 1 && $monthly['total'] === $expectedMonthlyTotal && array_sum($monthly['values']) === $expectedMonthlyTotal, 'CEJUSC monthly buckets do not reconcile to their date boundaries: ' . json_encode($monthly, JSON_UNESCAPED_UNICODE));
$pdo->exec("SET SESSION time_zone='+00:00'");
$result = $cejusc($pdo);
$assert($result['values'] === array_fill(0, 30, null) && $result['total'] === null, 'CEJUSC timezone mismatch must fail closed.');
$monthly = $cejuscMonths($pdo);
$assert($monthly['values'] === array_fill(0, 6, null) && $monthly['total'] === null, 'CEJUSC monthly timezone mismatch must fail closed.');
$pdo->exec("SET SESSION time_zone='-03:00'");
$pdo->exec("INSERT INTO cejusc_registros (id,created_at) VALUES ('unknown',NULL)");
$result = $cejusc($pdo);
$assert($result['values'] === array_fill(0, 30, null) && $result['total'] === null, 'CEJUSC with missing date must fail closed.');
$monthly = $cejuscMonths($pdo);
$assert($monthly['values'] === array_fill(0, 6, null) && $monthly['total'] === null, 'CEJUSC monthly series with missing date must fail closed.');
$pdo->exec('DROP TABLE cejusc_registros');
$result = $cejusc($pdo);
$assert($result['values'] === array_fill(0, 30, null) && $result['total'] === null, 'Missing CEJUSC table must be unavailable.');
$monthly = $cejuscMonths($pdo);
$assert($monthly['values'] === array_fill(0, 6, null) && $monthly['total'] === null, 'Missing CEJUSC table must make the monthly series unavailable.');
$pdo->exec('CREATE TABLE cejusc_registros (id VARCHAR(40) PRIMARY KEY) ENGINE=InnoDB');
$result = $cejusc($pdo);
$assert($result['values'] === array_fill(0, 30, null) && $result['total'] === null, 'Missing CEJUSC date column must be unavailable.');
$monthly = $cejuscMonths($pdo);
$assert($monthly['values'] === array_fill(0, 6, null) && $monthly['total'] === null, 'Missing CEJUSC date column must make the monthly series unavailable.');

$pdo->exec('DROP TABLE oficios_gabinete');
$result = $get($pdo);
$assert($result['cartorio'][0] === 1 && $result['totais']['cartorio'] === 2, 'Missing gabinete must not erase valid cartório.');
$assert($result['gabinete'] === array_fill(0, 30, null) && $result['totais']['gabinete'] === null, 'Missing table must be unavailable.');
$pdo->exec('CREATE TABLE oficios_gabinete (id VARCHAR(40) PRIMARY KEY) ENGINE=InnoDB');
$result = $get($pdo);
$assert($result['gabinete'] === array_fill(0, 30, null) && $result['totais']['gabinete'] === null, 'SQL failure must be unavailable.');
$pdo->exec("SET SESSION time_zone='+00:00'");
$result = $get($pdo);
$assert($result['cartorio'] === array_fill(0, 30, null) && $result['totais']['cartorio'] === null, 'Timezone mismatch must fail closed.');
$pdo->exec("SET SESSION time_zone='-03:00'");

$outgoingParent = $pdo->prepare('INSERT INTO cartas_expedidas (id,status,prazo_dias,created_at) VALUES (?,?,?,?)');
$outgoingStep = $pdo->prepare('INSERT INTO cartas_expedidas_subtarefas (id,carta_expedida_id,tipo,ordem,status,created_at,updated_at) VALUES (?,?,?,?,?,?,?)');
$receivedParent = $pdo->prepare('INSERT INTO cartas_recebidas (id,status,prazo_dias,data_recebimento,created_at) VALUES (?,?,?,?,?)');
$receivedStep = $pdo->prepare('INSERT INTO cartas_recebidas_subtarefas (id,carta_recebida_id,tipo,ordem,status,updated_at) VALUES (?,?,?,?,?,?)');
foreach ([['out-overdue', -2, 1], ['out-today', -1, 1], ['out-day-1', 0, 1], ['out-day-2', 0, 2], ['out-day-6', 0, 6], ['out-day-7', 0, 7]] as [$id, $offset, $days]) {
    $sentAt = $day->modify(sprintf('%+d days', $offset))->format('Y-m-d') . ' 12:00:00';
    $outgoingParent->execute([$id, 'aguardando cumprimento', $days, $sentAt]);
    $outgoingStep->execute([$id . '-send', $id, 'aguardando_envio', 1, 'concluida', $sentAt, $sentAt]);
    $outgoingStep->execute([$id . '-return', $id, 'aguardando_devolucao', 2, 'em_andamento', $sentAt, $sentAt]);
    $sentUtc = (new DateTimeImmutable($sentAt, new DateTimeZone('America/Bahia')))->setTimezone(new DateTimeZone('UTC'));
    $pdo->prepare("INSERT INTO tarefa_movimentacoes (entidade_tipo,entidade_id,evento,etapa,usuario_id,ocorrido_em_utc) VALUES ('carta_expedida',?,'stage_completed','aguardando_envio','synthetic-user',?)")
        ->execute([$id, $sentUtc->format('Y-m-d H:i:s.u')]);
}
foreach ([['in-overdue', -2, 1], ['in-today', -1, 1], ['in-day-1', 0, 1], ['in-day-2', 0, 2], ['in-day-6', 0, 6], ['in-day-7', 0, 7]] as [$id, $offset, $days]) {
    $receivedOn = $day->modify(sprintf('%+d days', $offset))->format('Y-m-d');
    $receivedParent->execute([$id, 'aguardando cumprimento', $days, $receivedOn, $receivedOn . ' 12:00:00']);
    $receivedStep->execute([$id . '-fulfill', $id, 'cumprimento', 1, 'em_andamento', $receivedOn . ' 12:00:00']);
}
$radar = static function (PDO $db): array {
    return (new DashboardResumoService($db, true))->resumo('synthetic-user', ['CARTORIO'])['geral']['radar_prazos_cartas'];
};
$radarResult = $radar($pdo);
$assert($radarResult === [
    'disponivel' => true,
    'escopo' => 'cartas_expedidas_e_recebidas',
    'vencidos' => 2,
    'vence_hoje' => 2,
    'proximas_48_horas' => 4,
    'apos_48_horas_ate_7_dias' => 2,
    'proximos_7_dias' => 8,
    'total_monitorado' => 10,
], 'Radar deve somar somente cartas, separar D0, D+1..D+2 e D+3..D+6 e excluir D+7: ' . json_encode($radarResult, JSON_UNESCAPED_UNICODE));
$pdo->prepare('UPDATE cartas_expedidas_subtarefas SET updated_at=? WHERE id=?')
    ->execute([$day->modify('-20 days')->format('Y-m-d') . ' 12:00:00', 'out-day-6-send']);
$radarAfterLegacyTimestampDrift = $radar($pdo);
$assert($radarAfterLegacyTimestampDrift['disponivel'] === true && $radarAfterLegacyTimestampDrift['vencidos'] === 3
    && $radarAfterLegacyTimestampDrift['apos_48_horas_ate_7_dias'] === 1 && $radarAfterLegacyTimestampDrift['total_monitorado'] === 10,
    'Radar deve refletir a mesma data operacional de envio usada pela página: ' . json_encode($radarAfterLegacyTimestampDrift, JSON_UNESCAPED_UNICODE));
$receivedParent->execute(['in-invalid-date', 'aguardando cumprimento', 1, null, null]);
$receivedStep->execute(['in-invalid-date-fulfill', 'in-invalid-date', 'cumprimento', 1, 'em_andamento', $day->format('Y-m-d') . ' 12:00:00']);
$assert($radar($pdo)['disponivel'] === false, 'Active received letter with an invalid deadline start must disable the radar.');
$invalidDeadline = (new DashboardResumoService($pdo, true))->resumo('synthetic-user', ['CARTORIO']);
$assert($invalidDeadline['pendencias_cartorio']['itens']['cartas_prazos_vencidos'] === null, 'Missing received-letter start must not undercount overdue letters.');
$outgoingOnly = (new DashboardResumoService($pdo, true))->resumo('synthetic-user', ['CARTORIO'])['geral']['radar_prazos_cartas_expedidas'];
$assert($outgoingOnly['disponivel'] === true && $outgoingOnly['escopo'] === 'cartas_expedidas'
    && $outgoingOnly['vencidos'] === 2 && $outgoingOnly['vence_hoje'] === 1
    && $outgoingOnly['proximas_48_horas'] === 2 && $outgoingOnly['apos_48_horas_ate_7_dias'] === 0
    && $outgoingOnly['total_monitorado'] === 5, 'Radar de expedidas deve permanecer disponível com escopo explícito.');
$outgoingParent->execute(['out-missing-dispatch-event', 'aguardando cumprimento', 1, $day->modify('-5 days')->format('Y-m-d') . ' 12:00:00']);
$outgoingStep->execute(['out-missing-dispatch-event-send', 'out-missing-dispatch-event', 'aguardando_envio', 1, 'concluida', $day->modify('-5 days')->format('Y-m-d') . ' 12:00:00', $day->modify('-5 days')->format('Y-m-d') . ' 12:00:00']);
$outgoingStep->execute(['out-missing-dispatch-event-return', 'out-missing-dispatch-event', 'aguardando_devolucao', 2, 'em_andamento', $day->format('Y-m-d') . ' 12:00:00', $day->format('Y-m-d') . ' 12:00:00']);
$outgoingAfterMissingEvent = (new DashboardResumoService($pdo, true))->resumo('synthetic-user', ['CARTORIO'])['geral']['radar_prazos_cartas_expedidas'];
$assert($outgoingAfterMissingEvent['disponivel'] === true && $outgoingAfterMissingEvent['vencidos'] === 3, 'Radar deve usar a data do envio concluído também quando ainda não há evento de trilha.');
$pdo->exec("DELETE FROM cartas_expedidas_subtarefas WHERE carta_expedida_id='out-missing-dispatch-event'");
$pdo->exec("DELETE FROM cartas_expedidas WHERE id='out-missing-dispatch-event'");
$pdo->exec("DELETE FROM cartas_recebidas_subtarefas WHERE carta_recebida_id='in-invalid-date'");
$pdo->exec("DELETE FROM cartas_recebidas WHERE id='in-invalid-date'");
$pdo->exec("SET SESSION time_zone='+00:00'");
$assert($radar($pdo)['disponivel'] === false, 'Radar must fail closed when the database timezone is not Bahia.');
$assert((new DashboardResumoService($pdo, true))->resumo('synthetic-user', ['CARTORIO'])['pendencias_cartorio']['itens']['cartas_prazos_vencidos'] === null, 'Overdue count must fail closed on timezone mismatch.');
$outgoingOnly = (new DashboardResumoService($pdo, true))->resumo('synthetic-user', ['CARTORIO'])['geral']['radar_prazos_cartas_expedidas'];
$assert($outgoingOnly['disponivel'] === false && $outgoingOnly['total_monitorado'] === null, 'Expedidas também devem recusar fuso incompatível.');
$pdo->exec("SET SESSION time_zone='-03:00'");
$pdo->exec('DROP TABLE cartas_recebidas_subtarefas');
$assert($radar($pdo)['disponivel'] === false, 'Radar must fail closed when received-letter deadline source is missing.');
$assert((new DashboardResumoService($pdo, true))->resumo('synthetic-user', ['CARTORIO'])['pendencias_cartorio']['itens']['cartas_prazos_vencidos'] === null, 'Overdue count must fail closed when received source is absent.');
$pdo->exec('CREATE TABLE cartas_recebidas_subtarefas (id VARCHAR(40) PRIMARY KEY, carta_recebida_id VARCHAR(40) NOT NULL, tipo VARCHAR(40) NOT NULL, ordem INT NULL, status VARCHAR(40) NULL, created_at DATETIME NULL, updated_at DATETIME NULL) ENGINE=InnoDB');
$pdo->prepare('INSERT INTO cartas_expedidas (id,status,prazo_dias,created_at) VALUES (?,?,?,?)')->execute(['pending-outgoing', 'em_andamento', 0, $day->format('Y-m-d') . ' 09:00:00']);
$pdo->prepare('INSERT INTO cartas_expedidas_subtarefas (id,carta_expedida_id,tipo,ordem,status,created_at,updated_at) VALUES (?,?,?,?,?,?,?)')->execute(['pending-outgoing-send', 'pending-outgoing', 'aguardando_envio', 1, 'em_andamento', $day->modify('-5 days')->format('Y-m-d') . ' 09:00:00', $day->format('Y-m-d') . ' 09:00:00']);
$pdo->prepare('INSERT INTO cartas_expedidas_subtarefas (id,carta_expedida_id,tipo,ordem,status,created_at,updated_at) VALUES (?,?,?,?,?,?,?)')->execute(['pending-outgoing-return', 'pending-outgoing', 'aguardando_devolucao', 2, 'pendente', $day->format('Y-m-d') . ' 09:00:00', null]);
$pdo->prepare('INSERT INTO cartas_expedidas (id,status,prazo_dias,created_at) VALUES (?,?,?,?)')->execute(['flow-sent-letter', 'aguardando cumprimento', 0, $day->modify('-10 days')->format('Y-m-d') . ' 09:00:00']);
foreach ([
    ['flow-sent-letter-send', 'aguardando_envio', 1, 'concluida'],
    ['flow-sent-letter-term', 'juntada_termo_envio', 2, 'em_andamento'],
    ['flow-sent-letter-return', 'aguardando_devolucao', 3, 'pendente'],
] as [$id, $type, $order, $status]) {
    $pdo->prepare('INSERT INTO cartas_expedidas_subtarefas (id,carta_expedida_id,tipo,ordem,status,created_at,updated_at) VALUES (?,?,?,?,?,?,?)')->execute([$id, 'flow-sent-letter', $type, $order, $status, $day->modify('-10 days')->format('Y-m-d') . ' 09:00:00', $status === 'pendente' ? null : $day->modify('-10 days')->format('Y-m-d') . ' 09:00:00']);
}
$pdo->prepare('INSERT INTO cartas_recebidas (id,status,prazo_dias,data_recebimento,created_at) VALUES (?,?,?,?,?)')->execute(['overdue-incoming', 'aguardando cumprimento', 30, $day->modify('-40 days')->format('Y-m-d'), $day->modify('-40 days')->format('Y-m-d') . ' 09:00:00']);
$pdo->prepare('INSERT INTO cartas_recebidas_subtarefas (id,carta_recebida_id,tipo,ordem,status,created_at,updated_at) VALUES (?,?,?,?,?,?,?)')->execute(['overdue-incoming-fulfill', 'overdue-incoming', 'cumprimento', 1, 'em_andamento', $day->modify('-40 days')->format('Y-m-d') . ' 09:00:00', $day->modify('-40 days')->format('Y-m-d') . ' 09:00:00']);
$pdo->exec("INSERT INTO guias (id,status,created_at) VALUES ('guide-pending-status','pendente',NOW())");
$guideStep = $pdo->prepare('INSERT INTO guias_subtarefas (id,guia_id,tipo,ordem,status,updated_at) VALUES (?,?,?,?,?,?)');
foreach ([['detalhamento_informacoes',1],['calculo_pena_multa',2],['expedicao_guia',3],['aguardando_assinatura',4],['juntada_automatica',5],['gerar_pdf',6]] as [$type,$order]) {
    $guideStep->execute(['guide-'.$order,'guide-pending-status',$type,$order,'concluida',$day->format('Y-m-d') . ' 09:00:00']);
}
$guideStep->execute(['guide-send','guide-pending-status','envio_guia',7,'em_andamento',$day->modify('-4 days')->format('Y-m-d') . ' 09:00:00']);
$guideStep->execute(['guide-term','guide-pending-status','juntada_termo_envio',8,'pendente',null]);
$pdo->prepare('INSERT INTO editais (id,criado_por,created_at) VALUES (?,?,?)')->execute(['pending-edict', null, $day->format('Y-m-d') . ' 09:00:00']);
$pdo->prepare('INSERT INTO editais_subtarefas (id,edital_id,tipo,status,created_at,updated_at) VALUES (?,?,?,?,?,?)')->execute(['pending-edict-publication','pending-edict','certificacao_publicacao','em_andamento',$day->modify('-6 days')->format('Y-m-d') . ' 09:00:00',$day->format('Y-m-d') . ' 09:00:00']);
$pdo->exec("INSERT INTO editais_alocados (id,edital_id,usuario_id,tipo,created_at) VALUES ('pending-edict-owner','pending-edict','synthetic-user','rule',NOW())");
$pdo->exec("INSERT INTO setores (id_setor,nome,codigo_area,ativo) VALUES ('vara-ilheus','1ª Vara Crime de Ilhéus','CARTORIO',1),('vara-outra','Outra Vara','CARTORIO',1)");
$pdo->exec("INSERT INTO usuarios (id_usuario,nome,sobrenome,instituicao,cadastro_ativo) VALUES ('synthetic-user','Pessoa','Sintética','1ª Vara Crime de Ilhéus',1)");
$pdo->exec("INSERT INTO usuario_perfil (usuario,perfil) VALUES ('synthetic-user','SERVIDOR-CARTORIO')");
$pdo->exec("INSERT INTO usuarios (id_usuario,nome,sobrenome,instituicao,cadastro_ativo) VALUES ('peer-one','Colega','Um','1ª Vara Crime de Ilhéus',1),('peer-two','Colega','Dois','1ª Vara Crime de Ilhéus',1),('peer-three','Colega','Três','1ª Vara Crime de Ilhéus',1),('peer-cross-unit','Colega','Outra Vara','Outra Vara',1),('peer-cross-sector','Colega','Outro setor','1ª Vara Crime de Ilhéus',1)");
$pdo->exec("INSERT INTO usuario_perfil (usuario,perfil) VALUES ('peer-one','SERVIDOR-CARTORIO'),('peer-two','SERVIDOR-CARTORIO'),('peer-three','SERVIDOR-CARTORIO'),('peer-cross-unit','SERVIDOR-CARTORIO'),('peer-cross-sector','SERVIDOR-CARTORIO')");
$pdo->exec("INSERT INTO usuario_setor (usuario,setor) VALUES ('synthetic-user','vara-ilheus'),('peer-one','vara-ilheus'),('peer-two','vara-ilheus'),('peer-three','vara-ilheus'),('peer-cross-unit','vara-ilheus'),('peer-cross-sector','vara-outra')");
$pdo->exec("INSERT INTO usuarios (id_usuario,nome,sobrenome,instituicao,cadastro_ativo) VALUES ('peer-other-function','Colega','Outra função','1ª Vara Crime de Ilhéus',1)");
$pdo->exec("INSERT INTO usuario_perfil (usuario,perfil) VALUES ('peer-other-function','SERVIDOR-GABINETE')");
$pdo->exec("INSERT INTO usuario_setor (usuario,setor) VALUES ('peer-other-function','vara-ilheus')");
$pdo->exec("INSERT INTO usuarios (id_usuario,nome,sobrenome,instituicao,cadastro_ativo) VALUES ('guide-send-user','Pessoa Envio','Guias','1ª Vara Crime de Ilhéus',1)");
$pdo->exec("INSERT INTO usuario_perfil (usuario,perfil) VALUES ('guide-send-user','SERVIDOR-CARTORIO')");
$pdo->exec("INSERT INTO cartas_expedidas_alocados (id,carta_expedida_id,usuario_id,tipo,created_at) VALUES ('pending-send-manual','pending-outgoing','guide-send-user','specific',NOW())");
$pdo->exec("INSERT INTO alocacoes_regras (id,regra,descricao,usuario_id) VALUES ('synthetic-rule','ALLOCATE-CARTAS-EXPEDIDAS-ENVIO','Regra sintética','synthetic-user')");
$pdo->exec("INSERT INTO alocacoes_regras (id,regra,descricao,usuario_id) VALUES ('synthetic-guide-expedition-rule','ALLOCATE-GUIAS-EXPEDICAO','Regra sintética de expedição','synthetic-user')");
$pdo->exec("INSERT INTO alocacoes_regras (id,regra,descricao,usuario_id) VALUES ('synthetic-guide-send-rule','ALLOCATE-GUIAS-ENVIO','Regra sintética de envio','guide-send-user')");
$pdo->exec("INSERT INTO alocacoes_regras (id,regra,descricao,usuario_id) VALUES ('synthetic-office-send-rule','ALLOCATE-CARTORIOOFICIOS','Regra sintética de envio de ofícios','synthetic-user'),('synthetic-office-join-rule','ALLOCATE-CARTORIOOFICIOS-JUNTADA','Regra sintética de juntada de ofícios','guide-send-user')");
$pdo->exec("UPDATE oficios_cartorio SET status='em_andamento' WHERE id IN ('first','last')");
$pdo->exec("INSERT INTO oficios_cartorio_subtarefas (id,oficio_cartorio_id,tipo,ordem,status,created_at,updated_at) VALUES ('pending-office-send-step','last','enviar_oficio',1,'em_andamento',DATE_SUB(NOW(),INTERVAL 8 DAY),DATE_SUB(NOW(),INTERVAL 8 DAY)),('pending-office-join-step','first','juntar_termo_envio',2,'em_andamento',DATE_SUB(NOW(),INTERVAL 2 DAY),DATE_SUB(NOW(),INTERVAL 2 DAY))");
$flowForPeriod = static fn(int $days): array => (new DashboardResumoService($pdo, true))->resumo('synthetic-user', ['CARTORIO'], null, $days)['geral']['fluxo_operacional'];
$flow7 = $flowForPeriod(7);
$flow30 = $flowForPeriod(30);
$assert($flow7['periodo_dias'] === 7 && $flow30['periodo_dias'] === 30, 'Operational flow must carry the selected period.');
$flowKeys7 = array_column($flow7['fluxos'] ?? [], 'chave');
$flowKeys30 = array_column($flow30['fluxos'] ?? [], 'chave');
$assert(in_array('guias', $flowKeys7, true) && in_array('cartas_expedidas', $flowKeys7, true)
    && in_array('oficios', $flowKeys7, true) && in_array('editais', $flowKeys7, true)
    && $flowKeys30 === $flowKeys7, 'Operational flow must expose independently mapped modules rather than a synthetic shared pipeline.');
$officeFlow = static function (array $flow): array {
    foreach ($flow['fluxos'] ?? [] as $module) if (($module['chave'] ?? null) === 'oficios') return $module;
    return [];
};
$office7 = $officeFlow($flow7);
$office30 = $officeFlow($flow30);
$assert(($office7['periodo_dias'] ?? null) === 7 && ($office30['periodo_dias'] ?? null) === 30
    && ($office7['escopo'] ?? null) === 'cadastros_no_periodo_estado_atual'
    && is_array($office7['etapas'] ?? null), 'Each flow must state its selected period and current-state scope.');
$recordPendingStart = $pdo->prepare('INSERT INTO tarefa_movimentacoes (entidade_tipo,entidade_id,subtarefa_id,evento,etapa,usuario_id,ocorrido_em_utc) VALUES (?,?,?,\'stage_started\',?,\'synthetic-user\',?)');
foreach ([
    ['carta_expedida','out-overdue','out-overdue-return','aguardando_devolucao',-2],
    ['carta_recebida','in-overdue','in-overdue-fulfill','cumprimento',-3],
    ['carta_recebida','overdue-incoming','overdue-incoming-fulfill','cumprimento',-40],
    ['carta_expedida','pending-outgoing','pending-outgoing-send','aguardando_envio',-5],
    ['oficio_cartorio','last','pending-office-send-step','enviar_oficio',-8],
    ['oficio_cartorio','first','pending-office-join-step','juntar_termo_envio',-2],
    ['guia','guide-pending-status','guide-send','envio_guia',-4],
    ['edital','pending-edict','pending-edict-publication','certificacao_publicacao',-6],
] as [$entity,$entityId,$subtaskId,$stage,$daysAgo]) {
    $occurred = $day->modify(sprintf('%+d days', $daysAgo))->setTime(12, 0)->setTimezone(new DateTimeZone('UTC'));
    $recordPendingStart->execute([$entity,$entityId,$subtaskId,$stage,$occurred->format('Y-m-d H:i:s.u')]);
}
$wire = static fn(array $summary) => json_decode(json_encode(Dashboard2Payload::fromResumo($summary), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
$pendingSummary = (new DashboardResumoService($pdo, true))->resumo('synthetic-user', ['CARTORIO']);
$pending = $pendingSummary['pendencias_cartorio'] ?? null;
$assert(is_array($pending) && $pending['disponivel'] === true
    && $pending['escopo'] === 'cartorio' && $pending['escopo_prazos'] === 'cartas_expedidas_e_recebidas'
    && $pending['itens'] === [
        'cartas_prazos_vencidos' => 3,
        'cartas_expedidas_envio' => 1,
        'oficios_envio' => 1,
        'oficios_juntada' => 1,
        'guias_expedicao' => 0,
        'guias_envio' => 1,
        'editais_publicacao' => 1,
    ], 'Pendências devem refletir somente cartas vencidas e as etapas operacionais atuais: ' . json_encode([
        'pending' => $pending,
        'queues' => $pendingSummary['geral']['filas'] ?? null,
    ], JSON_UNESCAPED_UNICODE));
$jsonPending = $wire($pendingSummary)['pendencias_cartorio'];
$assert($jsonPending['itens'] === $pending['itens'] && $jsonPending['cobertura_guias'] === $pending['cobertura_guias'], 'Serviço → adaptador → JSON deve preservar totais e cobertura.');
$assert(($jsonPending['detalhes']['cartas_expedidas_envio']['responsaveis'] ?? null) === [['nome'=>'Pessoa Envio Guias','proprio'=>false,'vinculo'=>'alocacao_manual']], 'JSON deve preservar responsável já gravado na tarefa quando a regra atual for diferente: ' . json_encode($jsonPending['detalhes']['cartas_expedidas_envio'] ?? null, JSON_UNESCAPED_UNICODE));
$assert(($jsonPending['detalhes']['cartas_prazos_vencidos']['responsaveis'] ?? null) === $jsonPending['detalhes']['cartas_expedidas_envio']['responsaveis'], 'Cartas vencidas devem preservar o responsável da fila de envio.');
$assert(($jsonPending['detalhes']['guias_expedicao']['responsaveis'] ?? null) === [['nome'=>'Pessoa Sintética','proprio'=>true,'vinculo'=>'regra_alocacao']], 'Guias devem expor a regra própria da etapa de expedição.');
$assert(($jsonPending['detalhes']['guias_envio']['responsaveis'] ?? null) === [['nome'=>'Pessoa Sintética','proprio'=>true,'vinculo'=>'regra_alocacao']], 'Guias aguardando envio devem usar o mesmo responsável definido para expedição.');
$assert(($jsonPending['detalhes']['oficios_envio']['responsaveis'] ?? null) === [['nome'=>'Pessoa Sintética','proprio'=>true,'vinculo'=>'regra_alocacao']]
    && ($jsonPending['detalhes']['oficios_juntada']['responsaveis'] ?? null) === [['nome'=>'Pessoa Envio Guias','proprio'=>false,'vinculo'=>'regra_alocacao']], 'Ofícios devem indicar o responsável configurado para cada etapa.');
$assert(($jsonPending['detalhes']['cartas_prazos_vencidos']['responsaveis'] ?? null) === $jsonPending['detalhes']['cartas_expedidas_envio']['responsaveis'], 'Cartas vencidas devem preservar o responsável da fila de envio.');
$assert(($jsonPending['detalhes']['editais_publicacao']['responsaveis'] ?? null) === [['nome'=>'Pessoa Sintética','proprio'=>true,'vinculo'=>'alocacao_edital']], 'Editais pendentes devem exibir o responsável atual sem expor o tipo de alocação.');
$assert(($jsonPending['detalhes']['cartas_expedidas_envio']['tempo_fila_dias'] ?? null) === 5
    && ($jsonPending['detalhes']['cartas_prazos_vencidos']['tempo_fila_cobertura'] ?? null) === 'completa'
    && is_int($jsonPending['detalhes']['cartas_prazos_vencidos']['tempo_fila_dias'] ?? null)
    && ($jsonPending['detalhes']['guias_envio']['tempo_fila_dias'] ?? null) === 4
    && ($jsonPending['detalhes']['oficios_envio']['tempo_fila_dias'] ?? null) === 8
    && ($jsonPending['detalhes']['oficios_juntada']['tempo_fila_dias'] ?? null) === 2,
    'Idade da fila deve chegar às linhas de cartas, guias e ofícios com cobertura completa: ' . json_encode($jsonPending['detalhes'] ?? null, JSON_UNESCAPED_UNICODE));
$otherPending = $wire((new DashboardResumoService($pdo, true))->resumo('another-user', ['CARTORIO']))['pendencias_cartorio'];
$assert(($otherPending['detalhes']['cartas_prazos_vencidos']['responsaveis'][0]['proprio'] ?? null) === false && ($otherPending['detalhes']['guias_expedicao']['responsaveis'][0]['proprio'] ?? null) === false, 'Other user must not be highlighted.');
$pdo->exec("INSERT INTO alocacoes_regras (id,regra,descricao,usuario_id) VALUES ('synthetic-duplicate-letter-rule','ALLOCATE-CARTAS-EXPEDIDAS-ENVIO','Regra duplicada sintética','missing-user')");
$ambiguousLetterOwner = $wire((new DashboardResumoService($pdo, true))->resumo('synthetic-user', ['CARTORIO']))['pendencias_cartorio'];
$assert(($ambiguousLetterOwner['detalhes']['cartas_expedidas_envio']['responsaveis'] ?? null) === [['nome'=>'Pessoa Envio Guias','proprio'=>false,'vinculo'=>'alocacao_manual']]
    && ($ambiguousLetterOwner['detalhes']['cartas_prazos_vencidos']['responsaveis'] ?? null) === $ambiguousLetterOwner['detalhes']['cartas_expedidas_envio']['responsaveis'],
    'A regra ambígua não deve apagar o responsável já gravado na tarefa.');
$pdo->exec("DELETE FROM alocacoes_regras WHERE id='synthetic-duplicate-letter-rule'");
$pdo->exec("DELETE FROM alocacoes_regras WHERE id IN ('synthetic-guide-expedition-rule','synthetic-guide-send-rule')");
$withoutGuideRule = $wire((new DashboardResumoService($pdo, true))->resumo('synthetic-user', ['CARTORIO']))['pendencias_cartorio'];
$assert(!isset($withoutGuideRule['detalhes']['guias_expedicao']['responsaveis']), 'An absent guide rule must not invent a responsible user.');
$assert(!isset($withoutGuideRule['detalhes']['guias_envio']['responsaveis']), 'An absent guide rule must not invent an envio responsible user.');
$pdo->exec("INSERT INTO alocacoes_regras (id,regra,descricao,usuario_id) VALUES ('synthetic-guide-send-rule','ALLOCATE-GUIAS-ENVIO','Regra sintética de envio','synthetic-user')");
foreach ([ [['GABINETE'], null], [['CARTORIO','GABINETE'], 'GABINETE'] ] as [$allowedAreas, $selectedArea]) {
    $deniedSummary = (new DashboardResumoService($pdo, true))->resumo('synthetic-user', $allowedAreas, $selectedArea);
    $deniedPending = $wire($deniedSummary)['pendencias_cartorio'];
    $assert($deniedPending['disponivel'] === false && count(array_filter($deniedPending['itens'], static fn($v)=>$v !== null)) === 0
        && !array_key_exists('cobertura_guias', $deniedPending) && !array_key_exists('detalhes', $deniedPending), 'JSON de gabinete não deve expor pendências do cartório.');
}
$businessNames = ['detalhamento_informacoes','calculo_pena_multa','expedicao_guia','aguardando_assinatura','juntada_automatica','gerar_pdf','envio_guia','juntada_termo_envio'];
for ($current=1; $current<=8; $current++) {
    $pdo->prepare('INSERT INTO guias (id,status,created_at) VALUES (?, ?, NOW())')->execute(['business-guide-'.$current, 'em_andamento']);
    foreach ($businessNames as $i=>$type) {
        $order=$i+1;
        $guideStep->execute(['business-'.$current.'-'.$order, 'business-guide-'.$current, $type, $order, $order<$current?'concluida':($order===$current?'em_andamento':'pendente'), $day->format('Y-m-d').' 09:00:00']);
    }
}
$pdo->exec("INSERT INTO guias (id,status,created_at) VALUES ('business-cancelled','cancelada',NOW())");
$businessPending = static fn() => (new DashboardResumoService($pdo, true))->resumo('synthetic-user', ['CARTORIO'])['pendencias_cartorio']['itens'];
$business = $businessPending();
$assert($business['guias_expedicao'] === 3 && $business['guias_envio'] === 5, 'Contagem deve seguir cadastro, expedição e envio, independentemente da etapa técnica atual.');
$pdo->exec("UPDATE guias_subtarefas SET status='pendente' WHERE id='business-6-1'");
$pdo->exec("INSERT INTO guias_subtarefas (id,guia_id,tipo,ordem,status) VALUES ('business-duplicate-intermediate','business-guide-6','aguardando_assinatura',4,'pendente')");
$business = $businessPending();
$assert($business['guias_expedicao'] === 3 && $business['guias_envio'] === 5, 'Etapa intermediária reaberta ou duplicada não altera marcos inequívocos.');
$pdo->exec("DELETE FROM guias_subtarefas WHERE id='business-duplicate-intermediate'");
$pdo->exec("UPDATE guias SET status='concluída' WHERE id='business-guide-8'");
$business = $businessPending();
$assert($business['guias_expedicao'] === 3 && $business['guias_envio'] === 5, 'Guia concluída com marcos concluídos sai de ambas filas.');
$pdo->exec("INSERT INTO guias_subtarefas (id,guia_id,tipo,ordem,status) VALUES ('business-duplicate','business-guide-1','expedicao_guia',3,'pendente')");
$partialSummary = (new DashboardResumoService($pdo, true))->resumo('synthetic-user', ['CARTORIO'])['pendencias_cartorio'];
$business = $partialSummary['itens'];
$assert($business['guias_expedicao'] === null && $business['guias_envio'] === null, 'Duplicata deve tornar ambos os totais indisponíveis.');
$assert(($partialSummary['cobertura_guias'] ?? null) === ['completa'=>false,'desconhecidas'=>1,'expedicao_minimo'=>2,'envio_minimo'=>5], 'Cobertura parcial deve preservar mínimos comprovados sem apresentá-los como totais.');
$jsonPartial = $wire((new DashboardResumoService($pdo, true))->resumo('synthetic-user', ['CARTORIO']))['pendencias_cartorio'];
$assert(($jsonPartial['cobertura_guias'] ?? null) === $partialSummary['cobertura_guias'] && $jsonPartial['itens']['guias_expedicao'] === null && $jsonPartial['itens']['guias_envio'] === null, 'JSON deve preservar mínimos parciais sem fabricar totais.');
$assert(!isset($jsonPartial['detalhes']['guias_envio']['responsaveis']), 'A regra independente de envio não deve substituir o responsável aprovado da expedição.');
$pdo->exec("DELETE FROM guias_subtarefas WHERE id='business-duplicate'");
$pdo->exec("UPDATE guias SET status='concluída' WHERE id='business-guide-7'");
$business = $businessPending();
$assert($business['guias_expedicao'] === null && $business['guias_envio'] === null, 'Guia principal concluída com envio pendente deve ser marcada desconhecida.');
$pdo->exec("UPDATE guias SET status='em_andamento' WHERE id='business-guide-7'");
$pdo->exec("UPDATE guias_subtarefas SET status='concluida' WHERE id='business-1-7'");
$business = $businessPending();
$assert($business['guias_expedicao'] === null && $business['guias_envio'] === null, 'Envio concluído antes de expedição não prova nenhuma das filas.');
$pdo->exec("UPDATE guias_subtarefas SET status='pendente' WHERE id='business-1-7'");
$pdo->exec("UPDATE guias SET status='desconhecido' WHERE id='business-guide-1'");
$business = $businessPending();
$assert($business['guias_expedicao'] === null && $business['guias_envio'] === null, 'Status principal desconhecido deve tornar totais indisponíveis.');
$pdo->exec("UPDATE guias SET status='em_andamento' WHERE id='business-guide-1'");
$pdo->exec("DELETE FROM guias_subtarefas WHERE id='business-1-7'");
$business = $businessPending();
$assert($business['guias_expedicao'] === null && $business['guias_envio'] === null, 'Marco de envio ausente não deve virar zero.');
$pdo->exec("DELETE FROM guias_subtarefas WHERE guia_id LIKE 'business-guide-%'");
$pdo->exec("DELETE FROM guias WHERE id LIKE 'business-%'");
$pdo->exec('ALTER TABLE editais_subtarefas ADD COLUMN dashboard2_fila_entrada_utc DATETIME NULL');
$age = static function () use ($pdo): array {
    $detail = (new DashboardResumoService($pdo, true))->resumo('synthetic-user', ['CARTORIO'])['pendencias_cartorio']['detalhes']['editais_publicacao'];
    return array_intersect_key($detail, array_flip(['tempo_fila_dias','tempo_fila_cobertura']));
};
$assert($age() === ['tempo_fila_dias'=>null, 'tempo_fila_cobertura'=>'parcial'], 'Registros anteriores à instrumentação não recebem tempo presumido.');
$pdo->prepare('UPDATE editais_subtarefas SET dashboard2_fila_entrada_utc=? WHERE id=?')->execute([gmdate('Y-m-d H:i:s', time() - 9 * 86400 - 60), 'pending-edict-publication']);
$assert($age() === ['tempo_fila_dias'=>9, 'tempo_fila_cobertura'=>'completa'], 'Tempo deve refletir apenas entrada comprovada em UTC.');
$jsonAge = $wire((new DashboardResumoService($pdo, true))->resumo('synthetic-user', ['CARTORIO']))['pendencias_cartorio']['detalhes']['editais_publicacao'] ?? null;
$assert(is_array($jsonAge) && $jsonAge['tempo_fila_dias'] === 9 && $jsonAge['tempo_fila_cobertura'] === 'completa', 'JSON deve preservar tempo completo da fila de editais.');
$pdo->prepare('UPDATE editais_subtarefas SET dashboard2_fila_entrada_utc=? WHERE id=?')->execute([gmdate('Y-m-d H:i:s', time() + 3600), 'pending-edict-publication']);
$assert($age() === ['tempo_fila_dias'=>null, 'tempo_fila_cobertura'=>'indisponivel'], 'Data futura não deve gerar tempo válido.');
$pdo->prepare('UPDATE editais_subtarefas SET dashboard2_fila_entrada_utc=? WHERE id=?')->execute([gmdate('Y-m-d H:i:s', time() - 9 * 86400 - 60), 'pending-edict-publication']);
$pdo->exec("INSERT INTO editais (id,status,created_at) VALUES ('pending-edict-old','pendente',NOW())");
$pdo->exec("INSERT INTO editais_subtarefas (id,edital_id,tipo,status) VALUES ('pending-edict-old-publication','pending-edict-old','certificacao_publicacao','em_andamento')");
$assert($age() === ['tempo_fila_dias'=>null, 'tempo_fila_cobertura'=>'parcial'], 'Uma pendência sem registro impede apresentar a idade da fila como completa.');
$pdo->exec("DELETE FROM editais_subtarefas WHERE id='pending-edict-old-publication'");
$pdo->exec("DELETE FROM editais WHERE id='pending-edict-old'");
$pdo->exec('DROP TABLE oficios_cartorio, oficios_gabinete, editais, cejusc_registros, sala_audiencias_pauta');
$pdo->exec("CREATE TABLE oficios_cartorio (id VARCHAR(40) PRIMARY KEY, status VARCHAR(40) NULL, criado_por VARCHAR(64) NULL, created_at DATETIME NULL) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE oficios_gabinete (id VARCHAR(40) PRIMARY KEY, status VARCHAR(40) NULL, criado_por VARCHAR(64) NULL, created_at DATETIME NULL) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE editais (id VARCHAR(40) PRIMARY KEY, status VARCHAR(40) NULL, criado_por VARCHAR(64) NULL, created_at DATETIME NULL) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE cejusc_registros (id VARCHAR(40) PRIMARY KEY, criado_por VARCHAR(64) NULL, created_at DATETIME NULL) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE sala_audiencias_pauta (id VARCHAR(40) PRIMARY KEY, id_pauta VARCHAR(40) UNIQUE, data_audiencia DATE NULL, hora_audiencia TIME NULL, tipo_audiencia VARCHAR(120) NULL, localizacao VARCHAR(255) NULL, status VARCHAR(40) NULL, ativo TINYINT(1) NOT NULL DEFAULT 1, criado_por VARCHAR(64) NULL, created_at DATETIME NULL) ENGINE=InnoDB");
$pdo->exec('DELETE FROM cartas_expedidas');
$personalDate = $day->format('Y-m-d') . ' 12:00:00';
$pdo->prepare('INSERT INTO cartas_expedidas (id,criado_por,created_at) VALUES (?,?,?)')->execute(['personal-letter', 'synthetic-user', $personalDate]);
$pdo->prepare('INSERT INTO oficios_cartorio (id,criado_por,created_at) VALUES (?,?,?)')->execute(['personal-office-cartorio', 'synthetic-user', $personalDate]);
$pdo->prepare('INSERT INTO oficios_gabinete (id,criado_por,created_at) VALUES (?,?,?)')->execute(['personal-office-gabinete', 'synthetic-user', $personalDate]);
$pdo->prepare('INSERT INTO editais (id,criado_por,created_at) VALUES (?,?,?)')->execute(['personal-edict', 'synthetic-user', $personalDate]);
$pdo->prepare('INSERT INTO cejusc_registros (id,criado_por,created_at) VALUES (?,?,?)')->execute(['personal-cejusc', 'synthetic-user', $personalDate]);
$pdo->prepare('INSERT INTO sala_audiencias_pauta (id,criado_por,created_at) VALUES (?,?,?)')->execute(['personal-hearing', 'synthetic-user', $personalDate]);
$pdo->prepare('INSERT INTO cartas_expedidas (id,criado_por,created_at) VALUES (?,?,?)')->execute(['peer-letter-1', 'peer-one', $personalDate]);
$pdo->prepare('INSERT INTO cartas_expedidas (id,criado_por,created_at) VALUES (?,?,?)')->execute(['peer-letter-2a', 'peer-two', $personalDate]);
$pdo->prepare('INSERT INTO cartas_expedidas (id,criado_por,created_at) VALUES (?,?,?)')->execute(['peer-letter-2b', 'peer-two', $personalDate]);
$pdo->prepare('INSERT INTO cartas_expedidas (id,criado_por,created_at) VALUES (?,?,?)')->execute(['peer-letter-3a', 'peer-three', $personalDate]);
$pdo->prepare('INSERT INTO cartas_expedidas (id,criado_por,created_at) VALUES (?,?,?)')->execute(['peer-letter-3b', 'peer-three', $personalDate]);
$pdo->prepare('INSERT INTO cartas_expedidas (id,criado_por,created_at) VALUES (?,?,?)')->execute(['peer-letter-3c', 'peer-three', $personalDate]);
$pdo->prepare('INSERT INTO cartas_expedidas (id,criado_por,created_at) VALUES (?,?,?)')->execute(['peer-other-function-letter', 'peer-other-function', $personalDate]);
$pdo->prepare('INSERT INTO cartas_expedidas (id,criado_por,created_at) VALUES (?,?,?)')->execute(['peer-cross-unit-letter', 'peer-cross-unit', $personalDate]);
$pdo->prepare('INSERT INTO cartas_expedidas (id,criado_por,created_at) VALUES (?,?,?)')->execute(['peer-cross-sector-letter', 'peer-cross-sector', $personalDate]);
$personalEventUtc = (new DateTimeImmutable($personalDate, new DateTimeZone('America/Bahia')))
    ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
$recordWorkEvent = $pdo->prepare('INSERT INTO tarefa_movimentacoes (entidade_tipo,entidade_id,evento,etapa,usuario_id,ocorrido_em_utc) VALUES (?,?,\'created\',\'cadastro\',?,?)');
$recordWorkEvent->execute(['carta_expedida', 'personal-letter', 'synthetic-user', $personalEventUtc]);
$recordWorkEvent->execute(['oficio_cartorio', 'personal-office-cartorio', 'synthetic-user', $personalEventUtc]);
$recordWorkEvent->execute(['oficio_gabinete', 'personal-office-gabinete', 'synthetic-user', $personalEventUtc]);
$recordWorkEvent->execute(['edital', 'personal-edict', 'synthetic-user', $personalEventUtc]);
foreach ([['peer-one', 1], ['peer-two', 2], ['peer-three', 3]] as [$peerId, $count]) {
    for ($index = 1; $index <= $count; $index++) {
        $recordWorkEvent->execute(['carta_expedida', $peerId . '-letter-event-' . $index, $peerId, $personalEventUtc]);
    }
}
$personal = (new DashboardResumoService($pdo, true))->resumo('synthetic-user', ['CARTORIO', 'AUDIENCIAS'])['usuario']['dashboard2'];
$assert(($personal['comparativo_unidade']['cartas_expedidas'] ?? null) === ['disponivel'=>true,'percentual'=>-50], 'Personal letter registrations should compare the user against all three eligible peers, including a verified zero if present, without returning peer counts.');
$assert(($personal['comparativo_unidade']['medidas_cejusc_cadastradas'] ?? null) === ['disponivel'=>false], 'A zero peer mean must suppress the comparison.');
$assert(($personal['comparativo_unidade']['pessoas_cadastradas'] ?? null) === ['disponivel'=>false], 'Partial person history must suppress a peer comparison.');
$futurePeerEventUtc = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+5 minutes')->format('Y-m-d H:i:s.u');
$recordWorkEvent->execute(['carta_expedida', 'peer-future-event', 'peer-one', $futurePeerEventUtc]);
$undatedPeer = (new DashboardResumoService($pdo, true))->resumo('synthetic-user', ['CARTORIO', 'AUDIENCIAS'])['usuario']['dashboard2'];
$assert(($undatedPeer['comparativo_unidade']['cartas_expedidas'] ?? null) === ['disponivel'=>false], 'Peer task events with a future timestamp must invalidate the comparison.');
$pdo->exec("DELETE FROM tarefa_movimentacoes WHERE entidade_id='peer-future-event'");
$pdo->exec("DELETE FROM usuario_perfil WHERE usuario='peer-three'");
$belowPeerThreshold = (new DashboardResumoService($pdo, true))->resumo('synthetic-user', ['CARTORIO', 'AUDIENCIAS'])['usuario']['dashboard2'];
$assert(($belowPeerThreshold['comparativo_unidade']['cartas_expedidas'] ?? null) === ['disponivel'=>false], 'Fewer than three comparable peers must suppress the comparison.');
$pdo->exec("INSERT INTO usuario_perfil (usuario,perfil) VALUES ('peer-three','SERVIDOR-CARTORIO')");
$personalMetrics = $personal['metricas'] ?? [];
foreach (['cartas_expedidas' => 1, 'oficios_expedidos' => 2, 'editais_expedidos' => 1, 'medidas_cejusc_cadastradas' => 1, 'guias_expedidas' => 2, 'audiencias_cadastradas' => 1] as $metric => $expected) {
    $series = $personalMetrics[$metric] ?? null;
    $assert(is_array($series) && count($series['values'] ?? []) === 30 && $series['total'] === $expected && array_sum($series['values']) === $expected, 'Personal attribution does not reconcile for ' . $metric . ': ' . json_encode($series, JSON_UNESCAPED_UNICODE));
}
$pdo->prepare('INSERT INTO oficios_cartorio (id,criado_por,created_at) VALUES (?,NULL,?)')->execute(['unattributed-office', $personalDate]);
$unattributedPersonal = (new DashboardResumoService($pdo, true))->resumo('synthetic-user', ['CARTORIO', 'AUDIENCIAS'])['usuario']['dashboard2']['metricas']['oficios_expedidos'];
$assert(is_array($unattributedPersonal) && $unattributedPersonal['total'] === 2
    && array_sum($unattributedPersonal['values']) === 2,
    'An unattributed office must not change event-based productivity.');
$pdo->prepare('INSERT INTO oficios_cartorio (id,criado_por,created_at) VALUES (?,NULL,NULL)')->execute(['undated-unattributed-office']);
$undatedUnattributedPersonal = (new DashboardResumoService($pdo, true))->resumo('synthetic-user', ['CARTORIO', 'AUDIENCIAS'])['usuario']['dashboard2']['metricas']['oficios_expedidos'];
$assert(is_array($undatedUnattributedPersonal) && $undatedUnattributedPersonal['total'] === 2
    && array_sum($undatedUnattributedPersonal['values']) === 2,
    'An undated office without a completed-task event must not change event-based productivity.');
$pdo->exec("DELETE FROM oficios_cartorio WHERE id='undated-unattributed-office'");
$markerLocal = $day->modify('-1 day')->setTime(12, 0, 0, 500000);
$markerUtc = $markerLocal->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
$pdo->prepare("UPDATE dashboard2_metric_coverage SET coverage_started_at_utc=? WHERE metric_key='pessoas_cadastradas'")->execute([$markerUtc]);
$pdo->prepare('UPDATE partes SET created_at=? WHERE id=?')->execute([$markerLocal->modify('-1 second')->format('Y-m-d H:i:s'), 'tracked-person']);
$personFixture = $pdo->prepare('INSERT INTO partes (id,nome_completo,criado_por,created_at) VALUES (?,?,?,?)');
$personFixture->execute(['people-same-second', 'Pessoa sintética', 'synthetic-user', $markerLocal->format('Y-m-d H:i:s')]);
$getPeople = static fn () => (new DashboardResumoService($pdo, true))->resumo('synthetic-user', ['CARTORIO'])['usuario']['dashboard2']['metricas']['pessoas_cadastradas'];
$people = $getPeople();
$assert($people['total'] === null && $people['values'] === array_fill(0, 30, null), 'Registros anteriores ou no segundo ambíguo não podem resultar em contagem ou zero comprovado.');
$personFixture->execute(['people-after-marker', 'Pessoa sintética', 'synthetic-user', $markerLocal->modify('+1 second')->format('Y-m-d H:i:s')]);
$personFixture->execute(['people-other-user', 'Pessoa sintética', 'synthetic-other', $markerLocal->modify('+2 seconds')->format('Y-m-d H:i:s')]);
$people = $getPeople();
$assert($people['total'] === 1 && $people['complete'] === false && $people['identified_partial'] === true && $people['values'][28] === 1
    && count(array_filter($people['values'], static fn ($value) => $value !== null)) === 1,
    'Apenas cadastro posterior e atribuído ao usuário deve contar; dias sem prova permanecem desconhecidos.');
$pdo->exec("DELETE FROM partes WHERE id IN ('menor','legacy-attribution-unknown','tracked-person-unattributed')");
$olderMarker = $day->modify('-100 days')->setTime(0, 0)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
$pdo->prepare("UPDATE dashboard2_metric_coverage SET coverage_started_at_utc=? WHERE metric_key='pessoas_cadastradas'")->execute([$olderMarker]);
$personFixture->execute(['people-peer-one-a', 'Pessoa sintética', 'peer-one', $day->format('Y-m-d') . ' 12:00:00']);
$personFixture->execute(['people-peer-one-b', 'Pessoa sintética', 'peer-one', $day->format('Y-m-d') . ' 12:00:01']);
$personFixture->execute(['people-peer-two-a', 'Pessoa sintética', 'peer-two', $day->format('Y-m-d') . ' 12:00:02']);
$personFixture->execute(['people-peer-two-b', 'Pessoa sintética', 'peer-two', $day->format('Y-m-d') . ' 12:00:03']);
foreach (range(1, 4) as $index) {
    $personFixture->execute(['people-peer-three-' . $index, 'Pessoa sintética', 'peer-three', $day->format('Y-m-d') . ' 12:00:' . str_pad((string) (3 + $index), 2, '0', STR_PAD_LEFT)]);
}
$people = $getPeople();
$assert($people['complete'] === true && $people['total'] === 3 && array_sum($people['values']) === 3
    && count(array_filter($people['values'], static fn ($value) => $value === 0)) === 29,
    'Uma janela integralmente coberta, atribuída e sem rota de exclusão comprova zeros nos dias sem cadastro.');
$completePeople = (new DashboardResumoService($pdo, true))->resumo('synthetic-user', ['CARTORIO', 'AUDIENCIAS'])['usuario']['dashboard2'];
$assert(($completePeople['comparativo_unidade']['pessoas_cadastradas'] ?? null) === ['disponivel'=>true,'percentual'=>13],
    'Pessoas devem comparar a média de três colegas elegíveis sem expor contagens individuais.');
$personFixture->execute(['people-peer-unattributed', 'Pessoa sintética', null, $day->format('Y-m-d') . ' 12:00:10']);
$unattributedPeople = $getPeople();
$unattributedComparison = (new DashboardResumoService($pdo, true))->resumo('synthetic-user', ['CARTORIO', 'AUDIENCIAS'])['usuario']['dashboard2'];
$assert($unattributedPeople['complete'] === false && $unattributedPeople['identified_partial'] === true
    && ($unattributedComparison['comparativo_unidade']['pessoas_cadastradas'] ?? null) === ['disponivel'=>false],
    'Cadastro sem autoria dentro da janela deve retirar total completo e comparativo.');
$pdo->exec("DELETE FROM partes WHERE id='people-peer-unattributed'");
$getSevenPeople = static fn () => (new DashboardResumoService($pdo, true))->resumo('synthetic-user', ['CARTORIO'], null, 7)['usuario']['dashboard2']['metricas']['pessoas_cadastradas'];
$baselineSeven = $getSevenPeople()['total'];
$baselineThirty = $people['total'];
$personFixture->execute(['people-seven-first', 'Pessoa sintética', 'synthetic-user', $day->modify('-6 days')->format('Y-m-d') . ' 12:00:00']);
$personFixture->execute(['people-seven-before', 'Pessoa sintética', 'synthetic-user', $day->modify('-7 days')->format('Y-m-d') . ' 12:00:00']);
$assert($getSevenPeople()['total'] === $baselineSeven + 1 && $getPeople()['total'] === $baselineThirty + 2, 'A série deve respeitar os limites de sete e trinta dias.');
$noKnown = (new DashboardResumoService($pdo, true))->resumo('synthetic-without-events', ['CARTORIO'])['usuario']['dashboard2']['metricas']['pessoas_cadastradas'];
$assert($noKnown['total'] === 0 && $noKnown['complete'] === true && $noKnown['values'] === array_fill(0, 30, 0), 'Zero só é provado quando toda a janela tem cobertura e autoria.');
$futureMarker = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d H:i:s.u');
$pdo->prepare("UPDATE dashboard2_metric_coverage SET coverage_started_at_utc=? WHERE metric_key='pessoas_cadastradas'")->execute([$futureMarker]);
$assert($getPeople()['total'] === null, 'Marco futuro deve resultar em indisponibilidade.');
$pdo->prepare("UPDATE dashboard2_metric_coverage SET coverage_started_at_utc=? WHERE metric_key='pessoas_cadastradas'")->execute([$markerUtc]);
$nearFuture = (new DateTimeImmutable('now', new DateTimeZone('America/Bahia')))->modify('+1 minute');
if ($nearFuture->format('Y-m-d') === $day->format('Y-m-d')) {
    $personFixture->execute(['people-future', 'Pessoa sintética', 'synthetic-user', $nearFuture->format('Y-m-d H:i:s')]);
    $assert($getPeople()['total'] === null, 'Cadastro futuro no período não pode ser contado.');
    $pdo->exec("DELETE FROM partes WHERE id='people-future'");
}
$pdo->exec("SET SESSION time_zone='+00:00'");
$assert($getPeople()['total'] === null, 'Fuso divergente deve manter a série indisponível.');
$pdo->exec("SET SESSION time_zone='-03:00'");
$assert(is_array($personalMetrics['consultas_realizadas'] ?? null) && $personalMetrics['consultas_realizadas']['total'] === null,
    'Unsupported consultation metric must remain explicitly unavailable.');
$assert(($personal['comparativo_unidade']['editais_expedidos'] ?? null) === ['disponivel'=>false], 'Metrics with no completed event among the comparison cohort must suppress a zero denominator.');
$pdo->exec('DROP TABLE cartas_expedidas_subtarefas');
$assert((new DashboardResumoService($pdo, true))->resumo('synthetic-user', ['CARTORIO'])['pendencias_cartorio']['itens']['cartas_prazos_vencidos'] === null, 'Overdue count must fail closed when outgoing source is absent.');
echo "PASS: Dashboard 2 office series on disposable MySQL/InnoDB\n";
