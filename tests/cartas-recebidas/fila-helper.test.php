<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/helpers/CartasRecebidasFilaHelper.php';

function receivedQueueAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

date_default_timezone_set('America/Bahia');
$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('CREATE TABLE cartas_recebidas_subtarefas (id TEXT, carta_recebida_id TEXT, tipo TEXT, ordem INTEGER, status TEXT, dados_especificos TEXT, created_at TEXT, updated_at TEXT)');
$db->exec("INSERT INTO cartas_recebidas_subtarefas VALUES ('s1','C1','cumprimento',1,'em_andamento',NULL,'2026-11-29 10:00:00','2026-11-29 10:00:00'), ('s2','C1','devolucao',2,'pendente',NULL,'2026-11-29 10:00:00','2026-11-29 10:00:00'), ('s3','C2','cumprimento',1,'em_andamento',NULL,'2026-11-29 10:00:00','2026-11-29 10:00:00')");
$batch = (new CartasRecebidasSubtarefasRepository($db))->findByCartaIds(['C1', 'C2', 'C1', '', 'C3']);
receivedQueueAssert(count($batch['C1'] ?? []) === 2 && count($batch['C2'] ?? []) === 1 && !isset($batch['C3']), 'Busca em lote das subtarefas retornou dados incorretos.');
$emptyBatch = (new CartasRecebidasSubtarefasRepository($db))->findByCartaIds([]);
receivedQueueAssert($emptyBatch === [], 'Busca em lote vazia deve retornar sem consultar a tabela.');

$cumprimento = [
    ['id' => 's1', 'tipo' => 'cumprimento', 'ordem' => 1, 'status' => 'em_andamento', 'updated_at' => '2026-11-29 10:00:00'],
    ['id' => 's2', 'tipo' => 'devolucao', 'ordem' => 2, 'status' => 'pendente', 'updated_at' => '2026-11-29 09:00:00'],
];
$flow = CartasRecebidasFilaHelper::resolver(['Status' => 'aguardando cumprimento'], $cumprimento);
receivedQueueAssert($flow['grupo'] === 'cumprimento' && $flow['etapa'] === 'cumprimento' && $flow['consistente'] === true, 'Etapa inicial não resolvida.');
receivedQueueAssert(is_int($flow['inicio']), 'Horário da etapa inicial ausente.');

$devolucao = [
    ['id' => 's1', 'tipo' => 'cumprimento', 'ordem' => 1, 'status' => 'concluida', 'updated_at' => '2026-11-29 11:00:00'],
    ['id' => 's2', 'tipo' => 'devolucao', 'ordem' => 2, 'status' => 'em_andamento', 'updated_at' => '2026-11-29 11:00:00'],
];
$flow = CartasRecebidasFilaHelper::resolver(['Status' => 'aguardando devolução'], $devolucao);
receivedQueueAssert($flow['grupo'] === 'devolucao' && $flow['etapa'] === 'devolucao' && $flow['consistente'] === true, 'Etapa de devolução não resolvida.');
receivedQueueAssert(CartasRecebidasFilaHelper::resolver(['Status' => 'em_andamento'], $devolucao)['grupo'] === 'devolucao', 'Status legado não mapeado.');

$juntadaTermo = [
    ['tipo' => 'cumprimento', 'ordem' => 1, 'status' => 'concluida'],
    ['tipo' => 'devolucao', 'ordem' => 2, 'status' => 'concluida'],
    ['tipo' => 'juntada_termo_devolucao', 'ordem' => 3, 'status' => 'em_andamento'],
    ['tipo' => 'baixa', 'ordem' => 4, 'status' => 'pendente'],
];
$flow = CartasRecebidasFilaHelper::resolver(['Status' => 'aguardando juntada do termo de devolução'], $juntadaTermo);
receivedQueueAssert($flow['grupo'] === 'juntada_termo_devolucao' && $flow['consistente'] === true, 'Juntada do termo não resolvida.');
$baixa = $juntadaTermo;
$baixa[2]['status'] = 'concluida'; $baixa[3]['status'] = 'em_andamento';
$flow = CartasRecebidasFilaHelper::resolver(['Status' => 'aguardando baixa'], $baixa);
receivedQueueAssert($flow['grupo'] === 'baixa' && $flow['consistente'] === true, 'Baixa não resolvida.');
$baixa[3]['status'] = 'concluida';
receivedQueueAssert(CartasRecebidasFilaHelper::resolver(['Status' => 'concluída'], $baixa)['grupo'] === 'encerrada', 'Fluxo completo não foi reconhecido.');

$concluida = [
    ['tipo' => 'cumprimento', 'ordem' => 1, 'status' => 'concluída'],
    ['tipo' => 'devolucao', 'ordem' => 2, 'status' => 'concluida'],
];
receivedQueueAssert(CartasRecebidasFilaHelper::resolver(['Status' => 'concluída'], $concluida)['grupo'] === 'encerrada', 'Carta finalizada não foi reconhecida.');
receivedQueueAssert(CartasRecebidasFilaHelper::resolver(['Status' => 'cancelada'], [])['grupo'] === 'cancelada', 'Carta cancelada não foi reconhecida.');
receivedQueueAssert(CartasRecebidasFilaHelper::resolver(['Status' => 'aguardando cumprimento'], [])['consistente'] === false, 'Subtarefas ausentes não foram sinalizadas.');
receivedQueueAssert(CartasRecebidasFilaHelper::resolver(['Status' => 'aguardando cumprimento'], [$cumprimento[0], $cumprimento[0]])['grupo'] === 'conferir', 'Subtarefas duplicadas não foram sinalizadas.');
receivedQueueAssert(CartasRecebidasFilaHelper::resolver(['Status' => 'aguardando cumprimento'], [
    ['tipo' => 'devolucao', 'ordem' => 1, 'status' => 'em_andamento'], $cumprimento[1],
])['grupo'] === 'conferir', 'Tipo e ordem conflitantes não foram sinalizados.');
receivedQueueAssert(CartasRecebidasFilaHelper::resolver(['Status' => 'aguardando cumprimento'], [
    $cumprimento[0], ['tipo' => 'devolucao', 'ordem' => 2, 'status' => 'em_andamento'],
])['grupo'] === 'conferir', 'Etapas conflitantes não foram sinalizadas.');
receivedQueueAssert(CartasRecebidasFilaHelper::resolver(['Status' => 'aguardando cumprimento'], [
    ['tipo' => 'cumprimento', 'ordem' => 1, 'status' => 'em_andamento', 'updated_at' => '2026-11-31 10:00:00'],
    $cumprimento[1],
])['inicio'] === null, 'Data inválida não deve gerar tempo na etapa.');
receivedQueueAssert(CartasRecebidasFilaHelper::formatarTempo(time() - 3600, time()) === '1h', 'Formatação do tempo na etapa está incorreta.');

echo "PASS: etapas, legado, estados terminais, inconsistências e relógio da fila de cartas recebidas.\n";
