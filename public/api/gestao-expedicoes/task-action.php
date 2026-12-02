<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/app/helpers/ApiErrorReporter.php';
ApiErrorReporter::register('public/api/gestao-expedicoes/task-action.php');
require_once dirname(__DIR__, 3) . '/app/helpers/ApiAccessGuard.php';
ApiAccessGuard::requireAccess(['gestaoexpedicoesdetail'], true);
require_once dirname(__DIR__, 3) . '/app/helpers/Conection.php';
require_once dirname(__DIR__, 3) . '/app/services/GestaoExpedicoesService.php';
header('Content-Type: application/json; charset=UTF-8');

$payload = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($payload)) { http_response_code(400); echo json_encode(['error'=>'Dados inválidos.']); exit; }
try {
    $tarefaId = trim((string) ($payload['tarefa_id'] ?? ''));
    $acao = trim((string) ($payload['acao'] ?? ''));
    if (!preg_match('/^GET-[A-Z0-9]{26}$/', $tarefaId)) throw new InvalidArgumentException('Tarefa inválida.');
    $atorId = trim((string) ($_SESSION['id_usuario'] ?? ''));
    if ($atorId === '') { http_response_code(401); echo json_encode(['error'=>'Sessão expirada.']); exit; }
    (new GestaoExpedicoesService(Conection::getInstance()->getConnection()))->executarTarefaParaUsuario($tarefaId, $acao, $atorId);
    echo json_encode(['ok'=>true], JSON_UNESCAPED_UNICODE);
} catch (InvalidArgumentException $exception) {
    http_response_code(400); echo json_encode(['error'=>$exception->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $exception) {
    http_response_code(500); echo json_encode(['error'=>ApiErrorReporter::genericMessage($exception, 'public/api/gestao-expedicoes/task-action.php')], JSON_UNESCAPED_UNICODE);
}
