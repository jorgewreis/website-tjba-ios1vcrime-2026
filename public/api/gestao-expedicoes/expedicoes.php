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
$actor = gestaoExpedicoesActorId();

require_once dirname(__DIR__, 3) . '/app/repositories/GestaoExpedicoesRepository.php';
require_once dirname(__DIR__, 3) . '/app/access/GestaoExpedicoesRecordAccess.php';
gestaoExpedicoesRun(static function () use ($id, $processoId, $limite, $offset, $actor): array {
    $connection = gestaoExpedicoesConnection();
    $profiles = gestaoExpedicoesProfiles($actor);
    $repository = new GestaoExpedicoesRepository($connection);
    if ($id !== '') {
        $row = $repository->expedicao($id);
        if ($row === null) {
            gestaoExpedicoesJson(404, ['error' => 'Expedição não encontrada.']);
        }
        GestaoExpedicoesRecordAccess::assertProcesso($connection, $actor, (string) $row['processo_id'], $profiles);

        return $row;
    }

    GestaoExpedicoesRecordAccess::assertProcesso($connection, $actor, $processoId, $profiles);

    return [
        'items' => $repository->listarPorProcesso($processoId, $limite, $offset),
        'total' => $repository->contarPorProcesso($processoId),
    ];
});
