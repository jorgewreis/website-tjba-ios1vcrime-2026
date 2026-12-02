<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../app/helpers/bootstrap.php';
require_once __DIR__ . '/../app/models/Usuario.php';
require_once __DIR__ . '/../app/helpers/Conection.php';
require_once __DIR__ . '/../app/access/AccessEvaluator.php';

// Impedir cache: a home só pode ser servida após verificação em cada request
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Cache-Control: post-check=0, pre-check=0', false);
header('Pragma: no-cache');
header('Expires: 0');
header('X-Home-Build: debug-' . gmdate('Y-m-d-His'));


// 1) Exige sessão com token e id_usuario (redireciona se não autenticado)
Security::requireAuthentication();

// 2) Validar token no banco (expiração e consistência)
$usuario = new Usuario();
$user = $usuario->validarToken($_SESSION['token']);

if (!$user) {
    Security::clearAuthenticatedSession();
    header('Location: /index.php');
    exit;
}

$userName = $_SESSION['nome'] ?? ($user['nome'] ?? '');
$userSetores = [];

$sessionUserId = trim((string) ($_SESSION['id_usuario'] ?? ($user['id_usuario'] ?? '')));
if ($sessionUserId !== '') {
    try {
        $connection = Conection::getInstance()->getConnection();
        $stmtSetores = $connection->prepare("
            SELECT s.nome
            FROM usuario_setor us
            INNER JOIN setores s ON s.id_setor = us.setor
            WHERE us.usuario = ?
        ");
        $stmtSetores->execute([$sessionUserId]);
        $userSetores = $stmtSetores->fetchAll(PDO::FETCH_COLUMN);

        if (empty($userSetores)) {
            $stmtFallback = $connection->prepare("SELECT instituicao FROM usuarios WHERE id_usuario = ? LIMIT 1");
            $stmtFallback->execute([$sessionUserId]);
            $fallbackSetor = trim((string) $stmtFallback->fetchColumn());
            if ($fallbackSetor !== '' && $fallbackSetor !== '-') {
                $userSetores = [$fallbackSetor];
            }
        }
    } catch (Throwable $e) {
        $userSetores = [];
    }
}

$userPerfisDb = [];
if ($sessionUserId !== '') {
    try {
        $userPerfisDb = $usuario->listarPerfisUsuario($sessionUserId);
    } catch (Throwable $e) {
        $userPerfisDb = [];
    }
}

require_once __DIR__ . '/../app/helpers/EffectiveAccessProfiles.php';

if ($sessionUserId !== '' && is_array($userPerfisDb)) {
    EffectiveAccessProfiles::applyDefaultOperacionalIfCumulative($userPerfisDb);
    $principal = Security::resolveDefaultSessionProfile($userPerfisDb);
    $current = trim((string) ($_SESSION['user_profile'] ?? ''));
    if ($principal !== null && $principal !== '') {
        if (strcasecmp($current, $principal) !== 0) {
            $_SESSION['user_profile'] = $principal;
        }
    } elseif ($current !== '') {
        unset($_SESSION['user_profile']);
    }
}

require_once __DIR__ . '/../app/helpers/UsuarioPerfisAutorizacao.php';

$userPerfisEfectivos = [];
$podeAlternarModoAdmin = false;
if ($sessionUserId !== '') {
    $userPerfisEfectivos = UsuarioPerfisAutorizacao::perfisDoUsuario($sessionUserId);
    $podeAlternarModoAdmin = EffectiveAccessProfiles::canOfferAdminModeToggle(is_array($userPerfisDb) ? $userPerfisDb : []);
}
$modoAdminAtivoNavbar = !$podeAlternarModoAdmin || !EffectiveAccessProfiles::isAdminSuppressed();

require_once __DIR__ . '/../app/helpers/UserAccessHelper.php';
require_once __DIR__ . '/../app/helpers/UserInitialsHelper.php';
$isUsuarioExterno = $sessionUserId !== '' && UserAccessHelper::isUsuarioExterno($userPerfisDb);
$hasPerfilEstudante = false;
foreach ($userPerfisDb as $p) {
    if (strtoupper(trim((string) $p)) === 'ESTUDANTE') {
        $hasPerfilEstudante = true;
        break;
    }
}
$defaultHomePage = $isUsuarioExterno ? 'dashboardexterno' : 'dashboard';
$dashboard2Enabled = in_array(
    strtolower((string) envValue('DASHBOARD2_ENABLED', '1')),
    ['1', 'true', 'yes', 'on'],
    true
);
$showDashboard2Link = $dashboard2Enabled
    && AccessEvaluator::canAccessPage('dashboard2', $userPerfisEfectivos);

/** Nome completo e linha de perfil/lotação para o badge do avatar (navbar). */
$userDisplayFullName = trim((string) ($userName ?? ''));
$avatarBadgePerfisLine = '';
$avatarNomeNav = '';
$avatarSobrenomeNav = '';
$userCargoNav = '';

if ($sessionUserId !== '') {
    try {
        $pdoName = Conection::getInstance()->getConnection();
        $stName = $pdoName->prepare('SELECT nome, sobrenome, cargo FROM usuarios WHERE id_usuario = ? LIMIT 1');
        $stName->execute([$sessionUserId]);
        $rowName = $stName->fetch(PDO::FETCH_ASSOC);
        if ($rowName) {
            $avatarNomeNav = trim((string) ($rowName['nome'] ?? ''));
            $avatarSobrenomeNav = trim((string) ($rowName['sobrenome'] ?? ''));
            $userCargoNav = trim((string) ($rowName['cargo'] ?? ''));
            $userDisplayFullName = trim($avatarNomeNav . ' ' . $avatarSobrenomeNav);
        }
    } catch (Throwable $e) {
        // mantém $userName
    }

    $badgeParts = [];
    foreach ($userPerfisEfectivos as $p) {
        $u = strtoupper(trim((string) $p));
        if ($u === 'DIRETORA' || $u === 'MAGISTRADA') {
            $u = 'CHEFIA';
        }
        if ($u !== '' && !in_array($u, $badgeParts, true)) {
            $badgeParts[] = $u;
        }
    }

    $suppressSetor = in_array('ADMIN', $badgeParts, true) || in_array('CHEFIA', $badgeParts, true);
    if (!$suppressSetor) {
        $needSetor = false;
        foreach (['ESTAGIARIO', 'SERVIDOR'] as $role) {
            if (in_array($role, $badgeParts, true)) {
                $needSetor = true;
                break;
            }
        }
        if ($needSetor) {
            foreach ($userSetores as $sn) {
                $nomeSetor = trim((string) $sn);
                if ($nomeSetor === '') {
                    continue;
                }
                $t = mb_strtolower($nomeSetor, 'UTF-8');
                $cod = '';
                if (strpos($t, 'gab') !== false) {
                    $cod = 'GABINETE';
                } elseif (strpos($t, 'cart') !== false) {
                    $cod = 'CARTORIO';
                } elseif (strpos($t, 'audi') !== false) {
                    $cod = 'AUDIENCIA';
                } elseif (strpos($t, 'vara') !== false) {
                    $cod = 'VARA';
                } else {
                    $cod = strtoupper(preg_replace('/\s+/u', ' ', $nomeSetor));
                }
                if ($cod !== '' && !in_array($cod, $badgeParts, true)) {
                    $badgeParts[] = $cod;
                }
            }
        }
    }

    $avatarBadgePerfisLine = implode(' | ', $badgeParts);
}

$avatarNavbarInitials = UserInitialsHelper::fromNomeSobrenome($avatarNomeNav, $avatarSobrenomeNav);
if ($avatarNavbarInitials === '—') {
    $avatarNavbarInitials = '?';
}

$avatarSummaryTitle = $userDisplayFullName;
if ($podeAlternarModoAdmin) {
    if ($avatarBadgePerfisLine !== '') {
        $avatarSummaryTitle .= ' | ' . $avatarBadgePerfisLine;
    }
} else {
    if ($userCargoNav !== '') {
        $avatarSummaryTitle .= ' | ' . $userCargoNav;
    } elseif ($avatarBadgePerfisLine !== '') {
        $avatarSummaryTitle .= ' | ' . $avatarBadgePerfisLine;
    }
}

/** Texto exibido na navbar quando não há alternância Admin/Operacional (somente cargo cadastrado, com fallback). */
$navbarCargoDisplay = '';
if ($sessionUserId !== '' && !$podeAlternarModoAdmin) {
    $navbarCargoDisplay = $userCargoNav !== '' ? $userCargoNav : ($avatarBadgePerfisLine !== '' ? $avatarBadgePerfisLine : '—');
}

$flashProfileSavedToast = null;
if (!empty($_SESSION['flash_profile_saved_toast'])) {
    $flashProfileSavedToast = (string) $_SESSION['flash_profile_saved_toast'];
    unset($_SESSION['flash_profile_saved_toast']);
}
?>

<!DOCTYPE html>
<html lang="pt-BR">
<head>  
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?php echo htmlspecialchars(Security::generateCSRFToken(), ENT_QUOTES, 'UTF-8'); ?>">
    <title>Primeira Vara Crime de Ilhéus - Sistema de Gestão</title>

    <link rel="stylesheet" href="/assets/css/shared/reset.css">
    <link rel="stylesheet" href="/assets/css/shared/color.css">
    <link rel="stylesheet" href="/assets/css/shared/layout.css?v=<?php echo hash_file('sha256', __DIR__ . '/assets/css/shared/layout.css') ?: time(); ?>">
    <link rel="stylesheet" href="/assets/css/shared/toast.css">
    <style>
        /* Navbar: avatar + resumo à esquerda (modelo model-page-home-header) */
        .navbar-nav-left {
            display: flex;
            align-items: center;
            justify-content: flex-start;
            flex: 1;
            min-width: 0;
            position: relative;
        }
        .nav-avatar-navbar-wrap {
            position: relative;
            flex-shrink: 0;
            outline: none;
        }
        .nav-new-avatar {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 65px;
            height: 64px;
            margin-left: -24px;
            border-radius: 6px 0 0 6px;
            overflow: hidden;
            background: transparent;
        }
        .nav-new-avatar .nav-new-avatar-initials {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 44px;
            height: 44px;
            font-size: 1rem;
            font-weight: 600;
            border-radius: 5px;
            box-shadow: 0 2px 6px rgba(0, 0, 0, 0.4);
            background: #170E22;
            background: linear-gradient(60deg, rgba(23, 14, 34, 1) 0%, rgba(92, 31, 145, 1) 100%);
            color: #fff;
        }
        .navbar-nav-left .layout-menu-toggle {
            position: absolute;
            left: 58px;
            top: 50%;
            transform: translateY(-50%);
            width: 40px;
            height: 40px;
            margin-right: 0;
            z-index: 2;
        }
        .navbar-nav-left .layout-menu-toggle .nav-link {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 40px;
            height: 40px;
            padding: 0;
        }
        .nav-item-user-summary {
            display: none;
            position: absolute;
            left: 25px;
            align-items: center;
            flex: 0 1 auto;
            max-width: 400px;
            margin-left: 10px;
            min-width: 0;
        }
        .user-summary-inline {
            display: flex;
            flex-direction: column;
            align-items: flex-start;
            justify-content: center;
            max-width: 400px;
            min-width: 0;
            text-align: left;
            margin-left: 10px;
        }
        .user-summary-name {
            font-weight: 600;
            font-size: 14px;
            line-height: 1.25;
            color: var(--color-text-primary);
            max-width: 400px;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
        .user-summary-roles {
            font-size: 11px;
            line-height: 1.3;
            color: var(--color-text-secondary);
            margin-top: 2px;
            max-width: 400px;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
        @media (max-width: 767px) {
            .navbar-nav-left .nav-new-avatar {
                width: 44px;
                height: 44px;
                margin-left: 0;
            }

            .navbar-nav-left .layout-menu-toggle {
                position: static;
                transform: none;
                width: 44px;
                height: 44px;
                margin-inline-start: 4px;
                padding: 0;
            }

            .navbar-nav-left .layout-menu-toggle .nav-link {
                flex: 0 0 44px;
                width: 44px;
                height: 44px;
                margin: 0;
            }
        }

        @media (min-width: 1280px) {
            .nav-item-user-summary {
                display: flex;
            }
            /* Com o resumo visível à esquerda, não exibe o popover no hover */
            .nav-avatar-navbar-wrap .avatar-popover {
                display: none !important;
            }
        }

        /* Tooltip nome/perfis em telas estreitas */
        .avatar-popover {
            position: absolute;
            inset-block-start: calc(100% + 8px);
            inset-inline-start: 0;
            inset-inline-end: auto;
            min-width: 220px;
            max-width: min(400px, 92vw);
            padding: 8px 12px;
            border-radius: 8px;
            background: var(--color-background-elevated);
            border: 1px solid var(--color-border);
            box-shadow: 0 8px 24px rgba(0, 0, 0, 0.12);
            z-index: 1100;
            opacity: 0;
            visibility: hidden;
            pointer-events: none;
            transition: opacity 0.15s ease, visibility 0.15s ease;
        }
        .nav-avatar-navbar-wrap:hover .avatar-popover,
        .nav-avatar-navbar-wrap:focus-within .avatar-popover {
            opacity: 1;
            visibility: visible;
            pointer-events: auto;
        }
        .avatar-popover-name {
            font-weight: 600;
            font-size: 12px;
            color: var(--color-text-primary);
            line-height: 1.35;
            margin-bottom: 6px;
            word-break: break-word;
        }
        .avatar-popover-roles {
            font-size: 9px;
            color: var(--color-text-secondary);
            line-height: 1.4;
            word-break: break-word;
            margin-right: 10px;
            text-transform: uppercase;
        }
        .avatar-popover-mode {
            margin-top: 10px;
            padding-top: 8px;
            border-top: 1px solid var(--color-border);
            width: 100%;
        }
        .avatar-popover-mode-label {
            display: block;
            font-size: 10px;
            font-weight: 600;
            color: var(--color-text-secondary);
            margin-bottom: 6px;
        }
        .avatar-popover-mode-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
        }
        .avatar-popover-cargo {
            margin-top: 8px;
            padding-top: 8px;
            border-top: 1px solid var(--color-border);
            font-size: 11px;
            line-height: 1.35;
            word-break: break-word;
        }
        .user-summary-cargo {
            display: block;
            margin-top: 4px;
            font-size: 11px;
            line-height: 1.3;
            max-width: 280px;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
        @media (min-width: 1280px) {
            .user-summary-cargo {
                display: inline;
                margin-top: 0;
                margin-left: 10px;
                vertical-align: baseline;
            }
        }
        .avatar-popover-roles.is-active {
            color: var(--color-primary);
            font-weight: 600;
        }
        @media (min-width: 1280px) {
            .user-summary-mode {
                display: flex;
                flex-direction: row;
                flex-wrap: wrap;   
                gap: 10px;
                align-items: center;
                justify-content: flex-start;
            }

            .user-summary-roles{
                text-transform: uppercase;
            }
            .user-summary-roles.is-active {
                font-weight: 700;
            }

            .avatar-popover .avatar-popover-mode {
                display: none;
            }
        }
    </style>

    <!-- Ícones: fi-rs-* (regular-straight), fi-br-* (bold-rounded) -->
    <link rel="stylesheet" href="https://cdn-uicons.flaticon.com/3.0.0/uicons-regular-straight/css/uicons-regular-straight.css">
    <link rel="stylesheet" href="https://cdn-uicons.flaticon.com/3.0.0/uicons-bold-rounded/css/uicons-bold-rounded.css">
    <link rel="icon" type="image/x-icon" href="/assets/img/favicon.ico">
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
</head>
<body>

    <!-- CONTEÚDO DO SITE -->
    <div class="view layout-wraper layout-wraper--home">

        <div class="layout-container">

            <nav class="layout-menu" id="layout-menu" aria-label="Menu principal">
                <div class="brand-name">
                    <button type="button" class="brand-name-link">
                        <span class="name-primary">Sistema de Gestão</span>
                        <span class="name-secondary">Primeira Vara Crime</span>
                    </button>
                    <button type="button" class="layout-menu-toggle" aria-label="Fechar menu principal">
                        <svg aria-hidden="true" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M15 6l-6 6 6 6"/></svg>
                    </button>
                </div>
                <ul class="menu-inner">
                    <li class="menu-item active">
                        <button type="button" class="menu-link" data-target="<?php echo htmlspecialchars($defaultHomePage, ENT_QUOTES, 'UTF-8'); ?>">
                            <img class="icon-menu" src="/assets/icons/House-1--Streamline-Ultimate.png" alt="">
                            <span class="text"><?php echo $isUsuarioExterno ? 'Início' : 'Dashboard'; ?></span>
                        </button>
                    </li>
                    <?php if ($showDashboard2Link): ?>
                    <li class="menu-item">
                        <button type="button" class="menu-link" data-target="dashboard2">
                            <i class="fi fi-br-layout-fluid" aria-hidden="true"></i>
                            <span class="text">Dashboard 2</span>
                        </button>
                    </li>
                    <?php endif; ?>
                </ul>
            </nav>

            <div class="layout-page">            
                <!-- NAVBAR -->
                <nav class="layout-navbar">
                    <div class="navbar-nav-left">
                        <div class="nav-avatar-navbar-wrap" tabindex="0" aria-label="Usuário logado" aria-describedby="user-summary-navbar">
                            <div class="nav-new-avatar">
                                <span class="nav-new-avatar-initials"><?php echo htmlspecialchars($avatarNavbarInitials, ENT_QUOTES, 'UTF-8'); ?></span>
                            </div>
                            <div id="avatar-profile-popover" class="avatar-popover" role="tooltip">
                                <div class="avatar-popover-name"><?php echo htmlspecialchars($userDisplayFullName !== '' ? $userDisplayFullName : 'Usuário', ENT_QUOTES, 'UTF-8'); ?></div>
                                <?php if ($podeAlternarModoAdmin): ?>
                                <div class="avatar-popover-mode" role="group" aria-label="Modo">
                                    <div class="avatar-popover-mode-actions">
                                        <button type="button" class="avatar-popover-roles<?php echo $modoAdminAtivoNavbar ? ' is-active' : ''; ?>" data-admin-mode="1" aria-pressed="<?php echo $modoAdminAtivoNavbar ? 'true' : 'false'; ?>">Admin</button>
                                        <button type="button" class="avatar-popover-roles<?php echo !$modoAdminAtivoNavbar ? ' is-active' : ''; ?>" data-admin-mode="0" aria-pressed="<?php echo !$modoAdminAtivoNavbar ? 'true' : 'false'; ?>">Operacional</button>
                                    </div>
                                </div>
                                <?php elseif ($navbarCargoDisplay !== ''): ?>
                                <div class="avatar-popover-cargo minor-info"><?php echo htmlspecialchars($navbarCargoDisplay, ENT_QUOTES, 'UTF-8'); ?></div>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="layout-menu-toggle">
                            <button type="button" class="nav-item nav-link" aria-label="Abrir menu principal" aria-controls="layout-menu" aria-expanded="false">
                                <svg aria-hidden="true" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M4 6h16M4 12h16M4 18h16"/></svg>
                            </button>
                        </div>
                        <div class="nav-item nav-item-user-summary">
                            <div class="user-summary-inline" id="user-summary-navbar" title="<?php echo htmlspecialchars($avatarSummaryTitle !== '' ? $avatarSummaryTitle : 'Usuário', ENT_QUOTES, 'UTF-8'); ?>">
                                <span class="user-summary-name"><?php echo htmlspecialchars($userDisplayFullName !== '' ? $userDisplayFullName : 'Usuário', ENT_QUOTES, 'UTF-8'); ?></span>
                                <?php if ($podeAlternarModoAdmin): ?>
                                <div class="user-summary-mode" role="group" aria-label="Modo de acesso">
                                    <button type="button" class="user-summary-roles<?php echo $modoAdminAtivoNavbar ? ' is-active' : ''; ?>" data-admin-mode="1" aria-pressed="<?php echo $modoAdminAtivoNavbar ? 'true' : 'false'; ?>">Admin</button>
                                    <button type="button" class="user-summary-roles<?php echo !$modoAdminAtivoNavbar ? ' is-active' : ''; ?>" data-admin-mode="0" aria-pressed="<?php echo !$modoAdminAtivoNavbar ? 'true' : 'false'; ?>">Operacional</button>
                                </div>
                                <?php elseif ($navbarCargoDisplay !== ''): ?>
                                <span class="user-summary-cargo minor-info" aria-label="Cargo"><?php echo htmlspecialchars($navbarCargoDisplay, ENT_QUOTES, 'UTF-8'); ?></span>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                    <div class="navbar-nav-right">
                        <ul class="navbar-nav">
                            <li class="nav-item" data-target="<?php echo htmlspecialchars($defaultHomePage, ENT_QUOTES, 'UTF-8'); ?>">
                                <button type="button" class="nav-link" aria-label="Página inicial">
                                    <i class="fi fi-br-layout-fluid"></i>
                                </button>
                            </li>
                            <li class="nav-item">
                                <button type="button" class="nav-link" id="themeToggle" tabindex="0" aria-label="Alternar tema" title="Alternar tema (claro / escuro / automático)">
                                    <i class="fi fi-rs-eclipse-alt"></i>
                                </button>
                            </li>
                            <li class="nav-item">
                                <button type="button" class="nav-link disabled" disabled aria-disabled="true">
                                    <i class="fi fi-rs-bell"></i>
                                </button>
                            </li>
                            <li class="nav-item nav-item-settings" id="nav-item-settings">
                                <button type="button" class="nav-link" id="settings-menu-trigger" aria-expanded="false" aria-haspopup="true" aria-label="Configurações e perfil">
                                    <i class="fi fi-rs-settings"></i>
                                </button>
                                <div class="settings-dropdown" id="settings-dropdown" role="menu" aria-label="Menu Perfil" hidden>
                                    <div class="settings-dropdown-inner">
                                        <div class="menu-header">
                                            <span class="menu-header-text">Perfil</span>
                                        </div>
                                        <ul class="settings-dropdown-list">
                                            <li class="menu-item">
                                                <button type="button" class="menu-link" role="menuitem" data-settings="alterar-senha">Alterar senha</button>
                                            </li>
                                            <li class="menu-item">
                                                <button type="button" class="menu-link" role="menuitem" data-settings="alterar-dados">Alterar dados pessoais</button>
                                            </li>
                                        </ul>
                                    </div>
                                </div>
                            </li>
                        </ul>
                    </div>
                </nav>
                <!-- /NAVBAR -->

                <!-- CONTENT WRAPER -->
                <div class="content-wrapper">
                    <iframe class="target-page" id="frame" data-ficha-workspace title="Área de trabalho da Vara" src="/frame.php?page=<?php echo htmlspecialchars($defaultHomePage, ENT_QUOTES, 'UTF-8'); ?>"></iframe>
                </div>
            </div>            
        </div>        

        <div class="layout-overlay"></div>
        <div class="drag-target"></div>

        <div id="toast-container" class="toast-container" aria-live="polite"></div>
    </div>

    <?php require __DIR__ . '/../app/views/internal/_processo_ficha_modal_assets.php'; ?>
    <script src="/assets/js/shared/prefs.js" defer></script>
    <script src="/assets/js/shared/toast.js" defer></script>
    <script src="/assets/js/shared/navigate-buttons.js" defer></script>
    <script src="/assets/js/shared/user-context.js" defer></script>
    <script src="/assets/js/shared/common.js?v=logout-csrf-20261114" defer></script>
    <script src="/assets/js/shared/menu.js?v=<?php echo hash_file('sha256', __DIR__ . '/assets/js/shared/menu.js') ?: time(); ?>" defer></script>

    <script>
        /** Página inicial do iframe (dashboard interno ou início externo). Alinhado ao PHP $defaultHomePage. */
        const DEFAULT_HOME_PAGE = <?php echo json_encode($defaultHomePage, JSON_UNESCAPED_UNICODE); ?>;
        const SHOW_DASHBOARD2_LINK = <?php echo json_encode($showDashboard2Link, JSON_UNESCAPED_UNICODE); ?>;
        /** Mesmo critério de app/helpers/UserAccessHelper.php — menu não deve exibir rotas internas. */
        const IS_USUARIO_EXTERNO = <?php echo json_encode($isUsuarioExterno, JSON_UNESCAPED_UNICODE); ?>;
        /** Perfil ESTUDANTE no cadastro (externo: recursos em Estudantes; ver public/frame.php). */
        const HAS_PERFIL_ESTUDANTE = <?php echo json_encode($hasPerfilEstudante, JSON_UNESCAPED_UNICODE); ?>;
        /** Consultor externo: consulta de partes (alinhado a frame.php — consultas_partes). */
        const MENU_TARGETS_CONSULTAS_EXTERNO_CONSULTOR = new Set(['consultapartes', 'instituicoespublicas']);
        /** Estudante externo: pauta e painel na seção Estudantes. */
        const MENU_TARGETS_CONSULTAS_EXTERNO_ESTUDANTE = new Set(['estudapauta', 'estudapainel']);

        /** Mesma regra de app/access/AccessEvaluator.php (recalculada no cliente após fetch de perfis). */
        const COMPOSITE_PROFILE_RE = /^(ESTAGIARIO|SERVIDOR)-(CARTORIO|GABINETE|AUDIENCIAS)$/;

        const MENU_SECTIONS = [
            {
                section: 'Cartório',
                items: [
                    { iconImage: '/assets/icons/Email-Action-Send-2--Streamline-Ultimate.png', label: 'Cartas Expedidas', target: 'cartasexpedidas' },
                    { iconImage: '/assets/icons/Email-Action-Read-Document--Streamline-Ultimate.png', label: 'Cartas Recebidas', target: 'cartasrecebidas' },
                    { iconImage: '/assets/icons/Newspaper-Fold--Streamline-Ultimate.png', label: 'Editais', target: 'editais' },
                    { iconImage: '/assets/icons/Certified-Diploma-2--Streamline-Ultimate.png', label: 'Medidas Protetivas', target: 'medidasprotetivas' },
                    { iconImage: '/assets/icons/Office-Business-Card--Streamline-Ultimate.png', label: 'Guias', target: 'guias' },
                    { iconImage: '/assets/icons/Business-Contract-Give--Streamline-Ultimate.png', label: 'Ofícios', target: 'oficioscartorio' },
                    { iconImage: '/assets/icons/Business-Contract-Give--Streamline-Ultimate.png', label: 'Ofícios — nova interface', target: 'oficioscartorio2' }
                ]
            },
            {
                section: 'Gabinete',
                items: [
                    { icon: 'fi fi-rs-license', label: 'Ofícios', target: 'oficiosgabinete' },
                    { icon: 'fi fi-rs-lock', label: 'Réus Presos', target: 'reuspresos' },
                    { icon: 'fi fi-rs-lock', label: 'Réus Presos - Substituto', target: 'reuspresossubstituto' },
                    { icon: 'fi fi-rs-sensor-on', label: 'Monitoramento', target: 'monitoramentogabinete'}
                ]
            },
            {
                section: 'Gestão de Expedições',
                items: [
                    { icon: 'fi fi-rs-paper-plane', label: 'Expedições', target: 'gestaoexpedicoes' },
                    { icon: 'fi fi-rs-document', label: 'Verbos', target: 'gestaoexpedicoesverbos', allowedPerfis: ['ADMIN', 'CHEFIA'] },
                    { icon: 'fi fi-rs-folder', label: 'Tipos de expedição', target: 'gestaoexpedicoescategorias', allowedPerfis: ['ADMIN', 'CHEFIA'] },
                    { icon: 'fi fi-rs-clipboard-list-check', label: 'Tipos de tarefa', target: 'gestaoexpedicoestipos', allowedPerfis: ['ADMIN', 'CHEFIA'] },
                    { icon: 'fi fi-rs-building', label: 'Destinos', target: 'gestaoexpedicoesdestinos', allowedPerfis: ['ADMIN', 'CHEFIA'] },
                    { icon: 'fi fi-rs-folder-open', label: 'Meios', target: 'gestaoexpedicoesmeios', allowedPerfis: ['ADMIN', 'CHEFIA'] },
                    { icon: 'fi fi-rs-settings', label: 'Regras de tarefas', target: 'gestaoexpedicoesregras', allowedPerfis: ['ADMIN', 'CHEFIA'] },
                    { icon: 'fi fi-rs-clipboard-list-check', label: 'Etapas da regra', target: 'gestaoexpedicoesregrasetapas', allowedPerfis: ['ADMIN', 'CHEFIA'] }
                ]
            },
            {
                section: 'Sala de Audiências',
                items: [
                    { icon: 'fi fi-rs-clipboard-list-check', label: 'Pauta de Audiências', target: 'salapauta' },
                    { icon: 'fi fi-rs-document', label: 'Atas de Audiências', target: 'salaata' },
                    { icon: 'fi fi-rs-calendar-day', label: 'Painel do dia', target: 'salapaineldia' }
                ]
            },
            {
                section: 'Estudantes',
                items: [
                    { icon: 'fi fi-rs-clipboard-list-check', label: 'Pauta de Audiências', target: 'estudapauta' },
                    { icon: 'fi fi-rs-screen', label: 'Painel em tempo real', target: 'estudapainel' }
                ]
            },
            {
                section: 'Consultas',
                items: [
                    { icon: 'fi fi-rs-users-alt', label: 'Consulta Partes', target: 'consultapartes' },
                    { icon: 'fi fi-rs-folder-open', label: 'Consulta Processos', target: 'consultaprocessos' },
                    { icon: 'fi fi-rs-building', label: 'Consulta Orgãos', target: 'instituicoespublicas' }
                ]
            },
            {
                section: 'Ferramentas',
                items: [
                    { icon: 'fi fi-rs-magic-wand', label: 'Skills', target: 'skills' },
                    { icon: 'fi fi-rs-users-alt', label: 'Regras de alocação', target: 'regrasalocacao', allowedPerfis: ['ADMIN', 'CHEFIA'] }
                ]
            },
            {
                section: 'Admin',
                items: [
                    { icon: 'fi fi-rs-id-badge', label: 'Usuários', target: 'usuarioslist', allowedPerfis: ['ADMIN'] },
                    { icon: 'fi fi-rs-calendar', label: 'Feriados', target: 'feriadoslist', allowedPerfis: ['ADMIN', 'CHEFIA', 'DIRETORA'] }
                ]
            }
        ];

        const INITIAL_USER_PERFIS = <?php echo json_encode(array_values(array_filter(array_map(static function ($p) {
            return trim((string) $p);
        }, $userPerfisEfectivos))), JSON_UNESCAPED_UNICODE); ?>;
        const PODE_ALTERNAR_MODO_ADMIN = <?php echo json_encode($podeAlternarModoAdmin, JSON_UNESCAPED_UNICODE); ?>;
        let modoAdminAtivo = <?php echo json_encode($modoAdminAtivoNavbar, JSON_UNESCAPED_UNICODE); ?>;
        /** Com supressão de ADMIN na sessão, o menu lateral não deve listar a seção Admin (CHEFIA sozinha não reabre esse bloco). */
        const SESSAO_SUPRIMIU_ADMIN_MENU = <?php echo json_encode($sessionUserId !== '' && EffectiveAccessProfiles::isAdminSuppressed(), JSON_UNESCAPED_UNICODE); ?>;
        const USER_SETORES = <?php echo json_encode(array_values(array_filter(array_map(static function ($s) {
            return trim((string) $s);
        }, $userSetores))), JSON_UNESCAPED_UNICODE); ?>;

        window.__APP_CONTEXT = Object.assign({}, window.__APP_CONTEXT || {}, {
            initialPerfis: INITIAL_USER_PERFIS,
            fallbackPerfis: [],
            allowedRulePerfis: ['ADMIN', 'DIRETORA', 'MAGISTRADA'],
            currentUser: {
                id: <?php echo json_encode($sessionUserId, JSON_UNESCAPED_UNICODE); ?>,
                nome: <?php echo json_encode($userDisplayFullName !== '' ? $userDisplayFullName : $userName, JSON_UNESCAPED_UNICODE); ?>,
                usuario: <?php echo json_encode($userDisplayFullName !== '' ? $userDisplayFullName : $userName, JSON_UNESCAPED_UNICODE); ?>
            }
        });

        /**
         * Unifica fontes de perfil, normaliza maiúsculas e mapeia perfis legados para CHEFIA (mesmo critério do sistema).
         */
        function normalizePerfis(perfis) {
            if (window.App && App.User && typeof App.User.normalizePerfis === 'function') {
                return App.User.normalizePerfis(perfis);
            }
            const out = [];
            const seen = new Set();
            (perfis || []).forEach((raw) => {
                let p = String(raw || '').trim().toUpperCase();
                if (p === 'DIRETORA' || p === 'MAGISTRADA') {
                    p = 'CHEFIA';
                }
                if (!p || seen.has(p)) {
                    return;
                }
                seen.add(p);
                out.push(p);
            });
            return out;
        }

        async function postAdminMode(modoAdmin) {
            const res = await fetch('/api/session/set-admin-mode.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ modo_admin: modoAdmin })
            });
            let data = null;
            try {
                data = await res.json();
            } catch (e) {
                data = null;
            }
            if (!res.ok || !data || !data.success) {
                const msg = (data && (data.error || data.message)) ? String(data.error || data.message) : 'Falha ao alterar modo.';
                throw new Error(msg);
            }
            return data;
        }

        function clearDynamicMenuItems() {
            const menuRoot = document.querySelector('.menu-inner');
            if (!menuRoot) {
                return;
            }
            menuRoot.querySelectorAll(':scope > li').forEach((li, idx) => {
                if (idx > 0) {
                    li.remove();
                }
            });
        }

        async function rebuildDynamicMenu(refreshPerfis) {
            clearDynamicMenuItems();
            const perfis = await fetchUserPerfis(refreshPerfis === true);
            const permittedSections = getPermittedSections(perfis);
            buildMenuForSections(permittedSections, normalizePerfis(perfis));
            appendDashboard2Link();
            appendLogoutItem();
        }

        async function fetchUserPerfis(refresh) {
            if (window.App && App.User && typeof App.User.fetchPerfis === 'function') {
                return App.User.fetchPerfis('/admin/api/getPerfis.php', {
                    initialPerfis: INITIAL_USER_PERFIS,
                    fallbackPerfis: [],
                    refresh: refresh === true
                });
            }
            try {
                const response = await fetch('/admin/api/getPerfis.php');
                if (response.ok) {
                    const result = await response.json();
                    if (result && result.success && Array.isArray(result.perfis)) {
                        return normalizePerfis(result.perfis);
                    }
                }
            } catch (error) {
                // usa bootstrap
            }
            return normalizePerfis([].concat(INITIAL_USER_PERFIS || []));
        }

        function computePermittedMenuSectionsFromPerfis(perfis) {
            const norm = normalizePerfis(perfis);
            if (IS_USUARIO_EXTERNO) {
                if (HAS_PERFIL_ESTUDANTE) {
                    return ['Estudantes'];
                }
                return ['Consultas'];
            }
            if (norm.includes('ADMIN') || norm.includes('CHEFIA')) {
                const comAcessoAmplo = ['Cartório', 'Gabinete', 'Gestão de Expedições', 'Sala de Audiências', 'Consultas', 'Ferramentas'];
                if (norm.includes('ADMIN')) {
                    comAcessoAmplo.push('Estudantes');
                }
                if (!SESSAO_SUPRIMIU_ADMIN_MENU) {
                    comAcessoAmplo.push('Admin');
                }
                return comAcessoAmplo;
            }
            const sections = [];
            norm.forEach((p) => {
                const m = COMPOSITE_PROFILE_RE.exec(p);
                if (m) {
                    if (m[2] === 'CARTORIO') {
                        sections.push('Cartório');
                        sections.push('Gestão de Expedições');
                    } else if (m[2] === 'GABINETE') {
                        sections.push('Gabinete');
                        sections.push('Gestão de Expedições');
                    } else {
                        sections.push('Sala de Audiências');
                    }
                }
            });
            let hasComposite = false;
            norm.forEach((p) => {
                if (COMPOSITE_PROFILE_RE.test(p)) {
                    hasComposite = true;
                }
            });
            if (hasComposite) {
                sections.push('Consultas');
            }
            sections.push('Ferramentas');
            const order = ['Cartório', 'Gabinete', 'Gestão de Expedições', 'Sala de Audiências', 'Estudantes', 'Consultas', 'Ferramentas', 'Admin'];
            const uniq = [...new Set(sections)];
            const ordered = [];
            order.forEach((label) => {
                if (uniq.includes(label)) {
                    ordered.push(label);
                }
            });
            return ordered;
        }

        function getPermittedSections(perfis) {
            return new Set(computePermittedMenuSectionsFromPerfis(perfis));
        }

        function createMenuLink({ icon, iconImage, label, target }) {
            const link = document.createElement('button');
            link.type = 'button';
            link.className = 'menu-link';

            if (target) {
                link.dataset.target = target;
            }

            if (iconImage) {
                const iconElement = document.createElement('img');
                iconElement.className = 'icon-menu-list';
                iconElement.src = iconImage;
                iconElement.alt = '';
                link.appendChild(iconElement);
            } else if (icon) {
                const iconElement = document.createElement('i');
                iconElement.className = icon;
                link.appendChild(iconElement);
            }

            const text = document.createElement('span');
            text.className = 'text';
            text.textContent = label;
            link.appendChild(text);

            return link;
        }

        function createMenuItem(item) {
            const menuItem = document.createElement('li');
            menuItem.className = 'menu-item';

            if (item.type === 'submenu') {
                const link = document.createElement('button');
                link.type = 'button';
                link.className = 'menu-link menu-toggle';

                if (item.icon) {
                    const iconElement = document.createElement('i');
                    iconElement.className = item.icon;
                    link.appendChild(iconElement);
                }

                const text = document.createElement('span');
                text.className = 'text';
                text.textContent = item.label;
                link.appendChild(text);

                menuItem.appendChild(link);

                const submenu = document.createElement('ul');
                submenu.className = 'menu-sub';

                item.children.forEach(child => {
                    const childItem = document.createElement('li');
                    childItem.className = 'menu-item';
                    childItem.appendChild(createMenuLink(child));
                    submenu.appendChild(childItem);
                });

                menuItem.appendChild(submenu);
                return menuItem;
            }

            menuItem.appendChild(createMenuLink(item));
            return menuItem;
        }

        function appendLogoutItem() {
            const menuRoot = document.querySelector('.menu-inner');
            if (!menuRoot) return;

            const li = document.createElement('li');
            li.className = 'menu-item menu-item-logout';
            const link = document.createElement('button');
            link.type = 'button';
            link.className = 'menu-link';
            link.id = 'logout-btn';
            link.dataset.logout = '';
            link.title = 'Sair com segurança';
            link.innerHTML = '<i class="fi fi-rs-sign-out-alt"></i><span class="text">Sair</span>';
            link.addEventListener('click', function(e) {
                e.preventDefault();
                App.Common.performLogout('/logout.php', true);
            });
            li.appendChild(link);
            menuRoot.appendChild(li);
        }

        function appendDashboard2Link() {
            if (!SHOW_DASHBOARD2_LINK || IS_USUARIO_EXTERNO) return;

            const menuRoot = document.querySelector('.menu-inner');
            if (!menuRoot) return;

            const li = document.createElement('li');
            li.className = 'menu-item';
            const link = document.createElement('button');
            link.type = 'button';
            link.className = 'menu-link';
            link.dataset.target = 'dashboard2';
            link.innerHTML = '<i class="fi fi-br-layout-fluid" aria-hidden="true"></i><span class="text">Dashboard 2</span>';
            li.appendChild(link);
            const logout = menuRoot.querySelector('.menu-item-logout');
            if (logout) menuRoot.insertBefore(li, logout);
            else menuRoot.appendChild(li);
        }

        function itemAllowedForUser(item, perfis) {
            if (!item.allowedPerfis || item.allowedPerfis.length === 0) {
                return true;
            }
            const n = normalizePerfis(perfis);
            return item.allowedPerfis.some((p) => {
                const u = String(p || '').trim().toUpperCase();
                const mapped = u === 'DIRETORA' || u === 'MAGISTRADA' ? 'CHEFIA' : u;
                return n.includes(mapped);
            });
        }

        /**
         * Visibilidade final do item: perfis admin + filtro de alvos para usuário externo (estudante/consultor).
         */
        function itemVisibleForUser(item, perfis) {
            if (!itemAllowedForUser(item, perfis)) {
                return false;
            }
            if (!IS_USUARIO_EXTERNO) {
                return true;
            }
            const t = (item.target || '').trim();
            if (!t) {
                return true;
            }
            if (HAS_PERFIL_ESTUDANTE) {
                return MENU_TARGETS_CONSULTAS_EXTERNO_ESTUDANTE.has(t);
            }
            return MENU_TARGETS_CONSULTAS_EXTERNO_CONSULTOR.has(t);
        }

        function buildMenuForSections(permittedSections, perfis) {
            const menuRoot = document.querySelector('.menu-inner');

            if (!menuRoot) {
                return;
            }

            MENU_SECTIONS.forEach(section => {
                if (!permittedSections.has(section.section)) {
                    return;
                }

                const visibleItems = [];
                section.items.forEach(item => {
                    if (!itemVisibleForUser(item, perfis)) {
                        return;
                    }
                    if (item.type === 'submenu') {
                        const children = (item.children || []).filter(c => itemVisibleForUser(c, perfis));
                        if (children.length === 0) {
                            return;
                        }
                        visibleItems.push(Object.assign({}, item, { children }));
                    } else {
                        visibleItems.push(item);
                    }
                });

                if (visibleItems.length === 0) {
                    return;
                }

                const header = document.createElement('li');
                header.className = 'menu-header';

                const headerLine = document.createElement('div');
                headerLine.className = 'menu-header-line';
                header.appendChild(headerLine);

                const headerText = document.createElement('span');
                headerText.className = 'menu-header-text';
                headerText.textContent = section.section;
                header.appendChild(headerText);

                menuRoot.appendChild(header);

                visibleItems.forEach(item => {
                    menuRoot.appendChild(createMenuItem(item));
                });
            });
        }

        async function initDynamicMenu() {
            await rebuildDynamicMenu(false);
        }

        function syncThemeToFrame(theme) {
            var frameEl = document.getElementById('frame');
            if (!frameEl) return;
            try {
                var doc = frameEl.contentDocument;
                if (!doc || !doc.documentElement) return;
                var effective = theme === 'auto' ? (window.matchMedia('(prefers-color-scheme: dark)').matches ? 'escuro' : 'claro') : theme;
                doc.documentElement.setAttribute('data-theme', effective);
            } catch (err) { /* cross-origin or not loaded */ }
        }

        /** Atualiza o ícone do botão de tema na barra superior (sol / lua / eclipse). */
        function updateThemeIcon(theme) {
            var themeToggle = document.getElementById('themeToggle');
            if (!themeToggle) return;
            var icon = themeToggle.querySelector('i');
            if (!icon) return;
            var iconClasses = { claro: 'fi fi-rs-sun', escuro: 'fi fi-rs-moon', auto: 'fi fi-rs-eclipse-alt' };
            icon.className = iconClasses[theme] || iconClasses.auto;
        }

        document.addEventListener("DOMContentLoaded", async function() {
            if (window.App && App.Prefs) App.Prefs.applyThemeFromCookie();
            var currentTheme = App.Prefs ? App.Prefs.getTheme() : 'claro';
            syncThemeToFrame(currentTheme);
            updateThemeIcon(currentTheme);
            var frameEl = document.getElementById('frame');
            if (frameEl) frameEl.addEventListener('load', function() { syncThemeToFrame(App.Prefs ? App.Prefs.getTheme() : 'claro'); });

            var themeToggle = document.getElementById('themeToggle');
            if (themeToggle && App.Prefs) {
                themeToggle.addEventListener('click', function(e) {
                    e.preventDefault();
                    var next = { claro: 'escuro', escuro: 'auto', auto: 'claro' };
                    var current = App.Prefs.getTheme();
                    var nextTheme = next[current] || 'claro';
                    App.Prefs.setTheme(nextTheme);
                    App.Prefs.applyTheme();
                    syncThemeToFrame(nextTheme);
                    updateThemeIcon(nextTheme);
                    if (window.App && App.Toast && App.Toast.show) {
                        var labels = { claro: 'Claro', escuro: 'Escuro', auto: 'Automático' };
                        App.Toast.show({ type: 'info', variant: 'simple', message: 'Tema alterado para ' + (labels[nextTheme] || nextTheme) + '.' });
                    }
                });
            }

            await initDynamicMenu();
            App.Menu.initMenu();

            if (PODE_ALTERNAR_MODO_ADMIN) {
                const modeButtons = document.querySelectorAll('button[data-admin-mode]');
                modeButtons.forEach((btn) => {
                    btn.addEventListener('click', async (ev) => {
                        ev.preventDefault();
                        ev.stopPropagation();
                        const wantAdmin = btn.getAttribute('data-admin-mode') === '1';
                        if (wantAdmin === modoAdminAtivo) {
                            return;
                        }
                        modeButtons.forEach((b) => {
                            b.disabled = true;
                        });
                        try {
                            await postAdminMode(wantAdmin);
                            window.location.reload();
                        } catch (err) {
                            modeButtons.forEach((b) => {
                                b.disabled = false;
                            });
                            if (window.App && App.Toast && typeof App.Toast.show === 'function') {
                                App.Toast.show({ type: 'error', title: 'Erro', message: String(err && err.message ? err.message : err) });
                            }
                        }
                    });
                });
            }

            /* Submenu flutuante do botão Configurações (ícone engrenagem) */
            (function initSettingsDropdown() {
                var trigger = document.getElementById('settings-menu-trigger');
                var dropdown = document.getElementById('settings-dropdown');
                var navItem = document.getElementById('nav-item-settings');
                if (!trigger || !dropdown) return;

                function openDropdown() {
                    dropdown.removeAttribute('hidden');
                    dropdown.classList.add('is-open');
                    trigger.setAttribute('aria-expanded', 'true');
                }
                function closeDropdown() {
                    dropdown.setAttribute('hidden', '');
                    dropdown.classList.remove('is-open');
                    trigger.setAttribute('aria-expanded', 'false');
                }
                function toggleDropdown(e) {
                    e.preventDefault();
                    e.stopPropagation();
                    var isOpen = dropdown.classList.contains('is-open');
                    if (isOpen) closeDropdown();
                    else openDropdown();
                }

                trigger.addEventListener('click', toggleDropdown);

                document.addEventListener('click', function(e) {
                    if (!dropdown.classList.contains('is-open')) return;
                    if (navItem && navItem.contains(e.target)) return;
                    closeDropdown();
                });

                dropdown.querySelectorAll('.menu-link[data-settings]').forEach(function(link) {
                    link.addEventListener('click', function(e) {
                        e.preventDefault();
                        var action = link.getAttribute('data-settings');
                        closeDropdown();
                        if (action === 'alterar-senha') {
                            window.location.href = '/alterar-senha.php';
                        } else if (action === 'alterar-dados') {
                            var frame = document.getElementById('frame');
                            if (frame) frame.src = '/frame.php?page=alterardados';
                        }
                    });
                });
            })();

            const menuController = App.Menu.initLayout();

            if (menuController) {
                window.menuController = menuController;
            }
        });
    </script>

    <script>
        const frame = document.getElementById('frame');

        function normalizeMenuTarget(page) {
            const p = String(page || '').trim().toLowerCase();
            if (!p) return '';

            if (['cejusc', 'cejusccreate', 'cejuscedit', 'medidasprotetivascreate', 'medidasprotetivasedit'].includes(p)) return 'medidasprotetivas';

            if (p === 'dashboard' || p === 'dashboardexterno') {
                return String(DEFAULT_HOME_PAGE || 'dashboard').toLowerCase();
            }

            if (p === 'usuarios' || p === 'usuariosedit' || p === 'usuarioscreate') return 'usuarioslist';
            if (p.startsWith('feriados')) return 'feriadoslist';

            if (p.endsWith('edit')) return p.slice(0, -4);
            if (p.endsWith('create')) return p.slice(0, -6);
            if (p.endsWith('rules')) return p.slice(0, -5);

            return p;
        }

        function setMenuActiveByTarget(target) {
            const normalized = normalizeMenuTarget(target);
            if (!normalized) return;

            const menuInner = document.querySelector('.menu-inner');
            if (!menuInner) return;

            menuInner.querySelectorAll('.menu-item').forEach((item) => item.classList.remove('active'));

            const link = menuInner.querySelector('.menu-link[data-target="' + normalized + '"]');
            if (!link) return;

            const item = link.closest('.menu-item');
            if (item) item.classList.add('active');

            const parentSub = link.closest('.menu-sub');
            const parentItem = parentSub ? parentSub.closest('.menu-item') : null;
            if (parentItem) parentItem.classList.add('active');
        }

        function getFramePageParam() {
            if (!frame) return '';

            // Preferir a URL real do iframe (após redirecionamentos internos).
            try {
                const cw = frame.contentWindow;
                if (cw && cw.location) {
                    const page = new URLSearchParams(cw.location.search || '').get('page');
                    if (page) return page;
                }
            } catch (e) {
                // fallback em caso de restrição de acesso
            }

            try {
                const url = new URL(frame.src || '', window.location.origin);
                return url.searchParams.get('page') || '';
            } catch (e) {
                return '';
            }
        }

        function syncMenuFromFrameSrc() {
            const page = getFramePageParam();
            if (page) setMenuActiveByTarget(page);
        }

        document.addEventListener('click', (event) => {
            const link = event.target.closest('[data-target]');

            if (!link) {
                return;
            }

            event.preventDefault();
            const page = link.getAttribute('data-target');

            if (!page) {
                return;
            }

            setMenuActiveByTarget(page);
            frame.src = '/frame.php?page=' + encodeURIComponent(page);
            const layoutWrapper = document.querySelector('.view.layout-wraper');
            const isDesktop = layoutWrapper?.classList.contains('menu-fixed');

            if (!isDesktop) {
                window.menuController?.close?.();
            }
        });

        if (frame) {
            frame.addEventListener('load', syncMenuFromFrameSrc);
            setTimeout(syncMenuFromFrameSrc, 0);
        }

        document.addEventListener('DOMContentLoaded', function () {
            var flashMsg = <?php echo json_encode($flashProfileSavedToast, JSON_UNESCAPED_UNICODE); ?>;
            if (flashMsg && window.App && App.Toast && App.Toast.show) {
                App.Toast.show({ type: 'success', variant: 'full', title: 'Sucesso', message: flashMsg });
            }
        });
    </script>

</body>

</html>
