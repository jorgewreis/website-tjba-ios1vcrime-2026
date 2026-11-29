<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/helpers/Dashboard2Payload.php';

$summary = [
    'agenda' => ['audiencias_7d' => 0, 'dias_nao_uteis_30d' => 2],
    'geral' => ['tarefas_abertas' => 4],
];
$payload = Dashboard2Payload::fromResumo($summary);
if ($payload['periodo_dias'] !== 30) {
    throw new RuntimeException('O payload deve assumir o período padrão de 30 dias.');
}
if ($payload['agenda']['audiencias_7d'] !== null) {
    throw new RuntimeException('A contagem inclusiva D0..D+7 não pode preencher a faixa de sete dias D0..D+6.');
}
if ($payload['agenda']['dias_nao_uteis_30d'] !== 2 || $payload['geral']['tarefas_abertas'] !== 4) {
    throw new RuntimeException('O adaptador deve preservar os campos que não altera.');
}
$periodPayload = Dashboard2Payload::fromResumo($summary, 7);
if ($periodPayload['periodo_dias'] !== 7 || $periodPayload['geral']['tarefas_abertas'] !== 4) {
    throw new RuntimeException('O adaptador deve expor o período solicitado sem alterar os demais dados.');
}
try {
    Dashboard2Payload::fromResumo($summary, 14);
    throw new RuntimeException('O adaptador deve rejeitar períodos não suportados.');
} catch (InvalidArgumentException) {
}

$disconnected = Dashboard2Payload::fromResumo(['setor' => ['conectado' => false, 'filas' => []], 'fila_parcial' => false]);
if ($disconnected['pendencias_cartorio']['disponivel'] !== false || array_filter($disconnected['pendencias_cartorio']['itens'], static fn ($v) => $v !== null)) {
    throw new RuntimeException('Sem acesso ao cartório nenhuma fila deve ser apresentada.');
}
$queues = [
    ['key' => 'cartas_expedidas', 'type' => 'aguardando_envio', 'count' => 4],
    ['key' => 'guias', 'type' => 'expedicao_guia', 'count' => 7],
    ['key' => 'guias', 'type' => 'envio_guia', 'count' => 2],
];
$complete = Dashboard2Payload::fromResumo([
    'setor' => ['conectado' => true, 'filas' => $queues],
    'geral' => ['radar_prazos_cartas' => ['disponivel' => true, 'escopo' => 'cartas_expedidas_e_recebidas', 'vencidos' => 3]],
    'fila_parcial' => false,
]);
$items = $complete['pendencias_cartorio']['itens'];
if ($complete['pendencias_cartorio']['escopo'] !== 'cartorio'
    || $complete['pendencias_cartorio']['escopo_prazos'] !== 'cartas_expedidas_e_recebidas'
    || $items !== ['cartas_prazos_vencidos' => 3, 'cartas_expedidas_envio' => 4, 'cartas_recebidas_devolucao' => 0, 'guias_expedicao' => 7, 'guias_envio' => 2, 'editais_publicacao' => 0]) {
    throw new RuntimeException('Filas completas devem preservar contagens, zero e o escopo de prazos de cartas.');
}
$withoutRadar = Dashboard2Payload::fromResumo(['setor' => ['conectado' => true, 'filas' => $queues], 'fila_parcial' => false]);
if ($withoutRadar['pendencias_cartorio']['disponivel'] !== false
    || $withoutRadar['pendencias_cartorio']['itens']['cartas_prazos_vencidos'] !== null) {
    throw new RuntimeException('A contagem de cartas vencidas não pode ser inferida sem um Radar completo.');
}
$partial = Dashboard2Payload::fromResumo(['setor' => ['conectado' => true, 'filas' => array_merge($queues, [['key' => 'guias', 'error' => true]])], 'fila_parcial' => true]);
$items = $partial['pendencias_cartorio']['itens'];
if ($items['cartas_expedidas_envio'] !== 4 || $items['guias_expedicao'] !== null || $items['guias_envio'] !== null || $items['editais_publicacao'] !== null) {
    throw new RuntimeException('Filas parciais não devem transformar falha ou ausência em zero.');
}
$duplicate = Dashboard2Payload::fromResumo(['setor' => ['conectado' => true, 'filas' => [$queues[0], $queues[0]]], 'fila_parcial' => false]);
if ($duplicate['pendencias_cartorio']['itens']['cartas_expedidas_envio'] !== null) throw new RuntimeException('Etapas duplicadas são ambíguas.');
$withoutGuideStage = Dashboard2Payload::fromResumo(['setor' => ['conectado' => true, 'filas' => []], 'fila_parcial' => false]);
if ($withoutGuideStage['pendencias_cartorio']['itens']['guias_expedicao'] !== null) throw new RuntimeException('Ausência da etapa de expedição não prova que não existam guias pendentes.');
$malformed = Dashboard2Payload::fromResumo(['setor' => ['conectado' => true, 'filas' => ['invalid']], 'fila_parcial' => false]);
if ($malformed['pendencias_cartorio']['disponivel'] !== false) throw new RuntimeException('Fonte malformada deve falhar fechada.');

echo "PASS Dashboard 2 bloqueia a contagem legada de agenda e preserva o restante do resumo\n";
