<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/app/helpers/ApiErrorReporter.php';
ApiErrorReporter::register('public/api/gestao-expedicoes/processo.php');
require_once dirname(__DIR__, 3) . '/app/helpers/ApiAccessGuard.php';
ApiAccessGuard::requireAccess(['gestaoexpedicoes']);
require_once dirname(__DIR__, 3) . '/app/helpers/ProcessoSetorAuthorization.php';
header('Content-Type: application/json; charset=UTF-8');
require_once dirname(__DIR__, 3) . '/app/helpers/Conection.php';
require_once dirname(__DIR__, 3) . '/app/repositories/ProcessosRepository.php';
require_once dirname(__DIR__, 3) . '/app/repositories/ProcessoVaraRepository.php';
$numero = trim((string) ($_GET['numero'] ?? ''));
if (strlen((string) preg_replace('/\D+/', '', $numero)) !== 20) {
    http_response_code(400); echo json_encode(['error' => 'Informe o número CNJ completo.'], JSON_UNESCAPED_UNICODE); exit;
}
try {
    $connection = Conection::getInstance()->getConnection();
    $processo = (new ProcessosRepository($connection))->findByNumero($numero);
    $userId = trim((string) ($_SESSION['id_usuario'] ?? ''));
    if ($processo === null || !empty($processo['sigiloso']) || !ProcessoSetorAuthorization::canAccessProcess($connection, $userId, (string) $processo['id'], false)) {
        http_response_code(404); echo json_encode(['error' => 'Processo indisponível para este cadastro.'], JSON_UNESCAPED_UNICODE); exit;
    }
    $varaRepository = new ProcessoVaraRepository($connection);
    $varaNome = $varaRepository->dadosDataJudPorProcesso((string) $processo['id'])['nome']
        ?? $varaRepository->porProcesso((string) $processo['id']);
    echo json_encode(['numero_processo' => (string) $processo['numero_processo'], 'vara_nome' => $varaNome], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    http_response_code(500); echo json_encode(['error' => ApiErrorReporter::genericMessage($exception, 'public/api/gestao-expedicoes/processo.php')], JSON_UNESCAPED_UNICODE);
}
