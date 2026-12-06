<?php
declare(strict_types=1);

/**
 * Endereço do módulo Fokus (Expedições), exibido num iframe dentro do shell deste site.
 *
 * O módulo não recebe identidade deste site. Ele usa o Fokus Cloud como emissor
 * único, com MFA (REI-505). Aqui só se decide se o item do menu deve aparecer
 * e qual origem o iframe carrega. Use um subdomínio deste mesmo site, para que os
 * cookies do módulo sejam de primeira parte.
 *
 * Variável (.env do servidor):
 *   FOKUS_MODULE_URL  origem HTTPS do módulo, ex.: https://law.ios1vcrime.com.br
 *                    (HTTP é recusado: o shell de produção é HTTPS e o navegador bloquearia o iframe)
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
            || ($parts['scheme'] ?? '') !== 'https'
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
