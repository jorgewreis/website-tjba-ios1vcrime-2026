<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/_bootstrap.php';
ApiErrorReporter::register('public/api/gestao-expedicoes/admin/meios-desativar.php');
gestaoExpedicoesGuard(['gestaoexpedicoesmeios'], true);
gestaoExpedicoesRequireMethod('POST');

$body = gestaoExpedicoesParsedBody();
$id = gestaoExpedicoesRequireId((string) ($body['id'] ?? ''), 'EME');
$actor = gestaoExpedicoesActorId();

require_once dirname(__DIR__, 4) . '/app/services/GestaoExpedicoesCatalogosService.php';
gestaoExpedicoesRun(static function () use ($id, $actor): array {
    $service = new GestaoExpedicoesCatalogosService(gestaoExpedicoesConnection());

    return $service->desativarMeio($id, $actor, gestaoExpedicoesProfiles($actor));
});
