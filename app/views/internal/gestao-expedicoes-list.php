<?php
declare(strict_types=1);
?>
<?php include __DIR__ . '/_internal_head_styles.php'; ?>
<link rel="stylesheet" href="/assets/css/shared/operational-page-shell.css">
<link rel="stylesheet" href="/assets/css/modules/gestao-expedicoes/page.css">
<main class="container-full card-page op-page-shell ge-page" id="gestao-expedicoes">
    <header class="ge-header op-page-header">
        <div><h1>Gestão de Expedições</h1><p>Acompanhe e execute as expedições de atos e comunicações do TJBA.</p></div>
        <button class="ge-primary" id="ge-open-create" type="button">Nova expedição</button>
    </header>
    <section class="ge-filter-panel" aria-label="Filtros de expedições">
        <form class="ge-filters" id="ge-filters" role="search">
            <label>Situação<select name="status"><option value="em_andamento" selected>Em andamento</option><option value="">Todas</option><option value="concluida">Concluída</option><option value="cancelada">Cancelada</option></select></label>
            <label>Processo<input name="processo" type="search" placeholder="Buscar por nº do processo" autocomplete="off"></label>
            <label>Tipo / regra<select name="tipo"><option value="">Todos</option></select></label>
            <label>Vencimento<select name="vencimento"><option value="">Todos</option><option value="vencido">Atrasado</option><option value="hoje">Hoje</option><option value="proximos_7_dias">Próximos 7 dias</option><option value="sem_prazo">Sem prazo</option></select></label>
            <button class="ge-filter-submit" type="submit">Filtrar</button>
        </form>
    </section>
    <section class="ge-list" aria-label="Lista de expedições">
        <span id="ge-count" class="ge-count ge-visually-hidden" aria-live="polite"></span>
        <div class="ge-table-scroll" tabindex="0" aria-label="Tabela de expedições; role horizontalmente para ver todas as colunas">
            <table class="ge-table"><thead><tr><th scope="col">Prioridade</th><th scope="col">Processo</th><th scope="col">Etapa</th><th scope="col">Tipo</th><th scope="col">Subtarefas</th><th scope="col">Usuário</th><th scope="col">Tempo na fila</th><th scope="col"><span class="ge-visually-hidden">Ações</span></th></tr></thead><tbody id="ge-rows"><tr><td colspan="8" class="ge-loading">Carregando expedições…</td></tr></tbody></table>
        </div>
        <div class="ge-empty" id="ge-empty" hidden><img class="ge-empty-mark" src="/assets/icons/Task-Checklist--Streamline-Ultimate.png" alt=""><h3>Nenhuma expedição encontrada</h3><p>Ajuste os filtros ou cadastre uma expedição para acompanhar suas etapas.</p><button type="button" class="ge-primary" id="ge-empty-create">Nova expedição</button></div>
        <div class="ge-list-footer"><span id="ge-page-summary"></span><nav class="ge-pagination" aria-label="Paginação"><button id="ge-prev" type="button" aria-label="Página anterior">Anterior</button><span id="ge-page-label"></span><button id="ge-next" type="button" aria-label="Próxima página">Próxima</button></nav></div>
        <p class="ge-caption">A ordem de exibição é operacional e não representa classificação judicial.</p>
    </section>
</main>

