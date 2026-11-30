(() => {
  if (parent === window) return;
  const cancel = document.getElementById('voltar-btn');
  for (const button of [cancel]) {
    button?.addEventListener('click', event => {
      event.preventDefault();
      event.stopImmediatePropagation();
      parent.postMessage({type:'ce-piloto-close'},location.origin);
    }, true);
  }
  if (document.querySelector('[data-ce-rule-saved]')) parent.postMessage({type:'ce-piloto-saved'},location.origin);
})();
