<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/_bootstrap.php';
ApiErrorReporter::register('public/api/gestao-expedicoes/admin/etapas-alocacao.php');
gestaoExpedicoesGuard(['gestaoexpedicoesregrasetapas'], true);
gestaoExpedicoesRequireMethod('POST');

$body = gestaoExpedicoesParsedBody();
$etapaId = gestaoExpedicoesRequireId((string) ($body['etapa_id'] ?? ''), 'EET');
$alocacao = $body['alocacao_regra_id'] ?? null;
if ($alocacao !== null && trim((string) $alocacao) !== '') {
    $alocacao = gestaoExpedicoesRequireId((string) $alocacao, 'ALR');
} else {
    $alocacao = null;
}
$actor = gestaoExpedicoesActorId();

require_once dirname(__DIR__, 4) . '/app/services/GestaoExpedicoesRegrasService.php';
gestaoExpedicoesRun(static function () use ($etapaId, $alocacao, $actor): array {
    $service = new GestaoExpedicoesRegrasService(gestaoExpedicoesConnection());

    return $service->configurarAlocacaoEtapa($etapaId, $alocacao, $actor, gestaoExpedicoesProfiles($actor));
});
