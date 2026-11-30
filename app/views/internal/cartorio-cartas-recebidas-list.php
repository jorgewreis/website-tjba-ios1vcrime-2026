<?php
declare(strict_types=1);

header('Content-Type: text/html; charset=UTF-8');
if (function_exists('mb_internal_encoding')) mb_internal_encoding('UTF-8');

require_once __DIR__ . '/../../services/CartasRecebidasService.php';
require_once __DIR__ . '/../../helpers/CartasRecebidasFilaHelper.php';
require_once __DIR__ . '/../../helpers/ProcessoBlocoListagemHelper.php';
require_once __DIR__ . '/../../helpers/RegistroMetadataHelper.php';
require_once __DIR__ . '/../../helpers/CartorioTimelineHelper.php';
require_once __DIR__ . '/../../helpers/DeleteAuthorization.php';

$connection = Conection::getInstance()->getConnection();
$finalidadeFilter = trim((string) ($_GET['finalidade'] ?? ''));
$statusFilter = trim((string) ($_GET['status'] ?? ''));
$processoFilter = trim((string) ($_GET['processo'] ?? ''));
$itemsPerPage = 15;
$currentPage = max(1, (int) ($_GET['page_number'] ?? 1));
$filters = ['finalidade' => $finalidadeFilter, 'status' => $statusFilter, 'processo' => $processoFilter];

try {
    $service = new CartasRecebidasService($connection);
    $listResult = $service->listCartasParaFila($filters, $itemsPerPage, ($currentPage - 1) * $itemsPerPage);
    $totalDocuments = (int) ($listResult['total'] ?? 0);
    $totalPages = max(1, (int) ceil($totalDocuments / $itemsPerPage));
    if ($currentPage > $totalPages) {
        $currentPage = $totalPages;
        $listResult = $service->listCartasParaFila($filters, $itemsPerPage, ($currentPage - 1) * $itemsPerPage);
    }
} catch (Throwable $exception) {
    error_log('cartas recebidas: não foi possível carregar a fila');
    http_response_code(503);
    echo '<p>Não foi possível carregar a fila de cartas recebidas. Tente novamente.</p>';
    return;
}

$rows = ProcessoBlocoListagemHelper::appendBlocoData($connection, $listResult['rows'] ?? []);
$registroListViewerContext = RegistroMetadataHelper::viewerContextFromSession();
$offset = ($currentPage - 1) * $itemsPerPage;
$displayedCount = count($rows);
$startItem = $displayedCount > 0 ? $offset + 1 : 0;
$endItem = $displayedCount > 0 ? $offset + $displayedCount : 0;

$statusOptions = [
    'pendente',
    CartasRecebidasUiCopy::STATUS_AGUARDANDO_CUMPRIMENTO,
    CartasRecebidasUiCopy::STATUS_AGUARDANDO_DEVOLUCAO,
    'concluída',
    'cancelada',
];
$rawStatusCounts = $service->getStatusCounts(array_replace($filters, ['status' => '']));
$legacyEmAndamento = (int) ($rawStatusCounts['em_andamento'] ?? 0);
$statusCounts = array_merge(array_fill_keys($statusOptions, 0), $rawStatusCounts);
$statusCounts[CartasRecebidasUiCopy::STATUS_AGUARDANDO_DEVOLUCAO] =
    (int) ($statusCounts[CartasRecebidasUiCopy::STATUS_AGUARDANDO_DEVOLUCAO] ?? 0) + $legacyEmAndamento;

$defaultFinalidades = [
    'Intimação para Audiência', 'Intimação de Decisão Interlocutória', 'Intimação da Sentença',
    'Citação para apresentar Defesa', 'Citação para apresentar Alegações Finais', 'Suspensão Condicional', 'Outra',
];
$rawFinalidadeCounts = $service->getFinalidadeCounts($filters);
$finalidadeCounts = [];
foreach (array_unique(array_merge($defaultFinalidades, array_keys($rawFinalidadeCounts))) as $term) {
    $finalidadeCounts[$term] = $rawFinalidadeCounts[$term] ?? 0;
}

$baseQueryParams = ['page' => 'cartasrecebidas', 'items_per_page' => $itemsPerPage];
if ($finalidadeFilter !== '') $baseQueryParams['finalidade'] = $finalidadeFilter;
if ($statusFilter !== '') $baseQueryParams['status'] = $statusFilter;
if ($processoFilter !== '') $baseQueryParams['processo'] = $processoFilter;
$exportQueryParams = $baseQueryParams;
$exportCsvUrl = '/api/internal-list-export/csv.php?' . http_build_query($exportQueryParams);
$exportPdfUrl = '/api/internal-list-export/pdf.php?' . http_build_query($exportQueryParams);

