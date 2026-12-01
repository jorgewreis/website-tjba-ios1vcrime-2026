<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';
ApiErrorReporter::register('public/api/gestao-expedicoes/expedicoes-criar.php');
gestaoExpedicoesGuard(['gestaoexpedicoes'], true);
gestaoExpedicoesRequireMethod('POST');

$body = gestaoExpedicoesParsedBody();
$processoId = gestaoExpedicoesRequireId((string) ($body['processo_id'] ?? ''), 'PRC');
$categoriaId = gestaoExpedicoesRequireId((string) ($body['categoria_id'] ?? ''), 'ECA');
$regraId = gestaoExpedicoesRequireId((string) ($body['regra_id'] ?? ''), 'EGR');
$prioridade = trim((string) ($body['prioridade'] ?? ''));
if (!in_array($prioridade, ['baixo', 'medio', 'alto', 'urgente', 'critico'], true)) {
    gestaoExpedicoesJson(400, ['error' => 'Informe a prioridade da expedição.']);
}
$actor = gestaoExpedicoesActorId();

require_once dirname(__DIR__, 3) . '/app/services/GestaoExpedicoesService.php';
require_once dirname(__DIR__, 3) . '/app/access/GestaoExpedicoesRecordAccess.php';
gestaoExpedicoesRun(static function () use ($processoId, $categoriaId, $regraId, $prioridade, $actor): array {
    $connection = gestaoExpedicoesConnection();
    $service = new GestaoExpedicoesService($connection);

    return gestaoExpedicoesMutate($connection, static function () use ($connection, $service, $processoId, $categoriaId, $regraId, $prioridade, $actor): array {
        GestaoExpedicoesRecordAccess::assertProcesso($connection, $actor, $processoId, gestaoExpedicoesProfiles($actor), true);

        return $service->criar($processoId, $categoriaId, $regraId, $prioridade, $actor);
    });
});
