<?php
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/app/helpers/ApiErrorReporter.php';
ApiErrorReporter::register('public/api/dashboard/resumo-v2.php');
require_once dirname(__DIR__, 3) . '/config/config.php';
require_once dirname(__DIR__, 3) . '/config/security.php';
require_once dirname(__DIR__, 3) . '/app/helpers/bootstrap.php';
require_once dirname(__DIR__, 3) . '/app/helpers/Conection.php';
require_once dirname(__DIR__, 3) . '/app/helpers/UserAccessHelper.php';
require_once dirname(__DIR__, 3) . '/app/models/Usuario.php';
require_once dirname(__DIR__, 3) . '/app/helpers/UsuarioPerfisAutorizacao.php';
require_once dirname(__DIR__, 3) . '/app/services/DashboardResumoService.php';
require_once dirname(__DIR__, 3) . '/app/helpers/Dashboard2Payload.php';
require_once dirname(__DIR__, 3) . '/app/access/AccessEvaluator.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    echo json_encode(['error' => 'Método não permitido.'], JSON_UNESCAPED_UNICODE);
    exit;
}
if (!in_array(strtolower((string) envValue('DASHBOARD2_ENABLED', '1')), ['1', 'true', 'yes', 'on'], true)) {
    http_response_code(404);
    echo json_encode(['error' => 'Recurso não encontrado.'], JSON_UNESCAPED_UNICODE);
    exit;
}
$periodDaysRaw = $_GET['dias'] ?? '30';
if (!is_string($periodDaysRaw) || !in_array($periodDaysRaw, ['7', '30', '90'], true)) {
    http_response_code(400);
    echo json_encode(['error' => 'Período inválido. Use dias=7, dias=30 ou dias=90.'], JSON_UNESCAPED_UNICODE);
    exit;
}
$periodDays = (int) $periodDaysRaw;
Security::requireAuthentication();
$userId = trim((string) ($_SESSION['id_usuario'] ?? ''));
if ($userId === '') {
    http_response_code(401);
    echo json_encode(['error' => 'Autenticação necessária.'], JSON_UNESCAPED_UNICODE);
    exit;
}
try {
    $profiles = UsuarioPerfisAutorizacao::perfisDoUsuario($userId);
    if (!is_array($profiles) || UserAccessHelper::isUsuarioExterno($profiles)
        || !AccessEvaluator::canAccessPage('dashboard2', $profiles)) {
        http_response_code(403);
        echo json_encode(['error' => 'Acesso restrito ao dashboard interno.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $areas = DashboardResumoService::areasAutorizadas($profiles);
    $selected = isset($_GET['setor']) ? strtoupper(trim((string) $_GET['setor'])) : null;
    $result = (new DashboardResumoService(Conection::getInstance()->getConnection(), true, AccessEvaluator::canAccessPage('salapauta', $profiles)))
        ->resumo($userId, $areas, $selected, $periodDays);
    echo json_encode(Dashboard2Payload::fromResumo($result, $periodDays), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
} catch (InvalidArgumentException $e) {
    http_response_code(403);
    echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('dashboard resumo v2: ' . ApiErrorReporter::genericMessage($e, 'public/api/dashboard/resumo-v2.php'));
    http_response_code(500);
    echo json_encode(['error' => 'Não foi possível carregar os indicadores.'], JSON_UNESCAPED_UNICODE);
}
