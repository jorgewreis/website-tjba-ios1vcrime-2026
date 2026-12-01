<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';
ApiErrorReporter::register('public/api/gestao-expedicoes/tarefas.php');
gestaoExpedicoesGuard(['gestaoexpedicoes'], false);
gestaoExpedicoesRequireMethod('GET');

$id = trim((string) ($_GET['id'] ?? ''));
$expedicaoId = trim((string) ($_GET['expedicao_id'] ?? ''));
if (($id === '') === ($expedicaoId === '')) {
    gestaoExpedicoesJson(400, ['error' => 'Informe o identificador da tarefa ou da expedição.']);
}
if ($id !== '') {
    $id = gestaoExpedicoesRequireId($id, 'GET');
} else {
    $expedicaoId = gestaoExpedicoesRequireId($expedicaoId, 'GEX');
}
$actor = gestaoExpedicoesActorId();

require_once dirname(__DIR__, 3) . '/app/repositories/GestaoExpedicoesRepository.php';
require_once dirname(__DIR__, 3) . '/app/access/GestaoExpedicoesRecordAccess.php';
gestaoExpedicoesRun(static function () use ($id, $expedicaoId, $actor): array {
    $connection = gestaoExpedicoesConnection();
    $profiles = gestaoExpedicoesProfiles($actor);
    $repository = new GestaoExpedicoesRepository($connection);
    $expedicaoAlvo = $expedicaoId;
    if ($id !== '') {
        $row = $repository->tarefa($id);
        if ($row === null) {
            gestaoExpedicoesJson(404, ['error' => 'Tarefa não encontrada.']);
        }
        $expedicaoAlvo = (string) $row['expedicao_id'];
    }
    $expedicao = $repository->expedicao($expedicaoAlvo);
    if ($expedicao === null) {
        gestaoExpedicoesJson(404, ['error' => 'Expedição não encontrada.']);
    }
    GestaoExpedicoesRecordAccess::assertProcesso($connection, $actor, (string) $expedicao['processo_id'], $profiles);
    if ($id !== '') {
        return $row;
    }

    return $repository->listarTarefas($expedicaoId);
});
