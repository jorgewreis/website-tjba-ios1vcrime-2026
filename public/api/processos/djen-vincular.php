<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
$root = dirname(__DIR__, 3);
require_once $root . '/app/helpers/ApiAccessGuard.php';
require_once $root . '/app/helpers/ProcessoSetorAuthorization.php';
require_once $root . '/app/helpers/ProcessoDataJudSessao.php';
require_once $root . '/app/repositories/ProcessosRepository.php';
require_once $root . '/app/services/DjenService.php';
require_once $root . '/app/services/DataJudService.php';
require_once $root . '/app/services/ProcessoDjenVinculoService.php';
ApiAccessGuard::requireAccess(['consultaprocessosedit'], true);
ApiErrorReporter::register('public/api/processos/djen-vincular.php');
$actor = (string)($_SESSION['id_usuario'] ?? '');
$pendente = null;
$send = static function (array $data, int $status=200) use (&$pendente, $actor): never {
    if ($pendente !== null) {
        try {
            ProcessoDataJudSessao::abrir($actor);
            ProcessoDataJudSessao::concluir($pendente);
            $pendente = null;
        } catch (Throwable $e) {
            $data = ['estado'=>'erro', 'code'=>'vinculo_indisponivel'];
            $status = 503;
        }
    }
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};
$payload = json_decode(file_get_contents('php://input') ?: '{}', true);
$id = $payload['processo_id'] ?? null;
if (!is_string($id) || preg_match('/^[A-Za-z0-9_-]{1,80}$/D', $id) !== 1) $send(['estado'=>'erro'], 400);
$campos = $payload['campos'] ?? null;
$esperado = $payload['publicacao'] ?? null;
if (!is_array($campos) || !array_is_list($campos) || count($campos) < 1 || count($campos) > 2
    || count(array_unique($campos, SORT_REGULAR)) !== count($campos)
    || count(array_filter($campos, static fn($v) => is_string($v) && in_array($v, ['classe','vara'], true))) !== count($campos)
    || !is_array($esperado) || !is_string($esperado['data'] ?? null)
    || !(is_string($esperado['codigo_classe'] ?? null) || array_key_exists('codigo_classe', $esperado) && $esperado['codigo_classe'] === null)
    || !(is_string($esperado['orgao'] ?? null) || array_key_exists('orgao', $esperado) && $esperado['orgao'] === null)) {
    $send(['estado'=>'erro','code'=>'solicitacao_invalida'], 400);
}
$db = null;
try {
    $db = Conection::getInstance()->getConnection();
    $repo = new ProcessosRepository($db);
    // Em ambas as etapas a ordem de locks é sessão, depois processo.
    ProcessoDataJudSessao::abrir($actor);
    $db->beginTransaction();
    if (!ProcessoSetorAuthorization::canModifyProcess($db, $actor, $id, true)) {
        $db->rollBack(); $send(['estado'=>'erro','code'=>'acesso_negado'], 403);
    }
    $proc = $repo->findById($id, true);
    if (!$proc || !in_array($proc['sigiloso'] ?? null, [0, '0', false], true)) { $db->rollBack(); $send(['estado'=>'indisponivel'], 409); }
    $numero = (string)$proc['numero_processo'];
    if (ProcessoDataJudSessao::bloqueado($id, $numero)) {
        $db->rollBack(); $send(['estado'=>'erro','code'=>'processo_restrito'], 409);
    }
    $pendente = ProcessoDataJudSessao::iniciar($id, $numero);
    $db->commit();
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

    // A indisponibilidade técnica da fonte não impede o vínculo. Ausência de
    // resultado, sigilo, ambiguidade e resposta incompleta não comprovam publicidade.
    $datajudSeguro = true;
    $verificacaoDatajud = 'indisponivel';
    $consultaIniciada = microtime(true);
    $configPath = $root . '/public/api/datajud/config.php';
    $config = is_file($configPath) ? require $configPath : [];
    if (!is_array($config) || (array_key_exists('api_key', $config) && !is_string($config['api_key']))) {
        throw new UnexpectedValueException('Configuração DataJud inválida.');
    }
    if (trim($config['api_key'] ?? '') !== '') {
        try {
            $ficha = (new DataJudService($config))->consultarRegistrosPublicos($numero);
            $datajudSeguro = ($ficha['estado'] ?? null) === 'disponivel'
                && is_array($ficha['registros'] ?? null) && array_is_list($ficha['registros'])
                && count($ficha['registros']) === 1;
            if ($datajudSeguro) $verificacaoDatajud = 'confirmado';
        } catch (DataJudAmbiguousResponseException $e) {
            $datajudSeguro = false;
        } catch (DataJudUpstreamException $e) {
            $datajudSeguro = in_array($e->reason, ['transport', 'authorization', 'unavailable',
                'local_throttled', 'pace_unavailable', 'throttled', 'retry_unrepresentable'], true);
        } catch (InvalidArgumentException $e) {
            $datajudSeguro = false;
        }
    }
    if (!$datajudSeguro) {
        ProcessoDataJudSessao::abrir($actor);
        ProcessoDataJudSessao::registrar($id, $numero, 'restrito', $consultaIniciada);
        $send(['estado'=>'erro', 'code'=>'processo_restrito'], 409);
    }
    $result = (new DjenService())->consultar($numero);
    if (($result['estado'] ?? '') !== 'encontrado') $send(['estado'=>'sem_publicacoes']);
    foreach (['data','codigo_classe','orgao'] as $key) {
        if (!array_key_exists($key, $result['publicacao']) || $esperado[$key] !== $result['publicacao'][$key]) {
            $send(['estado'=>'erro','code'=>'fonte_alterada'], 409);
        }
    }

    // Mantém o lock da sessão até o commit: uma restrição recém-observada
    // não pode ser perdida entre a rechecagem e a gravação.
    ProcessoDataJudSessao::abrir($actor);
    if (ProcessoDataJudSessao::bloqueado($id, $numero, $pendente)) $send(['estado'=>'erro','code'=>'processo_restrito'], 409);
    $db->beginTransaction();
    if (!ProcessoSetorAuthorization::canModifyProcess($db, $actor, $id, true)) {
        $db->rollBack(); $send(['estado'=>'erro','code'=>'acesso_negado'], 403);
    }
    $linked = (new ProcessoDjenVinculoService($db))->vincular($id, $numero, $actor, $result['publicacao'], $campos);
    ProcessoDataJudSessao::concluir($pendente);
    $pendente = null;
    $db->commit();
    $linked['datajud_verificacao'] = $verificacaoDatajud;
    $send($linked);
} catch (DjenUpstreamException $e) {
    if ($db && $db->inTransaction()) $db->rollBack();
    if ($e->reason === 'throttled') header('Retry-After: ' . ($e->retryAfter ?? 60));
    $send(['estado'=>'erro','code'=>'djen_'.$e->reason,'retry_after'=>$e->retryAfter], $e->reason === 'throttled' ? 429 : 503);
} catch (DomainException $e) {
    if ($db && $db->inTransaction()) $db->rollBack();
    $send(['estado'=>'indisponivel'], 409);
} catch (Throwable $e) {
    if ($db && $db->inTransaction()) $db->rollBack();
    ApiErrorReporter::logUnexpected($e, 'public/api/processos/djen-vincular.php');
    $send(['estado'=>'erro','code'=>'vinculo_indisponivel'], 503);
}
