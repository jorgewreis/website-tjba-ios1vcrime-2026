<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/services/PdfIntelligenceOXRGateway.php';
header('Content-Type: application/json; charset=UTF-8');
if (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) === '/health') {
    echo json_encode(PdfIntelligenceOXRGateway::health());
    exit;
}
$result = PdfIntelligenceOXRGateway::parseUploadedPdf($_FILES['file'] ?? []);
http_response_code($result['status']);
echo json_encode($result['payload'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
