<?php
declare(strict_types=1);

require_once dirname(__DIR__, 5) . '/app/helpers/ApiAccessGuard.php';
require_once dirname(__DIR__, 5) . '/app/services/PdfIntelligenceOXRGateway.php';
ApiAccessGuard::requireAccess(['skillspdfintelligence'], false);
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');

if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    echo json_encode(['available' => false]);
    exit;
}

$health = PdfIntelligenceOXRGateway::health();
http_response_code($health['available'] ? 200 : 503);
echo json_encode($health, JSON_UNESCAPED_UNICODE);
