<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/_bootstrap.php';
ApiErrorReporter::register('public/api/gestao-expedicoes/admin/etapas.php');
gestaoExpedicoesGuard(['gestaoexpedicoesregrasetapas'], false);
gestaoExpedicoesRequireMethod('GET');

$regraId = gestaoExpedicoesRequireId((string) ($_GET['regra_id'] ?? ''), 'EGR');
require_once dirname(__DIR__, 4) . '/app/services/GestaoExpedicoesRegrasService.php';
gestaoExpedicoesRun(static function () use ($regraId): array {
    $service = new GestaoExpedicoesRegrasService(gestaoExpedicoesConnection());
    $regra = $service->consultarRegra($regraId);
    if ($regra === null) {
        gestaoExpedicoesJson(404, ['error' => 'Regra não encontrada.']);
    }

    return $regra;
});
