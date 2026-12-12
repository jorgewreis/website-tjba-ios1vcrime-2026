<?php
declare(strict_types=1);

// O inicializador de sessão não deve substituir a política explícita de cache.
session_cache_limiter('');
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
$root = dirname(__DIR__, 3);
require_once $root . '/app/helpers/ApiAccessGuard.php';
require_once $root . '/app/helpers/ProcessoSetorAuthorization.php';
require_once $root . '/app/helpers/ProcessoDataJudSessao.php';
require_once $root . '/app/repositories/ProcessosRepository.php';
require_once $root . '/app/services/DataJudService.php';

ApiAccessGuard::requireAccess(['consultaprocessosedit'], true);
ApiErrorReporter::register('public/api/processos/datajud-registros.php');
$send = static function (array $body, int $status = 200): never {
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};
$indisponivel = ['estado' => 'indisponivel', 'registros' => []];
$payload = json_decode(file_get_contents('php://input') ?: '{}', true);
$id = is_array($payload) ? ($payload['processo_id'] ?? null) : null;
if (!is_string($id) || preg_match('/^[A-Za-z0-9_-]{1,80}$/D', $id) !== 1) $send($indisponivel, 400);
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
$publicoLocal = static fn (array $proc): bool => in_array($proc['sigiloso'] ?? null, [0, '0', false], true);
try {
    $connection = Conection::getInstance()->getConnection();
    $repo = new ProcessosRepository($connection);
    $proc = $repo->findById($id);
    if ($proc === null) $send($indisponivel, 404);
    if (!ProcessoSetorAuthorization::canAccessProcess($connection, $actor, $id, false)) $send($indisponivel, 403);
    if (!$publicoLocal($proc)) $send($indisponivel);
    $numero = (string) ($proc['numero_processo'] ?? '');
    $config = require $root . '/public/api/datajud/config.php';
    if (empty($config['api_key'])) $send($indisponivel + ['code' => 'datajud_not_configured'], 503);

    ProcessoDataJudSessao::abrir($actor);
    $consultaIniciada = microtime(true);
    $pendente = ProcessoDataJudSessao::iniciar($id, $numero);
    session_write_close();
    $resultado = (new DataJudService($config))->consultarRegistrosPublicos($numero);
    ProcessoDataJudSessao::abrir($actor);
    $atual = $repo->findById($id);
    if ($atual === null || !$publicoLocal($atual) || ($atual['numero_processo'] ?? null) !== $numero
        || !ProcessoSetorAuthorization::canAccessProcess($connection, $actor, $id, false)) {
        $encerrar();
        $send($indisponivel);
    }
    if (($resultado['estado'] ?? null) !== 'disponivel' || !is_array($resultado['registros'] ?? null)
        || !array_is_list($resultado['registros']) || count($resultado['registros']) < 1 || count($resultado['registros']) > 10) {
        $encerrar();
        $send($indisponivel);
    }
    // Projetar explicitamente o contrato impede repasse acidental de campos adicionais.
    $registros = [];
    foreach ($resultado['registros'] as $registro) {
        if (!is_array($registro) || !is_string($registro['identificador'] ?? null)
            || preg_match('/^[a-f0-9]{64}$/D', $registro['identificador']) !== 1
            || !is_string($registro['tribunal'] ?? null) || !is_string($registro['grau'] ?? null)
            || !is_string($registro['orgao'] ?? null) || !is_bool($registro['movimentos_disponiveis'] ?? null)
            || !is_array($registro['movimentos'] ?? null) || !array_is_list($registro['movimentos'])
            || count($registro['movimentos']) > 500
            || (isset($registro['classe']) && !is_string($registro['classe']))
            || (isset($registro['ultima_atualizacao']) && !is_string($registro['ultima_atualizacao']))) throw new UnexpectedValueException();
        $movimentos = [];
        foreach ($registro['movimentos'] as $movimento) {
            if (!is_array($movimento) || !is_string($movimento['nome'] ?? null)
                || (isset($movimento['codigo']) && !is_int($movimento['codigo']) && !(is_string($movimento['codigo']) && preg_match('/^[0-9]+$/D', $movimento['codigo'])))
                || (isset($movimento['data']) && !is_string($movimento['data']))
                || (isset($movimento['orgao']) && !is_string($movimento['orgao']))) throw new UnexpectedValueException();
            $movimentos[] = ['codigo' => $movimento['codigo'] ?? null, 'nome' => $movimento['nome'],
                'data' => $movimento['data'] ?? null, 'orgao' => $movimento['orgao'] ?? null];
        }
        $registros[] = ['identificador' => $registro['identificador'], 'tribunal' => $registro['tribunal'],
            'grau' => $registro['grau'], 'orgao' => $registro['orgao'], 'classe' => $registro['classe'] ?? null,
            'ultima_atualizacao' => $registro['ultima_atualizacao'] ?? null,
            'movimentos_disponiveis' => $registro['movimentos_disponiveis'], 'movimentos' => $movimentos];
    }
    // Vários registros não identificam qual deles autorizaria a vinculação DJEN.
    $encerrar(count($registros) > 1 ? 'restrito' : null);
    $send(['estado' => 'disponivel', 'registros' => $registros]);
} catch (DataJudUpstreamException $erro) {
    // Dados incompletos incluem excesso de resultados e identificadores duplicados;
    // não comprovam que o vínculo posterior possa ser liberado.
    try { $encerrar($erro->reason === 'incomplete' ? 'restrito' : null); } catch (Throwable $sessaoErro) { $send($indisponivel, 503); }
    $code = match ($erro->reason) {
        'local_throttled' => 'datajud_local_throttled', 'throttled' => 'datajud_throttled',
        'incomplete' => 'datajud_incomplete', 'authorization' => 'datajud_authorization',
        'transport' => 'datajud_transport', default => 'datajud_unavailable',
    };
    $erro->emitRetryHeader();
    $send($indisponivel + ['code' => $code, 'retry_after' => $erro->retryAfter], $erro->httpStatus());
} catch (DataJudAmbiguousResponseException $erro) {
    try { $encerrar('restrito'); } catch (Throwable $sessaoErro) { $send($indisponivel, 503); }
    $send($indisponivel + ['code' => 'datajud_ambiguous'], 409);
} catch (InvalidArgumentException $erro) {
    try { $encerrar(); } catch (Throwable $sessaoErro) { $send($indisponivel, 503); }
    $send($indisponivel + ['code' => 'datajud_not_queryable'], 422);
} catch (Throwable $erro) {
    try { $encerrar(); } catch (Throwable $sessaoErro) { /* Mantém bloqueio na sessão. */ }
    ApiErrorReporter::logUnexpected($erro, 'public/api/processos/datajud-registros.php');
    $send($indisponivel, 502);
}
