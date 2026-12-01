(() => {
  'use strict';
  const form = document.getElementById('ofc2-flows-form');
  if (!form) return;
  form.addEventListener('submit', async event => {
    event.preventDefault();
    if (form.dataset.canEdit !== '1') return;
    const button = form.querySelector('button[type="submit"]');
    button.disabled = true;
    try {
      const response = await fetch('/api/cartorio-oficios-v2/fluxos.php', {
        method: 'POST', headers: {'Content-Type':'application/json'},
        body: JSON.stringify({excecoes: [...form.querySelectorAll('input[name="excecoes[]"]:checked')].map(input => input.value)})
      });
      const data = await response.json();
      if (!response.ok) throw new Error(data.error || 'Não foi possível salvar a configuração.');
      showToast({type:'success', message:'Exceções de fluxo salvas.'});
    } catch (error) {
      showToast({type:'error', title:'Erro', message:error.message || 'Não foi possível salvar a configuração.'});
    } finally { button.disabled = false; }
  });
})();
