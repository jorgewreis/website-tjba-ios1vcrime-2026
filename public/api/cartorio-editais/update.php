<?php
declare(strict_types=1);


require_once dirname(__DIR__, 3) . '/app/helpers/ApiErrorReporter.php';
ApiErrorReporter::register('public/api/cartorio-editais/update.php');
header('Content-Type: application/json; charset=UTF-8');

$basePath = dirname(__DIR__, 3);
require_once $basePath . '/app/helpers/ApiAccessGuard.php';
ApiAccessGuard::requireAccess(['editaisedit'], true);
require_once $basePath . '/app/helpers/Conection.php';
require_once $basePath . '/app/helpers/BootstrapHelper.php';
require_once $basePath . '/app/services/EditaisService.php';

$connection = Conection::getInstance()->getConnection();
$actorId = trim((string) ($_SESSION['id_usuario'] ?? ''));
if ($actorId === '') {
    http_response_code(401);
    echo json_encode(['error' => 'Usuário não autenticado.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$payload = file_get_contents('php://input') ?: '';
$parsed = json_decode($payload, true);
if (!is_array($parsed)) {
    $parsed = $_POST;
}

$id = trim((string) ($parsed['id'] ?? ''));
if ($id === '') {
    http_response_code(400);
    echo json_encode(['error' => 'Identificador do edital é obrigatório.'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $service = new EditaisService($connection);
    $service->update($id, $parsed, $actorId);
    echo json_encode(['success' => true], JSON_UNESCAPED_UNICODE);
} catch (\InvalidArgumentException $exception) {
    http_response_code(400);
    echo json_encode(['error' => $exception->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (\Throwable $exception) {
    ApiErrorReporter::logUnexpected($exception, 'public/api/cartorio-editais/update.php');
    http_response_code(500);
    echo json_encode(['error' => 'Erro ao atualizar edital.'], JSON_UNESCAPED_UNICODE);
}
