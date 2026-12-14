<?php
declare(strict_types=1);

/**
 * Página de entrada no modelo do Fokus: foto de fundo e um cartão de vidro roxo à direita (decisão de 10/12/2026).
 * Neutra por decisão de 10/12/2026: nenhum dado de unidade ou sistema aparece antes de o usuário escolher
 * o sistema e a unidade (nome, endereço e avisos da Vara ficam fora desta página).
 * Incluída por _layout_login.php quando $layoutVisual === 'vidro', depois de calcular o aviso de dia sem
 * expediente, a versão e a data de atualização. O formulário de CPF e senha continua em login-form.php,
 * no iframe #login-iframe, agora em versão transparente (?visual=vidro).
 *
 * O botão do Fokus Cloud só aparece quando o login pelo Cloud está ligado (OIDC_ENABLED=1).
 */

$_h = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
$_cloudLigado = function_exists('envValue') && envValue('OIDC_ENABLED', '') === '1';
$_cssEntrada = __DIR__ . '/assets/css/shared/entrada-vidro.css';
// Com o Cloud ligado, o botão dele é o principal e o formulário local fica como alternativa.
$_formularioSrc = $iframeSrc . ($_cloudLigado ? '&cloud=1' : '');
// O Fokus Lead não tem login local: quem escolhe o Lead segue para o login do Cloud com o sistema já marcado.
$_cloudOrigem = function_exists('envValue') ? rtrim((string) envValue('OIDC_ISSUER', ''), '/') : '';
$_leadHref = preg_match('#^https://[^/?\#]+$#', $_cloudOrigem) === 1 ? $_cloudOrigem . '/entrar?sistema=lead' : '';
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#2b1544">
    <title>Entrar | Fokus Cloud</title>
    <link rel="stylesheet" href="/assets/css/shared/toast.css">
    <link rel="stylesheet" href="/assets/css/shared/entrada-vidro.css?v=<?php echo (int) (@filemtime($_cssEntrada) ?: time()); ?>">
    <link rel="icon" type="image/x-icon" href="/assets/img/favicon.ico">
    <script>
        // A abertura animada roda em toda entrada na tela (pedido de 10/12/2026), exceto com movimento reduzido.
        (function () {
            try {
                var reduzido = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
                <?php if ($_leadHref !== ''): ?>
                if (window.localStorage.getItem('entradaSistema') === 'lead') document.documentElement.classList.add('sistema-lead');
                <?php endif; ?>
                if (reduzido) return;
                document.documentElement.classList.add('entrada--abertura');
            } catch (e) { /* sem armazenamento: abre direto no estado final */ }
        })();
    </script>
