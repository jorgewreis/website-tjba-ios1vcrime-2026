<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/_bootstrap.php';
ApiErrorReporter::register('public/api/gestao-expedicoes/admin/etapas-reordenar.php');
gestaoExpedicoesGuard(['gestaoexpedicoesregrasetapas'], true);
gestaoExpedicoesRequireMethod('POST');

$body = gestaoExpedicoesParsedBody();
$regraId = gestaoExpedicoesRequireId((string) ($body['regra_id'] ?? ''), 'EGR');
$ids = $body['ids'] ?? null;
if (!is_array($ids) || $ids === []) {
    gestaoExpedicoesJson(400, ['error' => 'Informe a sequência de etapas.']);
}
$normalizados = [];
foreach ($ids as $id) {
    $normalizados[] = gestaoExpedicoesRequireId((string) $id, 'EET');
}
$actor = gestaoExpedicoesActorId();

require_once dirname(__DIR__, 4) . '/app/services/GestaoExpedicoesRegrasService.php';
gestaoExpedicoesRun(static function () use ($regraId, $normalizados, $actor): array {
    $service = new GestaoExpedicoesRegrasService(gestaoExpedicoesConnection());

    return $service->reordenarEtapas($regraId, $normalizados, $actor, gestaoExpedicoesProfiles($actor));
});
