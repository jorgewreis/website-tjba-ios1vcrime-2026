<?php
declare(strict_types=1);

session_cache_limiter('');
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
$root = dirname(__DIR__, 3);
require_once $root . '/app/helpers/ApiAccessGuard.php';
require_once $root . '/app/helpers/ProcessoSetorAuthorization.php';
require_once $root . '/app/helpers/ProcessoDataJudSessao.php';
require_once $root . '/app/repositories/ProcessosRepository.php';
require_once $root . '/app/services/DjenService.php';

ApiAccessGuard::requireAccess(['consultaprocessosedit'], true);
ApiErrorReporter::register('public/api/processos/djen-ficha.php');
$send = static function (array $body, int $status = 200): never {
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};
$payload = json_decode(file_get_contents('php://input') ?: '{}', true);
$id = $payload['processo_id'] ?? null;
if (!is_string($id) || preg_match('/^[A-Za-z0-9_-]{1,80}$/D', $id) !== 1) $send(['estado' => 'indisponivel'], 400);
$actor = (string) ($_SESSION['id_usuario'] ?? '');
try {
    $connection = Conection::getInstance()->getConnection();
    $repo = new ProcessosRepository($connection);
    $proc = $repo->findById($id);
    if ($proc === null) $send(['estado' => 'indisponivel'], 404);
    if (!ProcessoSetorAuthorization::canAccessProcess($connection, $actor, $id, false)) $send(['estado' => 'indisponivel'], 403);
    if (!in_array($proc['sigiloso'] ?? null, [0, '0', false], true)) $send(['estado' => 'restrito']);
    $numero = (string) ($proc['numero_processo'] ?? '');
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    $result = (new DjenService())->consultar($numero);
    ProcessoDataJudSessao::abrir($actor);
    $atual = $repo->findById($id);
    if ($atual === null || !in_array($atual['sigiloso'] ?? null, [0, '0', false], true)
        || $numero !== ($atual['numero_processo'] ?? null)
        || !ProcessoSetorAuthorization::canAccessProcess($connection, $actor, $id, false)) $send(['estado' => 'indisponivel']);
    $send($result);
} catch (DjenUpstreamException $erro) {
    if ($erro->reason === 'throttled') header('Retry-After: ' . ($erro->retryAfter ?? 60));
    $send(['estado' => 'erro', 'code' => 'djen_' . $erro->reason, 'retry_after' => $erro->retryAfter], $erro->reason === 'throttled' ? 429 : 503);
} catch (InvalidArgumentException $erro) {
    $send(['estado' => 'erro', 'code' => 'djen_not_queryable'], 422);
} catch (Throwable $erro) {
    ApiErrorReporter::logUnexpected($erro, 'public/api/processos/djen-ficha.php');
    $send(['estado' => 'erro', 'code' => 'djen_unavailable'], 502);
}
