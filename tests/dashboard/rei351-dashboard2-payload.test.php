<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/helpers/Dashboard2Payload.php';
function checkPayload(bool $value, string $message): void { if (!$value) throw new RuntimeException($message); }
$items = ['cartas_prazos_vencidos'=>2,'cartas_expedidas_envio'=>4,'oficios_envio'=>1,'oficios_juntada'=>2,'guias_expedicao'=>3,'guias_envio'=>5,'editais_publicacao'=>1];
$pending = [
    'disponivel'=>true, 'escopo'=>'cartorio', 'escopo_prazos'=>'cartas_expedidas_e_recebidas', 'itens'=>$items,
    'cobertura_guias'=>['completa'=>true,'desconhecidas'=>0,'expedicao_minimo'=>3,'envio_minimo'=>5],
    'detalhes'=>[
        'cartas_prazos_vencidos'=>['responsaveis'=>[['nome'=>'Pessoa Sintética','proprio'=>true,'vinculo'=>'alocacao_manual']]],
        'cartas_expedidas_envio'=>['responsaveis'=>[['nome'=>'Pessoa Sintética','proprio'=>true,'vinculo'=>'alocacao_manual']], 'tempo_fila_dias'=>4,'tempo_fila_cobertura'=>'completa'],
        'oficios_envio'=>['responsaveis'=>[['nome'=>'Pessoa Sintética','proprio'=>true,'vinculo'=>'regra_alocacao']], 'tempo_fila_dias'=>2,'tempo_fila_cobertura'=>'completa'],
        'oficios_juntada'=>['responsaveis'=>[['nome'=>'Pessoa Sintética','proprio'=>false,'vinculo'=>'regra_alocacao']], 'tempo_fila_dias'=>9,'tempo_fila_cobertura'=>'completa'],
        'guias_expedicao'=>['tempo_fila_dias'=>2,'tempo_fila_cobertura'=>'completa'],
        'editais_publicacao'=>['responsaveis'=>[['nome'=>'Pessoa Sintética','proprio'=>false,'vinculo'=>'alocacao_edital']], 'tempo_fila_dias'=>9,'tempo_fila_cobertura'=>'completa'],
    ],
];
$summary = ['agenda'=>['audiencias_7d'=>0,'dias_nao_uteis_30d'=>2], 'setor'=>['conectado'=>true,'areas'=>['CARTORIO','GABINETE'],'selecionado'=>null,'filas'=>[]], 'pendencias_cartorio'=>$pending];
$summary['usuario'] = ['dashboard2' => ['comparativo_unidade' => [
    'cartas_expedidas' => ['disponivel'=>true,'percentual'=>17,'usuarios'=>['nao-vazar'],'media'=>999],
    'oficios_expedidos' => ['disponivel'=>true,'percentual'=>'12'],
]]];
$payload = Dashboard2Payload::fromResumo($summary, 7);
checkPayload($payload['pendencias_cartorio'] == $pending, 'Contrato estrito deve sobreviver integralmente.');
checkPayload($payload['pendencias_cartorio']['itens']['oficios_envio'] === 1
    && $payload['pendencias_cartorio']['itens']['oficios_juntada'] === 2
    && $payload['pendencias_cartorio']['detalhes']['oficios_juntada']['responsaveis'][0]['vinculo'] === 'regra_alocacao',
    'As duas etapas de ofício devem atravessar o payload com contagem, responsável e cobertura de idade.');
checkPayload($payload['pendencias_cartorio']['detalhes']['cartas_prazos_vencidos']['responsaveis'][0]['vinculo'] === 'alocacao_manual'
    && $payload['pendencias_cartorio']['detalhes']['cartas_prazos_vencidos']['responsaveis'] === $payload['pendencias_cartorio']['detalhes']['cartas_expedidas_envio']['responsaveis'], 'A linha agregada de cartas vencidas deve preservar o vínculo manual vigente.');
