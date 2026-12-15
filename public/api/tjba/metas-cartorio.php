<?php
declare(strict_types=1);


require_once dirname(__DIR__, 3) . '/app/helpers/ApiErrorReporter.php';
ApiErrorReporter::register('public/api/tjba/metas-cartorio.php');
header('Content-Type: application/json; charset=UTF-8');

$basePath = dirname(__DIR__, 3);
require_once $basePath . '/app/helpers/BootstrapHelper.php';
require_once $basePath . '/config/security.php';
require_once $basePath . '/app/services/TjbaMetasCartorio.php';

// REI-761: sem consumidor público; acesso anônimo não dispara chamadas ao TJBA.
if (!Security::isAuthenticated()) {
    respond(['error' => 'Sessão expirada ou não autenticada.'], 401);
}

try {
    $resultado = TjbaMetasCartorio::obter(TjbaMetasCartorio::caminhoCache());
    header('X-Metas-Origem: ' . $resultado['origem']);
    respond($resultado['payload']);
} catch (TjbaMetasSemDadosException $e) {
    respond(['error' => $e->getMessage()], 502);
} catch (RuntimeException $e) {
    respond(['error' => ApiErrorReporter::genericMessage($e, 'public/api/tjba/metas-cartorio.php')], 502);
}

function respond(array $payload, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}
