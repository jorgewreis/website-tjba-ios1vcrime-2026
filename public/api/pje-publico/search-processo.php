<?php
declare(strict_types=1);


require_once dirname(__DIR__, 3) . '/app/helpers/ApiErrorReporter.php';
ApiErrorReporter::register('public/api/pje-publico/search-processo.php');
header('Content-Type: application/json; charset=UTF-8');
@ini_set('default_socket_timeout', '25');
@set_time_limit(30);

require_once dirname(__DIR__, 3) . '/config/config.php';

$enabled = strtolower((string) envValue('PJE_PUBLIC_TEST_PAGE_ENABLED', '0'));
if (!in_array($enabled, ['1', 'true', 'yes', 'on'], true)) {
    respond(['error' => 'Consulta pública PJe de teste desabilitada neste ambiente.'], 404);
}

if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
    respond(['error' => 'Método não permitido.'], 405);
}
if (!pjeSameOrigin()) {
    respond(['error' => 'Requisição inválida.'], 403);
}
require_once dirname(__DIR__, 3) . '/config/security.php';
if (!Security::isAuthenticated()) {
    respond(['error' => 'Sessão expirada ou não autenticada.'], 401);
}

$apiBaseUrl = rtrim(trim((string) envValue('PJE_PUBLIC_API_BASE_URL', 'http://127.0.0.1:8000')), '/');
$apiParts = parse_url($apiBaseUrl);
if ($apiBaseUrl === '' || !is_array($apiParts) || !isset($apiParts['scheme'], $apiParts['host'])
    || !in_array(strtolower((string) $apiParts['scheme']), ['http', 'https'], true)
    || isset($apiParts['user']) || isset($apiParts['pass'])) {
    respond(['error' => 'API pública PJe de teste não configurada.'], 500);
}

$rawInput = file_get_contents('php://input') ?: '';
$payload = json_decode($rawInput, true);
if (!is_array($payload)) {
    $payload = $_POST;
}

$healthcheck = !empty($payload['healthcheck']);
if ($healthcheck) {
    proxyRequest($apiBaseUrl . '/health');
}

$numero = isset($payload['numero']) ? (string) $payload['numero'] : '';

$digits = trim(preg_replace('/\D+/', '', $numero) ?? '');
if ($digits === '' || strlen($digits) !== 20) {
    respond(['error' => 'Número do processo inválido. Forneça 20 dígitos sem pontuação.'], 400);
}

$raw = !empty($payload['raw']);
$path = '/pje/' . rawurlencode($digits) . ($raw ? '/raw' : '');
proxyRequest($apiBaseUrl . $path);

function proxyRequest(string $url): void
{
    $timeout = (int) envValue('PJE_PUBLIC_PROXY_TIMEOUT_SECONDS', '30');
    if ($timeout <= 0) {
        $timeout = 30;
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => false,
        CURLOPT_HTTPGET => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
        CURLOPT_HTTPHEADER => [
            'Accept: application/json',
        ],
    ]);

    $body = curl_exec($ch);
    $curlError = curl_error($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($curlError !== '' || !is_string($body) || $body === '') {
        ApiErrorReporter::logUnexpected(new RuntimeException('PJe test upstream transport failure'), 'public/api/pje-publico/search-processo.php');
        respond(['error' => 'Não foi possível consultar o serviço público PJe de teste.'], 502);
    }

    $decoded = json_decode($body, true);
    if (!is_array($decoded)) {
        respond(['error' => 'Resposta inválida da API pública PJe de teste.'], 502);
    }

    if ($status < 200 || $status >= 300) {
        ApiErrorReporter::logUnexpected(new RuntimeException('PJe test upstream returned an error status'), 'public/api/pje-publico/search-processo.php');
        respond(['error' => 'Não foi possível consultar o serviço público PJe de teste.'], $status >= 400 && $status < 600 ? $status : 502);
    }

    respond(['data' => $decoded], 200);
}

function pjeSameOrigin(): bool
{
    $host = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $scheme = function_exists('appIsHttpsRequest') && appIsHttpsRequest() ? 'https' : 'http';
    $request = $host === '' ? false : parse_url($scheme . '://' . $host);
    if (!is_array($request) || empty($request['host'])
        || isset($request['user']) || isset($request['pass'])
        || isset($request['path']) || isset($request['query']) || isset($request['fragment'])) {
        return false;
    }

    $origin = trim((string) ($_SERVER['HTTP_ORIGIN'] ?? ''));
    $source = $origin !== '' ? $origin : trim((string) ($_SERVER['HTTP_REFERER'] ?? ''));
    $parts = $source === '' ? false : parse_url($source);
    if (!is_array($parts) || empty($parts['host']) || empty($parts['scheme'])
        || isset($parts['user']) || isset($parts['pass'])) {
        return false;
    }
    if ($origin !== '' && (isset($parts['path']) || isset($parts['query']) || isset($parts['fragment']))) {
        return false;
    }
    $sourceScheme = strtolower((string) $parts['scheme']);
    if (!in_array($sourceScheme, ['http', 'https'], true) || $sourceScheme !== $scheme) {
        return false;
    }
    $defaultPort = $scheme === 'https' ? 443 : 80;
    return hash_equals(strtolower((string) $request['host']), strtolower((string) $parts['host']))
        && (int) ($request['port'] ?? $defaultPort) === (int) ($parts['port'] ?? $defaultPort);
}

function respond(array $payload, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}
