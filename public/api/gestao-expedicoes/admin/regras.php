<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/_bootstrap.php';
ApiErrorReporter::register('public/api/gestao-expedicoes/admin/regras.php');
gestaoExpedicoesGuard(['gestaoexpedicoesregras'], false);
gestaoExpedicoesRequireMethod('GET');

$categoriaId = gestaoExpedicoesRequireId((string) ($_GET['categoria_id'] ?? ''), 'ECA');
require_once dirname(__DIR__, 4) . '/app/services/GestaoExpedicoesRegrasService.php';
gestaoExpedicoesRun(static function () use ($categoriaId): array {
    $service = new GestaoExpedicoesRegrasService(gestaoExpedicoesConnection());

    return $service->listarRegrasPorCategoria($categoriaId, false);
});