<dialog class="ge-drawer" id="ge-drawer" aria-labelledby="ge-drawer-title">
    <form id="ge-create-form" class="ge-drawer-form">
        <header class="ge-drawer-header"><div><h2 id="ge-drawer-title">Nova expedição</h2><p>Crie uma nova expedição e defina as regras de execução.</p></div><button type="button" class="ge-icon-button" data-close-drawer aria-label="Fechar painel">Fechar</button></header>
        <div class="ge-drawer-content">
            <label class="ge-field">Processo <span aria-hidden="true">*</span><input name="numero_processo" inputmode="numeric" placeholder="0000000-00.0000.0.00.0000" required maxlength="25" autocomplete="off" aria-describedby="ge-process-help ge-process-feedback"><small id="ge-process-help">Informe o número completo do processo.</small><small id="ge-process-feedback" aria-live="polite"></small></label>
            <label class="ge-field">Categoria <span aria-hidden="true">*</span><select name="categoria_id" required><option value="">Selecione</option></select></label>
            <label class="ge-field">Regra de tarefas <span aria-hidden="true">*</span><select name="regra_id" required disabled><option value="">Selecione a categoria primeiro</option></select></label>
            <section class="ge-priority" aria-labelledby="ge-priority-title"><h3 id="ge-priority-title">Prioridade operacional</h3><div class="ge-priority-options">
                <label><input type="radio" name="prioridade" value="baixo"><img src="/assets/icons/gestao-expedicoes/prioridade/priority-leve.png" alt=""><span>Leve</span></label>
                <label><input type="radio" name="prioridade" value="medio" checked><img src="/assets/icons/gestao-expedicoes/prioridade/priority-media.png" alt=""><span>Média</span></label>
                <label><input type="radio" name="prioridade" value="alto"><img src="/assets/icons/gestao-expedicoes/prioridade/priority-alta.png" alt=""><span>Alta</span></label>
                <label><input type="radio" name="prioridade" value="urgente"><img src="/assets/icons/gestao-expedicoes/prioridade/priority-urgente.png" alt=""><span>Urgente</span></label>
                <label><input type="radio" name="prioridade" value="critico"><img src="/assets/icons/gestao-expedicoes/prioridade/priority-critico.png" alt=""><span>Crítica</span></label>
            </div></section>
            <section class="ge-preview" aria-labelledby="ge-preview-title"><div class="ge-preview-head"><h3 id="ge-preview-title">Etapas previstas</h3><span id="ge-step-count">0 etapas</span></div><ol id="ge-preview-steps"><li class="ge-preview-placeholder">A sequência aparecerá após selecionar a regra.</li></ol></section>
            <section class="ge-preview-due" aria-labelledby="ge-preview-due-title"><div class="ge-preview-head"><div><h3 id="ge-preview-due-title">Vencimentos</h3><p>Prazos previstos para cada etapa.</p></div></div><ul id="ge-preview-due"><li class="ge-preview-placeholder">Os vencimentos aparecerão após selecionar a regra.</li></ul></section>
        </div>
        <footer class="ge-drawer-footer"><button class="ge-secondary" type="button" data-close-drawer>Cancelar</button><button class="ge-primary" type="submit" id="ge-review-create" disabled>Criar expedição</button></footer>
    </form>
</dialog>

<dialog class="ge-confirm" id="ge-confirm" aria-labelledby="ge-confirm-title"><div class="ge-confirm-box"><header><div><p class="ge-eyebrow">CONFIRMAÇÃO</p><h2 id="ge-confirm-title">Conferir expedição</h2></div><button type="button" class="ge-icon-button" data-close-confirm>Fechar</button></header><p class="ge-confirm-copy">Confira os dados antes de criar este registro.</p><dl id="ge-confirm-details"></dl><div class="ge-confirm-steps"><h3>Etapas desta expedição</h3><ol id="ge-confirm-steps"></ol></div><footer><button type="button" class="ge-secondary" id="ge-back-edit">Voltar e editar</button><button type="button" class="ge-primary" id="ge-confirm-submit">Confirmar expedição</button></footer></div></dialog>
<dialog class="ge-step-editor" id="ge-step-editor" aria-labelledby="ge-step-editor-title">
    <form id="ge-step-editor-form">
        <header><div><p class="ge-eyebrow">SUBTAREFA</p><h2 id="ge-step-editor-title">Editar subtarefa</h2><p id="ge-step-editor-name"></p></div><button type="button" class="btn btn-secondary-outline" data-close-step-editor>Fechar</button></header>
        <div class="ge-step-editor-content">
            <label class="ge-field">Status inicial
                <select name="estado_inicial" required><option value="pendente">Pendente</option><option value="concluida">Concluída</option></select>
            </label>
            <label class="ge-field">Prioridade
                <select name="prioridade" required><option value="baixo">Leve</option><option value="medio">Média</option><option value="alto">Alta</option><option value="urgente">Urgente</option><option value="critico">Crítica</option></select>
                <small id="ge-step-priority-help"></small>
            </label>
        </div>
        <footer><button type="button" class="btn btn-secondary-outline" data-close-step-editor>Cancelar</button><button type="submit" class="btn btn-primary">Aplicar alterações</button></footer>
    </form>
</dialog>
<script src="/assets/js/modules/gestao-expedicoes/page.js" defer></script>
