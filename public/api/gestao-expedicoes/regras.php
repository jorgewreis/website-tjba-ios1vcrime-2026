<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';
ApiErrorReporter::register('public/api/gestao-expedicoes/regras.php');
gestaoExpedicoesGuard(['gestaoexpedicoes'], false);
gestaoExpedicoesRequireMethod('GET');

$categoriaId = gestaoExpedicoesRequireId((string) ($_GET['categoria_id'] ?? ''), 'ECA');
require_once dirname(__DIR__, 3) . '/app/services/GestaoExpedicoesRegrasService.php';
gestaoExpedicoesRun(static function () use ($categoriaId): array {
    $service = new GestaoExpedicoesRegrasService(gestaoExpedicoesConnection());

    return $service->listarRegrasAtivasSelecionaveis($categoriaId);
});
