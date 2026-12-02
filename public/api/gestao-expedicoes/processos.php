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

    $varaNome = null;
    try {
        $varaRepository = new ProcessoVaraRepository($connection);
        $dadosVara = $varaRepository->dadosDataJudPorProcesso((string) $processo['id']);
        $varaNome = is_array($dadosVara) ? ($dadosVara['nome'] ?? null) : null;
        if (!is_string($varaNome) || trim($varaNome) === '') {
            $varaNome = $varaRepository->porProcesso((string) $processo['id']);
        }
    } catch (Throwable) {
        $varaNome = null;
    }
    if (is_string($varaNome)) {
        $varaNome = preg_replace('/[\x00-\x1F\x7F]/u', '', $varaNome);
        $varaNome = trim((string) $varaNome);
        $varaNome = $varaNome === '' ? null : $varaNome;
    } else {
        $varaNome = null;
    }

    return [
        'id' => (string) $processo['id'],
        'numero_processo' => (string) $processo['numero_processo'],
        'vara_nome' => $varaNome,
    ];
});
