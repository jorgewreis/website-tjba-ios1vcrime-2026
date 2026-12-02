<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';
ApiErrorReporter::register('public/api/gestao-expedicoes/processos.php');
gestaoExpedicoesGuard(['gestaoexpedicoes', 'gestaoexpedicoescreate'], false);
gestaoExpedicoesRequireMethod('GET');

$numero = trim((string) ($_GET['numero'] ?? ''));
if ($numero === '') {
    gestaoExpedicoesJson(400, ['error' => 'Informe o número do processo.']);
}
$actor = gestaoExpedicoesActorId();

gestaoExpedicoesRun(static function () use ($numero, $actor): array {
    require_once dirname(__DIR__, 3) . '/app/repositories/GestaoExpedicoesRepository.php';
    require_once dirname(__DIR__, 3) . '/app/repositories/ProcessoVaraRepository.php';
    require_once dirname(__DIR__, 3) . '/app/access/GestaoExpedicoesRecordAccess.php';
    $connection = gestaoExpedicoesConnection();
    $repository = new GestaoExpedicoesRepository($connection);
    $processo = $repository->encontrarProcessoPorNumero($numero);
    if ($processo === null) {
        throw new InvalidArgumentException('Processo não encontrado.');
    }
    GestaoExpedicoesRecordAccess::assertProcesso(
        $connection,
        $actor,
        (string) $processo['id'],
        gestaoExpedicoesProfiles($actor)
    );

    $varaRepository = new ProcessoVaraRepository($connection);
    $varaNome = $varaRepository->dadosDataJudPorProcesso((string) $processo['id'])['nome']
        ?? $varaRepository->porProcesso((string) $processo['id']);

    return [
        'id' => (string) $processo['id'],
        'numero_processo' => (string) $processo['numero_processo'],
        'vara_nome' => $varaNome,
    ];
});
