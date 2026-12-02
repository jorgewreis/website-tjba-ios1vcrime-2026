<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/_bootstrap.php';
ApiErrorReporter::register('public/api/gestao-expedicoes/admin/tipos-criar.php');
gestaoExpedicoesGuard(['gestaoexpedicoestipos'], true);
gestaoExpedicoesRequireMethod('POST');

$body = gestaoExpedicoesParsedBody();
$nome = trim((string) ($body['nome'] ?? ''));
if ($nome === '') {
    gestaoExpedicoesJson(400, ['error' => 'Informe o nome do documento.']);
}
$categoriaIds = $body['categoria_ids'] ?? [];
if (!is_array($categoriaIds)) {
    gestaoExpedicoesJson(400, ['error' => 'Tipos de expedição inválidos.']);
}
$actor = gestaoExpedicoesActorId();

require_once dirname(__DIR__, 4) . '/app/services/GestaoExpedicoesCatalogosService.php';
gestaoExpedicoesRun(static function () use ($nome, $categoriaIds, $actor): array {
    $service = new GestaoExpedicoesCatalogosService(gestaoExpedicoesConnection());

    return $service->criarTipoTarefa($nome, $actor, gestaoExpedicoesProfiles($actor), $categoriaIds);
});
