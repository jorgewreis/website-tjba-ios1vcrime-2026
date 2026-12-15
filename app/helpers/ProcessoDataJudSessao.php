<?php
declare(strict_types=1);

/** Sinal temporário restrito à sessão autenticada, sem dados de partes ou conteúdo. */
final class ProcessoDataJudSessao
{
    private const CHAVE = 'datajud_restricoes_ficha';
    private const MAXIMO = 100;

    public static function abrir(string $ator): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE && !session_start()) throw new RuntimeException('Sessão indisponível.');
        $atual = $_SESSION['id_usuario'] ?? null;
        if (!is_string($atual) || $ator === '' || !hash_equals($ator, $atual)) throw new RuntimeException('Sessão alterada.');
    }

    public static function bloqueado(string $id, string $numero, ?string $pendenteProprio = null): bool
    {
        if (session_status() !== PHP_SESSION_ACTIVE) throw new LogicException('Sessão não bloqueada.');
        $estado = $_SESSION[self::CHAVE] ?? [];
        if (!is_array($estado) || !empty($estado['excedido'])
            || !is_array($estado['pendentes'] ?? []) || !is_array($estado['itens'] ?? [])) return true;
        if ($pendenteProprio !== null) {
            $proprio = $estado['pendentes'][$pendenteProprio] ?? null;
            if (!is_array($proprio) || ($proprio['id'] ?? null) !== hash('sha256', $id)
                || ($proprio['numero'] ?? null) !== self::hashNumero($numero)) return true;
        }
        foreach (($estado['pendentes'] ?? []) as $token => $pendente) {
            if ($token === $pendenteProprio) continue;
            if (is_array($pendente) && ($pendente['id'] ?? null) === hash('sha256', $id)
                && ($pendente['numero'] ?? null) === self::hashNumero($numero)) return true;
        }
        $entry = $estado['itens'][hash('sha256', $id)] ?? null;
        if ($entry !== null && (!is_array($entry) || !is_string($entry['numero'] ?? null))) return true;
        return is_array($entry) && isset($entry['numero']) && hash_equals((string)$entry['numero'], self::hashNumero($numero));
    }

    public static function iniciar(string $id, string $numero): string
    {
        if (session_status() !== PHP_SESSION_ACTIVE) throw new LogicException('Sessão não bloqueada.');
        $estado = $_SESSION[self::CHAVE] ?? ['itens'=>[]];
        if (!is_array($estado) || !is_array($estado['itens'] ?? null) || !is_array($estado['pendentes'] ?? [])) throw new RuntimeException('Estado de sessão inválido.');
        if (count($estado['pendentes'] ?? []) >= self::MAXIMO) throw new RuntimeException('Muitas consultas pendentes.');
        $token = bin2hex(random_bytes(16));
        $estado['pendentes'][$token] = ['id'=>hash('sha256', $id), 'numero'=>self::hashNumero($numero)];
        $_SESSION[self::CHAVE] = $estado;
        return $token;
    }

    public static function concluir(string $token): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) throw new LogicException('Sessão não bloqueada.');
        unset($_SESSION[self::CHAVE]['pendentes'][$token]);
    }

    private static function hashNumero(string $numero): string
    {
        return hash('sha256', preg_replace('/\D+/', '', $numero));
    }

    public static function registrar(string $id, string $numero, string $estadoFicha, float $consultaIniciada): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) throw new LogicException('Sessão não bloqueada.');
        if (!in_array($estadoFicha, ['restrito','disponivel'], true)) return;
        $estado = $_SESSION[self::CHAVE] ?? ['itens'=>[]];
        if (!is_array($estado) || !is_array($estado['itens'] ?? null)) throw new RuntimeException('Estado de sessão inválido.');
        $key = hash('sha256', $id);
        $numeroHash = self::hashNumero($numero);
        if ($estadoFicha === 'restrito') {
            if (!isset($estado['itens'][$key]) && count($estado['itens']) >= self::MAXIMO) {
                $estado['excedido'] = true;
            } else {
                $estado['itens'][$key] = ['numero'=>$numeroHash, 'observado'=>microtime(true)];
            }
        } elseif (isset($estado['itens'][$key]) && is_array($estado['itens'][$key])
            && hash_equals((string)($estado['itens'][$key]['numero'] ?? ''), $numeroHash)
            && $consultaIniciada > (float)($estado['itens'][$key]['observado'] ?? PHP_FLOAT_MAX)) {
            unset($estado['itens'][$key]);
        }
        $_SESSION[self::CHAVE] = $estado;
    }
}
