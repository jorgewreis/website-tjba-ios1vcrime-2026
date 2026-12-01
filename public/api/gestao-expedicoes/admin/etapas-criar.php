<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/_bootstrap.php';
ApiErrorReporter::register('public/api/gestao-expedicoes/admin/etapas-criar.php');
gestaoExpedicoesGuard(['gestaoexpedicoesregrasetapas'], true);
gestaoExpedicoesRequireMethod('POST');

$body = gestaoExpedicoesParsedBody();
$regraId = gestaoExpedicoesRequireId((string) ($body['regra_id'] ?? ''), 'EGR');
$actor = gestaoExpedicoesActorId();
$dados = [
    'prazo_dias' => $body['prazo_dias'] ?? null,
    'alocacao_regra_id' => $body['alocacao_regra_id'] ?? null,
    'verbo_id' => $body['verbo_id'] ?? null,
    'tipo_tarefa_id' => $body['tipo_tarefa_id'] ?? null,
    'destino_id' => $body['destino_id'] ?? null,
    'meio_id' => $body['meio_id'] ?? null,
    'estado_inicial' => $body['estado_inicial'] ?? null,
    'prioridade_minima' => $body['prioridade_minima'] ?? null,
    'area' => $body['area'] ?? null,
];

require_once dirname(__DIR__, 4) . '/app/services/GestaoExpedicoesRegrasService.php';
gestaoExpedicoesRun(static function () use ($regraId, $dados, $actor): array {
    $service = new GestaoExpedicoesRegrasService(gestaoExpedicoesConnection());

    return $service->criarEtapa($regraId, $dados, $actor, gestaoExpedicoesProfiles($actor));
});
