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

require_once dirname(__DIR__, 3) . '/app/repositories/GestaoExpedicoesRepository.php';
gestaoExpedicoesRun(static function () use ($id, $expedicaoId): array {
    $repository = new GestaoExpedicoesRepository(gestaoExpedicoesConnection());
    if ($id !== '') {
        $row = $repository->tarefa($id);
        if ($row === null) {
            gestaoExpedicoesJson(404, ['error' => 'Tarefa não encontrada.']);
        }

        return $row;
    }

    return $repository->listarTarefas($expedicaoId);
});
