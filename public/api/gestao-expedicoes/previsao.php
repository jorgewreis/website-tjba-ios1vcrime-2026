<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';
ApiErrorReporter::register('public/api/gestao-expedicoes/previsao.php');
gestaoExpedicoesGuard(['gestaoexpedicoescreate', 'gestaoexpedicoes'], false);
gestaoExpedicoesRequireMethod('GET');

$categoriaId = gestaoExpedicoesRequireId((string) ($_GET['categoria_id'] ?? ''), 'ECA');
$regraId = gestaoExpedicoesRequireId((string) ($_GET['regra_id'] ?? ''), 'EGR');

gestaoExpedicoesRun(static function () use ($categoriaId, $regraId): array {
    require_once dirname(__DIR__, 3) . '/app/services/GestaoExpedicoesService.php';
    $service = new GestaoExpedicoesService(gestaoExpedicoesConnection());

    return $service->prever($categoriaId, $regraId);
});
