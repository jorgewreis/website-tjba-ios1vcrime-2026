<?php
declare(strict_types=1);

header('Content-Type: text/html; charset=UTF-8');
if (function_exists('mb_internal_encoding')) {
    mb_internal_encoding('UTF-8');
}

require_once __DIR__ . '/../../helpers/Conection.php';
require_once __DIR__ . '/../../helpers/DashboardConsultaSearchTokenHelper.php';
require_once __DIR__ . '/../../services/InstituicoesPublicasService.php';
require_once __DIR__ . '/../../helpers/InstituicoesConsultaPolicy.php';
require_once __DIR__ . '/../../../config/security.php';

$connection = Conection::getInstance()->getConnection();
$dashboardSearchNonce = DashboardConsultaSearchTokenHelper::issue('instituicao');

$routePage = trim((string) ($_GET['page'] ?? 'instituicoespublicas'));
$nomeFilter = trim($_GET['nome'] ?? '');
$allowedPerPage = [15];
$itemsPerPage = 15;
if (!in_array($itemsPerPage, $allowedPerPage, true)) {
    $itemsPerPage = 15;
}
$currentPage = isset($_GET['page_number']) ? max(1, (int) $_GET['page_number']) : (isset($_GET['page']) && is_numeric($_GET['page']) ? max(1, (int) $_GET['page']) : 1);

$filtrou = ($nomeFilter !== '');

$rows = [];
$totalDocuments = 0;
$totalPages = 1;
$startItem = 0;
$endItem = 0;

if ($filtrou) {
    $filters = ['nome' => $nomeFilter];
    $offset = ($currentPage - 1) * $itemsPerPage;

    try {
        if (InstituicoesConsultaPolicy::onlyActiveForUser((string) ($_SESSION['id_usuario'] ?? ''))) $filters['ativo'] = 1;
        $service = new InstituicoesPublicasService($connection);
        $listResult = $service->list($filters, $itemsPerPage, $offset);
        $rows = $listResult['rows'] ?? [];
        $totalDocuments = (int) ($listResult['total'] ?? 0);
    } catch (Throwable $e) {
        die('Erro ao carregar os dados: ' . $e->getMessage());
    }

    $totalPages = max(1, (int) ceil($totalDocuments / $itemsPerPage));
    if ($currentPage > $totalPages && $totalPages > 0) {
        $currentPage = $totalPages;
    }
    $offset = ($currentPage - 1) * $itemsPerPage;
    $displayedCount = count($rows);
    $startItem = $displayedCount > 0 ? $offset + 1 : 0;
    $endItem = $displayedCount > 0 ? $offset + $displayedCount : 0;
}

$baseQueryParams = ['page' => $routePage, 'items_per_page' => $itemsPerPage];
if ($nomeFilter !== '') {
    $baseQueryParams['nome'] = $nomeFilter;
}

$paginationButtons = [];
if ($totalPages > 0) {
    $paginationButtons = $totalPages <= 5 ? range(1, $totalPages) : array_slice(range(1, $totalPages), max(0, $currentPage - 3), 5);
    if ($totalPages > 5 && $currentPage <= 3) {
        $paginationButtons = array_merge(range(1, 4), [$totalPages]);
    }
}

$documentsLabel = $totalDocuments === 1 ? 'registro' : 'registros';
$pagesLabel = $totalPages === 1 ? 'página' : 'páginas';
$itemsLabel = $itemsPerPage === 1 ? 'item' : 'itens';
?>
<!DOCTYPE html>
<html lang="pt-BR">
    <head>
        <meta charset="utf-8">
        <meta http-equiv="X-UA-Compatible" content="IE=edge">
        <title>Instituições Públicas - Primeira Vara Crime de Ilhéus</title>
        <meta name="description" content="">
        <meta name="viewport" content="width=device-width, initial-scale=1">
                <?php include __DIR__ . '/_internal_head_styles.php'; ?>

        <link rel="stylesheet" href="https://cdn-uicons.flaticon.com/3.0.0/uicons-regular-rounded/css/uicons-regular-rounded.css">
        <?php include __DIR__ . '/_toast_script.php'; ?>
    </head>
