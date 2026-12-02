<?php
declare(strict_types=1);
require_once __DIR__ . '/_bootstrap.php';
ApiErrorReporter::register('public/api/gestao-expedicoes/task-action.php');
gestaoExpedicoesGuard(['gestaoexpedicoes'], true);
gestaoExpedicoesRequireMethod('POST');
require_once dirname(__DIR__, 3) . '/app/services/GestaoExpedicoesService.php';

$payload = gestaoExpedicoesParsedBody();
if ($payload === []) gestaoExpedicoesJson(400, ['error'=>'Dados inválidos.']);
try {
    $tarefaId = gestaoExpedicoesRequireId((string) ($payload['tarefa_id'] ?? ''), 'GET');
    $acao = trim((string) ($payload['acao'] ?? ''));
    if (!preg_match('/^GET-[A-Z0-9]{26}$/', $tarefaId)) throw new InvalidArgumentException('Tarefa inválida.');
    $atorId = trim((string) ($_SESSION['id_usuario'] ?? ''));
    if ($atorId === '') gestaoExpedicoesJson(401, ['error'=>'Sessão expirada.']);
    (new GestaoExpedicoesService(gestaoExpedicoesConnection()))->executarTarefaParaUsuario($tarefaId, $acao, $atorId);
    gestaoExpedicoesJson(200, ['ok'=>true]);
} catch (InvalidArgumentException $exception) {
    gestaoExpedicoesJson(400, ['error'=>$exception->getMessage()]);
} catch (Throwable $exception) {
    gestaoExpedicoesJson(500, ['error'=>ApiErrorReporter::genericMessage($exception, 'public/api/gestao-expedicoes/task-action.php')]);
}
