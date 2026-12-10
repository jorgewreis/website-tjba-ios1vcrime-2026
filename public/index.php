<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../app/helpers/bootstrap.php';

// Evita HTML em cache com token CSRF antigo após logout (login falhava até F5).
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Cache-Control: post-check=0, pre-check=0', false);
header('Pragma: no-cache');
header('Expires: 0');

if (Security::isAuthenticated()) {
    header('Location: /home.php');
    exit;
}

// A página oficial de login do Law e do Lead é a do Fokus Cloud. Com o OIDC ligado,
// a raiz leva direto a ela. A exceção é logo após sair (?saiu=1): sem isso, a sessão
// ainda aberta no Cloud devolveria o usuário logado na mesma hora. O formulário local
// abaixo fica como reserva quando o OIDC está desligado.
if (envValue('OIDC_ENABLED', '') === '1' && !isset($_GET['saiu'])) {
    header('Location: /oidc_start.php');
    exit;
}

$iframeSrc = '/views/public/login-form.php?visual=vidro';
$layoutVisual = 'vidro';
$pageTitle  = 'Primeira Vara Crime de Ilhéus - Sistema de Gestão';

include __DIR__ . '/_layout_login.php';
