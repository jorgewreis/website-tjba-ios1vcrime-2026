<?php
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/app/helpers/ApiErrorReporter.php';
ApiErrorReporter::register('public/api/dashboard/registrar-consulta.php');
require_once dirname(__DIR__, 3) . '/config/config.php';
require_once dirname(__DIR__, 3) . '/config/security.php';
require_once dirname(__DIR__, 3) . '/app/helpers/ApiAccessGuard.php';
require_once dirname(__DIR__, 3) . '/app/helpers/Conection.php';
require_once dirname(__DIR__, 3) . '/app/services/DashboardConsultaEventService.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
ApiAccessGuard::requireAccess(['consultaprocessos', 'consultapartes', 'instituicoespublicas', 'consultaprocessosedit', 'consultapartesedit', 'instituicoespublicasedit'], true);
$nonce = $_POST['nonce'] ?? null;
$csrf = $_POST['csrf_token'] ?? null;
if (!is_string($nonce) || !preg_match('/^[a-f0-9]{48}$/D', $nonce)
    || !is_string($csrf) || !Security::verifyCSRFToken($csrf)) {
    http_response_code(403); echo '{"error":"Requisição inválida."}'; exit;
}
$entry = $_SESSION['dashboard_consulta_tokens'][$nonce] ?? null;
$routes = [
    'processo' => ['visualizacao_ficha' => 'consultaprocessosedit', 'busca_listagem' => 'consultaprocessos'],
    'parte' => ['visualizacao_ficha' => 'consultapartesedit', 'busca_listagem' => 'consultapartes'],
    'instituicao' => ['visualizacao_ficha' => 'instituicoespublicasedit', 'busca_listagem' => 'instituicoespublicas'],
];
if (!is_array($entry) || !is_string($entry['tipo'] ?? null) || !isset($routes[$entry['tipo']])
    || !is_string($entry['origem'] ?? null) || !isset($routes[$entry['tipo']][$entry['origem']])
    || ($entry['rota'] ?? null) !== $routes[$entry['tipo']][$entry['origem']]
    || !is_int($entry['expira'] ?? null) || $entry['expira'] < time()) {
    http_response_code(403); echo '{"error":"Requisição inválida."}'; exit;
}
ApiAccessGuard::requireAccess([$entry['rota']], true);
try {
    (new DashboardConsultaEventService(Conection::getInstance()->getConnection()))
        ->registrar(trim((string) ($_SESSION['id_usuario'] ?? '')), $entry['tipo'], $entry['origem'], $nonce);
    unset($_SESSION['dashboard_consulta_tokens'][$nonce]);
    echo '{"ok":true}';
} catch (Throwable $e) {
    error_log('dashboard consulta: falha ao registrar evento.');
    http_response_code(503); echo '{"error":"Registro indisponível."}';
}
