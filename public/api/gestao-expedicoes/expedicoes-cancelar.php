<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';
ApiErrorReporter::register('public/api/gestao-expedicoes/expedicoes-cancelar.php');
gestaoExpedicoesGuard(['gestaoexpedicoes'], true);
gestaoExpedicoesRequireMethod('POST');

$body = gestaoExpedicoesParsedBody();
$expedicaoId = gestaoExpedicoesRequireId((string) ($body['expedicao_id'] ?? ''), 'GEX');
$actor = gestaoExpedicoesActorId();

require_once dirname(__DIR__, 3) . '/app/services/GestaoExpedicoesService.php';
require_once dirname(__DIR__, 3) . '/app/repositories/GestaoExpedicoesRepository.php';
require_once dirname(__DIR__, 3) . '/app/access/GestaoExpedicoesRecordAccess.php';
require_once dirname(__DIR__, 3) . '/app/access/ProfileNormalizer.php';
gestaoExpedicoesRun(static function () use ($expedicaoId, $actor): array {
    $connection = gestaoExpedicoesConnection();
    $repository = new GestaoExpedicoesRepository($connection);
    $service = new GestaoExpedicoesService($connection);
    $profiles = gestaoExpedicoesProfiles($actor);

    return gestaoExpedicoesMutate($connection, static function () use ($connection, $repository, $service, $expedicaoId, $actor, $profiles): array {
        $expedicao = $repository->expedicao($expedicaoId);
        if ($expedicao === null) {
            gestaoExpedicoesJson(404, ['error' => 'Expedição não encontrada.']);
        }
        GestaoExpedicoesRecordAccess::assertProcesso($connection, $actor, (string) $expedicao['processo_id'], $profiles, true);
        if (!ProfileNormalizer::isElevated(ProfileNormalizer::normalize($profiles))) {
            throw new GestaoExpedicoesRecordForbidden('Acesso negado.');
        }
        $service->cancelarExpedicao($expedicaoId, $actor);
        $atual = $repository->expedicao($expedicaoId);
        if ($atual === null) {
            gestaoExpedicoesJson(404, ['error' => 'Expedição não encontrada.']);
        }

        return ['id' => $expedicaoId, 'situacao' => (string) $atual['situacao']];
    });
});
