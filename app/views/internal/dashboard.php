<?php
declare(strict_types=1);
Security::requireAuthentication();
$dashboardJs = dirname(__DIR__, 3) . '/public/assets/js/dashboard-interno.js';
$dashboardCss = dirname(__DIR__, 3) . '/public/assets/css/dashboard-interno.css';
require_once __DIR__ . '/../../access/ProfileNormalizer.php';
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Dashboard - Primeira Vara Crime de Ilhéus</title>
    <?php include __DIR__ . '/_internal_head_styles.php'; ?>
    <link rel="stylesheet" href="/assets/css/dashboard-interno.css?v=<?php echo (int)@filemtime($dashboardCss); ?>">
</head>
<body class="page-internal dashboard-interno">
    <div class="spacing-top-page"></div>
    <header class="header-page"><div class="location"><span class="all">Interno -</span> <span class="specific">Dashboard</span></div><h1 class="title-page">Visão operacional</h1></header>
    <main id="dashboard-interno" class="dashboard-shell" aria-label="Visão operacional do sistema" aria-live="polite">
      <div id="dashboard-erro" class="dashboard-error" hidden></div>
      <div class="dashboard-interno-columns">
        <section class="dashboard-column dashboard-system" aria-labelledby="dash-system-title">
          <header><span class="column-kicker">SISTEMA</span><h2 id="dash-system-title">Fluxo geral</h2></header>
          <article class="dash-card dash-letters-card" aria-label="Cadastro de Expedição de Cartas nos últimos 30 dias">
            <div class="dash-summary-heading"><strong>Cadastro de Expedição de Cartas</strong><span>Últimos 30 dias</span></div>
            <div class="dash-summary-stats">
              <div><span><i class="legend-dot legend-purple" aria-hidden="true"></i>Expedidas</span><strong id="dash-registered-expedidas">—</strong></div>
            </div>
            <small class="dash-summary-period">Cadastros por dia · últimos 30 dias</small>
            <div class="dash-letters-chart"><canvas id="dash-chart-cadastros-semana" aria-label="Cartas expedidas cadastradas por dia nos últimos 30 dias"></canvas></div>
          </article>
        </section>
        <section id="dash-sector-column" class="dashboard-column dashboard-sector" aria-labelledby="dash-sector-title" hidden>
          <header><span class="column-kicker">SETOR</span><h2 id="dash-sector-title">Minha área</h2></header>
          <article id="dash-cartorio-queue" class="dash-card dash-sector-queue" hidden>
            <div class="dash-sector-metric" id="dash-queue-expedidas-row"><span><b>Cartas Expedidas</b><br>aguardando envio<span id="dash-queue-expedidas-responsaveis" class="dash-sector-responsaveis" hidden></span></span><strong id="dash-queue-expedidas">—</strong></div>
            <div class="dash-sector-metric" id="dash-queue-guias-expedicao-row" hidden><span><b>Guias</b><br>aguardando expedição<span id="dash-queue-guias-expedicao-responsaveis" class="dash-sector-responsaveis" hidden></span></span><strong id="dash-queue-guias-expedicao">—</strong></div>
            <div class="dash-sector-metric" id="dash-queue-guias-envio-row" hidden><span><b>Guias</b><br>aguardando envio<span id="dash-queue-guias-envio-responsaveis" class="dash-sector-responsaveis" hidden></span></span><strong id="dash-queue-guias-envio">—</strong></div>
            <div class="dash-sector-metric dash-sector-overdue" id="dash-overdue-expedidas-row" hidden><span><b>Cartas Expedidas</b><br>com prazo vencido<span id="dash-overdue-expedidas-responsaveis" class="dash-sector-responsaveis" hidden></span></span><strong id="dash-overdue-expedidas">—</strong></div>
          </article>
        </section>
        <section class="dashboard-column dashboard-work" aria-labelledby="dash-work-title">
          <header><span class="column-kicker">PRODUTIVIDADE</span><h2 id="dash-work-title">Meu trabalho</h2></header>
          <article class="dash-card dash-production-summary" aria-label="Movimentações do usuário nos últimos 30 dias">
            <div class="dash-summary-heading"><strong>Movimentações</strong><span class="dash-production-period">Últimos 30 dias</span></div>
            <div class="dash-production-grid">
              <div class="dash-production-metric"><span class="dash-production-label"><i class="legend-dot legend-purple" aria-hidden="true"></i>Cartas Expedidas</span><strong class="dash-production-number" id="dash-done-expedidas">—</strong></div>
              <div class="dash-production-metric"><span class="dash-production-label"><i class="legend-dot legend-mint" aria-hidden="true"></i>Medidas Protetivas Expedidas</span><strong class="dash-production-number dash-production-green" id="dash-done-medidas-protetivas">—</strong></div>
            </div>
          </article>
        </section>
        <section class="dashboard-column dashboard-agenda" aria-labelledby="dash-agenda-title">
          <header><span class="column-kicker">AGENDA</span><h2 id="dash-agenda-title">Agenda e alertas</h2></header>
          <div id="dash-alerts" class="dash-alert-list"></div>
        </section>
      </div>
    </main>
    <?php include __DIR__ . '/_profile_saved_reload_parent.php'; ?>
    <script src="/assets/js/vendor-chart.umd.js"></script>
    <script src="/assets/js/dashboard-interno.js?v=<?php echo (int)@filemtime($dashboardJs); ?>"></script>
</body></html>
