<?php
declare(strict_types=1);
require_once __DIR__ . '/_bootstrap.php';
ApiErrorReporter::register('public/api/gestao-expedicoes/cancel.php');
gestaoExpedicoesGuard(['gestaoexpedicoesregras'], true);
gestaoExpedicoesRequireMethod('POST');
require_once dirname(__DIR__, 3) . '/app/services/GestaoExpedicoesService.php';
require_once dirname(__DIR__, 3) . '/app/access/ProfileNormalizer.php';
$payload=gestaoExpedicoesParsedBody();
try {
    $ator=gestaoExpedicoesActorId();
    $perfis=ProfileNormalizer::normalize(gestaoExpedicoesProfiles($ator));
    if (!array_intersect(['ADMIN','CHEFIA'], $perfis)) { http_response_code(403); echo json_encode(['error'=>'Somente Admin ou Chefia pode cancelar.']); exit; }
    $service=new GestaoExpedicoesService(gestaoExpedicoesConnection());
    if (!empty($payload['expedicao_id'])) $service->cancelarExpedicao((string)$payload['expedicao_id'],$ator);
    else $service->cancelarTarefa((string)($payload['tarefa_id'] ?? ''),$ator);
    echo json_encode(['ok'=>true]);
} catch (InvalidArgumentException $e) { http_response_code(400); echo json_encode(['error'=>$e->getMessage()]); }
catch (Throwable $e) { http_response_code(500); echo json_encode(['error'=>ApiErrorReporter::genericMessage($e,'public/api/gestao-expedicoes/cancel.php')]); }
