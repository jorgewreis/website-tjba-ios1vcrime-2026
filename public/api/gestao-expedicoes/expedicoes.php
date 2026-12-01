<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';
ApiErrorReporter::register('public/api/gestao-expedicoes/expedicoes.php');
gestaoExpedicoesGuard(['gestaoexpedicoes'], false);
gestaoExpedicoesRequireMethod('GET');

$id = trim((string) ($_GET['id'] ?? ''));
$processoId = trim((string) ($_GET['processo_id'] ?? ''));
if (($id === '') === ($processoId === '')) {
    gestaoExpedicoesJson(400, ['error' => 'Informe o identificador da expedição ou do processo.']);
}
if ($id !== '') {
    $id = gestaoExpedicoesRequireId($id, 'GEX');
} else {
    $processoId = gestaoExpedicoesRequireId($processoId, 'PRC');
}
$limite = isset($_GET['limite']) ? (int) $_GET['limite'] : 50;
$offset = isset($_GET['offset']) ? (int) $_GET['offset'] : 0;

require_once dirname(__DIR__, 3) . '/app/repositories/GestaoExpedicoesRepository.php';
gestaoExpedicoesRun(static function () use ($id, $processoId, $limite, $offset): array {
    $repository = new GestaoExpedicoesRepository(gestaoExpedicoesConnection());
    if ($id !== '') {
        $row = $repository->expedicao($id);
        if ($row === null) {
            gestaoExpedicoesJson(404, ['error' => 'Expedição não encontrada.']);
        }

        return $row;
    }

    return [
        'items' => $repository->listarPorProcesso($processoId, $limite, $offset),
        'total' => $repository->contarPorProcesso($processoId),
    ];
});
