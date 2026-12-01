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
$actor = gestaoExpedicoesActorId();

require_once dirname(__DIR__, 3) . '/app/repositories/GestaoExpedicoesRepository.php';
require_once dirname(__DIR__, 3) . '/app/access/GestaoExpedicoesRecordAccess.php';
gestaoExpedicoesRun(static function () use ($tipo, $id, $actor): array {
    $connection = gestaoExpedicoesConnection();
    $repository = new GestaoExpedicoesRepository($connection);
    if ($tipo === 'expedicao') {
        $expedicao = $repository->expedicao($id);
    } else {
        $tarefa = $repository->tarefa($id);
        $expedicao = $tarefa === null ? null : $repository->expedicao((string) $tarefa['expedicao_id']);
    }
    if ($expedicao === null) {
        gestaoExpedicoesJson(404, ['error' => 'Registro não encontrado.']);
    }
    GestaoExpedicoesRecordAccess::assertProcesso(
        $connection,
        $actor,
        (string) $expedicao['processo_id'],
        gestaoExpedicoesProfiles($actor)
    );

    return $repository->listarHistorico($tipo, $id);
});
