<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';
ApiErrorReporter::register('public/api/gestao-expedicoes/tarefas-cancelar.php');
gestaoExpedicoesGuard(['gestaoexpedicoes'], true);
gestaoExpedicoesRequireMethod('POST');

$body = gestaoExpedicoesParsedBody();
$tarefaId = gestaoExpedicoesRequireId((string) ($body['tarefa_id'] ?? $body['id'] ?? ''), 'GET');
$actor = gestaoExpedicoesActorId();

require_once dirname(__DIR__, 3) . '/app/services/GestaoExpedicoesService.php';
require_once dirname(__DIR__, 3) . '/app/repositories/GestaoExpedicoesRepository.php';
require_once dirname(__DIR__, 3) . '/app/access/GestaoExpedicoesRecordAccess.php';
require_once dirname(__DIR__, 3) . '/app/access/ProfileNormalizer.php';
gestaoExpedicoesRun(static function () use ($tarefaId, $actor): array {
    $connection = gestaoExpedicoesConnection();
    $repository = new GestaoExpedicoesRepository($connection);
    $service = new GestaoExpedicoesService($connection);
    $profiles = gestaoExpedicoesProfiles($actor);

    return gestaoExpedicoesMutate($connection, static function () use ($connection, $repository, $service, $tarefaId, $actor, $profiles): array {
        $tarefa = $repository->tarefa($tarefaId);
        if ($tarefa === null) {
            gestaoExpedicoesJson(404, ['error' => 'Tarefa não encontrada.']);
        }
        $expedicao = $repository->expedicao((string) $tarefa['expedicao_id']);
        if ($expedicao === null) {
            gestaoExpedicoesJson(404, ['error' => 'Expedição não encontrada.']);
        }
        GestaoExpedicoesRecordAccess::assertProcesso(
            $connection,
            $actor,
            (string) $expedicao['processo_id'],
            $profiles,
            true
        );
        if (!ProfileNormalizer::isElevated(ProfileNormalizer::normalize($profiles))) {
            throw new GestaoExpedicoesRecordForbidden('Acesso negado.');
        }
        $service->cancelarTarefa($tarefaId, $actor);
        $atual = $repository->tarefa($tarefaId);
        if ($atual === null) {
            gestaoExpedicoesJson(404, ['error' => 'Tarefa não encontrada.']);
        }

        return ['id' => $tarefaId, 'status' => (string) $atual['status']];
    });
});
