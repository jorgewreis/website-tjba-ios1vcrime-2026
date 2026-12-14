<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../../config/security.php';
require_once __DIR__ . '/../../../app/helpers/bootstrap.php';

if (Security::isAuthenticated()) {
    header('Location: /home.php');
    exit;
}

$csrfToken = Security::generateCSRFToken();

// Versão transparente, usada dentro do cartão de vidro da página de entrada (index.php).
$_visualVidro = ($_GET['visual'] ?? '') === 'vidro';
$_vidroPrincipal = $_visualVidro && ($_GET['cloud'] ?? '') !== '1';

// Verifica se o banco de dados está acessível
$_sistemaOnline = false;
try {
    Conection::getInstance()->getConnection();
    $_sistemaOnline = true;
} catch (Throwable $_e) {
    error_log('login-form DB check: ' . $_e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login</title>

    <link rel="stylesheet" href="/assets/css/shared/reset.css">
    <link rel="stylesheet" href="/assets/css/shared/color.css">
    <link rel="stylesheet" href="/assets/css/shared/form.css">
    <link rel="stylesheet" href="/assets/css/shared/table.css">
    <link rel="stylesheet" href="/assets/css/shared/layout.css">
    <link rel="stylesheet" href="/assets/css/shared/login.css?v=<?php echo (int) (@filemtime(dirname(__DIR__, 2) . '/assets/css/shared/login.css') ?: time()); ?>">

    <link rel="stylesheet" href="https://cdn-uicons.flaticon.com/3.0.0/uicons-regular-straight/css/uicons-regular-straight.css">

    <script>
        (function() {
            var name = 'tjba_1vcrime_theme';
            var i = document.cookie.indexOf(name + '=');
            if (i === -1) return;
            i += name.length + 1;
            var end = document.cookie.indexOf(';', i);
            var t = decodeURIComponent((end === -1 ? document.cookie.slice(i) : document.cookie.slice(i, end)).trim());
            if (t === 'claro' || t === 'escuro' || t === 'auto') document.documentElement.setAttribute('data-theme', t);
        })();
    </script>

    <?php if ($_visualVidro): ?>
    <link rel="stylesheet" href="/assets/css/shared/login-form-vidro.css?v=<?php echo (int) (@filemtime(dirname(__DIR__, 2) . '/assets/css/shared/login-form-vidro.css') ?: time()); ?>">
    <?php endif; ?>
    <style>
        html, body {
            margin: 0;
            padding: 0;
            width: 100%;
            height: 100%;
            background-color: var(--color-background-elevated);
            overflow-x: hidden;
            overflow-y: auto;
        }
    </style>
</head>
<body class="login-form-page<?php echo $_visualVidro ? ' login-form-page--vidro' : ''; ?><?php echo $_vidroPrincipal ? ' login-form-page--principal' : ''; ?>">

    <div class="title-page" style="margin-top: 30px;">
        <?php if ($_sistemaOnline): ?>
            <span class="title">Bem vindo</span>
            <span class="info-title">Sistema online: porque filas são coisa do passado</span>
        <?php else: ?>
            <span class="title" style="color: var(--color-danger);">Ops...</span>
            <span class="info-title">Sistema offline no momento. Enquanto isso, as filas agradecem.</span>
        <?php endif; ?>
    </div>

    <form class="form-login" id="loginForm" <?php if (!$_sistemaOnline): ?>aria-disabled="true"<?php endif; ?>>
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
        <?php if ($_visualVidro): ?>
        <?php /* Unidade escolhida na entrada (14/12/2026). Só apresentação por ora: a escolha não é enviada ao login.
                 O botão de estudantes aparece depois de escolher uma unidade com o módulo de audiências.
                 Este é o endereço da Vara (ios1vcrime), então a unidade já vem marcada; no Cloud o select abre sem seleção. */ ?>
        <div class="display-flex row row-full justify-start align-center padding-x-lg padding-y-md">
            <div class="col">
                <label for="unidade">Unidade</label>
                <select id="unidade" class="width-500" autocomplete="off">
                    <option value="">Selecione a unidade</option>
                    <option value="primeira-vara-crime-ilheus" data-modulos="audiencias" selected>Primeira Vara Crime de Ilhéus</option>
                </select>
            </div>
        </div>
        <?php endif; ?>

        <div class="display-flex row row-full justify-start align-center padding-x-lg padding-y-md">
            <div class="col">
                <label for="cpf">Login (CPF)</label>
                <input class="width-500" type="text" id="cpf" name="cpf" required>
            </div>
        </div>

        <div class="display-flex row row-full justify-start align-center padding-x-lg padding-y-md">
            <div class="col">
                <label for="senha">Senha</label>
                <input class="width-400" type="password" id="senha" name="senha" required>
            </div>
        </div>

        <div class="display-flex row row-full justify-between align-center padding-x-sm">
            <div class="col">
                <label class="checkbox-label">
                    <input type="checkbox" id="lembrarUsuario" name="lembrar" value="1">
                    <span>Lembrar-me</span>
                </label>
            </div>
            <div class="col">
                <label class="link-login">
                    <button type="button" class="link-like" data-nav-href="/recupera_senha.php">Esqueceu a senha?</button>
                </label>
            </div>
        </div>

        <div class="display-flex row row-full justify-start align-center padding-x-lg padding-y-md">
            <select id="themeSelect" class="width-400 height-sm white" title="Preferência de tema">
                <option value="claro" selected>Tema claro</option>
                <option value="auto">Tema automático</option>
                <option value="escuro">Tema escuro</option>
            </select>
        </div>

        <div class="display-flex row row-full justify-start align-center padding-x-lg padding-y-md border-bottom">
            <button class="btn btn-primary width-300" type="submit">Entrar</button>
        </div>

        <div class="display-flex row row-full justify-start align-center">
            <div class="alert-heading danger" id="alert-login">
                <div class="alert-header">
                    <span class="text">Erro</span>
                    <i class="fi fi-rs-cross"></i>
                </div>
                <span class="alert-text" id="erro"></span>
            </div>
        </div>

        <?php /* Na entrada (vidro) o botão fica escondido até escolher uma unidade com o módulo de audiências
                 (regra de 14/12/2026, que substitui a de 10/12). Fora da entrada, aparece sempre. */ ?>
        <div class="display-flex row row-full justify-start align-center padding-x-lg padding-y-md" id="cadastroEstudantes"<?php echo $_visualVidro ? ' hidden' : ''; ?>>
            <div class="col">
                <button type="button" class="btn btn-primary-outline" data-nav-href="/cadastro_estudantes.php">Cadastro de estudantes</button>
                <label>Estudantes de Direito devem se cadastrar para acompanhamento de audiências.</label>
            </div>
        </div>
    </form>

    <script src="/assets/js/shared/navigate-buttons-iframe.js" defer></script>
    <script src="/assets/js/shared/cpf.js" defer></script>
    <script src="/assets/js/shared/prefs.js" defer></script>
    <script src="/assets/js/shared/toast-helper.js" defer></script>
    <script defer>
        // Shim para compatibilidade com libs que usam App.Toast
        window.App = window.App || {};
        App.Toast = { show: function(opts) { showToast(opts); } };

        document.addEventListener('DOMContentLoaded', async function () {
            const cpfInput   = document.querySelector('#cpf');
            const senhaInput = document.querySelector('#senha');
            const alertBox   = document.querySelector('#alert-login');
            const themeSelect = document.querySelector('#themeSelect');
            const lembrarCheck = document.querySelector('#lembrarUsuario');

            cpfInput?.addEventListener('click', function () {
                if (cpfInput) cpfInput.value = '';
                if (senhaInput) senhaInput.value = '';
                if (alertBox) alertBox.style.display = 'none';
            });

            senhaInput?.addEventListener('click', function () {
                if (senhaInput) senhaInput.value = '';
                if (alertBox) alertBox.style.display = 'none';
            });

            if (App.Prefs) {
                App.Prefs.applyThemeFromCookie();
                const savedCpf = App.Prefs.getRememberCpf();
                if (savedCpf && cpfInput) {
                    cpfInput.value = savedCpf;
                    if (lembrarCheck) lembrarCheck.checked = true;
                }
                const savedTheme = App.Prefs.getTheme();
                if (savedTheme && themeSelect) themeSelect.value = savedTheme;
                themeSelect?.addEventListener('change', function () {
                    App.Prefs.setTheme(themeSelect.value);
                    App.Prefs.applyTheme();
                    // Sincronizar tema no parent também
                    if (window.parent !== window) {
                        window.parent.postMessage({ type: 'APP_THEME', theme: themeSelect.value }, '*');
                    }
                });
            }

            // Cadastro de estudantes: na entrada, só depois de escolher uma unidade com o módulo de audiências.
            const unidadeSelect = document.getElementById('unidade');
            const estudantesBox = document.getElementById('cadastroEstudantes');
            if (unidadeSelect && estudantesBox) {
                const sincronizarEstudantes = function () {
                    const opcao = unidadeSelect.selectedOptions[0];
                    const modulos = opcao && opcao.value ? (opcao.dataset.modulos || '').split(/[\s,]+/) : [];
                    estudantesBox.hidden = modulos.indexOf('audiencias') === -1;
                };
                unidadeSelect.addEventListener('change', sincronizarEstudantes);
                sincronizarEstudantes();
            }

            await App.CPF.init('#cpf');

            const form = document.getElementById('loginForm');
            form.addEventListener('submit', async function (e) {
                e.preventDefault();
                const erroElement = document.getElementById('erro');
                if (alertBox) alertBox.style.display = 'none';

                const formData = new FormData(form);
                const btn = form.querySelector('button[type="submit"]');
                const originalText = btn ? btn.textContent : '';

                try {
                    if (btn) { btn.disabled = true; btn.textContent = 'Entrando...'; }

                    const response = await fetch('/login.php', {
                        method: 'POST',
                        body: formData,
                        credentials: 'include'
                    });
                    const result = await response.json();

                    if (response.ok && result && result.success === true) {
                        if (App.Prefs) {
                            const cpfVal = (formData.get('cpf') || '').replace(/\D/g, '');
                            if (lembrarCheck && lembrarCheck.checked && cpfVal.length === 11) {
                                App.Prefs.setRememberCpf(cpfInput.value.trim());
                            } else {
                                App.Prefs.clearRememberCpf();
                            }
                        }
                        // Navegar a janela principal para home
                        var dest = '/home.php';
                        if (window.parent !== window) {
                            window.parent.location.replace(dest);
                        } else {
                            window.location.replace(dest);
                        }
                        return;
                    }

                    const message = (result && result.message) ? result.message : 'Erro ao entrar.';
                    showToast({ type: 'error', title: 'Erro', message: message });
                    if (erroElement) erroElement.textContent = message;
                    if (alertBox) alertBox.style.display = 'flex';

                } catch (err) {
                    const msg = 'Erro de conexão. Tente novamente mais tarde.';
                    showToast({ type: 'error', title: 'Erro', message: msg });
                    if (erroElement) erroElement.textContent = msg;
                    if (alertBox) alertBox.style.display = 'flex';
                } finally {
                    if (btn) { btn.disabled = false; btn.textContent = originalText; }
                }
            });
        });
    </script>

    <?php if ($_visualVidro): ?>
    <script>
        // Informa a altura do formulário à página de entrada, que ajusta o iframe sem barra de rolagem.
        (function () {
            if (window.parent === window) return;
            function avisar() {
                var form = document.getElementById('loginForm');
                var altura = form ? form.getBoundingClientRect().bottom + window.scrollY + 4 : document.body.scrollHeight;
                window.parent.postMessage({ type: 'APP_FORM_HEIGHT', height: altura }, window.location.origin);
            }
            window.addEventListener('load', avisar);
            // A página de fora avisa o sistema escolhido (Law ou Lead) para o formulário trocar de cores.
            window.addEventListener('message', function (e) {
                if (e.origin !== window.location.origin || e.source !== window.parent) return;
                if (!e.data || e.data.type !== 'APP_SISTEMA') return;
                document.documentElement.classList.toggle('sistema-lead', e.data.sistema === 'lead');
            });
            try { if (window.localStorage.getItem('entradaSistema') === 'lead') document.documentElement.classList.add('sistema-lead'); } catch (e) { /* sem armazenamento */ }
            if (window.ResizeObserver) new ResizeObserver(avisar).observe(document.body);
        })();
    </script>
    <?php endif; ?>

    <?php if (!$_sistemaOnline): ?>
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            var form = document.getElementById('loginForm');
            if (!form) return;
            // Desabilita todos os campos e o botão de submit
            form.querySelectorAll('input, select, button[type="submit"]').forEach(function (el) {
                el.disabled = true;
            });
            // Substitui o botão de entrar por aviso
            var btn = form.querySelector('button[type="submit"]');
            if (btn) btn.textContent = 'Sistema indisponível';
        });
    </script>
    <?php endif; ?>

</body>
</html>
