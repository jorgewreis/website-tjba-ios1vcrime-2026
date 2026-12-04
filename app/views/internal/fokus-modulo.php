<?php
declare(strict_types=1);

/**
 * Leva o usuário ao módulo Fokus em navegação de topo (ver FokusModuleBridge).
 * Incluída por public/frame.php, que já validou sessão e permissão da página.
 * O login do Fokus Cloud não roda dentro de iframe: por isso a página sai do frame.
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
</head>
<body class="page-internal">
<div class="spacing-top-page"></div>
<main style="padding: 1.5rem;">
    <p>Abrindo o módulo Expedições (Fokus). O acesso é feito com a conta do Fokus Cloud, com verificação em duas etapas.</p>
    <p><a class="btn btn-primary" href="<?= $h($moduleUrl) ?>" target="_top" rel="noopener">Abrir o módulo</a></p>
</main>
<script>
(function () {
    var destino = <?= json_encode($moduleUrl, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?>;
    if (window.top && window.top !== window.self) {
        window.top.location.replace(destino);
    } else {
        window.location.replace(destino);
    }
})();
</script>
</body>
</html>