$groups = [
    'cumprimento' => ['Aguardando cumprimento', []],
    'devolucao' => ['Aguardando devolução', []],
    'juntada_termo_devolucao' => ['Aguardando juntada do termo de devolução', []],
    'baixa' => ['Aguardando baixa', []],
    'encerrada' => ['Finalizadas', []],
    'cancelada' => ['Canceladas', []],
    'conferir' => ['Etapa a conferir', []],
];
$allSubtasks = [];
foreach ($rows as $row) {
    foreach (($row['SubtarefasAll'] ?? []) as $subtask) $allSubtasks[] = $subtask;
}
$usuarioNomesPorId = cartorioTimelineCollectUsuarioNomesPorId($connection, $allSubtasks);
$agora = time();
foreach ($rows as &$row) {
    $flow = CartasRecebidasFilaHelper::resolver($row, $row['SubtarefasAll'] ?? []);
    $row['Fila'] = $flow;
    $groupKey = isset($groups[$flow['grupo']]) ? $flow['grupo'] : 'conferir';
    $row['GrupoFila'] = $groupKey;
    $row['TimelineFila'] = cartorioTimelineBuildViewData('cartas_recebidas', [
        'task' => [
            'status' => (string) ($row['Status'] ?? ''),
            'created_at' => (string) ($row['Data'] ?? ''),
            'numero_processo_origem' => (string) ($row['Processo'] ?? ''),
        ],
        'task_status' => (string) ($row['Status'] ?? ''),
        'subtarefas' => $row['SubtarefasAll'] ?? [],
        'ruleServidor' => (string) ($row['CriadoPorNome'] ?? ''),
        'usuarioNomesPorId' => $usuarioNomesPorId,
        'connection' => $connection,
    ]);
    $groups[$groupKey][1][] = $row;
}
unset($row);

$canDelete = DeleteAuthorization::usuarioPodeExcluir(
    trim((string) ($_SESSION['id_usuario'] ?? '')),
    DeleteAuthorization::perfisPadraoExclusao()
);
$assetsRoot = dirname(__DIR__, 3) . '/public/assets';
$pilotCssV = @filemtime($assetsRoot . '/css/modules/cartorio/cartas-expedidas-piloto.css') ?: time();
$receivedCssV = @filemtime($assetsRoot . '/css/modules/cartorio/cartas-recebidas-piloto.css') ?: time();
$pilotJsV = @filemtime($assetsRoot . '/js/modules/cartorio/cartas-recebidas/piloto.js') ?: time();
$sharedJs = [];
foreach (['user-context.js', 'page-helpers.js', 'toast-catalog.js', 'list-search.js', 'cartorio-task-list.js', 'registro-metadata-list.js', 'navigate-buttons.js', 'cartas-reiniciar.js'] as $asset) {
    $sharedJs[$asset] = @filemtime($assetsRoot . '/js/shared/' . $asset) ?: time();
}
?><!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Cartas Recebidas | Cartório</title>
    <link rel="stylesheet" href="/assets/css/modules/cartorio/cartas-expedidas-piloto.css?v=<?= (int) $pilotCssV ?>">
    <link rel="stylesheet" href="/assets/css/modules/cartorio/cartas-recebidas-piloto.css?v=<?= (int) $receivedCssV ?>">
    <?php require_once __DIR__ . '/_processo_ficha_modal_assets.php'; ?>
