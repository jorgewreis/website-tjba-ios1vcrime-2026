<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/_bootstrap.php';
ApiErrorReporter::register('public/api/gestao-expedicoes/admin/regras-atualizar.php');
gestaoExpedicoesGuard(['gestaoexpedicoesregras'], true);
gestaoExpedicoesRequireMethod('POST');

$body = gestaoExpedicoesParsedBody();
$regraId = gestaoExpedicoesRequireId((string) ($body['id'] ?? ''), 'EGR');
$nome = trim((string) ($body['nome'] ?? ''));
$estrutura = trim((string) ($body['estrutura'] ?? ''));
if ($nome === '' || $estrutura === '' || !array_key_exists('ativo', $body)) {
    gestaoExpedicoesJson(400, ['error' => 'Informe nome, estrutura e estado da regra.']);
}
$titulo = array_key_exists('titulo_tarefa_principal', $body) ? (string) $body['titulo_tarefa_principal'] : null;
$actor = gestaoExpedicoesActorId();

require_once dirname(__DIR__, 4) . '/app/services/GestaoExpedicoesRegrasService.php';
gestaoExpedicoesRun(static function () use ($regraId, $nome, $estrutura, $titulo, $body, $actor): array {
    $service = new GestaoExpedicoesRegrasService(gestaoExpedicoesConnection());

    return $service->atualizarRegra($regraId, $nome, $estrutura, $titulo, $body['ativo'], $actor, gestaoExpedicoesProfiles($actor));
});
