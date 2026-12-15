<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
$root = dirname(__DIR__, 3);
require_once $root . '/app/helpers/ApiAccessGuard.php';
require_once $root . '/app/helpers/ProcessoSetorAuthorization.php';
require_once $root . '/app/helpers/ProcessoFicha.php';
require_once $root . '/app/helpers/ProcessoDataJudSessao.php';
require_once $root . '/app/repositories/ProcessosRepository.php';
require_once $root . '/app/services/DataJudService.php';

ApiAccessGuard::requireAccess(['consultaprocessosedit'], true);
ApiErrorReporter::register('public/api/processos/datajud-ficha.php');

$send = static function (array $body, int $status = 200): never {
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};
$payload = json_decode(file_get_contents('php://input') ?: '{}', true);
$id = $payload['processo_id'] ?? null;
if (!is_string($id) || preg_match('/^[A-Za-z0-9_-]{1,80}$/D', $id) !== 1) {
    $send(['estado'=>'indisponivel'], 400);
}
$actor = (string) ($_SESSION['id_usuario'] ?? '');
$pendente = null;
$numero = '';
$consultaIniciada = 0.0;
$encerrar = static function (?string $estado = null) use (&$pendente, &$numero, &$consultaIniciada, $actor, $id): void {
    if ($pendente === null) return;
    ProcessoDataJudSessao::abrir($actor);
    if ($estado !== null) ProcessoDataJudSessao::registrar($id, $numero, $estado, $consultaIniciada);
    ProcessoDataJudSessao::concluir($pendente);
    $pendente = null;
};
try {
    $connection = Conection::getInstance()->getConnection();
    $repo = new ProcessosRepository($connection);
    $proc = $repo->findById($id);
    if ($proc === null) $send(['estado'=>'indisponivel'], 404);
    if (!ProcessoSetorAuthorization::canAccessProcess($connection, $actor, $id, false)) $send(['estado'=>'indisponivel'], 403);
    if (!in_array($proc['sigiloso'] ?? null, [0, '0', false], true)) $send(['estado'=>'restrito']);
    $numero = (string) ($proc['numero_processo'] ?? '');
    $config = require $root . '/public/api/datajud/config.php';
    if (empty($config['api_key'])) $send(['estado'=>'erro', 'code'=>'datajud_not_configured'], 503);

    // A leitura é separada da sincronização; nenhum campo local é gravado.
    ProcessoDataJudSessao::abrir($actor);
    $consultaIniciada = microtime(true);
    $pendente = ProcessoDataJudSessao::iniciar($id, $numero);
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    $data = (new DataJudService($config))->consultarFichaPublica($numero);
    ProcessoDataJudSessao::abrir($actor);
    $atual = $repo->findById($id);
    if ($atual === null || !in_array($atual['sigiloso'] ?? null, [0, '0', false], true) || $numero !== ($atual['numero_processo'] ?? null)
        || !ProcessoSetorAuthorization::canAccessProcess($connection, $actor, $id, false)) {
        $encerrar();
        $send(['estado'=>'indisponivel']);
    }
    $resultado = ProcessoFicha::dataJudPublico($data);
    $encerrar($resultado['estado']);
    $send($resultado);
} catch (DataJudUpstreamException $erro) {
    try { $encerrar(); } catch (Throwable $sessaoErro) { $send(['estado'=>'erro'], 503); }
    // Codes are from a fixed vocabulary. Do not expose upstream bodies or configuration.
    $code = match ($erro->reason) {
        'local_throttled' => 'datajud_local_throttled',
        'throttled' => 'datajud_throttled',
        'incomplete' => 'datajud_incomplete',
        'authorization' => 'datajud_authorization',
        'transport' => 'datajud_transport',
        default => 'datajud_unavailable',
    };
    $erro->emitRetryHeader();
    $send(['estado'=>'erro', 'code'=>$code, 'retry_after'=>$erro->retryAfter], $erro->httpStatus());
} catch (DataJudAmbiguousResponseException $erro) {
    // A ambiguidade não é evidência de que a vinculação automática seja segura.
    try { $encerrar('restrito'); } catch (Throwable $sessaoErro) { $send(['estado'=>'erro'], 503); }
    $send(['estado'=>'erro', 'code'=>'datajud_ambiguous'], 409);
} catch (InvalidArgumentException $erro) {
    try { $encerrar(); } catch (Throwable $sessaoErro) { $send(['estado'=>'erro'], 503); }
    $send(['estado'=>'erro', 'code'=>'datajud_not_queryable'], 422);
} catch (Throwable $erro) {
    try { $encerrar(); } catch (Throwable $sessaoErro) { /* Mantém bloqueio na sessão. */ }
    ApiErrorReporter::logUnexpected($erro, 'public/api/processos/datajud-ficha.php');
    $send(['estado'=>'erro'], 502);
}
