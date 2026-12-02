<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';
ApiErrorReporter::register('public/api/gestao-expedicoes/expedicoes-detalhe.php');
gestaoExpedicoesGuard(['gestaoexpedicoes'], false);
gestaoExpedicoesRequireMethod('GET');

$id = gestaoExpedicoesRequireId((string) ($_GET['id'] ?? ''), 'GEX');
$actor = gestaoExpedicoesActorId();

require_once dirname(__DIR__, 3) . '/app/services/GestaoExpedicoesService.php';
require_once dirname(__DIR__, 3) . '/app/access/GestaoExpedicoesRecordAccess.php';
require_once dirname(__DIR__, 3) . '/app/access/ProfileNormalizer.php';
gestaoExpedicoesRun(static function () use ($id, $actor): array {
    $connection = gestaoExpedicoesConnection();
    $service = new GestaoExpedicoesService($connection);
    $detalhe = $service->detalhar($id);
    $profiles = gestaoExpedicoesProfiles($actor);
    GestaoExpedicoesRecordAccess::assertProcesso(
        $connection,
        $actor,
        (string) $detalhe['expedicao']['processo_id'],
        $profiles
    );
    $detalhe['pode_cancelar'] = ProfileNormalizer::isElevated(ProfileNormalizer::normalize($profiles));

    return $detalhe;
});