checkPayload($payload['periodo_dias'] === 7 && $payload['agenda']['audiencias_7d'] === null, 'Período e proteção da agenda devem ser mantidos.');
checkPayload($payload['usuario']['dashboard2']['comparativo_unidade']['cartas_expedidas'] === ['disponivel'=>true,'percentual'=>17]
    && $payload['usuario']['dashboard2']['comparativo_unidade']['oficios_expedidos'] === ['disponivel'=>false]
    && !isset($payload['usuario']['dashboard2']['comparativo_unidade']['cartas_expedidas']['usuarios']),
    'O payload deve expor somente percentuais validados e indisponibilidade, sem totais ou identidades da coorte.');
$partial = $summary;
$partial['pendencias_cartorio']['disponivel'] = false;
$partial['pendencias_cartorio']['itens']['guias_expedicao'] = null;
$partial['pendencias_cartorio']['itens']['guias_envio'] = null;
$partial['pendencias_cartorio']['cobertura_guias'] = ['completa'=>false,'desconhecidas'=>2,'expedicao_minimo'=>3,'envio_minimo'=>0];
$out = Dashboard2Payload::fromResumo($partial)['pendencias_cartorio'];
checkPayload($out['itens'] === $partial['pendencias_cartorio']['itens']
    && $out['cobertura_guias'] === $partial['pendencias_cartorio']['cobertura_guias']
    && $out['detalhes']['guias_expedicao']['tempo_fila_dias'] === null,
    'Mínimos parciais, idades e null não podem ser substituídos por totais ou zeros.');
