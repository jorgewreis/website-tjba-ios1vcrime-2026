(() => {
  'use strict';
  const dialog = document.getElementById('ofc2-dialog');
  const panel = document.getElementById('ofc2-panel');
  const closeButton = document.getElementById('ofc2-close');
  const title = document.getElementById('ofc2-panel-title');
  const form = document.getElementById('ofc2-form');
  const detail = document.getElementById('ofc2-detail-view');
  const process = document.getElementById('ofc2-process');
  const type = document.getElementById('ofc2-type');
  const mean = document.getElementById('ofc2-mean');
  const meanWrap = document.getElementById('ofc2-mean-wrap');
  const processOptional = document.getElementById('ofc2-process-optional');
  const flowNote = document.getElementById('ofc2-flow-note');
  let lastTrigger = null;
  let editingType = '';
  let editingFlow = '';
  const close = () => {
    const done = () => { dialog.close(); if (lastTrigger?.isConnected) lastTrigger.focus({preventScroll:true}); };
    if (window.PainelDeslizante) window.PainelDeslizante.fechar(dialog, panel, done);
    else done();
  };
  const open = trigger => {
    if (trigger) lastTrigger = trigger;
    if (window.PainelDeslizante) window.PainelDeslizante.abrir(dialog, panel, closeButton);
    else { dialog.showModal(); closeButton.focus(); }
  };
  const isAdminType = value => (window.OFICIOS_V2?.administrative || []).includes(value);
  const isCartorio = value => (window.OFICIOS_V2?.exceptions || []).includes(value);
  function syncType() {
    const cartorio = type.value === editingType && editingFlow !== ''
      ? editingFlow === 'cartorio'
      : isCartorio(type.value);
    const optional = isAdminType(type.value);
    meanWrap.hidden = !cartorio;
    mean.required = cartorio;
    process.required = !optional;
    processOptional.hidden = !optional;
    const persistedFlow = type.value === editingType && editingFlow !== '';
    flowNote.textContent = !type.value ? 'Selecione o tipo para ver o fluxo aplicado.' : cartorio
      ? (persistedFlow ? 'Este ofício mantém o fluxo salvo: Envio → Juntada do termo → Concluído.' : 'Exceção configurada: o ofício seguirá Envio → Juntada do termo → Concluído.')
      : (persistedFlow ? 'Este ofício mantém o fluxo CCM salvo.' : 'Fluxo padrão: CCM. O cadastro é concluído neste ato.');
  }
  function newForm(editing = false) {
    form.reset(); form.hidden = false; detail.hidden = true;
    document.getElementById('ofc2-id').value = '';
    editingType = ''; editingFlow = '';
    title.textContent = editing ? 'Editar ofício pendente' : 'Novo ofício';
    document.getElementById('ofc2-save').textContent = editing ? 'Salvar alterações' : 'Cadastrar';
    syncType();
  }
  document.getElementById('ofc2-new')?.addEventListener('click', event => { newForm(false); open(event.currentTarget); });
  document.getElementById('ofc2-cancel')?.addEventListener('click', close);
  closeButton.addEventListener('click', close);
  dialog.addEventListener('cancel', event => { event.preventDefault(); close(); });
  type.addEventListener('change', syncType);
  process.addEventListener('input', () => {
    const digits = process.value.replace(/\D/g, '').slice(0, 20);
    const parts = [digits.slice(0,7), digits.slice(7,9), digits.slice(9,13), digits.slice(13,14), digits.slice(14,16), digits.slice(16,20)];
    let out = parts[0]; if (digits.length > 7) out += '-' + parts[1]; if (digits.length > 9) out += '.' + parts[2];
    if (digits.length > 13) out += '.' + parts[3]; if (digits.length > 14) out += '.' + parts[4]; if (digits.length > 16) out += '.' + parts[5];
    process.value = out;
  });
  document.querySelectorAll('.ofc2-edit').forEach(button => button.addEventListener('click', () => {
    newForm(true);
    document.getElementById('ofc2-id').value = button.dataset.id || '';
    process.value = button.dataset.process === '—' ? '' : (button.dataset.process || '');
    type.value = button.dataset.type || '';
    editingType = type.value; editingFlow = button.dataset.flow || '';
    mean.value = button.dataset.mean || '';
    syncType(); open(button);
  }));
  document.querySelectorAll('.ofc2-detail').forEach(button => button.addEventListener('click', () => {
    form.hidden = true; detail.hidden = false; detail.replaceChildren(); title.textContent = 'Detalhes do ofício';
    const wrap = document.createElement('div'); wrap.className = 'ofc2-detail-card';
    for (const [label, value] of [['Número',button.dataset.number],['Tipo',button.dataset.type],['Processo',button.dataset.process],['Fluxo',button.dataset.flow],['Status',button.dataset.status],['Cadastrado em',button.dataset.created]]) {
      const item = document.createElement('div'); const key = document.createElement('b'); const text = document.createElement('span'); key.textContent = label; text.textContent = value || '—'; item.append(key,text); wrap.append(item);
    }
    if (button.dataset.processHref) { const link = document.createElement('a'); link.href = button.dataset.processHref; link.textContent = 'Abrir ficha do processo'; wrap.append(link); }
    detail.append(wrap); open(button);
  }));
  form.addEventListener('submit', async event => {
    event.preventDefault();
    if (!form.reportValidity()) return;
    const save = document.getElementById('ofc2-save'); save.disabled = true;
    const id = document.getElementById('ofc2-id').value;
    const payload = {id, numero_processo:process.value.trim(), tipo_oficio:type.value, meio_envio:mean.value};
    try {
      const response = await fetch(id ? '/api/cartorio-oficios-v2/update.php' : '/api/cartorio-oficios-v2/create.php', {
        method:'POST', headers:{'Content-Type':'application/json'}, credentials:'same-origin', body:JSON.stringify(payload)
      });
      const data = await response.json();
      if (!response.ok) throw new Error(data.error || 'Não foi possível salvar o ofício.');
      showToast({type:'success', message:id ? 'Ofício atualizado.' : `Ofício ${data.numero_oficio || ''} cadastrado.`});
      setTimeout(() => location.reload(), 450);
    } catch (error) {
      showToast({type:'error', title:'Erro', message:error.message || 'Não foi possível salvar o ofício.'});
    } finally { save.disabled = false; }
  });
  document.querySelectorAll('.ofc2-complete').forEach(button => button.addEventListener('click', async () => {
    if (!window.confirm('Confirmar a conclusão desta etapa?')) return;
    button.disabled = true;
    try {
      const response = await fetch('/api/cartorio-oficios/concluir-subtarefa.php', {method:'POST',headers:{'Content-Type':'application/json'},credentials:'same-origin',body:JSON.stringify({subtarefa_id:button.dataset.taskId})});
      const data = await response.json(); if (!response.ok || !data.success) throw new Error(data.error || 'Não foi possível concluir a etapa.');
      location.reload();
    } catch (error) { showToast({type:'error',title:'Erro',message:error.message || 'Não foi possível concluir a etapa.'}); button.disabled=false; }
  }));
})();
