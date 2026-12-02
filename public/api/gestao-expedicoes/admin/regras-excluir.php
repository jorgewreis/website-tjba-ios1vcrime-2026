<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/_bootstrap.php';
ApiErrorReporter::register('public/api/gestao-expedicoes/admin/regras-excluir.php');
gestaoExpedicoesGuard(['gestaoexpedicoesregras'], true);
gestaoExpedicoesRequireMethod('POST');

$body = gestaoExpedicoesParsedBody();
$regraId = gestaoExpedicoesRequireId((string) ($body['id'] ?? ''), 'EGR');
$actor = gestaoExpedicoesActorId();

require_once dirname(__DIR__, 4) . '/app/services/GestaoExpedicoesRegrasService.php';
gestaoExpedicoesRun(static function () use ($regraId, $actor): array {
    $service = new GestaoExpedicoesRegrasService(gestaoExpedicoesConnection());
    $service->excluirRegraInativa($regraId, $actor, gestaoExpedicoesProfiles($actor));

    return ['id' => $regraId, 'excluido' => true];
});
