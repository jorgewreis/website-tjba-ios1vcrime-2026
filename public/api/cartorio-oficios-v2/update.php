<?php
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/app/helpers/ApiErrorReporter.php';
ApiErrorReporter::register('public/api/cartorio-oficios-v2/update.php');
require_once dirname(__DIR__, 3) . '/app/helpers/ApiAccessGuard.php';
ApiAccessGuard::requireAccess(['oficioscartorio2'], true);

header('Content-Type: application/json; charset=UTF-8');
$basePath = dirname(__DIR__, 3);
require_once $basePath . '/app/helpers/Conection.php';
require_once $basePath . '/app/helpers/BootstrapHelper.php';
require_once $basePath . '/app/services/OficiosCartorioService.php';

$payload = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($payload)) {
    http_response_code(400);
    echo json_encode(['error' => 'Dados da edição inválidos.'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    (new OficiosCartorioService(Conection::getInstance()->getConnection()))
        ->updatePendingForConfiguredType(
            trim((string) ($payload['id'] ?? '')),
            $payload,
            trim((string) ($_SESSION['id_usuario'] ?? '')) ?: null
        );
    echo json_encode(['updated' => true], JSON_UNESCAPED_UNICODE);
} catch (InvalidArgumentException $exception) {
    http_response_code(400);
    echo json_encode(['error' => $exception->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $exception) {
    http_response_code(500);
    echo json_encode(['error' => ApiErrorReporter::genericMessage($exception, 'public/api/cartorio-oficios-v2/update.php')], JSON_UNESCAPED_UNICODE);
}
