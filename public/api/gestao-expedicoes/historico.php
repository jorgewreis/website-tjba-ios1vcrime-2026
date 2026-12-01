<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';
ApiErrorReporter::register('public/api/gestao-expedicoes/historico.php');
gestaoExpedicoesGuard(['gestaoexpedicoes'], false);
gestaoExpedicoesRequireMethod('GET');

$tipo = trim((string) ($_GET['tipo'] ?? ''));
$prefixos = ['expedicao' => 'GEX', 'tarefa' => 'GET'];
if (!isset($prefixos[$tipo])) {
    gestaoExpedicoesJson(400, ['error' => 'Informe o tipo de registro.']);
}
$id = gestaoExpedicoesRequireId((string) ($_GET['id'] ?? ''), $prefixos[$tipo]);

require_once dirname(__DIR__, 3) . '/app/repositories/GestaoExpedicoesRepository.php';
gestaoExpedicoesRun(static function () use ($tipo, $id): array {
    $repository = new GestaoExpedicoesRepository(gestaoExpedicoesConnection());

    return $repository->listarHistorico($tipo, $id);
});
