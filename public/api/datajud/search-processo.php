<?php
declare(strict_types=1);


require_once dirname(__DIR__, 3) . '/app/helpers/ApiErrorReporter.php';
ApiErrorReporter::register('public/api/datajud/search-processo.php');
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

require_once dirname(__DIR__, 3) . '/app/helpers/ApiAccessGuard.php';
// O painel interno também inclui os perfis internos legados sem setor composto.
ApiAccessGuard::requireAccess(['dashboard'], true);

$config = require __DIR__ . '/config.php';

if (($config['api_key'] ?? '') === '') {
    respond(['error' => 'Integração DataJud não configurada.'], 500);
}

$rawInput = file_get_contents('php://input') ?: '';
$payload = json_decode($rawInput, true);
if (!is_array($payload)) {
    $payload = $_POST;
}

$numero = isset($payload['numero']) ? (string) $payload['numero'] : '';

require_once dirname(__DIR__, 3) . '/app/helpers/CnjValidator.php';
require_once dirname(__DIR__, 3) . '/app/services/DataJudService.php';

try {
    $numero = CnjValidator::digits20OrThrow($numero);
} catch (InvalidArgumentException $e) {
    respond(['error' => $e->getMessage()], 400);
}

try {
    $service = new DataJudService($config);
    $data = $service->searchProcesso($numero);
} catch (InvalidArgumentException $e) {
    respond(['error' => $e->getMessage()], 400);
} catch (DataJudAmbiguousResponseException $e) {
    respond(['error' => 'O DataJud retornou mais de um registro para este processo; confira os dados manualmente.'], 409);
} catch (DataJudUpstreamException $e) {
    $e->respondForSync();
    exit;
} catch (RuntimeException $e) {
    $message = ApiErrorReporter::genericMessage($e, 'public/api/datajud/search-processo.php');
    respond(['error' => $message], 502);
}

$nivelSigilo = $data['nivel_sigilo'] ?? null;
$nivelRestritoConhecido = (is_int($nivelSigilo) && $nivelSigilo >= 1 && $nivelSigilo <= 5)
    || (is_string($nivelSigilo) && preg_match('/^[1-5]$/D', $nivelSigilo) === 1);
$sigiloRestrito = ($data['sigilo_restrito'] ?? null) === true && $nivelRestritoConhecido;
$indisponivelPublico = ($data['indisponivel_na_base_publica'] ?? null) === true;

// Não devolva campos processuais quando a fonte indicar restrição. O número
// consultado já é conhecido pelo solicitante; nenhum dado do hit é necessário.
if ($sigiloRestrito) {
    respond([
        'data' => [],
        'sigilo_restrito' => true,
        'sigilo_mensagem' => 'Os dados deste processo não estão disponíveis para consulta pública.',
        'indisponivel_na_base_publica' => false,
    ]);
}

// Zero resultados completos é indisponibilidade na base pública, não prova de
// sigilo. Construa a resposta localmente sem repassar conteúdo do resultado.
if ($indisponivelPublico) {
    respond([
        'data' => [
            'numero' => $numero, 'tribunal' => null,
            'classe' => ['codigo' => null, 'descricao' => null],
            'assuntos' => [], 'assuntos_estado' => 'indisponivel', 'assuntos_completos' => false,
            'prioridades' => [], 'polo_passivo' => [], 'movimentos' => [], 'orgao_julgador' => [],
            'nivel_sigilo' => null, 'grau' => null, 'formato' => [], 'sistema' => [],
            'data_ajuizamento' => null, 'ultima_atualizacao' => null, 'id' => null,
            'indisponivel_na_base_publica' => true, 'sigilo_ausencia_verificada' => false,
            'resultado_unico_verificado' => false, 'fonte_confirmada_para_sincronizacao' => false,
        ],
        'sigilo_restrito' => false,
        'sigilo_mensagem' => 'Não há dados disponíveis na base pública do DataJud para este processo.',
        'indisponivel_na_base_publica' => true,
    ]);
}

// A ausência de marcador explícito não torna o processo público nem sigiloso.
if (($data['sigilo_restrito'] ?? null) !== false
    || ($data['sigilo_ausencia_verificada'] ?? null) !== true) {
    respond([
        'error' => 'Não foi possível confirmar o nível de sigilo informado pelo DataJud.',
        'code' => 'datajud_sigilo_indeterminado',
    ], 503);
}

// Mesmo público, um resultado sem prova de unicidade e execução completa não
// pode ser apresentado como uma consulta confiável nem como ausência.
if (($data['resultado_unico_verificado'] ?? null) !== true) {
    respond([
        'error' => 'O DataJud retornou uma consulta incompleta. Aguarde e tente novamente.',
        'code' => 'datajud_incomplete',
    ], 503);
}

$sigiloMensagem = isset($data['sigilo_mensagem']) ? $data['sigilo_mensagem'] : null;
unset($data['sigilo_restrito'], $data['sigilo_mensagem']);

respond([
    'data' => $data,
    'sigilo_restrito' => $sigiloRestrito,
    'sigilo_mensagem' => $sigiloMensagem,
    'indisponivel_na_base_publica' => $indisponivelPublico,
]);

function respond(array $payload, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}
