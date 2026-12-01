<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';
ApiErrorReporter::register('public/api/gestao-expedicoes/tarefas-concluir.php');
gestaoExpedicoesGuard(['gestaoexpedicoes'], true);
gestaoExpedicoesRequireMethod('POST');

$body = gestaoExpedicoesParsedBody();
$tarefaId = gestaoExpedicoesRequireId((string) ($body['tarefa_id'] ?? ''), 'GET');
$actor = gestaoExpedicoesActorId();

require_once dirname(__DIR__, 3) . '/app/services/GestaoExpedicoesService.php';
require_once dirname(__DIR__, 3) . '/app/repositories/GestaoExpedicoesRepository.php';
require_once dirname(__DIR__, 3) . '/app/access/GestaoExpedicoesRecordAccess.php';
gestaoExpedicoesRun(static function () use ($tarefaId, $actor): array {
    $connection = gestaoExpedicoesConnection();
    $repository = new GestaoExpedicoesRepository($connection);
    $tarefa = $repository->tarefa($tarefaId);
    if ($tarefa === null) {
        gestaoExpedicoesJson(404, ['error' => 'Tarefa não encontrada.']);
    }
    $expedicao = $repository->expedicao((string) $tarefa['expedicao_id']);
    if ($expedicao === null) {
        gestaoExpedicoesJson(404, ['error' => 'Expedição não encontrada.']);
    }
    GestaoExpedicoesRecordAccess::assertExecucaoTarefa(
        $connection,
        $actor,
        (string) $expedicao['processo_id'],
        isset($tarefa['area']) ? (string) $tarefa['area'] : null,
        gestaoExpedicoesProfiles($actor)
    );
    $service = new GestaoExpedicoesService($connection);
    $service->concluirTarefa($tarefaId, $actor);

    return ['id' => $tarefaId, 'status' => 'concluida'];
});
