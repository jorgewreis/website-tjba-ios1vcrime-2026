<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/_bootstrap.php';
ApiErrorReporter::register('public/api/gestao-expedicoes/admin/verbos-criar.php');
gestaoExpedicoesGuard(['gestaoexpedicoesverbos'], true);
gestaoExpedicoesRequireMethod('POST');

$body = gestaoExpedicoesParsedBody();
$nome = trim((string) ($body['nome'] ?? ''));
if ($nome === '') {
    gestaoExpedicoesJson(400, ['error' => 'Informe o nome do verbo.']);
}
$actor = gestaoExpedicoesActorId();

require_once dirname(__DIR__, 4) . '/app/services/GestaoExpedicoesCatalogosService.php';
gestaoExpedicoesRun(static function () use ($nome, $actor): array {
    $service = new GestaoExpedicoesCatalogosService(gestaoExpedicoesConnection());

    return $service->criarVerbo($nome, $actor, gestaoExpedicoesProfiles($actor));
});
