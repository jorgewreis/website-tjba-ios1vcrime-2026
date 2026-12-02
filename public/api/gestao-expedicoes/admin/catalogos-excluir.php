<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/_bootstrap.php';
ApiErrorReporter::register('public/api/gestao-expedicoes/admin/catalogos-excluir.php');
gestaoExpedicoesGuard(['gestaoexpedicoesregras'], true);
gestaoExpedicoesRequireMethod('POST');

$body = gestaoExpedicoesParsedBody();
$tipo = trim((string) ($body['tipo'] ?? ''));
$id = trim((string) ($body['id'] ?? ''));
$actor = gestaoExpedicoesActorId();

require_once dirname(__DIR__, 4) . '/app/services/GestaoExpedicoesCatalogosService.php';
gestaoExpedicoesRun(static function () use ($tipo, $id, $actor): array {
    $service = new GestaoExpedicoesCatalogosService(gestaoExpedicoesConnection());
    $profiles = gestaoExpedicoesProfiles($actor);
    match ($tipo) {
        'tipo_expedicao' => $service->excluirCategoriaInativa($id, $actor, $profiles),
        'documento' => $service->excluirTipoTarefaInativo($id, $actor, $profiles),
        'destino' => $service->excluirDestinoInativo($id, $actor, $profiles),
        'sistema' => $service->excluirMeioInativo($id, $actor, $profiles),
        default => throw new InvalidArgumentException('Tipo de cadastro inválido para exclusão.'),
    };

    return ['id' => $id, 'excluido' => true];
});
