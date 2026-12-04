<?php
declare(strict_types=1);

/**
 * Abre o módulo do Fokus dentro do iframe de trabalho (ver app/services/FokusModuleBridge.php).
 * Incluída por public/frame.php, que já validou sessão, usuário ($userId) e permissão da página.
 */
require_once __DIR__ . '/../../services/FokusModuleBridge.php';

header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
Security::requireAuthentication();

$moduleUrl = FokusModuleBridge::moduleUrl();
$assertion = null;
$falha = null;

if ($moduleUrl !== null && FokusModuleBridge::bridgeEnabled()) {
    try {
        $stmt = $connection->prepare('SELECT cpf, nome FROM usuarios WHERE id_usuario = ? AND COALESCE(cadastro_ativo, 1) = 1 LIMIT 1');
        $stmt->execute([$userId]);
        $cadastro = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($cadastro === null) {
            $falha = 'Cadastro do usuário não encontrado.';
        } else {
            $assertion = FokusModuleBridge::issueAssertion((string) $userId, (string) $cadastro['cpf'], $cadastro['nome'] ?? null);
        }
    } catch (Throwable $e) {
        error_log('Ponte do Fokus: ' . $e->getMessage());
        $falha = 'Não foi possível preparar o acesso ao módulo.';
    }
} elseif ($moduleUrl !== null) {
    header('Location: ' . $moduleUrl . '/', true, 302);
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
    <meta name="referrer" content="no-referrer">
    <?php include __DIR__ . '/_internal_head_styles.php'; ?>
</head>
<body class="page-internal">
<div class="spacing-top-page"></div>
<div class="header-page">
    <div class="location">
        <span class="all">Interno - Fokus -</span>
        <span class="specific">Expedições</span>
    </div>
    <h1 class="title-page">Expedições (Fokus)</h1>
</div>
<main style="padding: 1.5rem;">
<?php if ($moduleUrl === null): ?>
    <p>O módulo do Fokus ainda não está configurado neste ambiente.</p>
<?php elseif ($assertion === null): ?>
    <p><?= $h($falha ?? 'Não foi possível abrir o módulo.') ?></p>
<?php else: ?>
    <form id="fokus-bridge" method="post" action="<?= $h($moduleUrl . '/api/auth/legacy-bridge') ?>">
        <input type="hidden" name="assertion" value="<?= $h($assertion) ?>">
        <p>Abrindo o módulo do Fokus…</p>
        <noscript><button type="submit" class="btn btn-primary">Continuar</button></noscript>
    </form>
    <script>document.getElementById('fokus-bridge').submit();</script>
<?php endif; ?>
</main>
</body>
</html>
