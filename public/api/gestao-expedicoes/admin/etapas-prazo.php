<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/_bootstrap.php';
ApiErrorReporter::register('public/api/gestao-expedicoes/admin/etapas-prazo.php');
gestaoExpedicoesGuard(['gestaoexpedicoesregrasetapas'], true);
gestaoExpedicoesRequireMethod('POST');

$body = gestaoExpedicoesParsedBody();
if (!array_key_exists('etapa_id', $body) || !array_key_exists('prazo_dias', $body)) {
    gestaoExpedicoesJson(400, ['error' => 'Informe a etapa e o prazo.']);
}
$etapaId = gestaoExpedicoesRequireId((string) $body['etapa_id'], 'EET');
$prazo = $body['prazo_dias'];
$actor = gestaoExpedicoesActorId();

require_once dirname(__DIR__, 4) . '/app/services/GestaoExpedicoesRegrasService.php';
gestaoExpedicoesRun(static function () use ($etapaId, $prazo, $actor): array {
    $service = new GestaoExpedicoesRegrasService(gestaoExpedicoesConnection());

    return $service->configurarPrazoEtapa($etapaId, $prazo, $actor, gestaoExpedicoesProfiles($actor));
});
