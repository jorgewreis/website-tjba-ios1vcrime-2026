<?php
declare(strict_types=1);

// Incluído após ficha encontrada ou busca na listagem concluída com sucesso.
if (!isset($dashboardConsultaTipo) || !in_array($dashboardConsultaTipo, ['processo', 'parte', 'instituicao'], true)
    || session_status() !== PHP_SESSION_ACTIVE || empty($_SESSION['id_usuario'])) return;
$dashboardConsultaOrigem = isset($dashboardConsultaOrigem) && is_string($dashboardConsultaOrigem)
    ? $dashboardConsultaOrigem : 'visualizacao_ficha';
if (!in_array($dashboardConsultaOrigem, ['visualizacao_ficha', 'busca_listagem'], true)) return;
$dashboardConsultaRota = [
    'processo' => $dashboardConsultaOrigem === 'busca_listagem' ? 'consultaprocessos' : 'consultaprocessosedit',
    'parte' => $dashboardConsultaOrigem === 'busca_listagem' ? 'consultapartes' : 'consultapartesedit',
    'instituicao' => $dashboardConsultaOrigem === 'busca_listagem' ? 'instituicoespublicas' : 'instituicoespublicasedit',
][$dashboardConsultaTipo];
try { $dashboardConsultaNonce = bin2hex(random_bytes(24)); }
catch (Throwable $e) { error_log('dashboard consulta: falha ao criar autorização temporária.'); return; }
if ($dashboardConsultaOrigem === 'busca_listagem') {
    $dashboardSearchNonce = $_GET['dashboard_search_nonce'] ?? null;
    if (!is_string($dashboardSearchNonce) || !preg_match('/^[a-f0-9]{48}$/D', $dashboardSearchNonce)) return;
    $dashboardSearchKey = $_SESSION['dashboard_consulta_search_key'] ?? null;
    if (!is_string($dashboardSearchKey) || !preg_match('/^[a-f0-9]{64}$/D', $dashboardSearchKey)) {
        try { $dashboardSearchKey = bin2hex(random_bytes(32)); }
        catch (Throwable $e) { error_log('dashboard consulta: falha ao criar chave idempotente.'); return; }
        $_SESSION['dashboard_consulta_search_key'] = $dashboardSearchKey;
    }
    // Mesmo URL/reload mantém a chave idempotente; nova submissão recebe outro valor no navegador.
    $dashboardConsultaNonce = substr(hash_hmac('sha256', 'dashboard-search:' . $dashboardConsultaTipo . ':' . $dashboardSearchNonce, hex2bin($dashboardSearchKey)), 0, 48);
}
$dashboardConsultaTokens = is_array($_SESSION['dashboard_consulta_tokens'] ?? null) ? $_SESSION['dashboard_consulta_tokens'] : [];
$dashboardConsultaTokens = array_filter($dashboardConsultaTokens, static fn ($item): bool => is_array($item) && ($item['expira'] ?? 0) >= time());
$dashboardConsultaTokens = array_slice($dashboardConsultaTokens, -29, null, true);
$dashboardConsultaTokens[$dashboardConsultaNonce] = [
    'tipo' => $dashboardConsultaTipo,
    'origem' => $dashboardConsultaOrigem,
    'rota' => $dashboardConsultaRota,
    'expira' => time() + 300,
];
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
