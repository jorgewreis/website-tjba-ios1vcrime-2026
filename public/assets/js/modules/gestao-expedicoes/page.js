(() => {
  'use strict';
  const root = document.getElementById('gestao-expedicoes');
  if (!root) return;
  const $ = (selector, parent = document) => parent.querySelector(selector);
  const rows = $('#ge-rows'), filters = $('#ge-filters'), drawer = $('#ge-drawer'), confirmDialog = $('#ge-confirm'), form = $('#ge-create-form');
  const stepEditor = $('#ge-step-editor'), stepEditorForm = $('#ge-step-editor-form');
  const typeFilter = $('select[name="tipo"]', filters), category = $('select[name="categoria_id"]', form), rule = $('select[name="regra_id"]', form);
  const priorityIcons = { baixo: 'priority-leve.png', medio: 'priority-media.png', alto: 'priority-alta.png', urgente: 'priority-urgente.png', critico: 'priority-critico.png' };
  const statusIcons = { em_andamento: 'status-em-andamento.png', pendente: 'status-pendente.png', bloqueada: 'status-planejado.png', concluida: 'status-concluido.png', cancelada: 'status-cancelado.png' };
  let page = 1, totalPages = 0, catalogData = { tipos: [], regras: {}, catalogos: {} }, activeRule = null, editingStepId = null;
  const stepOverrides = new Map();
  let verifiedProcessNumber = '';
  const esc = (value) => String(value ?? '').replace(/[&<>"']/g, (char) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[char]);
  const toast = (type, message) => { if (typeof window.showToast === 'function') window.showToast({ type, message, title: type === 'error' ? 'Não foi possível concluir' : undefined }); };
  async function api(url, options = {}) {
    const response = await fetch(url, { credentials: 'same-origin', ...options });
    const data = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(data.error || 'Não foi possível carregar as informações.');
    return data;
  }
  function fillSelect(select, items, placeholder) {
    select.replaceChildren(new Option(placeholder, ''));
    items.forEach((item) => select.add(new Option(item.nome, item.id)));
  }
  function fillTypeRuleFilter() {
    typeFilter.replaceChildren(new Option('Todos', ''));
    const types = catalogData.tipos || [];
    if (types.length) {
      const group = document.createElement('optgroup'); group.label = 'Tipos';
      types.forEach((item) => group.append(new Option(item.nome, item.id)));
      typeFilter.append(group);
    }
    const rulesGroup = document.createElement('optgroup'); rulesGroup.label = 'Regras de tarefas';
    types.forEach((type) => (catalogData.regras[type.id] || []).forEach((item) => {
      rulesGroup.append(new Option(`${type.nome} · ${item.nome}`, item.id));
    }));
    if (rulesGroup.children.length) typeFilter.append(rulesGroup);
  }
  function displayDate(value, time = false) {
    if (!value) return 'Sem prazo';
    const date = new Date(String(value).replace(' ', 'T') + (String(value).includes('Z') ? '' : '-03:00'));
    if (Number.isNaN(date.getTime())) return 'Sem prazo';
    return new Intl.DateTimeFormat('pt-BR', { timeZone: 'America/Bahia', day: '2-digit', month: 'short', ...(time ? { hour: '2-digit', minute: '2-digit' } : {}) }).format(date);
  }
  function queueAge(value) {
    if (!value) return '—';
    const then = new Date(String(value).replace(' ', 'T') + '-03:00');
    if (Number.isNaN(then.getTime())) return '—';
    const days = Math.max(0, Math.floor((Date.now() - then.getTime()) / 86400000));
    return days === 0 ? 'Hoje' : `${days} ${days === 1 ? 'dia' : 'dias'}`;
  }
  function previewDue(steps, index, step) {
    if (step.prazo_dias == null) return 'Sem prazo';
    const activeIndex = steps.findIndex((item) => item.estado_inicial !== 'concluida');
    if (index !== activeIndex) return 'Prazo começa após a liberação';
    const today = Object.fromEntries(new Intl.DateTimeFormat('en', { timeZone: 'America/Bahia', year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(new Date()).map((part) => [part.type, part.value]));
    const due = new Date(Date.UTC(Number(today.year), Number(today.month) - 1, Number(today.day) + Number(step.prazo_dias)));
    return `${new Intl.DateTimeFormat('pt-BR', { timeZone: 'UTC', day: '2-digit', month: '2-digit', year: 'numeric' }).format(due)} · 23:59`;
  }
  function priorityLabel(value) { return ({ baixo: 'Leve', medio: 'Média', alto: 'Alta', urgente: 'Urgente', critico: 'Crítica' })[value] || 'Média'; }
  function effectivePriority(value, minimum = 'baixo') {
    const ranks = { baixo: 1, medio: 2, alto: 3, urgente: 4, critico: 5 };
    return (ranks[value] || 2) < (ranks[minimum] || 1) ? minimum : value;
  }
  function renderRows(data) {
    rows.replaceChildren();
    const empty = $('#ge-empty'); empty.hidden = data.data.length !== 0;
    $('.ge-table-scroll').hidden = data.data.length === 0;
    data.data.forEach((item) => {
      const tr = document.createElement('tr');
      const priority = priorityIcons[item.prioridade] || priorityIcons.medio;
      const status = statusIcons[item.status_etapa] || (item.situacao === 'concluida' ? statusIcons.concluida : item.situacao === 'cancelada' ? statusIcons.cancelada : statusIcons.em_andamento);
      const stage = item.etapa_atual || (item.situacao === 'concluida' ? 'Expedição concluída' : item.situacao === 'cancelada' ? 'Expedição cancelada' : 'Sem etapa ativa');
      const statusText = item.situacao === 'concluida' ? 'Concluída' : item.situacao === 'cancelada' ? 'Cancelada' : item.status_etapa === 'pendente' ? 'Pendente' : 'Em andamento';
      const responsible = item.responsavel_nome || 'Não atribuído';
      const initials = responsible.split(/\s+/).filter(Boolean).slice(0, 2).map((name) => name[0]).join('').toUpperCase() || '—';
      const completed = Number(item.etapas_concluidas) || 0, total = Number(item.etapas_total) || 0;
      const progress = total ? Math.min(100, Math.round((completed / total) * 100)) : 0;
      const actionLabel = item.status_etapa === 'em_andamento' ? 'Concluir' : item.status_etapa === 'pendente' ? 'Iniciar' : '';
      const action = actionLabel && item.tarefa_ativa_id ? `<button type="button" class="btn btn-primary" data-list-task="${esc(item.tarefa_ativa_id)}" data-list-action="${actionLabel === 'Concluir' ? 'concluir' : 'iniciar'}">${actionLabel}</button>` : '';
      tr.innerHTML = `<td><span class="ge-priority-cell" title="Prioridade: ${priorityLabel(item.prioridade)}"><img src="/assets/icons/gestao-expedicoes/prioridade/${priority}" alt=""></span></td><td><strong>${esc(item.numero_processo)}</strong><small>${esc(item.regra_nome)}</small></td><td><span class="ge-status-cell"><img src="/assets/icons/gestao-expedicoes/status/${status}" alt=""><span>${esc(stage)}<small>${statusText}</small></span></span></td><td>${esc(item.categoria_nome)}</td><td><span class="ge-progress" role="img" aria-label="${completed} de ${total} etapas concluídas"><span class="ge-progress-count">${completed}/${total}</span><span class="ge-progress-track" aria-hidden="true"><span class="ge-progress-fill" data-complete="${total > 0 && completed === total}" style="width:${progress}%"></span></span></span></td><td><span class="ge-responsible"><span class="ge-avatar" aria-hidden="true">${esc(initials)}</span>${esc(responsible)}</span></td><td>${queueAge(item.iniciada_em)}</td><td>${action}<button type="button" class="btn btn-secondary-outline ge-detail-open" data-nav-href="/frame.php?page=gestaoexpedicoesdetail&id=${encodeURIComponent(item.id)}">Abrir</button></td>`;
      rows.append(tr);
    });
    $('#ge-count').textContent = `${data.pagination.total} ${data.pagination.total === 1 ? 'expedição' : 'expedições'}`;
    $('#ge-page-summary').textContent = data.pagination.total ? `Mostrando ${(page - 1) * 15 + 1}–${Math.min(page * 15, data.pagination.total)} de ${data.pagination.total}` : '';
    totalPages = data.pagination.total_pages;
    $('#ge-page-label').textContent = totalPages ? `Página ${page} de ${totalPages}` : '';
    $('#ge-prev').disabled = page <= 1; $('#ge-next').disabled = page >= totalPages;
  }
  async function loadList() {
    rows.innerHTML = '<tr><td colspan="8" class="ge-loading">Carregando expedições…</td></tr>';
    try {
      const query = new URLSearchParams(new FormData(filters)); query.set('page', String(page));
      renderRows(await api(`/api/gestao-expedicoes/list.php?${query}`));
    } catch (error) { rows.innerHTML = `<tr><td colspan="8" class="ge-error">${esc(error.message)} <button type="button" id="ge-retry">Tentar novamente</button></td></tr>`; $('#ge-empty').hidden = true; }
  }
  function openDrawer() { form.reset(); $('input[name="numero_processo"]', form).setCustomValidity(''); rule.disabled = true; activeRule = null; editingStepId = null; stepOverrides.clear(); verifiedProcessNumber = ''; $('#ge-process-feedback').textContent = ''; $('#ge-review-create').disabled = true; renderPreview(null); drawer.showModal(); }
  async function verifyProcess() {
    const input = $('input[name="numero_processo"]', form), feedback = $('#ge-process-feedback');
    const number = input.value.trim();
    if (number === '') { feedback.textContent = ''; verifiedProcessNumber = ''; return false; }
    feedback.textContent = 'Verificando processo…';
    try {
      const result = await api(`/api/gestao-expedicoes/processo.php?numero=${encodeURIComponent(number)}`);
      if (input.value.trim() !== number) return false;
      input.value = result.numero_processo; input.setCustomValidity(''); verifiedProcessNumber = result.numero_processo;
      const vara = typeof result.vara_nome === 'string' ? result.vara_nome.trim() : '';
      $('#ge-process-help').textContent = vara || 'Processo localizado no cadastro.';
      feedback.textContent = 'Processo localizado no cadastro.'; feedback.dataset.state = 'success'; return true;
    } catch (error) {
      input.setCustomValidity(error.message); verifiedProcessNumber = '';
      feedback.textContent = error.message; feedback.dataset.state = 'error'; return false;
    }
  }
  function renderPreview(selected) {
    const list = $('#ge-preview-steps'), dueList = $('#ge-preview-due'); list.replaceChildren(); dueList.replaceChildren();
    const steps = (selected?.etapas || []).map((step) => ({ ...step, ...(stepOverrides.get(step.id) || {}) }));
    $('#ge-step-count').textContent = `${steps.length} ${steps.length === 1 ? 'etapa' : 'etapas'}`;
    if (!steps.length) { const li = document.createElement('li'); li.className = 'ge-preview-placeholder'; li.textContent = 'A sequência aparecerá após selecionar a regra.'; list.append(li); const due = li.cloneNode(true); due.textContent = 'Os vencimentos aparecerão após selecionar a regra.'; dueList.append(due); return; }
    const names = Object.fromEntries(Object.values(catalogData.catalogos || {}).flat().map((item) => [item.id, item.nome]));
    const activeIndex = steps.findIndex((item) => item.estado_inicial !== 'concluida');
    steps.forEach((step, index) => {
      const li = document.createElement('li');
      const parts = [step.verbo_id, step.tipo_tarefa_id, step.destino_id, step.meio_id].map((id) => names[id]).filter(Boolean);
      const title = parts.join(' · ') || `Etapa ${index + 1}`;
      const due = step.estado_inicial === 'concluida' ? 'Concluída' : previewDue(steps, index, step);
      const status = step.estado_inicial === 'concluida' ? 'Concluída' : 'Pendente';
      const taskPriority = effectivePriority(step.prioridade || $('input[name="prioridade"]:checked', form)?.value || 'medio', step.prioridade_minima);
      li.innerHTML = `<span class="ge-step-index" aria-hidden="true">${index + 1}</span><span class="ge-step-copy"><strong>${esc(title)}</strong><small>${esc(status)} · Prioridade ${esc(priorityLabel(taskPriority))}</small></span><button type="button" class="btn btn-secondary-outline ge-step-edit" data-edit-step="${esc(step.id)}">Editar</button>`;
      list.append(li);
      const dueItem = document.createElement('li');
      dueItem.innerHTML = `<span class="ge-due-title">${esc(title)}</span><span class="ge-due-value">${esc(due)}</span>`;
      dueList.append(dueItem);
    });
  }
  function updateRules() {
    const selected = category.value;
    const options = catalogData.regras[selected] || [];
    fillSelect(rule, options, options.length ? 'Selecione uma regra' : 'Nenhuma regra ativa disponível');
    rule.disabled = options.length === 0; activeRule = null; stepOverrides.clear(); renderPreview(null); $('#ge-review-create').disabled = true;
  }
  function openStepEditor(stepId) {
    const step = activeRule?.etapas?.find((item) => item.id === stepId);
    if (!step) return;
    editingStepId = stepId;
    const current = stepOverrides.get(stepId) || {};
    const selectedPriority = effectivePriority(current.prioridade || $('input[name="prioridade"]:checked', form)?.value || 'medio', step.prioridade_minima);
    const ranks = { baixo: 1, medio: 2, alto: 3, urgente: 4, critico: 5 };
    const minimum = step.prioridade_minima || 'medio';
    const prioritySelect = $('select[name="prioridade"]', stepEditorForm);
    Array.from(prioritySelect.options).forEach((option) => { option.disabled = ranks[option.value] < (ranks[minimum] || 1); });
    prioritySelect.value = ranks[selectedPriority] < (ranks[minimum] || 1) ? minimum : selectedPriority;
    $('select[name="estado_inicial"]', stepEditorForm).value = current.estado_inicial || step.estado_inicial || 'pendente';
    const names = Object.fromEntries(Object.values(catalogData.catalogos || {}).flat().map((item) => [item.id, item.nome]));
    $('#ge-step-editor-name').textContent = [step.verbo_id, step.tipo_tarefa_id, step.destino_id, step.meio_id].map((id) => names[id]).filter(Boolean).join(' · ');
    $('#ge-step-priority-help').textContent = `Prioridade mínima da etapa: ${priorityLabel(minimum)}.`;
    stepEditor.showModal();
  }
  function detail(label, value) { const dt = document.createElement('dt'), dd = document.createElement('dd'); dt.textContent = label; dd.textContent = value; $('#ge-confirm-details').append(dt, dd); }
  async function loadCatalogs() {
    catalogData = await api('/api/gestao-expedicoes/catalogos.php');
    fillTypeRuleFilter();
    fillSelect(category, catalogData.tipos || [], 'Selecione um tipo');
  }
  filters.addEventListener('submit', (event) => { event.preventDefault(); page = 1; loadList(); });
  $('#ge-prev').addEventListener('click', () => { if (page > 1) { page--; loadList(); } });
  $('#ge-next').addEventListener('click', () => { if (page < totalPages) { page++; loadList(); } });
  rows.addEventListener('click', async (event) => {
    if (event.target.id === 'ge-retry') return loadList();
    const action = event.target.closest('[data-list-task]');
    if (!action) return;
    action.disabled = true;
    try { await api('/api/gestao-expedicoes/task-action.php', { method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify({tarefa_id:action.dataset.listTask,acao:action.dataset.listAction}) }); toast('success', `Tarefa ${action.textContent.toLowerCase()}da.`); await loadList(); }
    catch (error) { toast('error',error.message); action.disabled=false; }
  });
  $('#ge-open-create').addEventListener('click', openDrawer); $('#ge-empty-create').addEventListener('click', openDrawer);
  category.addEventListener('change', updateRules);
  $('input[name="numero_processo"]', form).addEventListener('blur', verifyProcess);
  $('input[name="numero_processo"]', form).addEventListener('input', (event) => { verifiedProcessNumber = ''; event.target.setCustomValidity(''); $('#ge-process-help').textContent = 'Informe o número completo do processo.'; $('#ge-process-feedback').textContent = ''; });
  rule.addEventListener('change', () => { activeRule = (catalogData.regras[category.value] || []).find((item) => item.id === rule.value) || null; renderPreview(activeRule); $('#ge-review-create').disabled = !activeRule; });
  $('#ge-preview-steps').addEventListener('click', (event) => {
    const button = event.target.closest('[data-edit-step]');
    if (button) openStepEditor(button.dataset.editStep);
  });
  form.querySelectorAll('input[name="prioridade"]').forEach((input) => input.addEventListener('change', () => renderPreview(activeRule)));
  document.querySelectorAll('[data-close-step-editor]').forEach((button) => button.addEventListener('click', () => stepEditor.close()));
  stepEditorForm.addEventListener('submit', (event) => {
    event.preventDefault();
    if (!editingStepId) return;
    stepOverrides.set(editingStepId, {
      estado_inicial: $('select[name="estado_inicial"]', stepEditorForm).value,
      prioridade: $('select[name="prioridade"]', stepEditorForm).value
    });
    stepEditor.close();
    renderPreview(activeRule);
    toast('success', 'Subtarefa atualizada para esta expedição.');
  });
  document.querySelectorAll('[data-close-drawer]').forEach((button) => button.addEventListener('click', () => drawer.close()));
  document.querySelectorAll('[data-close-confirm]').forEach((button) => button.addEventListener('click', () => confirmDialog.close()));
  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    const processInput = $('input[name="numero_processo"]', form);
    if (!verifiedProcessNumber || processInput.value.trim() !== verifiedProcessNumber) {
      if (!(await verifyProcess())) { processInput.reportValidity(); return; }
    }
    if (!form.reportValidity() || !activeRule) return;
    const data = new FormData(form); $('#ge-confirm-details').replaceChildren();
    detail('Processo', data.get('numero_processo')); detail('Tipo', category.selectedOptions[0]?.textContent || ''); detail('Regra', rule.selectedOptions[0]?.textContent || ''); detail('Prioridade', priorityLabel(data.get('prioridade')));
    $('#ge-confirm-steps').replaceChildren(...Array.from($('#ge-preview-steps').children).map((item) => {
      const li = document.createElement('li');
      const title = item.querySelector('strong')?.textContent || '';
      const details = item.querySelector('small')?.textContent || '';
      li.textContent = details ? `${title} — ${details}` : title;
      return li;
    }));
    drawer.close(); confirmDialog.showModal();
  });
  $('#ge-back-edit').addEventListener('click', () => { confirmDialog.close(); drawer.showModal(); });
  $('#ge-confirm-submit').addEventListener('click', async () => {
    const button = $('#ge-confirm-submit'); button.disabled = true; button.textContent = 'Criando…';
    const data = new FormData(form);
    try {
      const subtarefas = Array.from(stepOverrides, ([etapa_id, values]) => ({ etapa_id, ...values }));
      await api('/api/gestao-expedicoes/create.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ numero_processo: data.get('numero_processo'), categoria_id: data.get('categoria_id'), regra_id: data.get('regra_id'), prioridade: data.get('prioridade'), subtarefas }) });
      confirmDialog.close(); drawer.close(); toast('success', 'Expedição criada.'); page = 1; await loadList();
    } catch (error) { toast('error', error.message); }
    finally { button.disabled = false; button.textContent = 'Confirmar expedição'; }
  });
  loadCatalogs().then(loadList).catch((error) => { rows.innerHTML = `<tr><td colspan="8" class="ge-error">${esc(error.message)} <button type="button" id="ge-retry">Tentar novamente</button></td></tr>`; });
})();
