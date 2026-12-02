<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/app/helpers/ApiErrorReporter.php';
ApiErrorReporter::register('public/api/gestao-expedicoes/detail.php');
require_once dirname(__DIR__, 3) . '/app/helpers/ApiAccessGuard.php';
ApiAccessGuard::requireAccess(['gestaoexpedicoesdetail']);
require_once dirname(__DIR__, 3) . '/app/helpers/Conection.php';
require_once dirname(__DIR__, 3) . '/app/access/GestaoExpedicoesScope.php';
require_once dirname(__DIR__, 3) . '/app/repositories/GestaoExpedicoesRepository.php';
header('Content-Type: application/json; charset=UTF-8');

try {
    $id = trim((string) ($_GET['id'] ?? ''));
    if (!preg_match('/^GEX-[A-Z0-9]{26}$/', $id)) throw new InvalidArgumentException('Expedição inválida.');
    $connection = Conection::getInstance()->getConnection();
    $scope = GestaoExpedicoesScope::processPredicate($connection, trim((string) ($_SESSION['id_usuario'] ?? '')));
    $repository = new GestaoExpedicoesRepository($connection);
    $expedicao = $repository->detalheExpedicao($id, $scope['sql'], $scope['params']);
    if ($expedicao === null) { http_response_code(404); echo json_encode(['error'=>'Expedição não encontrada.'], JSON_UNESCAPED_UNICODE); exit; }
    echo json_encode(['expedicao'=>$expedicao, 'tarefas'=>$repository->tarefasDaExpedicao($id)], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (InvalidArgumentException $exception) {
    http_response_code(400); echo json_encode(['error'=>$exception->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $exception) {
    http_response_code(500); echo json_encode(['error'=>ApiErrorReporter::genericMessage($exception, 'public/api/gestao-expedicoes/detail.php')], JSON_UNESCAPED_UNICODE);
}
