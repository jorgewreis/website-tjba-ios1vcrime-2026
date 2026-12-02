<?php
declare(strict_types=1);
$expedicaoId = trim((string) ($_GET['id'] ?? ''));
?>
<?php include __DIR__ . '/_internal_head_styles.php'; ?>
<link rel="stylesheet" href="/assets/css/shared/operational-page-shell.css">
<link rel="stylesheet" href="/assets/css/modules/gestao-expedicoes/detail.css">
<?php include __DIR__ . '/_toast_script.php'; ?>
<main class="container-full card-page op-page-shell ge-detail-page" id="gestao-expedicoes-detail" data-expedicao-id="<?= htmlspecialchars($expedicaoId, ENT_QUOTES, 'UTF-8') ?>">
    <header class="ge-detail-header op-page-header">
        <div>
            <p class="ge-eyebrow">GESTÃO DE EXPEDIÇÕES</p>
            <h1 id="ge-detail-title">Detalhe da expedição</h1>
            <p id="ge-detail-subtitle">Carregando informações operacionais…</p>
        </div>
        <button type="button" class="btn btn-secondary-outline" data-nav-href="/frame.php?page=gestaoexpedicoes">Voltar à lista</button>
    </header>
    <section class="ge-detail-summary" aria-label="Resumo da expedição" id="ge-detail-summary" aria-busy="true"></section>
    <div class="ge-detail-admin-actions" id="ge-detail-admin-actions" hidden>
        <button type="button" class="btn btn-danger-outline" id="ge-cancel-expedition">Cancelar expedição</button>
    </div>
    <section class="ge-detail-tasks" aria-labelledby="ge-detail-tasks-title">
        <header><div><p class="ge-eyebrow">SEQUÊNCIA OPERACIONAL</p><h2 id="ge-detail-tasks-title">Tarefas</h2></div><span id="ge-detail-count" aria-live="polite"></span></header>
        <ol id="ge-detail-task-list" class="ge-detail-task-list"><li class="ge-detail-loading">Carregando tarefas…</li></ol>
    </section>
    <section class="ge-detail-history" aria-labelledby="ge-detail-history-title">
        <header><p class="ge-eyebrow">AUDITORIA</p><h2 id="ge-detail-history-title">Histórico de alterações</h2></header>
        <ol id="ge-detail-history-list"><li class="ge-detail-loading">Carregando histórico…</li></ol>
    </section>
</main>
<script src="/assets/js/modules/gestao-expedicoes/detail.js" defer></script>
