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
check(Dashboard2GuiasPendencias::classify('concluída', []) === 'encerrada', 'Guia concluída deve sair das filas.');
check(Dashboard2GuiasPendencias::classify('desconhecido', $steps(1)) === null, 'Status principal desconhecido não prova estado.');
$missing=$steps(1); unset($missing[2]);
check(Dashboard2GuiasPendencias::classify('pendente', array_values($missing)) === null, 'Expedição ausente deve falhar fechado.');
$missing=$steps(1); unset($missing[6]);
check(Dashboard2GuiasPendencias::classify('pendente', array_values($missing)) === null, 'Envio ausente deve falhar fechado.');
$duplicate=$steps(1); $duplicate[]=$duplicate[2];
check(Dashboard2GuiasPendencias::classify('pendente', $duplicate) === null, 'Etapa duplicada deve falhar fechado.');
$bad=$steps(1); $bad[6]['status']='concluida';
check(Dashboard2GuiasPendencias::classify('pendente', $bad) === null, 'Envio concluído antes da expedição é contraditório.');
$bad=$steps(4); $bad[4]['status']='incerto';
check(Dashboard2GuiasPendencias::classify('em_andamento', $bad) === null, 'Status desconhecido deve falhar fechado.');
$skips=$steps(3); $skips[0]['status']='cancelada'; $skips[1]['status']='pulada';
check(Dashboard2GuiasPendencias::classify('em_andamento', $skips) === 'aguardando_expedicao', 'Etapas anteriores legitimamente puladas não saem da fila de expedição.');
echo "PASS: filas de guias por cadastro, expedição e envio; recusas de estado ambíguo\n";
