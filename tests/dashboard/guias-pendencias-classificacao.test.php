<?php
declare(strict_types=1);
require_once __DIR__ . '/../../app/services/Dashboard2GuiasPendencias.php';
function check(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }
$types = ['detalhamento_informacoes','calculo_pena_multa','expedicao_guia','aguardando_assinatura','juntada_automatica','gerar_pdf','envio_guia','juntada_termo_envio'];
$steps = static function (int $current) use ($types): array {
    $rows=[];
    foreach ($types as $i=>$type) { $order=$i+1; $rows[]=['id'=>'s'.$order,'tipo'=>$type,'ordem'=>$order,'status'=>$order<$current?'concluida':($order===$current?'em_andamento':'pendente')]; }
    return $rows;
};
foreach ([1,2,3] as $current) check(Dashboard2GuiasPendencias::classify('em_andamento', $steps($current)) === 'aguardando_expedicao', 'Etapa '.$current.' deve aguardar expedição.');
foreach ([4,5,6,7] as $current) check(Dashboard2GuiasPendencias::classify('em_andamento', $steps($current)) === 'aguardando_envio', 'Etapa '.$current.' deve aguardar envio.');
check(Dashboard2GuiasPendencias::classify('em_andamento', $steps(8)) === 'sem_pendencia', 'Envio concluído sai das duas filas.');
check(Dashboard2GuiasPendencias::classify('cancelada', []) === 'encerrada', 'Guia cancelada deve sair das filas.');
check(Dashboard2GuiasPendencias::classify('concluída', $steps(8)) === 'encerrada', 'Guia concluída e enviada deve sair das filas.');
check(Dashboard2GuiasPendencias::classify('concluída', $steps(7)) === null, 'Guia concluída com envio pendente é inconsistente.');
check(Dashboard2GuiasPendencias::classify('finalizada', []) === null, 'Guia finalizada sem marcos é inconsistente.');
check(Dashboard2GuiasPendencias::classify('desconhecido', $steps(1)) === null, 'Status principal desconhecido não prova estado.');
$missing=$steps(1); unset($missing[2]);
check(Dashboard2GuiasPendencias::classify('pendente', array_values($missing)) === null, 'Expedição ausente deve falhar fechado.');
$missing=$steps(1); unset($missing[6]);
check(Dashboard2GuiasPendencias::classify('pendente', array_values($missing)) === null, 'Envio ausente deve falhar fechado.');
$duplicate=$steps(1); $duplicate[]=$duplicate[2];
check(Dashboard2GuiasPendencias::classify('pendente', $duplicate) === null, 'Etapa duplicada deve falhar fechado.');
$bad=$steps(1); $bad[6]['status']='concluida';
check(Dashboard2GuiasPendencias::classify('pendente', $bad) === null, 'Envio concluído antes da expedição é contraditório.');
$bad=$steps(4); $bad[2]['status']='incerto';
check(Dashboard2GuiasPendencias::classify('em_andamento', $bad) === null, 'Status de marco desconhecido deve falhar fechado.');
$intermediate=$steps(6); $intermediate[0]['status']='pendente'; $intermediate[3]['status']='incerto';
check(Dashboard2GuiasPendencias::classify('em_andamento', $intermediate) === 'aguardando_envio', 'Reabertura ou legado intermediário não altera marcos válidos.');
$intermediate=$steps(8); $intermediate[0]['status']='pendente';
check(Dashboard2GuiasPendencias::classify('em_andamento', $intermediate) === 'sem_pendencia', 'Envio concluído encerra a fila ainda que etapa intermediária seja reaberta.');
$duplicateOther=$steps(6); $duplicateOther[]=$duplicateOther[3];
check(Dashboard2GuiasPendencias::classify('em_andamento', $duplicateOther) === 'aguardando_envio', 'Duplicata intermediária não invalida marcos inequívocos.');
$skips=$steps(3); $skips[0]['status']='cancelada'; $skips[1]['status']='pulada';
check(Dashboard2GuiasPendencias::classify('em_andamento', $skips) === 'aguardando_expedicao', 'Etapas anteriores legitimamente puladas não saem da fila de expedição.');
echo "PASS: filas de guias por cadastro, expedição e envio; recusas de estado ambíguo\n";
