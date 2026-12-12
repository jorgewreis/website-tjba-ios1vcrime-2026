<?php
declare(strict_types=1);

/**
 * Início do login pelo Fokus Cloud (REI-560). Gera state, nonce e verificador PKCE,
 * guarda-os na sessão e redireciona para o endpoint de autorização do emissor.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../app/services/OidcClient.php';

header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');

if (envValue('OIDC_ENABLED', '') !== '1') {
    http_response_code(404);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    exit;
}

if (Security::isAuthenticated()) {
    header('Location: /home.php');
    exit;
}

try {
    $cliente = new OidcClient(
        (string) envValue('OIDC_ISSUER', ''),
        (string) envValue('OIDC_CLIENT_ID', ''),
        (string) envValue('OIDC_REDIRECT_URI', '')
    );

    $state = OidcClient::novoSegredo();
    $nonce = OidcClient::novoSegredo();
    $verificador = OidcClient::novoVerificador();

    $_SESSION['oidc_login'] = [
        'state' => $state,
        'nonce' => $nonce,
        'verificador' => $verificador,
        'iniciado_em' => time(),
    ];

    $url = $cliente->urlAutorizacao($state, $nonce, OidcClient::desafioDoVerificador($verificador));
} catch (OidcException $erro) {
    error_log('oidc_start: falha de configuração ou de discovery (' . $erro->motivo() . ')');
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Login pelo Fokus Cloud indisponível no momento.';
    exit;
}

header('Location: ' . $url);
exit;
