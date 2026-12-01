<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';
ApiErrorReporter::register('public/api/gestao-expedicoes/catalogos.php');
gestaoExpedicoesGuard(['gestaoexpedicoes'], false);
gestaoExpedicoesRequireMethod('GET');

require_once dirname(__DIR__, 3) . '/app/services/GestaoExpedicoesCatalogosService.php';
gestaoExpedicoesRun(static function (): array {
    $service = new GestaoExpedicoesCatalogosService(gestaoExpedicoesConnection());
    $catalogos = $service->listarCatalogosAtivos();
    $catalogos['verbos'] = array_values(array_filter(
        $service->listarVerbos(),
        static fn (array $row): bool => (int) ($row['ativo'] ?? 0) === 1
    ));

    return $catalogos;
});
