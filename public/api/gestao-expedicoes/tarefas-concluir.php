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
    $service = new GestaoExpedicoesService($connection);

    return gestaoExpedicoesMutate($connection, static function () use ($connection, $repository, $service, $tarefaId, $actor): array {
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
            gestaoExpedicoesProfiles($actor),
            true
        );
        $service->concluirTarefa($tarefaId, $actor);
        $atual = $repository->tarefa($tarefaId);
        if ($atual === null) {
            gestaoExpedicoesJson(404, ['error' => 'Tarefa não encontrada.']);
        }

        return ['id' => $tarefaId, 'status' => (string) $atual['status']];
    });
});