foreach ([
    ['conectado'=>false,'areas'=>['GABINETE'],'selecionado'=>null],
    ['conectado'=>true,'areas'=>['GABINETE'],'selecionado'=>null],
    ['conectado'=>true,'areas'=>['CARTORIO','GABINETE'],'selecionado'=>'GABINETE'],
] as $sector) {
    $denied = $summary; $denied['setor'] = $sector;
    $out = Dashboard2Payload::fromResumo($denied)['pendencias_cartorio'];
    checkPayload($out['disponivel'] === false && count(array_filter($out['itens'], static fn($v)=>$v !== null)) === 0 && !array_key_exists('cobertura_guias', $out) && !array_key_exists('detalhes', $out), 'Setor negado não deve vazar pendências.');
}
$noSource = $summary; unset($noSource['pendencias_cartorio']);
$noSource['setor']['filas'] = []; $noSource['fila_parcial'] = false;
$out = Dashboard2Payload::fromResumo($noSource)['pendencias_cartorio'];
checkPayload(count(array_filter($out['itens'], static fn($v)=>$v !== null)) === 0, 'Filas legadas vazias não devem fabricar zeros.');
$bad = $summary; $bad['pendencias_cartorio']['cobertura_guias']['envio_minimo'] = 99;
$out = Dashboard2Payload::fromResumo($bad)['pendencias_cartorio'];
checkPayload($out['itens']['guias_expedicao'] === null && $out['itens']['guias_envio'] === null && !isset($out['cobertura_guias']), 'Cobertura incoerente deve falhar fechada.');
$bad = $summary; unset($bad['pendencias_cartorio']['cobertura_guias']);
$out = Dashboard2Payload::fromResumo($bad)['pendencias_cartorio'];
checkPayload($out['itens']['guias_expedicao'] === null && $out['itens']['guias_envio'] === null, 'Totais de guias sem cobertura comprovada devem ficar indisponíveis.');
$bad = $summary; $bad['pendencias_cartorio']['detalhes']['editais_publicacao'] = ['tempo_fila_dias'=>12,'tempo_fila_cobertura'=>'parcial'];
checkPayload(Dashboard2Payload::fromResumo($bad)['pendencias_cartorio']['detalhes']['editais_publicacao']['tempo_fila_dias'] === 12, 'Idade parcial conhecida deve atravessar como limite inferior explícito.');
$bad = $summary; $bad['pendencias_cartorio']['detalhes']['cartas_expedidas_envio']['tempo_fila_cobertura'] = 'parcial';
checkPayload(Dashboard2Payload::fromResumo($bad)['pendencias_cartorio']['detalhes']['cartas_expedidas_envio']['tempo_fila_dias'] === 4, 'Idade parcial conhecida da carta deve ser preservada como limite inferior.');
$bad = $summary; $bad['pendencias_cartorio']['detalhes']['cartas_expedidas_envio'] = ['tempo_fila_dias'=>null,'tempo_fila_cobertura'=>'parcial'];
checkPayload(Dashboard2Payload::fromResumo($bad)['pendencias_cartorio']['detalhes']['cartas_expedidas_envio']['tempo_fila_dias'] === null, 'Cobertura parcial sem datas conhecidas deve continuar indisponível.');
$bad = $summary; $bad['pendencias_cartorio']['detalhes']['editais_publicacao']['responsaveis'][0]['vinculo'] = 'regra_edital';
checkPayload(!isset(Dashboard2Payload::fromResumo($bad)['pendencias_cartorio']['detalhes']['editais_publicacao']['responsaveis']), 'Vínculo de responsável de edital fora do contrato deve ser removido.');
$bad = $summary; $bad['pendencias_cartorio']['itens']['cartas_expedidas_envio'] = '4';
$bad['pendencias_cartorio']['detalhes']['cartas_expedidas_envio']['responsaveis'][] = ['nome'=>'','proprio'=>true,'vinculo'=>'regra_envio'];
$bad['pendencias_cartorio']['detalhes']['cartas_expedidas_envio']['responsaveis'][] = ['nome'=>'Não autorizado','proprio'=>'true','vinculo'=>'regra_envio'];
$out = Dashboard2Payload::fromResumo($bad)['pendencias_cartorio'];
checkPayload($out['itens']['cartas_expedidas_envio'] === null && !array_key_exists('detalhes', $out), 'Contrato disponível com tipo inválido deve ser recusado.');
$bad = $summary;
$bad['pendencias_cartorio']['detalhes']['cartas_expedidas_envio']['responsaveis'][] = ['nome'=>'','proprio'=>true,'vinculo'=>'regra_envio'];
$bad['pendencias_cartorio']['detalhes']['cartas_expedidas_envio']['responsaveis'][] = ['nome'=>'Não autorizado','proprio'=>'true','vinculo'=>'regra_envio'];
$out = Dashboard2Payload::fromResumo($bad)['pendencias_cartorio'];
checkPayload(count($out['detalhes']['cartas_expedidas_envio']['responsaveis']) === 1, 'Responsáveis inválidos devem ser filtrados.');
$bad = $summary; $bad['pendencias_cartorio']['disponivel'] = false;
$out = Dashboard2Payload::fromResumo($bad)['pendencias_cartorio'];
checkPayload(count(array_filter($out['itens'], static fn($v)=>$v !== null)) === 0 && !array_key_exists('detalhes', $out), 'Contrato marcado indisponível mas totalmente preenchido é incoerente.');
$bad = $summary; $bad['geral']['radar_prazos_cartas'] = ['escopo'=>'cartas_expedidas_e_recebidas','vencidos'=>3];
$out = Dashboard2Payload::fromResumo($bad)['pendencias_cartorio'];
checkPayload($out['itens']['cartas_prazos_vencidos'] === null && $out['itens']['guias_envio'] === 5 && $out['disponivel'] === false, 'Divergência do radar deve ocultar somente cartas vencidas.');
$bad = $summary; $bad['pendencias_cartorio']['escopo'] = 'gabinete';
$out = Dashboard2Payload::fromResumo($bad)['pendencias_cartorio'];
checkPayload(count(array_filter($out['itens'], static fn($v)=>$v !== null)) === 0 && !array_key_exists('detalhes', $out), 'Escopo de origem incompatível deve falhar fechado.');
try { Dashboard2Payload::fromResumo($summary, 14); throw new RuntimeException('Período inválido aceito.'); } catch (InvalidArgumentException) {}
echo "PASS Dashboard 2 preserva contrato estrito e protege escopo\n";
