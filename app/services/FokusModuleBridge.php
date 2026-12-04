<?php
declare(strict_types=1);

/**
 * Endereço do módulo Fokus (Expedições) publicado no site fokus do CloudPanel.
 *
 * O módulo não recebe identidade deste site. Ele usa o Fokus Cloud como emissor
 * único, com MFA (REI-505). Aqui só se decide se o item do menu deve aparecer
 * e para onde a navegação de topo deve levar o usuário.
 *
 * Variável (.env do servidor):
 *   FOKUS_MODULE_URL  origem do módulo, ex.: https://law.fokuscloud.com.br
 */
final class FokusModuleBridge
{
    public static function moduleUrl(): ?string
    {
        $url = trim((string) envValue('FOKUS_MODULE_URL', ''));
        if ($url === '') {
            return null;
        }
        $parts = parse_url($url);
        if (!is_array($parts)
            || !in_array($parts['scheme'] ?? '', ['https', 'http'], true)
            || empty($parts['host'])
            || (isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/')
            || isset($parts['query'])
            || isset($parts['fragment'])
            || isset($parts['user'])
        ) {
            error_log('FOKUS_MODULE_URL inválida: informe apenas a origem do módulo.');
            return null;
        }
        return rtrim($url, '/');
    }
}
