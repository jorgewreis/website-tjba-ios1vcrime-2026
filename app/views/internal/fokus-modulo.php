<?php
declare(strict_types=1);

/**
 * Exibe o módulo Fokus (Expedições) dentro do shell do site, num iframe (decisão de 04/12/2026).
 * Incluída por public/frame.php, que já validou sessão e permissão da página.
 * O módulo é publicado num subdomínio deste mesmo site (ex.: law.ios1vcrime.com.br), então seus
 * cookies são de primeira parte e funcionam no iframe. O login do Fokus Cloud, com MFA, não roda
 * em iframe: o próprio módulo leva o usuário para a página inteira de login e o devolve para cá.
 */
require_once __DIR__ . '/../../services/FokusModuleBridge.php';

header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store');
Security::requireAuthentication();

$moduleUrl = FokusModuleBridge::moduleUrl();
if ($moduleUrl === null) {
    http_response_code(404);
    echo 'Página não encontrada';
    exit;
}

$h = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <title>Expedições (Fokus)</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <?php include __DIR__ . '/_internal_head_styles.php'; ?>
    <style>
        html, body { height: 100%; margin: 0; }
        .fokus-modulo { display: flex; flex-direction: column; height: 100vh; }
        .fokus-modulo iframe { flex: 1 1 auto; width: 100%; border: 0; }
        .fokus-modulo .fokus-modulo-aviso { padding: .5rem 1rem; font-size: .875rem; }
    </style>
</head>
<body class="page-internal">
<div class="fokus-modulo">
    <iframe
        src="<?= $h($moduleUrl) ?>/"
        title="Expedições (Fokus)"
        referrerpolicy="strict-origin-when-cross-origin"
        allow="clipboard-write"
        loading="eager"></iframe>
    <p class="fokus-modulo-aviso">
        Se o módulo não carregar, <a href="<?= $h($moduleUrl) ?>/" target="_blank" rel="noopener">abra-o em outra aba</a>.
    </p>
</div>
</body>
</html>
