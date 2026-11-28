<?php
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/app/helpers/ApiErrorReporter.php';
ApiErrorReporter::register('public/api/cartorio-cartas/historico-reinicios.php');
require_once dirname(__DIR__, 3) . '/app/helpers/ApiAccessGuard.php';
require_once dirname(__DIR__, 3) . '/app/helpers/UsuarioPerfisAutorizacao.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    echo json_encode(['error' => 'Método não permitido.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$module = trim((string) ($_GET['modulo'] ?? ''));
if (!in_array($module, ['expedidas', 'recebidas'], true)) {
    http_response_code(400);
    echo json_encode(['error' => 'Módulo inválido.'], JSON_UNESCAPED_UNICODE);
    exit;
}
ApiAccessGuard::requireAccess([$module === 'expedidas' ? 'cartasexpedidas' : 'cartasrecebidas']);
$userId = trim((string) ($_SESSION['id_usuario'] ?? ''));
$profiles = UsuarioPerfisAutorizacao::perfisDoUsuario($userId);
$authorizedProfiles = ['ADMIN', 'CHEFIA', 'DIRETORA', 'MAGISTRADA', 'SERVIDOR-CARTORIO', 'ESTAGIARIO-CARTORIO'];
if ($userId === '' || !array_intersect($profiles, $authorizedProfiles)) {
    http_response_code(403);
    echo json_encode(['error' => 'Acesso negado.'], JSON_UNESCAPED_UNICODE);
    exit;
}

require_once dirname(__DIR__, 3) . '/app/helpers/Conection.php';
require_once dirname(__DIR__, 3) . '/app/services/CartasReinicioService.php';
$cartaId = trim((string) ($_GET['carta_id'] ?? ''));
if ($cartaId === '') {
    http_response_code(400);
    echo json_encode(['error' => 'Identificador da carta obrigatório.'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    echo json_encode(['data' => CartasReinicioService::historico(Conection::getInstance()->getConnection(), $module, $cartaId)], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    ApiErrorReporter::logUnexpected($exception, 'public/api/cartorio-cartas/historico-reinicios.php');
    http_response_code(500);
    echo json_encode(['error' => 'Não foi possível consultar o histórico de reinícios.'], JSON_UNESCAPED_UNICODE);
}
