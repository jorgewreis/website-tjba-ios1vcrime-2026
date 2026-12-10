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
 *   FOKUS_SHELL_ENTRADA  1 faz a home.php do usuário interno redirecionar para o módulo (o Fokus vira
 *                    a casca do site e as telas antigas abrem nele, no círculo "Antigo")
 */
final class FokusModuleBridge
{
    /**
     * Valor do cabeçalho Content-Security-Policy do frame.php: este site e, se o módulo Fokus está
     * configurado, a origem dele podem emoldurar as telas (o Fokus abre as telas antigas no círculo
     * "Antigo"). Sem o módulo, só o próprio site.
     */
    public static function frameAncestorsPolicy(): string
    {
        $origin = self::moduleUrl();
        return $origin === null ? "frame-ancestors 'self'" : "frame-ancestors 'self' " . $origin;
    }

    /**
     * Para onde a home.php leva o usuário interno quando o Fokus é a casca do site
     * (FOKUS_SHELL_ENTRADA=1). Fica desligado por padrão; "?legado=1" na home.php mantém o menu antigo.
     */
    public static function shellEntryUrl(bool $usuarioExterno, bool $manterLegado): ?string
    {
        if ($usuarioExterno || $manterLegado) {
            return null;
        }
        if (!in_array(strtolower(trim((string) envValue('FOKUS_SHELL_ENTRADA', '0'))), ['1', 'true', 'yes', 'on'], true)) {
            return null;
        }
        return self::moduleUrl();
    }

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