<body class="page-internal">

    <div class="spacing-top-page"></div>

    <div class="header-page">
        <div class="location">
            <span class="all">Interno - Consultas -</span>
            <span class="specific">Instituições Públicas</span>
        </div>
    </div>

    <div class="container-full card-page">

        <form method="get" id="form-filters" class="display-flex col col-full" style="width:100%" data-auto-submit-filters>
            <input type="hidden" name="page" value="<?php echo htmlspecialchars($routePage); ?>">
            <input type="hidden" name="dashboard_search_nonce" value="<?php echo htmlspecialchars($dashboardSearchNonce, ENT_QUOTES, 'UTF-8'); ?>">
            <div class="card-title">
                <h1 class="title-page">Instituições Públicas</h1>
                <div class="display-flex row row-fit justify-end align-center gap-x-md gap-y-md flex-wrap">
                    <input type="text" class="height-md list-search-input" id="filter-nome" name="nome" placeholder="Pesquisar instituição" aria-label="Pesquisar instituição" value="<?php echo htmlspecialchars($nomeFilter, ENT_QUOTES); ?>">
                    <?php
                    $listExportPage = $routePage;
                    $listExportQuery = $baseQueryParams;
                    include __DIR__ . '/_list_export_buttons.php';
                    ?>
                    <button type="button" class="btn btn-primary height-md" id="novo-cadastro-btn">Nova instituição</button>
                </div>
            </div>
        </form>

        <?php if (!$filtrou): ?>
        <div class="display-flex col col-full register border-bottom status-current border-bottom" style="margin-bottom: 15px;">
            <div class="display-flex row row-full padding-x-sm padding-y-sm">
                <span class="padding-y-md major-info">Informe o nome (ou parte do nome); a lista atualiza ao digitar.</span>
            </div>
        </div>

        <?php elseif (!empty($rows)): ?>
            <?php foreach ($rows as $row): ?>
            <div class="display-flex col col-full register border-bottom">
                <div class="display-flex row row-full justify-between padding-x-sm padding-y-sm align-center">
                    <div class="display-flex row row-fit justify-start gap-y-sm">
                        <div class="col width-500 inst-info">
                            <span class="minor-info"><?php echo htmlspecialchars($row['nome'] ?? '—'); ?></span>
                            <span class="major-info"><?php echo htmlspecialchars($row['nome_fantasia'] ?? '—'); ?></span>
                        </div>
                        <div class="col width-300 inst-cnpj">
                            <span class="minor-info">CNPJ</span>
                            <span class="major-info"><?php echo htmlspecialchars($row['cnpj'] ?? '—'); ?></span>
                        </div>
                        <div class="col width-400 inst-observacoes">
                            <span class="minor-info">Observações</span>
                            <span class="major-info"><?php echo htmlspecialchars($row['observacoes'] ?? '—'); ?></span>
                        </div>
                    </div>
                    <div class="display-flex row row-fit justify-end">
                        <div class="col inst-edit">
                            <button type="button" class="btn btn-editar" title="Editar" data-edit-id="<?php echo htmlspecialchars($row['id'] ?? ''); ?>"><i class="fi fi-rr-pen-square"></i></button>
                        </div>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
            <?php else: ?>
                <div class="display-flex col col-full register border-bottom">
                    <div class="display-flex row row-full padding-x-sm padding-y-sm">
                        <span class="major-info">Nenhuma instituição encontrada para os critérios informados.</span>
                    </div>
                </div>
            <?php endif; ?>

        <div class="display-flex row row-full justify-between padding-x-md padding-y-md">
            <span class="pagination-info">
                Mostrando <?php echo $startItem; ?>-<?php echo $endItem; ?> de <?php echo $totalDocuments; ?> <?php echo $documentsLabel; ?>
                <?php if ($totalPages > 0): ?>(<?php echo $totalPages; ?> <?php echo $pagesLabel; ?>, <?php echo $itemsPerPage; ?> <?php echo $itemsLabel; ?> por página)<?php endif; ?>
            </span>
            <?php if ($totalPages > 0): ?>
                <div class="pagination-controls">
                    <?php
                    $prevParams = $baseQueryParams;
                    $prevParams['page_number'] = max(1, $currentPage - 1);
                    $nextParams = $baseQueryParams;
                    $nextParams['page_number'] = min($totalPages, $currentPage + 1);
                    ?>
                    <button type="button" class="pagination-symbol<?php echo $currentPage <= 1 ? ' disabled' : ''; ?>" <?php if ($currentPage > 1): ?>data-nav-href="?<?php echo htmlspecialchars(http_build_query($prevParams), ENT_QUOTES); ?>"<?php else: ?>disabled aria-disabled="true"<?php endif; ?>>‹</button>
                    <?php foreach ($paginationButtons as $p): $qp = $baseQueryParams; $qp['page_number'] = $p; ?>
                        <button type="button" class="pagination-number<?php echo $p === $currentPage ? ' active' : ''; ?>" <?php if ($p !== $currentPage): ?>data-nav-href="?<?php echo htmlspecialchars(http_build_query($qp), ENT_QUOTES); ?>"<?php else: ?>disabled<?php endif; ?>><?php echo $p; ?></button>
                    <?php endforeach; ?>
                    <button type="button" class="pagination-symbol<?php echo $currentPage >= $totalPages ? ' disabled' : ''; ?>" <?php if ($currentPage < $totalPages): ?>data-nav-href="?<?php echo htmlspecialchars(http_build_query($nextParams), ENT_QUOTES); ?>"<?php else: ?>disabled aria-disabled="true"<?php endif; ?>>›</button>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="footer-page">
        <div class="location">
            <span class="all">Aplicativo web desenvolvido integralmente por </span>
            <span class="specific">Jorge Reis Develop</span>
            <span class="all">- Copyright 2018 a 2026 - Todos os direitos reservados.</span>
        </div>
    </div>

    <script>
    (function() {
        var filterNome = document.getElementById('filter-nome');
        if (filterNome && typeof TextFormatter !== 'undefined' && TextFormatter.formatProperName) {
            filterNome.addEventListener('blur', function() {
                this.value = TextFormatter.formatProperName(this.value, 255);
            });
        }
        document.getElementById('novo-cadastro-btn').addEventListener('click', function() {
            window.location.href = '/frame.php?page=instituicoespublicascreate';
        });
        document.querySelectorAll('button[data-edit-id]').forEach(function(btn) {
            btn.addEventListener('click', function() {
                var id = this.getAttribute('data-edit-id');
                if (id) window.location.href = '/frame.php?page=instituicoespublicasedit&id=' + encodeURIComponent(id);
            });
        });
    })();
    </script>
<?php if ($filtrou && !array_key_exists('page_number', $_GET)
    && is_string($_GET['dashboard_search_nonce'] ?? null)
    && preg_match('/^[a-f0-9]{48}$/D', $_GET['dashboard_search_nonce'])):
    $dashboardConsultaTipo = 'instituicao';
    $dashboardConsultaOrigem = 'busca_listagem';
    include __DIR__ . '/_dashboard-consulta-evento.php';
endif; ?>
</body>
</html>
