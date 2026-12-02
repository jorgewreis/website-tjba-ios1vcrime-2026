<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/_bootstrap.php';
ApiErrorReporter::register('public/api/gestao-expedicoes/admin/tipos-atualizar.php');
gestaoExpedicoesGuard(['gestaoexpedicoestipos'], true);
gestaoExpedicoesRequireMethod('POST');

$body = gestaoExpedicoesParsedBody();
$id = gestaoExpedicoesRequireId((string) ($body['id'] ?? ''), 'ETP');
$nome = trim((string) ($body['nome'] ?? ''));
if ($nome === '') {
    gestaoExpedicoesJson(400, ['error' => 'Informe o nome do documento.']);
}
$categoriaIds = array_key_exists('categoria_ids', $body) ? $body['categoria_ids'] : null;
if ($categoriaIds !== null && !is_array($categoriaIds)) {
    gestaoExpedicoesJson(400, ['error' => 'Tipos de expedição inválidos.']);
}
$actor = gestaoExpedicoesActorId();

require_once dirname(__DIR__, 4) . '/app/services/GestaoExpedicoesCatalogosService.php';
gestaoExpedicoesRun(static function () use ($id, $nome, $categoriaIds, $actor): array {
    $service = new GestaoExpedicoesCatalogosService(gestaoExpedicoesConnection());

    return $service->atualizarTipoTarefa($id, $nome, $actor, gestaoExpedicoesProfiles($actor), $categoriaIds);
});
