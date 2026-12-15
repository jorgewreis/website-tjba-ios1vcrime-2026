/**
 * Ponte entre os formulários (login, recuperar senha, cadastro de estudantes) e a moldura de vidro da página
 * de entrada (_layout_entrada_vidro.php). Só é carregado com ?visual=vidro, dentro de um iframe do mesmo site.
 *
 * - informa a altura do formulário (APP_FORM_HEIGHT) para o cartão crescer sem barra de rolagem;
 * - recebe o sistema escolhido (APP_SISTEMA) para trocar as cores entre Law e Lead;
 * - qualquer elemento com data-cartao="login|recupera|cadastro" pede à moldura para trocar de cartão
 *   (APP_CARTAO), no lugar de navegar para outra página;
 * - expõe window.entradaIrParaCartao(nome) para os formulários voltarem ao login depois de concluir.
 */
(function () {
    if (window.parent === window) return;
    var origem = window.location.origin;

    function avisar() {
        // Com o cartão fora de cena o iframe pode medir zero: não mande uma altura inútil.
        if (!window.innerWidth) return;
        var form = document.querySelector('.form-login');
        var altura = form ? form.getBoundingClientRect().bottom + window.scrollY + 4 : document.body.scrollHeight;
        if (altura > 8) window.parent.postMessage({ type: 'APP_FORM_HEIGHT', height: altura }, origem);
    }

    window.entradaIrParaCartao = function (cartao) {
        window.parent.postMessage({ type: 'APP_CARTAO', cartao: cartao }, origem);
    };

    // Links que abrem em outra aba (ex.: termos da LGPD) seguem funcionando sem o navigate-buttons-iframe.js.
    document.addEventListener('click', function (e) {
        var link = e.target.closest('[data-nav-target="_blank"][data-nav-href]');
        if (!link || link.disabled) return;
        var href = String(link.getAttribute('data-nav-href') || '').trim();
        if (href === '' || href === '#') return;
        e.preventDefault();
        window.open(href, '_blank', 'noopener,noreferrer');
    });

    document.addEventListener('click', function (e) {
        var el = e.target.closest('[data-cartao]');
        if (!el || el.disabled) return;
        e.preventDefault();
        window.entradaIrParaCartao(String(el.getAttribute('data-cartao') || ''));
    });

    window.addEventListener('message', function (e) {
        if (e.origin !== origem || e.source !== window.parent) return;
        if (!e.data || e.data.type !== 'APP_SISTEMA') return;
        document.documentElement.classList.toggle('sistema-lead', e.data.sistema === 'lead');
    });

    try { if (window.localStorage.getItem('entradaSistema') === 'lead') document.documentElement.classList.add('sistema-lead'); } catch (e) { /* sem armazenamento */ }
    window.addEventListener('load', avisar);
    if (window.ResizeObserver) new ResizeObserver(avisar).observe(document.body);
})();