</head>
<body class="ce-piloto cr-piloto">
<main class="ce-workspace cr-workspace">
    <section class="ce-queue cr-queue" aria-label="Fila de cartas recebidas">
        <header class="ce-header cr-header">
            <div class="ce-header-copy"><p class="ce-eyebrow">Cartório / Recebimento</p><h1>Cartas Recebidas</h1><p class="ce-support">Acompanhe as cartas recebidas e organize as etapas de cumprimento e devolução.</p></div>
            <div class="ce-tools">
                <a class="ce-button primary" href="?page=cartasrecebidascreate&amp;piloto=1" data-cr-frame data-title="Nova carta recebida">+ Novo cadastro</a>
            </div>
        </header>
        <form method="get" class="ce-toolbar cr-toolbar" role="search">
            <input type="hidden" name="page" value="cartasrecebidas">
            <input type="search" name="processo" aria-label="Pesquisar pelo processo de origem" placeholder="Pesquisar pelo processo" value="<?= htmlspecialchars($processoFilter, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
            <select name="status" aria-label="Filtrar por status">
                <option value="">Etapas ativas</option>
                <?php foreach ($statusOptions as $option): $label = CartasRecebidasUiCopy::rotuloBadgeStatusTarefa($option); ?>
                    <option value="<?= htmlspecialchars($option, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" <?= $statusFilter === $option ? 'selected' : '' ?>><?= htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?> (<?= (int) ($statusCounts[$option] ?? 0) ?>)</option>
                <?php endforeach; ?>
            </select>
            <select name="finalidade" aria-label="Filtrar por finalidade">
                <option value="">Todas as finalidades</option>
                <?php foreach ($finalidadeCounts as $term => $count): ?>
                    <option value="<?= htmlspecialchars($term, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" <?= $finalidadeFilter === $term ? 'selected' : '' ?>><?= htmlspecialchars($term, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?> (<?= (int) $count ?>)</option>
                <?php endforeach; ?>
            </select>
            <button class="ce-button" type="submit">Filtrar</button>
            <details class="ce-dropdown"><summary>Exportar</summary><div><a href="<?= htmlspecialchars($exportPdfUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">PDF</a><a href="<?= htmlspecialchars($exportCsvUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">CSV</a><button type="button" data-cr-print>Imprimir</button></div></details>
        </form>
        <div class="ce-columns ce-grid cr-grid cr-columns" aria-hidden="true"><span>Processo</span><span>Origem</span><span>Finalidade</span><span>Prazo</span><span>Recebida em</span><span>Tempo na etapa</span><span>Ações</span></div>
        <?php if ($rows === []): ?><p class="ce-empty"><?= $statusFilter !== '' || $finalidadeFilter !== '' || $processoFilter !== '' ? 'Nenhuma carta encontrada com esses filtros.' : 'Nenhuma carta aguardando providências.' ?></p><?php endif; ?>
        <?php foreach ($groups as $groupKey => [$label, $items]): ?>
            <?php if ($items === []) continue; ?>
            <details class="ce-group <?= htmlspecialchars($groupKey, ENT_QUOTES, 'UTF-8') ?>" <?= in_array($groupKey, ['encerrada', 'cancelada'], true) && $statusFilter === '' ? '' : 'open' ?>>
                <summary><span class="ce-dot"></span><?= htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?> <span class="ce-tag" title="Cartas nesta página" aria-label="<?= count($items) ?> nesta página"><?= count($items) ?></span></summary>
                <?php foreach ($items as $row): require __DIR__ . '/partials/cartas-recebidas-piloto-row.php'; endforeach; ?>
            </details>
        <?php endforeach; ?>
        <?php if ($totalDocuments > 0): ?>
            <footer class="ce-pagination"><span><?= $startItem ?> a <?= $endItem ?> de <?= $totalDocuments ?> cartas</span><nav aria-label="Paginação">
                <?php if ($currentPage > 1): $params = $baseQueryParams; $params['page_number'] = $currentPage - 1; ?><a class="ce-button" href="?<?= htmlspecialchars(http_build_query($params), ENT_QUOTES, 'UTF-8') ?>">Anterior</a><?php endif; ?>
                <span>Página <?= $currentPage ?> de <?= $totalPages ?></span>
                <?php if ($currentPage < $totalPages): $params = $baseQueryParams; $params['page_number'] = $currentPage + 1; ?><a class="ce-button" href="?<?= htmlspecialchars(http_build_query($params), ENT_QUOTES, 'UTF-8') ?>">Próxima</a><?php endif; ?>
            </nav></footer>
        <?php endif; ?>
    </section>
    <dialog class="ce-layer" id="cr-layer" aria-labelledby="cr-panel-title">
        <aside id="cr-panel" class="ce-panel" aria-label="Painel da carta recebida" hidden>
            <header><h2 id="cr-panel-title">Detalhes da carta</h2><button type="button" class="ce-close" data-cr-close aria-label="Fechar painel">×</button></header>
            <div id="cr-panel-content"></div>
        </aside>
    </dialog>
    <div class="ce-toast" id="cr-feedback" aria-live="polite" role="status" hidden></div>
</main>
<script src="/assets/js/shared/user-context.js?v=<?= (int) $sharedJs['user-context.js'] ?>"></script>
<script src="/assets/js/shared/page-helpers.js?v=<?= (int) $sharedJs['page-helpers.js'] ?>"></script>
<script src="/assets/js/shared/toast-catalog.js?v=<?= (int) $sharedJs['toast-catalog.js'] ?>"></script>
<script src="/assets/js/shared/list-search.js?v=<?= (int) $sharedJs['list-search.js'] ?>"></script>
<script src="/assets/js/shared/cartorio-task-list.js?v=<?= (int) $sharedJs['cartorio-task-list.js'] ?>"></script>
<script src="/assets/js/shared/registro-metadata-list.js?v=<?= (int) $sharedJs['registro-metadata-list.js'] ?>"></script>
<script src="/assets/js/shared/navigate-buttons.js?v=<?= (int) $sharedJs['navigate-buttons.js'] ?>"></script>
<script src="/assets/js/shared/cartas-reiniciar.js?v=<?= (int) $sharedJs['cartas-reiniciar.js'] ?>"></script>
<script src="/assets/js/modules/cartorio/cartas-recebidas/piloto.js?v=<?= (int) $pilotJsV ?>" defer></script>
</body>
</html>
