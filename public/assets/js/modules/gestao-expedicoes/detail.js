(() => {
  'use strict';
  const root = document.getElementById('gestao-expedicoes-detail');
  const id = root?.dataset.expedicaoId || '';
  if (!root || !/^GEX-[A-Z0-9]{26}$/.test(id)) return;
  const $ = (selector) => document.querySelector(selector);
  const esc = (value) => String(value ?? '').replace(/[&<>"']/g, (char) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[char]);
  const labels = { bloqueada: 'Bloqueada', pendente: 'Pendente', em_andamento: 'Em andamento', concluida: 'Concluída', cancelada: 'Cancelada' };
  const priority = { baixo: 'Leve', medio: 'Média', alto: 'Alta', urgente: 'Urgente', critico: 'Crítica' };
  const notify = (type, message) => {
    const title = type === 'error' ? 'Não foi possível concluir' : '';
    if (window.App?.Page?.notify) return window.App.Page.notify(type, title, message);
    window.showToast?.({ type, title: title || undefined, message });
  };
  async function api(url, options = {}) {
    const response = await fetch(url, { credentials: 'same-origin', ...options });
    const data = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(data.error || 'Não foi possível carregar as informações.');
    return data;
  }
  function dueLabel(task) {
    if (!task.vencimento_em) return 'Sem prazo';
    if (task.status === 'bloqueada') return 'Prazo inicia após liberação';
    return new Date(String(task.vencimento_em).replace(' ', 'T') + '-03:00') < new Date() && !['concluida', 'cancelada'].includes(task.status) ? `Atrasada · ${task.vencimento_em}` : `Vencimento ${task.vencimento_em}`;
  }
  function render({ expedicao, tarefas, historico = [] }) {
    $('#ge-detail-admin-actions').hidden = !((window.__APP_CONTEXT?.initialPerfis || []).some((profile) => ['ADMIN', 'CHEFIA'].includes(profile)) && !['concluida', 'cancelada'].includes(expedicao.situacao));
    $('#ge-detail-title').textContent = expedicao.numero_processo || 'Detalhe da expedição';
    $('#ge-detail-subtitle').textContent = `${expedicao.categoria_nome} · ${expedicao.regra_nome}`;
    $('#ge-detail-summary').setAttribute('aria-busy', 'false');
    $('#ge-detail-summary').innerHTML = `<dl><div><dt>Situação</dt><dd>${esc(expedicao.situacao === 'concluida' ? 'Concluída' : expedicao.situacao === 'cancelada' ? 'Cancelada' : 'Em andamento')}</dd></div><div><dt>Prioridade</dt><dd>${esc(priority[expedicao.prioridade] || 'Média')}</dd></div><div><dt>Início</dt><dd>${esc(expedicao.iniciada_em || '—')}</dd></div></dl>`;
    const executaveis = tarefas.filter((task) => task.natureza === 'executavel');
    $('#ge-detail-count').textContent = `${executaveis.filter((task) => task.status === 'concluida').length}/${executaveis.length} concluídas`;
    $('#ge-detail-task-list').replaceChildren(...tarefas.map((task) => {
      const item = document.createElement('li');
      item.className = `ge-detail-task ge-detail-task--${task.status} ${task.natureza === 'agrupadora' ? 'ge-detail-task--parent' : ''}`;
      const canCancel = (window.__APP_CONTEXT?.initialPerfis || []).some((profile) => ['ADMIN', 'CHEFIA'].includes(profile));
      const action = task.natureza === 'executavel' && task.status === 'pendente'
        ? `<button type="button" class="btn btn-primary" data-task-action="iniciar" data-task-id="${esc(task.id)}">Iniciar</button>`
        : task.natureza === 'executavel' && task.status === 'em_andamento'
          ? `<button type="button" class="btn btn-primary" data-task-action="concluir" data-task-id="${esc(task.id)}">Concluir</button>` : '';
      const cancel = canCancel && task.natureza === 'executavel' && !['concluida', 'cancelada'].includes(task.status) ? `<button type="button" class="btn btn-danger-outline" data-cancel-task="${esc(task.id)}">Cancelar</button>` : '';
      item.innerHTML = `<span class="ge-detail-step" aria-hidden="true">${task.natureza === 'agrupadora' ? 'Resumo' : esc(task.ordem)}</span><div class="ge-detail-task-copy"><h3>${esc(task.titulo)}</h3><p><span class="ge-detail-status">${esc(labels[task.status] || task.status)}</span> · ${esc(task.responsavel_nome || 'Sem responsável')} · ${esc(task.alocacao_regra_id ? 'Alocação por regra' : 'Alocação operacional')} · ${esc(dueLabel(task))}</p></div><div class="ge-detail-task-actions">${action}${cancel}</div>`;
      return item;
    }));
    $('#ge-detail-history-list').replaceChildren(...historico.map((event) => { const item = document.createElement('li'); item.textContent = `${event.ocorrido_em} · ${event.ator_nome || event.ator_id} · ${event.evento}`; return item; }));
  }
  async function load() {
    $('#ge-detail-summary').setAttribute('aria-busy', 'true');
    try { render(await api(`/api/gestao-expedicoes/detail.php?id=${encodeURIComponent(id)}`)); }
    catch (error) { $('#ge-detail-task-list').innerHTML = `<li class="ge-detail-error">${esc(error.message)}</li>`; notify('error', error.message); }
  }
  $('#ge-detail-task-list').addEventListener('click', async (event) => {
    const cancel = event.target.closest('[data-cancel-task]');
    if (cancel) {
      cancel.disabled = true;
      try { await api('/api/gestao-expedicoes/cancel.php', { method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify({tarefa_id:cancel.dataset.cancelTask}) }); notify('success','Tarefa cancelada.'); await load(); }
      catch (error) { notify('error',error.message); cancel.disabled=false; }
      return;
    }
    const button = event.target.closest('[data-task-action]');
    if (!button) return;
    button.disabled = true;
    try {
      await api('/api/gestao-expedicoes/task-action.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ tarefa_id: button.dataset.taskId, acao: button.dataset.taskAction }) });
      notify('success', button.dataset.taskAction === 'iniciar' ? 'Tarefa iniciada.' : 'Tarefa concluída.');
      await load();
    } catch (error) { notify('error', error.message); button.disabled = false; }
  });
  $('#ge-cancel-expedition').addEventListener('click', async (event) => {
    event.currentTarget.disabled = true;
    try { await api('/api/gestao-expedicoes/cancel.php', { method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify({expedicao_id:id}) }); notify('success','Expedição cancelada.'); await load(); }
    catch (error) { notify('error',error.message); event.currentTarget.disabled=false; }
  });
  load();
})();
