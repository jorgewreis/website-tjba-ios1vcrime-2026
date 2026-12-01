(() => {
  'use strict';
  const dialog = document.getElementById('ofc2-dialog');
  const panel = document.getElementById('ofc2-panel');
  const closeButton = document.getElementById('ofc2-close');
  const panelTitle = document.getElementById('ofc2-panel-title');
  const form = document.getElementById('ofc2-form');
  const detail = document.getElementById('ofc2-detail-view');
  const process = document.getElementById('ofc2-process');
  const type = document.getElementById('ofc2-type');
  const mean = document.getElementById('ofc2-mean');
  const meanWrap = document.getElementById('ofc2-mean-wrap');
  const processOptional = document.getElementById('ofc2-process-optional');
  const flowNote = document.getElementById('ofc2-flow-note');
  const feedback = document.getElementById('ofc2-feedback');
  let lastTrigger = null;
  let editingType = '';
  let editingFlow = '';
  let feedbackTimer = 0;

  function notify(message) {
    feedback.textContent = message;
    feedback.hidden = false;
    window.clearTimeout(feedbackTimer);
    feedbackTimer = window.setTimeout(() => { feedback.hidden = true; }, 4200);
  }

  function closePanel() {
    if (panel.hidden) return;
    const finish = () => {
      panel.hidden = true;
      if (dialog.open) dialog.close();
      if (lastTrigger?.isConnected) lastTrigger.focus({preventScroll:true});
    };
    if (window.PainelDeslizante) window.PainelDeslizante.fechar(dialog, panel, finish);
    else finish();
  }

  function openPanel(trigger) {
    if (trigger) {
      const menu = trigger.closest('.ce-dropdown');
      lastTrigger = menu?.querySelector('summary') || trigger;
      if (menu) menu.open = false;
    }
    panel.hidden = false;
    if (window.PainelDeslizante) window.PainelDeslizante.abrir(dialog, panel, closeButton);
    else { dialog.showModal(); closeButton.focus({preventScroll:true}); }
  }

  const isAdministrativeType = value => (window.OFICIOS_V2?.administrative || []).includes(value);
  const isConfiguredException = value => (window.OFICIOS_V2?.exceptions || []).includes(value);

  function syncType() {
    const configuredFlow = type.value === editingType && editingFlow !== ''
      ? editingFlow === 'cartorio'
      : isConfiguredException(type.value);
    const processOptionalForType = isAdministrativeType(type.value);
    meanWrap.hidden = !configuredFlow;
    mean.required = configuredFlow;
    process.required = !processOptionalForType;
    processOptional.hidden = !processOptionalForType;
    const preserveSavedFlow = type.value === editingType && editingFlow !== '';
    flowNote.textContent = !type.value ? 'Selecione o tipo para ver o fluxo aplicado.' : configuredFlow
      ? (preserveSavedFlow ? 'Este ofício mantém o fluxo salvo: Envio → Juntada do termo → Concluído.' : 'Exceção configurada: Envio → Juntada do termo → Concluído.')
      : (preserveSavedFlow ? 'Este ofício mantém o fluxo CCM salvo.' : 'Fluxo padrão: CCM. O cadastro é concluído neste ato.');
  }

  function prepareForm(editing = false) {
    form.reset();
    form.hidden = false;
    detail.hidden = true;
    document.getElementById('ofc2-id').value = '';
    editingType = '';
    editingFlow = '';
    panelTitle.textContent = editing ? 'Editar ofício pendente' : 'Novo ofício';
    document.getElementById('ofc2-save').textContent = editing ? 'Salvar alterações' : 'Cadastrar';
    syncType();
  }

  document.getElementById('ofc2-new')?.addEventListener('click', event => {
    prepareForm(false);
    openPanel(event.currentTarget);
  });
  document.getElementById('ofc2-cancel')?.addEventListener('click', closePanel);
  closeButton.addEventListener('click', closePanel);
  dialog.addEventListener('cancel', event => { event.preventDefault(); closePanel(); });
  type.addEventListener('change', syncType);
  document.addEventListener('click', event => {
    document.querySelectorAll('.ce-dropdown[open]').forEach(menu => {
      if (!menu.contains(event.target)) menu.open = false;
    });
  });

  process.addEventListener('input', () => {
    const digits = process.value.replace(/\D/g, '').slice(0, 20);
    const parts = [digits.slice(0,7), digits.slice(7,9), digits.slice(9,13), digits.slice(13,14), digits.slice(14,16), digits.slice(16,20)];
    let out = parts[0];
    if (digits.length > 7) out += '-' + parts[1];
    if (digits.length > 9) out += '.' + parts[2];
    if (digits.length > 13) out += '.' + parts[3];
    if (digits.length > 14) out += '.' + parts[4];
    if (digits.length > 16) out += '.' + parts[5];
    process.value = out;
  });

  document.querySelectorAll('.ofc2-edit').forEach(button => button.addEventListener('click', () => {
    prepareForm(true);
    document.getElementById('ofc2-id').value = button.dataset.id || '';
    process.value = button.dataset.process === '—' ? '' : (button.dataset.process || '');
    type.value = button.dataset.type || '';
    editingType = type.value;
    editingFlow = button.dataset.flow || '';
    mean.value = button.dataset.mean || '';
    syncType();
    openPanel(button);
  }));

  document.querySelectorAll('.ofc2-detail').forEach(button => button.addEventListener('click', () => {
    form.hidden = true;
    detail.hidden = false;
    detail.replaceChildren();
    panelTitle.textContent = 'Dados do ofício';
    const wrap = document.createElement('div');
    wrap.className = 'ofc2-detail-card';
    const list = document.createElement('dl');
    for (const [label, value] of [['Número',button.dataset.number],['Tipo',button.dataset.type],['Processo',button.dataset.process],['Fluxo',button.dataset.flow],['Status',button.dataset.status],['Cadastrado em',button.dataset.created]]) {
      const key = document.createElement('dt');
      const text = document.createElement('dd');
      key.textContent = label;
      text.textContent = value || '—';
      list.append(key, text);
    }
    wrap.append(list);
    if (button.dataset.processHref) {
      const link = document.createElement('a');
      link.href = button.dataset.processHref;
      link.textContent = 'Ver processo';
      wrap.append(link);
    }
    detail.append(wrap);
    openPanel(button);
  }));

  form.addEventListener('submit', async event => {
    event.preventDefault();
    if (!form.reportValidity()) return;
    const save = document.getElementById('ofc2-save');
    save.disabled = true;
    const id = document.getElementById('ofc2-id').value;
    const payload = {id, numero_processo:process.value.trim(), tipo_oficio:type.value, meio_envio:mean.value};
    try {
      const response = await fetch(id ? '/api/cartorio-oficios-v2/update.php' : '/api/cartorio-oficios-v2/create.php', {
        method:'POST', headers:{'Content-Type':'application/json'}, credentials:'same-origin', body:JSON.stringify(payload)
      });
      const data = await response.json();
      if (!response.ok) throw new Error(data.error || 'Não foi possível salvar o ofício.');
      notify(id ? 'Ofício atualizado.' : `Ofício ${data.numero_oficio || ''} cadastrado.`);
      window.setTimeout(() => location.reload(), 450);
    } catch (error) {
      notify(error.message || 'Não foi possível salvar o ofício.');
    } finally { save.disabled = false; }
  });

  document.querySelectorAll('.ofc2-complete').forEach(button => button.addEventListener('click', async () => {
    if (!window.confirm('Confirmar a conclusão desta etapa?')) return;
    button.disabled = true;
    try {
      const response = await fetch('/api/cartorio-oficios/concluir-subtarefa.php', {
        method:'POST', headers:{'Content-Type':'application/json'}, credentials:'same-origin',
        body:JSON.stringify({subtarefa_id:button.dataset.taskId})
      });
      const data = await response.json();
      if (!response.ok || !data.success) throw new Error(data.error || 'Não foi possível concluir a etapa.');
      location.reload();
    } catch (error) {
      notify(error.message || 'Não foi possível concluir a etapa.');
      button.disabled = false;
    }
  }));
})();
