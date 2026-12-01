<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';
ApiErrorReporter::register('public/api/gestao-expedicoes/expedicoes-listar.php');
gestaoExpedicoesGuard(['gestaoexpedicoes'], false);
gestaoExpedicoesRequireMethod('GET');

$actor = gestaoExpedicoesActorId();
$pagina = isset($_GET['page_number']) ? (int) $_GET['page_number'] : 1;
$limite = 20;
$offset = max(0, ($pagina < 1 ? 0 : $pagina - 1) * $limite);
$filtros = [
    'situacao' => trim((string) ($_GET['situacao'] ?? '')),
    'processo' => trim((string) ($_GET['processo'] ?? '')),
    'categoria_id' => trim((string) ($_GET['categoria_id'] ?? '')),
    'vencimento' => trim((string) ($_GET['vencimento'] ?? '')),
];

gestaoExpedicoesRun(static function () use ($actor, $filtros, $limite, $offset, $pagina): array {
    require_once dirname(__DIR__, 3) . '/app/repositories/GestaoExpedicoesRepository.php';
    $repository = new GestaoExpedicoesRepository(gestaoExpedicoesConnection());
    $total = $repository->contarVisiveis($actor, $filtros);

    return [
        'items' => $repository->listarVisiveis($actor, $filtros, $limite, $offset),
        'total' => $total,
        'page' => max(1, $pagina),
        'per_page' => $limite,
        'pages' => max(1, (int) ceil($total / $limite)),
    ];
});
