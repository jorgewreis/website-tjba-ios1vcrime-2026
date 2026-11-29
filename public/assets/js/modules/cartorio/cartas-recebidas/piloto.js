(() => {
  'use strict';

  const layer = document.getElementById('cr-layer');
  const panel = document.getElementById('cr-panel');
  const content = document.getElementById('cr-panel-content');
  const title = document.getElementById('cr-panel-title');
  const closeButton = panel?.querySelector('[data-cr-close]');
  const feedback = document.getElementById('cr-feedback');
  if (!layer || !panel || !content || !title || !closeButton || !feedback) return;

  let trigger = null;
  let frame = null;
  let dirty = false;
  let successful = false;
  let busy = false;
  let timer = 0;
  let deleteConfirmation = null;
  const scrollKey = 'cr-list-scroll-on-close';

  function notify(message) {
    feedback.textContent = message;
    feedback.hidden = false;
    window.clearTimeout(timer);
    timer = window.setTimeout(() => { feedback.hidden = true; }, 4200);
  }

  function listAddress(url) {
    const normalized = new URL(url, location.href);
    normalized.searchParams.delete('cr_ok');
    return normalized.pathname + normalized.search;
  }

  function saveScroll() {
    try { sessionStorage.setItem(scrollKey, JSON.stringify([listAddress(location.href), window.scrollY])); }
    catch (_) { /* O painel continua utilizável sem armazenamento da sessão. */ }
  }

  function restoreScroll() {
    try {
      const saved = JSON.parse(sessionStorage.getItem(scrollKey) || 'null');
      if (!Array.isArray(saved) || saved[0] !== listAddress(location.href)) return;
      sessionStorage.removeItem(scrollKey);
      window.requestAnimationFrame(() => window.scrollTo(0, Number(saved[1]) || 0));
    } catch (_) { /* A navegação permanece funcional se sessionStorage estiver indisponível. */ }
  }

  function framePage() {
    try { return frame ? new URL(frame.contentWindow.location.href).searchParams.get('page') : null; }
    catch (_) { return null; }
  }

  function finishForm(message) {
    successful = true;
    dirty = false;
    closePanel(true, message);
  }

  function closePanel(refresh, message) {
    if (panel.hidden) return;
    if (dirty && !successful && !window.confirm('Descartar as alterações não salvas?')) return;
    panel.hidden = true;
    if (layer.open) layer.close();
    content.replaceChildren();
    frame = null;
    dirty = false;
    successful = false;
    if (trigger?.isConnected) trigger.focus({ preventScroll: true });
    if (refresh) {
      saveScroll();
      const next = new URL(location.href);
      next.searchParams.set('cr_ok', message || 'operacao');
      location.replace(next);
    }
  }

  function openPanel(label, source, node) {
    const menu = source.closest('.ce-dropdown');
    if (!panel.contains(source)) trigger = menu?.querySelector('summary') || source;
    if (menu) menu.open = false;
    title.textContent = label;
    content.replaceChildren(node);
    panel.hidden = false;
    frame = node instanceof HTMLIFrameElement ? node : null;
    dirty = false;
    successful = false;
    if (!layer.open) layer.showModal();
    closeButton.focus({ preventScroll: true });
  }

  function openFrame(link) {
    const iframe = document.createElement('iframe');
    iframe.title = link.dataset.title || 'Formulário de carta recebida';
    const address = new URL(link.href, location.href);
    address.searchParams.set('piloto', '1');
    address.searchParams.set('embed', '1');
    iframe.src = address.toString();
    iframe.addEventListener('load', () => {
      if (iframe !== frame) return;
      const documentInFrame = iframe.contentDocument;
      if (!documentInFrame) return;
      documentInFrame.addEventListener('input', markDirty, true);
      documentInFrame.addEventListener('change', markDirty, true);
      documentInFrame.addEventListener('keydown', event => {
        if (event.key === 'Escape' && !event.defaultPrevented) closePanel(false);
      });
    });
    openPanel(link.dataset.title || 'Carta recebida', link, iframe);
  }

  function markDirty(event) {
    if (event.target.matches('input:not([type=hidden]),select,textarea')) dirty = true;
  }

  function switchTab(button) {
    const root = button.closest('.cr-detail');
    if (!root) return;
    for (const tab of root.querySelectorAll('[data-cr-tab]')) {
      const active = tab === button;
      tab.setAttribute('aria-selected', String(active));
      tab.tabIndex = active ? 0 : -1;
      const target = root.querySelector('#' + CSS.escape(tab.getAttribute('aria-controls')));
      if (target) target.hidden = !active;
    }
  }

  const actions = {
    continuar: {
      url: '/api/cartorio-cartas-recebidas/avancar.php',
      payload: id => ({ carta_id: id }),
      success: data => data.success === true,
      message: 'Carta recebida movimentada com sucesso.'
    },
    reiniciar: {
      url: '/api/cartorio-cartas/reiniciar.php',
      payload: id => ({ carta_id: id, modulo: 'recebidas' }),
      success: data => data.success === true,
      confirm: 'Reiniciar esta carta e voltar para Aguardando cumprimento?',
      message: 'Etapas reiniciadas.'
    },
    cancelar: {
      url: '/api/cartorio-cartas-recebidas/cancel.php',
      payload: id => ({ id }),
      success: data => data.success === true,
      confirm: 'Cancelar esta carta? O registro será mantido.',
      message: 'Carta recebida cancelada.'
    },
    excluir: {
      url: '/api/cartorio-cartas-recebidas/delete.php',
      payload: id => ({ id }),
      success: data => data.deleted === true,
      message: 'Carta recebida excluída.'
    }
  };

  async function runAction(button) {
    const actionName = button.dataset.crAction;
    const action = actions[actionName];
    const id = String(button.dataset.id || '').trim();
    if (!action || !id || busy || button.disabled) return;

    if (actionName === 'excluir') {
      const now = Date.now();
      if (!deleteConfirmation || deleteConfirmation.id !== id || deleteConfirmation.expires < now) {
        deleteConfirmation = { id, expires: now + 5000 };
        notify('Clique novamente em até 5 segundos para confirmar a exclusão definitiva.');
        return;
      }
      deleteConfirmation = null;
    }
    if (action.confirm && !window.confirm(action.confirm)) return;

    busy = true;
    button.disabled = true;
    try {
      const response = await fetch(action.url, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(action.payload(id))
      });
      const data = await response.json();
      if (!response.ok || !action.success(data)) throw new Error(data.error || 'Não foi possível concluir a ação.');
      const next = new URL(location.href);
      next.searchParams.set('cr_ok', actionName);
      location.replace(next);
    } catch (error) {
      notify(error.message || 'Não foi possível concluir a ação.');
      busy = false;
      button.disabled = false;
    }
  }

  document.addEventListener('click', async event => {
    const target = event.target.closest('a,button,summary');
    document.querySelectorAll(':is(.ce-dropdown,.ce-process-indicators)[open]').forEach(menu => {
      if (!menu.contains(event.target)) menu.open = false;
    });
    if (!target) return;
    if (target.matches('[data-cr-frame]')) { event.preventDefault(); openFrame(target); }
    else if (target.matches('[data-cr-close]')) closePanel(false);
    else if (target.matches('[data-cr-print]')) window.print();
    else if (target.matches('[data-cr-details]')) {
      const template = document.getElementById(target.dataset.crDetails);
      if (template instanceof HTMLTemplateElement) openPanel('Detalhes da carta recebida', target, template.content.cloneNode(true));
    } else if (target.matches('[data-cr-tab]')) switchTab(target);
    else if (target.matches('[data-cr-action]')) await runAction(target);
    else if (target.matches('[data-cr-copy]')) {
      try {
        await navigator.clipboard.writeText(target.dataset.crCopy || '');
        notify('Número do processo copiado.');
      } catch (_) { notify('Não foi possível copiar o número.'); }
    }
  });

  document.addEventListener('keydown', event => {
    if (event.key === 'Escape' && panel && !panel.hidden) { event.preventDefault(); closePanel(false); }
    if (!event.target.matches('[data-cr-tab]') || !['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
    const root = event.target.closest('.cr-detail');
    const tabs = root ? [...root.querySelectorAll('[data-cr-tab]')] : [];
    const index = tabs.indexOf(event.target);
    if (index < 0) return;
    const nextIndex = event.key === 'Home' ? 0 : event.key === 'End' ? tabs.length - 1 : (index + (event.key === 'ArrowRight' ? 1 : -1) + tabs.length) % tabs.length;
    event.preventDefault();
    switchTab(tabs[nextIndex]);
    tabs[nextIndex].focus();
  });

  layer.addEventListener('cancel', event => { event.preventDefault(); closePanel(false); });
  let pressedOutside = false;
  layer.addEventListener('pointerdown', event => { pressedOutside = event.target === layer; });
  layer.addEventListener('click', event => {
    if (pressedOutside && event.target === layer) closePanel(false);
    pressedOutside = false;
  });

  window.addEventListener('message', event => {
    if (event.origin !== location.origin || !frame || event.source !== frame.contentWindow) return;
    const page = framePage();
    if (event.data?.type === 'cr-piloto-close') closePanel(false);
    if (page === 'cartasrecebidascreate' && event.data?.type === 'cr-piloto-created') finishForm('cadastro');
    if (page === 'cartasrecebidasedit' && event.data?.type === 'cr-piloto-updated') finishForm('edicao');
    if (page === 'cartasrecebidasedit' && event.data?.type === 'cr-piloto-action-completed') finishForm('operacao');
  });

  const stageTimers = [...document.querySelectorAll('[data-cr-stage-seconds]')];
  if (stageTimers.length) {
    const start = performance.now();
    window.setInterval(() => {
      const elapsed = Math.floor((performance.now() - start) / 1000);
      for (const node of stageTimers) {
        const minutes = Math.floor((Number(node.dataset.crStageSeconds) + elapsed) / 60);
        const hours = Math.floor(minutes / 60);
        const days = Math.floor(hours / 24);
        const months = Math.floor(days / 30);
        node.textContent = months > 0 ? months + (months === 1 ? 'mês' : 'meses') : days > 0 ? days + 'd' : hours > 0 ? hours + 'h' : minutes > 0 ? minutes + 'min' : '<1min';
      }
    }, 15000);
  }

  const collapsedForPrint = new Set();
  window.addEventListener('beforeprint', () => document.querySelectorAll('.ce-group:not([open])').forEach(group => { collapsedForPrint.add(group); group.open = true; }));
  window.addEventListener('afterprint', () => { collapsedForPrint.forEach(group => { group.open = false; }); collapsedForPrint.clear(); });

  restoreScroll();
  if (window.App?.Page && typeof App.Page.flushPostReloadToast === 'function') {
    App.Page.flushPostReloadToast('cartorio.postReloadToast');
  }
  const url = new URL(location.href);
  if (url.searchParams.has('cr_ok')) {
    const messages = { cadastro: 'Carta recebida cadastrada.', edicao: 'Alterações salvas.', salvar: 'Alterações salvas.', operacao: 'Carta recebida atualizada.', continuar: 'Etapa concluída.', reiniciar: 'Etapas reiniciadas.', cancelar: 'Carta recebida cancelada.', excluir: 'Carta recebida excluída.' };
    notify(messages[url.searchParams.get('cr_ok')] || 'Operação concluída.');
    url.searchParams.delete('cr_ok');
    history.replaceState(null, '', url);
  }
})();
