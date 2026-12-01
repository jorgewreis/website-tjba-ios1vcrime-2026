<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';
ApiErrorReporter::register('public/api/gestao-expedicoes/tarefas-cancelar.php');
gestaoExpedicoesGuard(['gestaoexpedicoes'], true);
gestaoExpedicoesRequireMethod('POST');

$body = gestaoExpedicoesParsedBody();
$tarefaId = gestaoExpedicoesRequireId((string) ($body['tarefa_id'] ?? ''), 'GET');
$actor = gestaoExpedicoesActorId();

require_once dirname(__DIR__, 3) . '/app/services/GestaoExpedicoesService.php';
gestaoExpedicoesRun(static function () use ($tarefaId, $actor): array {
    $service = new GestaoExpedicoesService(gestaoExpedicoesConnection());
    $service->cancelarTarefa($tarefaId, $actor);

    return ['id' => $tarefaId, 'status' => 'cancelada'];
});
