<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/_bootstrap.php';
ApiErrorReporter::register('public/api/gestao-expedicoes/admin/categorias.php');
gestaoExpedicoesGuard(['gestaoexpedicoescategorias'], false);
gestaoExpedicoesRequireMethod('GET');

require_once dirname(__DIR__, 4) . '/app/services/GestaoExpedicoesCatalogosService.php';
gestaoExpedicoesRun(static function (): array {
    $service = new GestaoExpedicoesCatalogosService(gestaoExpedicoesConnection());

    return $service->listarTiposExpedicao();
});