</head>
<body class="entrada">
    <div class="entrada__fundo" aria-hidden="true"></div>
    <div class="entrada__veu" aria-hidden="true"></div>
    <div class="entrada__embacado" aria-hidden="true"></div>
    <div class="entrada__abertura" aria-hidden="true">
        <p class="entrada__abertura-nome">Fokus Cloud</p>
        <p class="entrada__abertura-lema">Sistemas de Gestão Corporativa</p>
    </div>
    <main class="entrada__cena">
        <section class="entrada__cartao" id="entrada-cartao" aria-labelledby="entrada-titulo">
            <?php if ($_leadHref !== ''): ?>
            <div class="entrada__sistemas" role="radiogroup" aria-label="Sistema de acesso">
                <button type="button" role="radio" aria-checked="true" data-sistema="law">Fokus Law</button>
                <button type="button" role="radio" aria-checked="false" data-sistema="lead">Fokus Lead</button>
            </div>
            <?php else: ?>
            <div class="entrada__sistemas"><span aria-current="true">Fokus Law</span></div>
            <?php endif; ?>

            <h1 class="entrada__titulo" id="entrada-titulo">Bem-vindo de volta.</h1>

            <?php if ($_cloudLigado): ?>
                <p class="entrada__texto">Entre com a sua conta do Fokus Cloud, com verificação em duas etapas. O sistema e a unidade são escolhidos em seguida.</p>
                <a class="entrada__botao" id="entrada-cloud" href="/oidc_start.php" data-href-law="/oidc_start.php"<?php if ($_leadHref !== ''): ?> data-href-lead="<?php echo $_h($_leadHref); ?>"<?php endif; ?>>Entrar com Fokus Cloud</a>
                <p class="entrada__separador"><span>ou entre com CPF e senha</span></p>
            <?php else: ?>
                <p class="entrada__texto">Entre com o seu CPF e a sua senha.</p>
            <?php endif; ?>

            <iframe
                id="login-iframe"
                class="entrada__formulario"
                src="<?php echo $_h($_formularioSrc); ?>"
                title="Entrar com CPF e senha"
            ></iframe>

        </section>
    </main>

    <div class="entrada__nome entrada__nome--law" aria-hidden="true"><b>Fokus Law</b><span>Gestão Jurídica</span></div>
    <div class="entrada__nome entrada__nome--lead" aria-hidden="true"><b>Fokus Lead</b><span>Gestão Imobiliária</span></div>

    <?php /* Aviso de 14/12/2026 (variação 4 aprovada por Jorge): o site da Vara agora é parte do Grupo Fokus e do Fokus Law. */ ?>
    <aside class="entrada__aviso" id="entrada-aviso" role="note" aria-label="Aviso" hidden>
        <button type="button" class="entrada__aviso-fechar" id="entrada-aviso-fechar" aria-label="Fechar aviso">&times;</button>
        <span class="entrada__aviso-selo">Novidade</span>
        <strong>Bem-vindo à nova fase do site</strong>
        <p>O site da Primeira Vara Crime de Ilhéus agora faz parte do <b>Grupo Fokus</b> e do <b>Fokus Law</b>, o sistema de gestão judicial. Seu acesso continua com o mesmo CPF e senha, e as telas internas seguem funcionando como sempre, migrando aos poucos para o novo modelo.</p>
    </aside>

    <footer class="entrada__rodape">
        <span class="entrada__versao">Fokus Cloud · Versão <?php echo $_h($_siteVersion); ?> · Atualizado em <?php echo $_h($_siteUpdatedAtLabel); ?></span>
    </footer>

    <div id="toast-container" class="toast-container" aria-live="polite"></div>

    <script>
        // Aviso do Grupo Fokus: aparece junto com o nome do sistema e some de vez ao fechar neste navegador.
        (function () {
            var chave = 'avisoGrupoFokus-2026-12-14';
            var aviso = document.getElementById('entrada-aviso');
            if (!aviso) return;
            try { if (window.localStorage.getItem(chave) === '1') return; } catch (e) { /* sem armazenamento: mostra sempre */ }
            aviso.hidden = false;
            document.getElementById('entrada-aviso-fechar').addEventListener('click', function () {
                aviso.hidden = true;
                try { window.localStorage.setItem(chave, '1'); } catch (e) { /* ignora */ }
            });
        })();
    </script>

    <script src="/assets/js/shared/toast.js" defer></script>
    <script>
        (function () {
            var cartao = document.getElementById('entrada-cartao');
            var formulario = document.getElementById('login-iframe');
            var cloud = document.getElementById('entrada-cloud');
            var raiz = document.documentElement;
            var chaves = Array.prototype.slice.call(document.querySelectorAll('.entrada__sistemas [data-sistema]'));
            var reduzido = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

            // A abertura dura cerca de 3 s e os keyframes dela usam fill-mode "both", segurando o fundo em
            // "left center". Se a classe ficasse, a troca Law/Lead reiniciaria o fundo a partir do centro e ele
            // daria um pulo. Ao fim da abertura (ou na primeira troca) a classe sai e vale o estado estático,
            // idêntico ao último quadro da abertura.
            // O cartão congela no último quadro (is-trocando = animation:none) antes de a classe sair; sem isso, no
            // Lead o nome da animação de entrada mudaria e o cartão já visível reapareceria.
            function encerrarAbertura() {
                cartao.classList.add('is-trocando');
                raiz.classList.remove('entrada--abertura');
            }
            if (raiz.classList.contains('entrada--abertura')) window.setTimeout(encerrarAbertura, 3300);

            // Nome grande do sistema na foto: aparece depois que o cartão entra e some ao clicar em Entrar ou na alternância.
            var temporizadorNome = null;
            function esconderNome() { window.clearTimeout(temporizadorNome); raiz.classList.remove('nome-visivel'); }
            function mostrarNome(atraso) { window.clearTimeout(temporizadorNome); temporizadorNome = window.setTimeout(function () { raiz.classList.add('nome-visivel'); }, atraso); }
            mostrarNome(raiz.classList.contains('entrada--abertura') ? 2900 : 200);

            // Alternância Fokus Law / Fokus Lead (10/12/2026): no Lead a foto mostra o lado direito e o
            // cartão passa para a esquerda. A escolha fica guardada para a próxima visita.
            function sistemaAtual() { return raiz.classList.contains('sistema-lead') ? 'lead' : 'law'; }
            // O cartão é o mesmo nos dois sistemas: só o destino do botão do Cloud muda.
            function pintarChaves() {
                chaves.forEach(function (b) { b.setAttribute('aria-checked', String(b.getAttribute('data-sistema') === sistemaAtual())); });
                var destino = cloud && cloud.getAttribute('data-href-' + sistemaAtual());
                if (destino) cloud.setAttribute('href', destino);
                if (formulario.contentWindow) formulario.contentWindow.postMessage({ type: 'APP_SISTEMA', sistema: sistemaAtual() }, window.location.origin);
            }
            function escolher(codigo) {
                if (codigo === sistemaAtual()) return;
                var antes = cartao.getBoundingClientRect();
                esconderNome();
                mostrarNome(reduzido ? 0 : 1000);
                encerrarAbertura();
                cartao.classList.add('is-trocando');
                raiz.classList.toggle('sistema-lead', codigo === 'lead');
                pintarChaves();
                try { window.localStorage.setItem('entradaSistema', codigo); } catch (e) { /* sem armazenamento */ }
                if (reduzido || !cartao.animate) return;
                var depois = cartao.getBoundingClientRect();
                cartao.animate([{ transform: 'translate(' + (antes.left - depois.left) + 'px,' + (antes.top - depois.top) + 'px)' }, { transform: 'none' }],
                    { duration: 900, easing: 'cubic-bezier(.65,0,.25,1)' });
            }
            chaves.forEach(function (b) {
                b.addEventListener('click', function () { escolher(b.getAttribute('data-sistema')); });
                b.addEventListener('keydown', function (e) {
                    if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') return;
                    e.preventDefault();
                    var proximo = b.getAttribute('data-sistema') === 'law' ? 'lead' : 'law';
                    escolher(proximo);
                    chaves.forEach(function (x) { if (x.getAttribute('data-sistema') === proximo) x.focus(); });
                });
            });
            pintarChaves();

            // O cartão sai pela direita antes de deixar a página, e volta se a saída não acontecer.
            function sair(destino, substituir) {
                cartao.classList.add('is-saindo');
                esconderNome();
                window.setTimeout(function () {
                    if (substituir) window.location.replace(destino); else window.location.href = destino;
                    window.setTimeout(function () { cartao.classList.remove('is-saindo'); mostrarNome(200); }, 4000);
                }, reduzido ? 0 : 260);
            }

            if (cloud) {
                cloud.addEventListener('click', function (e) {
                    if (e.metaKey || e.ctrlKey || e.shiftKey || e.button !== 0) return;
                    e.preventDefault();
                    sair(cloud.getAttribute('href'), false);
                });
            }
            window.addEventListener('pageshow', function () { cartao.classList.remove('is-saindo'); });

            window.addEventListener('message', function (e) {
                // Só o próprio formulário, servido por este site, fala com a moldura.
                if (e.origin !== window.location.origin || e.source !== formulario.contentWindow) return;
                if (!e.data || typeof e.data !== 'object') return;
                var tipo = e.data.type;
                if (tipo === 'APP_TOAST') {
                    if (window.App && App.Toast && App.Toast.show) App.Toast.show(e.data.payload || {});
                    return;
                }
                if (tipo === 'APP_FORM_HEIGHT') {
                    var altura = Number(e.data.height);
                    if (isFinite(altura) && altura > 0) formulario.style.height = Math.ceil(altura) + 'px';
                    return;
                }
                if (tipo === 'APP_NAVIGATE') {
                    var href = String(e.data.href || '').trim();
                    if (href.charAt(0) === '/' && href.charAt(1) !== '/') sair(href, false);
                }
            });
        })();
    </script>
</body>
</html>
