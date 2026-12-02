<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/app/helpers/ApiErrorReporter.php';
ApiErrorReporter::register('public/api/gestao-expedicoes/create.php');
require_once dirname(__DIR__, 3) . '/app/helpers/ApiAccessGuard.php';
ApiAccessGuard::requireAccess(['gestaoexpedicoes'], true);
header('Content-Type: application/json; charset=UTF-8');
require_once dirname(__DIR__, 3) . '/app/helpers/Conection.php';
require_once dirname(__DIR__, 3) . '/app/repositories/ProcessosRepository.php';
require_once dirname(__DIR__, 3) . '/app/services/GestaoExpedicoesService.php';
$payload = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($payload)) { http_response_code(400); echo json_encode(['error' => 'Dados inválidos.']); exit; }
try {
    $connection = Conection::getInstance()->getConnection();
    $numero = trim((string) ($payload['numero_processo'] ?? ''));
    if ($numero === '') { throw new InvalidArgumentException('Informe o número do processo.'); }
    $processo = (new ProcessosRepository($connection))->findByNumero($numero);
    if ($processo === null) { throw new InvalidArgumentException('Processo indisponível para este cadastro.'); }
    $atorId = trim((string) ($_SESSION['id_usuario'] ?? ''));
    if ($atorId === '') { http_response_code(401); echo json_encode(['error' => 'Sessão expirada.']); exit; }
    $prioridades = ['baixo', 'medio', 'alto', 'urgente', 'critico'];
    $prioridade = (string) ($payload['prioridade'] ?? 'medio');
    if (!in_array($prioridade, $prioridades, true)) { throw new InvalidArgumentException('Selecione uma prioridade válida.'); }
    $subtarefas = $payload['subtarefas'] ?? [];
    if (!is_array($subtarefas)) { throw new InvalidArgumentException('Edição de subtarefas inválida.'); }
    $result = (new GestaoExpedicoesService($connection))->criarParaUsuario((string) $processo['id'], (string) ($payload['categoria_id'] ?? ''), (string) ($payload['regra_id'] ?? ''), $prioridade, $atorId, $subtarefas);
    http_response_code(201);
    echo json_encode(['id' => $result['id']], JSON_UNESCAPED_UNICODE);
} catch (InvalidArgumentException $exception) {
    http_response_code(400); echo json_encode(['error' => $exception->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $exception) {
    http_response_code(500); echo json_encode(['error' => ApiErrorReporter::genericMessage($exception, 'public/api/gestao-expedicoes/create.php')], JSON_UNESCAPED_UNICODE);
}
