<?php
declare(strict_types=1);

// Incluído somente após a ficha autorizada ter sido encontrada.
if (!isset($dashboardConsultaTipo) || !in_array($dashboardConsultaTipo, ['processo', 'parte', 'instituicao'], true)
    || session_status() !== PHP_SESSION_ACTIVE || empty($_SESSION['id_usuario'])) return;
try { $dashboardConsultaNonce = bin2hex(random_bytes(24)); }
catch (Throwable $e) { error_log('dashboard consulta: falha ao criar autorização temporária.'); return; }
$dashboardConsultaTokens = is_array($_SESSION['dashboard_consulta_tokens'] ?? null) ? $_SESSION['dashboard_consulta_tokens'] : [];
$dashboardConsultaTokens = array_filter($dashboardConsultaTokens, static fn ($item): bool => is_array($item) && ($item['expira'] ?? 0) >= time());
$dashboardConsultaTokens = array_slice($dashboardConsultaTokens, -29, null, true);
$dashboardConsultaTokens[$dashboardConsultaNonce] = ['tipo' => $dashboardConsultaTipo, 'expira' => time() + 300];
$_SESSION['dashboard_consulta_tokens'] = $dashboardConsultaTokens;
$dashboardConsultaCsrf = Security::generateCSRFToken();
?>
<script>
(() => {
  const body = new URLSearchParams({ nonce: <?php echo json_encode($dashboardConsultaNonce, JSON_HEX_TAG | JSON_HEX_AMP); ?>, csrf_token: <?php echo json_encode($dashboardConsultaCsrf, JSON_HEX_TAG | JSON_HEX_AMP); ?> });
  const attempt = async (number) => {
    try {
      const response = await fetch('/api/dashboard/registrar-consulta.php', { method: 'POST', credentials: 'same-origin', body, keepalive: true });
      if (response.status < 500 || number >= 2) return;
    } catch (_) { if (number >= 2) return; }
    setTimeout(() => attempt(number + 1), number === 0 ? 250 : 1000);
  };
  attempt(0);
})();
</script>
