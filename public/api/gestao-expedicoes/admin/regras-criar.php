<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/_bootstrap.php';
ApiErrorReporter::register('public/api/gestao-expedicoes/admin/regras-criar.php');
gestaoExpedicoesGuard(['gestaoexpedicoesregras'], true);
gestaoExpedicoesRequireMethod('POST');

$body = gestaoExpedicoesParsedBody();
$categoriaRaw = trim((string) ($body['categoria_id'] ?? ''));
if ($categoriaRaw === '') {
    gestaoExpedicoesJson(400, ['error' => 'Selecione o tipo de expedição.']);
}
$categoriaId = gestaoExpedicoesRequireId($categoriaRaw, 'ECA');
$nome = trim((string) ($body['nome'] ?? ''));
$estrutura = trim((string) ($body['estrutura'] ?? ''));
if ($nome === '' || $estrutura === '' || !array_key_exists('ativo', $body) || (is_string($body['ativo']) && trim($body['ativo']) === '')) {
    gestaoExpedicoesJson(400, ['error' => 'Informe nome, estrutura e estado da regra.']);
}
$titulo = array_key_exists('titulo_tarefa_principal', $body) && $body['titulo_tarefa_principal'] !== null
    ? (string) $body['titulo_tarefa_principal']
    : null;
$estadoInicialPai = $body['estado_inicial_tarefa_principal'] ?? ($body['estado_inicial_pai'] ?? null);
$actor = gestaoExpedicoesActorId();

require_once dirname(__DIR__, 4) . '/app/services/GestaoExpedicoesRegrasService.php';
gestaoExpedicoesRun(static function () use ($categoriaId, $nome, $estrutura, $titulo, $estadoInicialPai, $body, $actor): array {
    $service = new GestaoExpedicoesRegrasService(gestaoExpedicoesConnection());

    return $service->criarRegra($categoriaId, $nome, $estrutura, $titulo, $body['ativo'], $actor, gestaoExpedicoesProfiles($actor), $estadoInicialPai);
});
