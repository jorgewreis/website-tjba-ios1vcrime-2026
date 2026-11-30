<?php
declare(strict_types=1);

// Execute only against a newly-created, disposable MySQL database supplied by the isolated runner.
$dsn = getenv('TASK_MOVEMENTS_TEST_DSN');
if (!$dsn) {
    fwrite(STDERR, "TASK_MOVEMENTS_TEST_DSN ausente.\n");
    exit(2);
}
$pdo = new PDO($dsn, getenv('TASK_MOVEMENTS_TEST_USER') ?: '', getenv('TASK_MOVEMENTS_TEST_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$pdo->exec("CREATE TABLE usuarios (id_usuario VARCHAR(64) NOT NULL PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec("CREATE TABLE processos (id VARCHAR(64) NOT NULL PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec("INSERT INTO usuarios (id_usuario) VALUES ('synthetic-actor'), ('synthetic-owner')");
$pdo->exec("INSERT INTO processos (id) VALUES ('synthetic-process-id')");
$migrationPath = getenv('TASK_MOVEMENTS_MIGRATION_PATH') ?: (__DIR__ . '/../../database/migrations/20261129_create_tarefa_movimentacoes.sql');
$repositoryPath = getenv('TASK_MOVEMENTS_REPOSITORY_PATH') ?: (__DIR__ . '/../../app/repositories/TaskMovementEventRepository.php');
$migration = file_get_contents($migrationPath);
if (!is_string($migration)) throw new RuntimeException('Migration indisponível.');
$pdo->exec($migration);
$pdo->prepare('INSERT IGNORE INTO dashboard2_metric_coverage (metric_key, coverage_started_at_utc) VALUES (?, UTC_TIMESTAMP(6))')->execute(['tarefa_movimentacoes']);
if ((int)$pdo->query("SELECT COUNT(*) FROM dashboard2_metric_coverage WHERE metric_key='tarefa_movimentacoes'")->fetchColumn() !== 1) {
    throw new RuntimeException('Marco de cobertura da trilha não foi inicializado.');
}
require_once $repositoryPath;
$repository = new TaskMovementEventRepository();
$event = [
    'entity_type' => 'guia', 'entity_id' => 'synthetic-guide-id', 'subtask_id' => 'synthetic-subtask-id',
    'event' => 'status_changed', 'stage' => 'expedicao', 'from' => 'aguardando_expedicao', 'to' => 'expedida',
    'user_id' => 'synthetic-actor', 'responsible_user_id' => 'synthetic-owner',
    'process_id' => 'synthetic-process-id', 'occurred_at_utc' => '2026-11-29T12:30:45.123456Z',
    'idempotency_key' => hash('sha256', 'synthetic-guide-event-1'),
];

$pdo->beginTransaction();
$repository->record($pdo, $event);
$pdo->rollBack();
if ((int)$pdo->query('SELECT COUNT(*) FROM tarefa_movimentacoes')->fetchColumn() !== 0) {
    throw new RuntimeException('Evento permaneceu após rollback da mutação.');
}

$pdo->beginTransaction();
$repository->record($pdo, $event);
$pdo->commit();
$pdo->beginTransaction();
$repository->record($pdo, $event); // Repetição idempotente após commit.
$pdo->commit();
$row = $pdo->query('SELECT entidade_tipo, evento, etapa, usuario_id, responsavel_usuario_id, processo_id, ocorrido_em_utc, expires_at_utc FROM tarefa_movimentacoes')->fetch(PDO::FETCH_ASSOC);
if (!$row || $row['entidade_tipo'] !== 'guia' || $row['evento'] !== 'status_changed'
    || $row['etapa'] !== 'expedicao' || $row['usuario_id'] !== 'synthetic-actor'
    || $row['responsavel_usuario_id'] !== 'synthetic-owner' || $row['processo_id'] !== 'synthetic-process-id'
    || $row['ocorrido_em_utc'] !== '2026-11-29 12:30:45.123456'
    || $row['expires_at_utc'] !== '2027-11-29 12:30:45.123456') {
    throw new RuntimeException('Persistência, UTC, vínculo ou retenção divergente.');
}
if ((int)$pdo->query('SELECT COUNT(*) FROM tarefa_movimentacoes')->fetchColumn() !== 1) {
    throw new RuntimeException('Chave idempotente criou evento duplicado.');
}

$pdo->beginTransaction();
$deleted = $event;
$deleted['entity_id'] = 'synthetic-deleted-guide-id';
$deleted['event'] = 'deleted';
$deleted['stage'] = 'cadastro';
$deleted['idempotency_key'] = hash('sha256', 'synthetic-deleted-guide-event');
$repository->record($pdo, $deleted);
$pdo->commit();
if ((int)$pdo->query("SELECT COUNT(*) FROM tarefa_movimentacoes WHERE evento='deleted'")->fetchColumn() !== 1) {
    throw new RuntimeException('Evento de exclusão não foi registrado.');
}

$monitoramento = $event;
$monitoramento['entity_type'] = 'monitoramento_eletronico';
$monitoramento['entity_id'] = 'synthetic-monitoramento-id';
$monitoramento['subtask_id'] = null;
$monitoramento['event'] = 'created';
$monitoramento['stage'] = 'cadastro';
$monitoramento['idempotency_key'] = hash('sha256', 'synthetic-monitoramento-event');
$pdo->beginTransaction();
$repository->record($pdo, $monitoramento);
$pdo->commit();
if ((int)$pdo->query("SELECT COUNT(*) FROM tarefa_movimentacoes WHERE entidade_tipo='monitoramento_eletronico' AND entidade_id='synthetic-monitoramento-id'")->fetchColumn() !== 1) {
    throw new RuntimeException('O tipo monitoramento_eletronico não foi aceito pela trilha central.');
}

$pdo->beginTransaction();
foreach (['stage_started', 'assigned', 'updated'] as $eventType) {
    $change = $event;
    $change['entity_id'] = 'synthetic-' . $eventType . '-guide-id';
    $change['event'] = $eventType;
    $change['idempotency_key'] = hash('sha256', 'synthetic-' . $eventType . '-guide-event');
    $repository->record($pdo, $change);
}
$pdo->rollBack();

$pdo->beginTransaction();
try {
    $conflict = $event;
    $conflict['to'] = 'cancelada';
    $repository->record($pdo, $conflict);
    throw new RuntimeException('Colisão da chave idempotente foi aceita.');
} catch (LogicException $expected) {
    $pdo->rollBack();
}

$pdo->beginTransaction();
try {
    $bad = $event;
    $bad['idempotency_key'] = hash('sha256', 'missing-user-event');
    $bad['user_id'] = 'missing-user';
    $repository->record($pdo, $bad);
    throw new RuntimeException('Referência de usuário inexistente foi aceita.');
} catch (InvalidArgumentException $expected) {
    $pdo->rollBack();
}

$leap = $event;
$leap['entity_id'] = 'synthetic-leap-event';
$leap['subtask_id'] = null;
$leap['responsible_user_id'] = null;
$leap['process_id'] = null;
$leap['occurred_at_utc'] = '2024-02-29T12:30:45.123456Z';
$leap['idempotency_key'] = hash('sha256', 'synthetic-leap-event');
$pdo->beginTransaction();
$repository->record($pdo, $leap);
$pdo->commit();
$leapExpiry = $pdo->query("SELECT expires_at_utc FROM tarefa_movimentacoes WHERE entidade_id = 'synthetic-leap-event'")->fetchColumn();
if ($leapExpiry !== '2025-02-28 12:30:45.123456') {
    throw new RuntimeException('Retenção de aniversário em ano bissexto não foi limitada ao último dia do mês.');
}

$pdo->beginTransaction();
try {
    $bad = $event;
    $bad['idempotency_key'] = hash('sha256', 'bad-status-event');
    $bad['to'] = 'Não normalizado';
    $repository->record($pdo, $bad);
    throw new RuntimeException('Status fora do formato foi aceito.');
} catch (InvalidArgumentException $expected) {
    $pdo->rollBack();
}

$indexes = $pdo->query('SHOW INDEX FROM tarefa_movimentacoes')->fetchAll(PDO::FETCH_COLUMN, 2);
foreach ([
    'uq_tarefa_movimentacoes_idempotencia', 'idx_tarefa_movimentacoes_entidade',
    'idx_tarefa_movimentacoes_evento_etapa', 'idx_tarefa_movimentacoes_usuario',
    'idx_tarefa_movimentacoes_responsavel', 'idx_tarefa_movimentacoes_processo', 'idx_tarefa_movimentacoes_expira',
] as $index) {
    if (!in_array($index, $indexes, true)) throw new RuntimeException("Índice ausente: {$index}");
}

$pdo->exec("INSERT INTO tarefa_movimentacoes (entidade_tipo, entidade_id, evento, usuario_id, ocorrido_em_utc, expires_at_utc, chave_idempotencia) VALUES ('guia', 'expired-synthetic', 'created', 'synthetic-actor', '2024-01-01 00:00:00.000000', '2025-01-01 00:00:00.000000', '" . hash('sha256', 'expired-synthetic-event') . "')");
$purge = $pdo->prepare('DELETE FROM tarefa_movimentacoes WHERE expires_at_utc <= UTC_TIMESTAMP(6) ORDER BY expires_at_utc, id LIMIT 5000');
$purge->execute();
if ($purge->rowCount() !== 2 || (int)$pdo->query('SELECT COUNT(*) FROM tarefa_movimentacoes')->fetchColumn() !== 3) {
    throw new RuntimeException('Expurgo expirado não foi idempotente/seletivo.');
}
$plan = $pdo->query("EXPLAIN DELETE FROM tarefa_movimentacoes WHERE expires_at_utc <= UTC_TIMESTAMP(6) ORDER BY expires_at_utc, id LIMIT 5000")->fetch(PDO::FETCH_ASSOC);
if (($plan['key'] ?? null) !== 'idx_tarefa_movimentacoes_expira') {
    throw new RuntimeException('Consulta de expurgo não selecionou o índice de expiração.');
}

require_once getenv('DASHBOARD2_GUIDE_CLASSIFIER_PATH') ?: (__DIR__ . '/../../app/services/Dashboard2GuiasPendencias.php');
require_once getenv('DASHBOARD2_OPERATIONAL_SERVICE_PATH') ?: (__DIR__ . '/../../app/services/Dashboard2OperationalMetricsService.php');
require_once getenv('CARTAS_EXPEDIDAS_ESTADO_FLUXO_PATH') ?: (__DIR__ . '/../../app/helpers/CartasExpedidasEstadoFluxo.php');
$pdo->exec("SET time_zone = '-03:00'");
$pdo->exec("CREATE TABLE guias (id VARCHAR(64) PRIMARY KEY,status VARCHAR(32)) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE guias_subtarefas (id VARCHAR(64) PRIMARY KEY,guia_id VARCHAR(64),tipo VARCHAR(64),ordem INT,status VARCHAR(32),created_at DATETIME DEFAULT CURRENT_TIMESTAMP,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB");
$pdo->exec("INSERT INTO guias VALUES ('guide-flow-1','pendente')");
$guideStages = ['detalhamento_informacoes','calculo_pena_multa','expedicao_guia','aguardando_assinatura','juntada_automatica','gerar_pdf','envio_guia','juntada_termo_envio'];
$stageInsert = $pdo->prepare('INSERT INTO guias_subtarefas (id,guia_id,tipo,ordem,status) VALUES (?,?,?,?,?)');
foreach ($guideStages as $index=>$stageType) {
    $stageStatus = $index < 2 ? 'concluida' : ($index === 2 ? 'em_andamento' : 'pendente');
    $stageId = $index === 2 ? 'shared-stage-id' : 'guide-stage-'.($index+1);
    $stageInsert->execute([$stageId,'guide-flow-1',$stageType,$index+1,$stageStatus]);
}
$coverageStart = $pdo->prepare("UPDATE dashboard2_metric_coverage SET coverage_started_at_utc=UTC_TIMESTAMP(6)-INTERVAL 60 DAY WHERE metric_key='tarefa_movimentacoes'");
$coverageStart->execute();
$coverageProbe = (string)$pdo->query("SELECT coverage_started_at_utc FROM dashboard2_metric_coverage WHERE metric_key='tarefa_movimentacoes'")->fetchColumn();
$coverageParsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u',$coverageProbe,new DateTimeZone('UTC'));
if ($coverageParsed === false) throw new RuntimeException('Marco de cobertura não pode ser lido: '.$coverageProbe.'; '.json_encode(DateTimeImmutable::getLastErrors()));
$movementAt = (new DateTimeImmutable('now',new DateTimeZone('UTC')))->modify('-1 hour')->format('Y-m-d\\TH:i:s.u\\Z');
$guideStartEvent = [
    'entity_type'=>'guia','entity_id'=>'guide-flow-1','subtask_id'=>'shared-stage-id','event'=>'stage_started','stage'=>'expedicao_guia',
    'from'=>'pendente','to'=>'em_andamento','user_id'=>'synthetic-actor','responsible_user_id'=>'synthetic-owner',
    'process_id'=>null,'occurred_at_utc'=>$movementAt,'idempotency_key'=>hash('sha256','guide-flow-stage-start'),
];
$pdo->beginTransaction(); $repository->record($pdo,$guideStartEvent); $pdo->commit();
$guideCompletionEvent = $guideStartEvent;
$guideCompletionEvent['subtask_id']='guide-stage-2'; $guideCompletionEvent['event']='stage_completed'; $guideCompletionEvent['stage']='calculo_pena_multa';
$guideCompletionEvent['from']='em_andamento'; $guideCompletionEvent['to']='concluida'; $guideCompletionEvent['idempotency_key']=hash('sha256','guide-flow-stage-complete');
$pdo->beginTransaction(); $repository->record($pdo,$guideCompletionEvent); $pdo->commit();
$hearingStartEvent = $guideStartEvent;
$hearingStartEvent['entity_type']='audiencia'; $hearingStartEvent['entity_id']='hearing-flow-1'; $hearingStartEvent['subtask_id']=null;
$hearingStartEvent['stage']='realizacao'; $hearingStartEvent['idempotency_key']=hash('sha256','hearing-flow-stage-start');
$hearingCompleteEvent = $hearingStartEvent; $hearingCompleteEvent['event']='stage_completed';
$hearingCompleteEvent['from']='em_andamento'; $hearingCompleteEvent['to']='finalizada'; $hearingCompleteEvent['idempotency_key']=hash('sha256','hearing-flow-stage-complete');
$pdo->beginTransaction(); $repository->record($pdo,$hearingStartEvent); $repository->record($pdo,$hearingCompleteEvent); $pdo->commit();
$operational = new Dashboard2OperationalMetricsService($pdo);
$flow = $operational->guideFlow(true);
if ($flow['cobertura']!=='completa' || $flow['etapas']['aguardando_expedicao']!==1 || $flow['etapas']['expedidas']!==0 || $flow['total']!==1) {
    throw new RuntimeException('Fluxo de guias não foi classificado pelo estado atual validado.');
}
$evolution = $operational->queueEvolution(7); $last = count($evolution['labels'])-1;
if ($evolution['entradas'][$last]!==2 || $evolution['conclusoes'][$last]!==2 || $evolution['saldo'][$last]!==0
    || $evolution['interpretacao']!=='variacao_acumulada_sem_estoque_inicial' || $evolution['escopo']!=='tarefas_com_trilha') {
    throw new RuntimeException('Evolução diária não agregou os eventos reais de etapa: '.var_export($evolution,true));
}
$activity = $operational->unitActivities(7);
if ($activity['atividades'][$last]!==2 || $activity['total']!==2 || $activity['periodo_anterior_total']!==0) {
    throw new RuntimeException('Visão da Vara não agrupou as conclusões por período.');
}
$pdo->exec("CREATE TABLE cartas_expedidas (id VARCHAR(64) PRIMARY KEY,status VARCHAR(32),prazo_dias INT) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE cartas_expedidas_subtarefas (id VARCHAR(64) PRIMARY KEY,carta_expedida_id VARCHAR(64),tipo VARCHAR(64),ordem INT,status VARCHAR(32),created_at DATETIME DEFAULT CURRENT_TIMESTAMP,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE cartas_recebidas (id VARCHAR(64) PRIMARY KEY,status VARCHAR(32),prazo_dias INT,data_recebimento DATE) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE cartas_recebidas_subtarefas (id VARCHAR(64) PRIMARY KEY,carta_recebida_id VARCHAR(64),tipo VARCHAR(64),status VARCHAR(32),created_at DATETIME DEFAULT CURRENT_TIMESTAMP,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE oficios_cartorio (id VARCHAR(64) PRIMARY KEY,status VARCHAR(32)) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE oficios_cartorio_subtarefas (id VARCHAR(64) PRIMARY KEY,oficio_cartorio_id VARCHAR(64),tipo VARCHAR(64),status VARCHAR(32),created_at DATETIME DEFAULT CURRENT_TIMESTAMP,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE editais (id VARCHAR(64) PRIMARY KEY,status VARCHAR(32)) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE editais_subtarefas (id VARCHAR(64) PRIMARY KEY,edital_id VARCHAR(64),tipo VARCHAR(64),status VARCHAR(32),created_at DATETIME DEFAULT CURRENT_TIMESTAMP,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB");
$pdo->exec("INSERT INTO cartas_expedidas VALUES ('letter-overdue-1','pendente',7)");
$pdo->exec("INSERT INTO cartas_expedidas_subtarefas (id,carta_expedida_id,tipo,ordem,status,created_at,updated_at) VALUES ('letter-send-stage','letter-overdue-1','aguardando_envio',1,'concluida',DATE_SUB(CURDATE(),INTERVAL 20 DAY),DATE_SUB(CURDATE(),INTERVAL 20 DAY)),('shared-stage-id','letter-overdue-1','aguardando_devolucao',2,'em_andamento',DATE_SUB(CURDATE(),INTERVAL 20 DAY),DATE_SUB(CURDATE(),INTERVAL 20 DAY))");
$radar = $operational->outgoingLetterDeadlineBuckets(true);
if (($radar['disponivel'] ?? false) !== true || ($radar['vencidos'] ?? null) !== 1 || ($radar['maior_atraso_dias'] ?? null) !== 13) {
    throw new RuntimeException('Radar expedido deve alinhar o prazo com a data da etapa concluída no módulo: '.var_export($radar,true));
}
$bahiaToday = new DateTimeImmutable('today', new DateTimeZone('America/Bahia'));
$receivedDueToday = $pdo->prepare("INSERT INTO cartas_recebidas VALUES ('received-due-today','pendente',7,?)");
$receivedDueToday->execute([$bahiaToday->modify('-7 days')->format('Y-m-d')]);
$pdo->exec("INSERT INTO cartas_recebidas_subtarefas (id,carta_recebida_id,tipo,status) VALUES ('received-due-today-fulfil','received-due-today','cumprimento','em_andamento')");
$letterSentEvent = $guideStartEvent;
$letterSentEvent['entity_type']='carta_expedida'; $letterSentEvent['entity_id']='letter-overdue-1';
$letterSentEvent['subtask_id']='letter-send-stage'; $letterSentEvent['event']='stage_completed';
$letterSentEvent['stage']='aguardando_envio'; $letterSentEvent['from']='em_andamento'; $letterSentEvent['to']='concluida';
$letterSentEvent['occurred_at_utc']=(new DateTimeImmutable('now',new DateTimeZone('UTC')))->modify('-20 days')->format('Y-m-d\\TH:i:s.u\\Z');
$letterSentEvent['idempotency_key']=hash('sha256','letter-overdue-send-completed');
$pdo->beginTransaction(); $repository->record($pdo,$letterSentEvent); $pdo->commit();
$letterStartEvent = $guideStartEvent;
$letterStartEvent['entity_type']='carta_expedida'; $letterStartEvent['entity_id']='letter-overdue-1';
$letterStartEvent['subtask_id']='shared-stage-id'; $letterStartEvent['stage']='aguardando_devolucao';
$letterStartEvent['occurred_at_utc']=(new DateTimeImmutable('now',new DateTimeZone('UTC')))->modify('-19 days')->format('Y-m-d\\TH:i:s.u\\Z');
$letterStartEvent['idempotency_key']=hash('sha256','letter-overdue-stage-start');
$pdo->beginTransaction(); $repository->record($pdo,$letterStartEvent); $pdo->commit();
$pdo->prepare("UPDATE tarefa_movimentacoes SET ocorrido_em_utc=? WHERE entidade_tipo='guia' AND entidade_id='guide-flow-1' AND evento='stage_started' AND etapa='expedicao_guia'")->execute([(new DateTimeImmutable('now',new DateTimeZone('UTC')))->modify('-2 days')->format('Y-m-d H:i:s.u')]);
$pdo->exec("UPDATE guias_subtarefas SET updated_at=DATE_SUB(NOW(),INTERVAL 2 DAY) WHERE guia_id='guide-flow-1' AND ordem=3");
$simulationUtc = $bahiaToday->setTime(9, 0)->setTimezone(new DateTimeZone('UTC'));
$pdo->exec("SET time_zone = '+14:00'");
$pdo->exec('SET TIMESTAMP = ' . $simulationUtc->getTimestamp());
$boundaryDates = $pdo->query("SELECT CURDATE(), DATE(CONVERT_TZ(UTC_TIMESTAMP(),'+00:00','-03:00'))")->fetch(PDO::FETCH_NUM);
if (!is_array($boundaryDates) || $boundaryDates[0] !== $bahiaToday->modify('+1 day')->format('Y-m-d') || $boundaryDates[1] !== $bahiaToday->format('Y-m-d')) {
    throw new RuntimeException('A fixture não isolou a diferença entre o fuso da sessão MySQL e o dia Bahia.');
}
$aging = $operational->pendingAging(true,['cartas_prazos_vencidos'=>1,'cartas_expedidas_envio'=>0,'cartas_expedidas_cadastro'=>0,'oficios_envio'=>0,'oficios_juntada'=>0,'guias_expedicao'=>1,'guias_envio'=>0,'editais_publicacao'=>0]);
$pdo->exec('SET TIMESTAMP = 0');
$pdo->exec("SET time_zone = '-03:00'");
if ($aging['faixas'][0]['count']!==1 || $aging['faixas'][2]['count']!==1 || $aging['rastreadas']!==2 || $aging['sem_data']!==0 || !$aging['completa']
    || $aging['detalhes']['guias_expedicao'] !== ['tempo_fila_dias'=>2,'tempo_fila_cobertura'=>'completa']
    || $aging['detalhes']['cartas_prazos_vencidos'] !== ['tempo_fila_dias'=>20,'tempo_fila_cobertura'=>'completa']) {
    throw new RuntimeException('Envelhecimento não utilizou a data efetiva de entrada na etapa ou contou prazo de hoje como vencido fora do fuso Bahia: '.var_export($aging,true));
}
$assertCalendarAgeBucket = static function (int $days, string $expectedKey) use ($pdo, $operational): void {
    $pdo->exec("UPDATE tarefa_movimentacoes SET ocorrido_em_utc=UTC_TIMESTAMP(6)-INTERVAL {$days} DAY-INTERVAL 12 HOUR WHERE entidade_tipo='guia' AND entidade_id='guide-flow-1' AND evento='stage_started' AND etapa='expedicao_guia'");
    $pdo->exec("UPDATE guias_subtarefas SET updated_at=DATE_SUB(NOW(),INTERVAL {$days} DAY)-INTERVAL 12 HOUR WHERE guia_id='guide-flow-1' AND ordem=3");
    $result = $operational->pendingAging(true,['cartas_prazos_vencidos'=>0,'cartas_expedidas_envio'=>0,'cartas_expedidas_cadastro'=>0,'oficios_envio'=>0,'oficios_juntada'=>0,'guias_expedicao'=>1,'guias_envio'=>0,'editais_publicacao'=>0]);
    $counts = array_column($result['faixas'], 'count', 'key');
    if (!$result['completa'] || $result['rastreadas'] !== 1 || ($counts[$expectedKey] ?? null) !== 1
        || array_sum(array_filter($counts, static fn(int $count, string $key): bool => $key !== $expectedKey, ARRAY_FILTER_USE_BOTH)) !== 0) {
        throw new RuntimeException("Envelhecimento por dias de calendário classificou incorretamente {$days} dias: ".var_export($result,true));
    }
};
$assertCalendarAgeBucket(8, '8_a_15_dias');
$assertCalendarAgeBucket(16, '16_a_30_dias');
$assertCalendarAgeBucket(31, 'mais_de_30_dias');

$pdo->exec("INSERT INTO guias VALUES ('guide-flow-unknown','estado_legado_desconhecido')");
foreach ($guideStages as $index=>$stageType) {
    $stageInsert->execute(['unknown-guide-stage-'.($index+1),'guide-flow-unknown',$stageType,$index+1,'pendente']);
}
$unknownFlow = $operational->guideFlow(true);
if ($unknownFlow['cobertura'] !== 'parcial' || $unknownFlow['desconhecidas'] !== 1
    || $unknownFlow['total'] !== 1 || $unknownFlow['etapas']['aguardando_expedicao'] !== 1) {
    throw new RuntimeException('Status principal desconhecido de guia foi contado como ativo: '.var_export($unknownFlow,true));
}

$allocationEvent = $event;
$allocationEvent['entity_id'] = 'synthetic-rule-allocation';
$allocationEvent['event'] = 'assigned';
$allocationEvent['stage'] = 'alocacao';
$allocationEvent['from'] = null;
$allocationEvent['to'] = 'assigned';
$allocationEvent['allocation_source'] = 'rule';
$allocationEvent['allocation_rule'] = 'ALLOCATE-GUIAS-EXPEDICAO';
$allocationEvent['previous_responsible_user_id'] = 'synthetic-actor';
$allocationEvent['idempotency_key'] = hash('sha256', 'synthetic-rule-allocation-event');
$pdo->beginTransaction(); $repository->record($pdo, $allocationEvent); $pdo->commit();
$allocationRow = $pdo->query("SELECT usuario_id,responsavel_usuario_id,responsavel_anterior_usuario_id,processo_id,origem_alocacao,regra_alocacao,ocorrido_em_utc FROM tarefa_movimentacoes WHERE entidade_id='synthetic-rule-allocation'")->fetch(PDO::FETCH_ASSOC);
if (!$allocationRow || $allocationRow['usuario_id'] !== 'synthetic-actor' || $allocationRow['responsavel_usuario_id'] !== 'synthetic-owner'
    || $allocationRow['responsavel_anterior_usuario_id'] !== 'synthetic-actor' || $allocationRow['processo_id'] !== 'synthetic-process-id'
    || $allocationRow['origem_alocacao'] !== 'rule' || $allocationRow['regra_alocacao'] !== 'ALLOCATE-GUIAS-EXPEDICAO'
    || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{6}$/D', (string) $allocationRow['ocorrido_em_utc'])) {
    throw new RuntimeException('Evento de alocação não preservou regra, responsável anterior/novo, ator, processo e horário UTC.');
}
$cejuscEvent = $event;
$cejuscEvent['entity_type'] = 'cejusc_registro';
$cejuscEvent['entity_id'] = 'synthetic-cejusc-record';
$cejuscEvent['event'] = 'created';
$cejuscEvent['stage'] = 'cadastro';
$cejuscEvent['idempotency_key'] = hash('sha256', 'synthetic-cejusc-movement-event');
$pdo->beginTransaction(); $repository->record($pdo, $cejuscEvent); $pdo->commit();
if ((int) $pdo->query("SELECT COUNT(*) FROM tarefa_movimentacoes WHERE entidade_tipo='cejusc_registro' AND entidade_id='synthetic-cejusc-record' AND processo_id='synthetic-process-id'")->fetchColumn() !== 1) {
    throw new RuntimeException('A trilha não aceitou o vínculo do registro CEJUSC com o processo.');
}

echo "PASS task-movements-mysql: migration InnoDB, checks, índices, transação, UTC + 1 ano, idempotência e expurgo.\n";
echo "PASS Dashboard2OperationalMetricsService: fluxo guia, evolução, visão da unidade e aging.\n";
