<?php
declare(strict_types=1);

require_once dirname(__DIR__, 5) . '/app/helpers/ApiAccessGuard.php';
require_once dirname(__DIR__, 5) . '/app/services/PdfIntelligenceOXRGateway.php';
ApiAccessGuard::requireAccess(['skillspdfintelligence'], true);
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');

$csrfToken = trim((string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
if ($csrfToken === '' || !Security::verifyCSRFToken($csrfToken)) {
    http_response_code(403);
    echo json_encode(['error' => 'Requisição inválida. Atualize a página e tente novamente.'], JSON_UNESCAPED_UNICODE);
    exit;
}
if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(['error' => 'Método não permitido.'], JSON_UNESCAPED_UNICODE);
    exit;
}
if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > PdfIntelligenceOXRGateway::MAX_UPLOAD_BYTES + 1024 * 1024) {
    http_response_code(413);
    echo json_encode(['error' => 'O PDF excede o limite de 20 MB.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$result = PdfIntelligenceOXRGateway::parseUploadedPdf($_FILES['file'] ?? []);
http_response_code($result['status']);
echo json_encode($result['payload'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
