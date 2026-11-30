<?php
declare(strict_types=1);

/** Emite tokens de formulário vinculados à sessão para registrar buscas concluídas no servidor. */
final class DashboardConsultaSearchTokenHelper
{
    private const TYPES = ['processo', 'parte', 'instituicao'];
    private const TTL_SECONDS = 1800;
    private const MAX_TOKENS = 30;

    public static function issue(string $type): string
    {
        if (!in_array($type, self::TYPES, true) || session_status() !== PHP_SESSION_ACTIVE
            || empty($_SESSION['id_usuario'])) return '';
        try { $nonce = bin2hex(random_bytes(24)); }
        catch (Throwable $e) { error_log('dashboard consulta: falha ao emitir token de busca.'); return ''; }

        $tokens = is_array($_SESSION['dashboard_consulta_search_tokens'] ?? null)
            ? $_SESSION['dashboard_consulta_search_tokens'] : [];
        $tokens = array_filter($tokens, static fn ($item): bool => is_array($item) && ($item['expira'] ?? 0) >= time());
        $tokens = array_slice($tokens, -(self::MAX_TOKENS - 1), null, true);
        $tokens[$nonce] = ['tipo' => $type, 'expira' => time() + self::TTL_SECONDS];
        $_SESSION['dashboard_consulta_search_tokens'] = $tokens;
        return $nonce;
    }

    public static function consume(string $type, mixed $nonce): bool
    {
        if (!in_array($type, self::TYPES, true) || session_status() !== PHP_SESSION_ACTIVE
            || empty($_SESSION['id_usuario']) || !is_string($nonce) || !preg_match('/^[a-f0-9]{48}$/D', $nonce)) return false;
        $tokens = $_SESSION['dashboard_consulta_search_tokens'] ?? null;
        $entry = is_array($tokens) ? ($tokens[$nonce] ?? null) : null;
        if (!is_array($entry) || ($entry['tipo'] ?? null) !== $type
            || !is_int($entry['expira'] ?? null) || $entry['expira'] < time()) return false;
        unset($_SESSION['dashboard_consulta_search_tokens'][$nonce]);
        return true;
    }
}
