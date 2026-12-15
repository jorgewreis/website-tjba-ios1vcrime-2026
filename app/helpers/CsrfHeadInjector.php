<?php
declare(strict_types=1);

/**
 * REI-753: insere a meta csrf-token e o csrf-fetch.js logo após a primeira tag
 * <head> das telas internas servidas por frame.php, antes de qualquer outro
 * script. Respostas sem <head> ou com Content-Type não HTML ficam intactas.
 */
final class CsrfHeadInjector
{
    /** @param list<string> $headers Cabeçalhos já definidos (headers_list()). */
    public static function inject(string $buffer, string $token, int $version, array $headers = []): string
    {
        if ($token === '') {
            return $buffer;
        }
        foreach ($headers as $header) {
            if (stripos($header, 'Content-Type:') === 0 && stripos($header, 'text/html') === false) {
                return $buffer;
            }
        }
        if (preg_match('/<head\b[^>]*>/i', $buffer, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return $buffer;
        }

        $snippet = "\n" . '<meta name="csrf-token" content="' . htmlspecialchars($token, ENT_QUOTES, 'UTF-8') . '">'
            . "\n" . '<script src="/assets/js/shared/csrf-fetch.js?v=' . $version . '"></script>' . "\n";
        $offset = $match[0][1] + strlen($match[0][0]);

        return substr($buffer, 0, $offset) . $snippet . substr($buffer, $offset);
    }
}
