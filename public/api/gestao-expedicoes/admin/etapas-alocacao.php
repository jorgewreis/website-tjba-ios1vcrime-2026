<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/_bootstrap.php';
ApiErrorReporter::register('public/api/gestao-expedicoes/admin/etapas-alocacao.php');
gestaoExpedicoesGuard(['gestaoexpedicoesregrasetapas'], true);
gestaoExpedicoesRequireMethod('POST');

$body = gestaoExpedicoesParsedBody();
$etapaId = gestaoExpedicoesRequireId((string) ($body['etapa_id'] ?? ''), 'EET');
$titular = $body['responsavel_id'] ?? null;
if ($titular !== null && trim((string) $titular) !== '') {
    $titular = trim((string) $titular);
    if (preg_match('/^[A-Za-z0-9_-]{1,80}$/', $titular) !== 1) {
        gestaoExpedicoesJson(400, ['error' => 'Identificador inválido.']);
    }
} else {
    $titular = null;
}
$actor = gestaoExpedicoesActorId();

require_once dirname(__DIR__, 4) . '/app/services/GestaoExpedicoesRegrasService.php';
gestaoExpedicoesRun(static function () use ($etapaId, $titular, $actor): array {
    $service = new GestaoExpedicoesRegrasService(gestaoExpedicoesConnection());

    return $service->configurarAlocacaoEtapa($etapaId, $titular, $actor, gestaoExpedicoesProfiles($actor));
});
