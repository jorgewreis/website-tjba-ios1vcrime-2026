<?php
declare(strict_types=1);

/**
 * Página de entrada no modelo do Fokus: foto de fundo e um cartão de vidro roxo à direita (decisão de 10/12/2026).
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
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#2b1544">
    <title><?php echo $_h($pageTitle); ?></title>
    <link rel="stylesheet" href="/assets/css/shared/toast.css">
    <link rel="stylesheet" href="/assets/css/shared/entrada-vidro.css?v=<?php echo (int) (@filemtime($_cssEntrada) ?: time()); ?>">
    <link rel="icon" type="image/x-icon" href="/assets/img/favicon.ico">
    <script>
        // A abertura animada roda só na primeira visita da sessão e nunca com movimento reduzido.
        (function () {
            try {
                var reduzido = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
                if (reduzido || window.sessionStorage.getItem('entradaAbertura') === '1') return;
                window.sessionStorage.setItem('entradaAbertura', '1');
                document.documentElement.classList.add('entrada--abertura');
            } catch (e) { /* sem sessionStorage: abre direto no estado final */ }
        })();
    </script>
</head>
<body class="entrada">
    <div class="entrada__fundo" aria-hidden="true"></div>
    <div class="entrada__veu" aria-hidden="true"></div>
    <div class="entrada__embacado" aria-hidden="true"></div>
    <div class="entrada__abertura" aria-hidden="true">
        <span class="entrada__abertura-logo">F</span>
        <p class="entrada__abertura-nome">Fokus Cloud</p>
        <p class="entrada__abertura-lema">Gestão para a Justiça</p>
    </div>
    <main class="entrada__cena">
        <section class="entrada__cartao" id="entrada-cartao" aria-labelledby="entrada-titulo">
            <header class="entrada__marca">
                <span class="entrada__selo" aria-hidden="true">1ª</span>
                <span class="entrada__nome">Primeira Vara Criminal<small>Comarca de Ilhéus</small></span>
            </header>

            <?php if ($_leftBannerInfo !== null): ?>
                <p class="entrada__aviso" role="note"><?php echo $_h($_leftBannerInfo); ?></p>
            <?php endif; ?>

            <p class="entrada__sobretitulo">Sistema de Gestão</p>
            <h1 class="entrada__titulo" id="entrada-titulo">Bem-vindo de volta.</h1>

            <?php if ($_cloudLigado): ?>
                <p class="entrada__texto">Servidores e magistrados entram com a conta do Fokus Cloud, com verificação em duas etapas.</p>
                <a class="entrada__botao" id="entrada-cloud" href="/oidc_start.php">Entrar com Fokus Cloud <span aria-hidden="true">→</span></a>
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

    <footer class="entrada__rodape">
        <strong>Rua Dr. Hygino Filho, bloco C, 1º andar, sala 132 · Jardim Atlântico, Ilhéus/BA</strong>
        <span>Tel. 73 3234-3428 · WhatsApp 71 99610-8241 · ilheus1vcriminal@tjba.jus.br</span>
        <span class="entrada__versao">Uma solução da Fokus Cloud para a Justiça · Versão <?php echo $_h($_siteVersion); ?> · Atualizado em <?php echo $_h($_siteUpdatedAtLabel); ?></span>
    </footer>

    <div id="toast-container" class="toast-container" aria-live="polite"></div>

    <script src="/assets/js/shared/toast.js" defer></script>
    <script>
        (function () {
            var cartao = document.getElementById('entrada-cartao');
            var formulario = document.getElementById('login-iframe');
            var cloud = document.getElementById('entrada-cloud');

            // O cartão sai pela direita antes de deixar a página, e volta se a saída não acontecer.
            function sair(destino, substituir) {
                cartao.classList.add('is-saindo');
                var reduzido = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
                window.setTimeout(function () {
                    if (substituir) window.location.replace(destino); else window.location.href = destino;
                    window.setTimeout(function () { cartao.classList.remove('is-saindo'); }, 4000);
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
