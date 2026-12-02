<?php
declare(strict_types=1);
require_once __DIR__ . '/_bootstrap.php';
ApiErrorReporter::register('public/api/gestao-expedicoes/detail.php');
gestaoExpedicoesGuard(['gestaoexpedicoes'], false);
gestaoExpedicoesRequireMethod('GET');
require_once dirname(__DIR__, 3) . '/app/helpers/Conection.php';
require_once dirname(__DIR__, 3) . '/app/access/GestaoExpedicoesScope.php';
require_once dirname(__DIR__, 3) . '/app/repositories/GestaoExpedicoesRepository.php';
require_once dirname(__DIR__, 3) . '/app/services/GestaoExpedicoesService.php';

try {
    $id = trim((string) ($_GET['id'] ?? ''));
    if (!preg_match('/^GEX-[A-Z0-9]{26}$/', $id)) throw new InvalidArgumentException('Expedição inválida.');
    $connection = Conection::getInstance()->getConnection();
    $scope = GestaoExpedicoesScope::processPredicate($connection, trim((string) ($_SESSION['id_usuario'] ?? '')));
    $repository = new GestaoExpedicoesRepository($connection);
    $expedicao = $repository->detalheExpedicao($id, $scope['sql'], $scope['params']);
    if ($expedicao === null) { http_response_code(404); echo json_encode(['error'=>'Expedição não encontrada.'], JSON_UNESCAPED_UNICODE); exit; }
    $detalhe = (new GestaoExpedicoesService($connection))->detalhar($id);
    echo json_encode(['expedicao'=>$expedicao, 'tarefas'=>$detalhe['tarefas'], 'historico'=>$detalhe['historico']], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (InvalidArgumentException $exception) {
    http_response_code(400); echo json_encode(['error'=>$exception->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $exception) {
    http_response_code(500); echo json_encode(['error'=>ApiErrorReporter::genericMessage($exception, 'public/api/gestao-expedicoes/detail.php')], JSON_UNESCAPED_UNICODE);
}
