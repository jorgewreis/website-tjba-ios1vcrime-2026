<?php
declare(strict_types=1);

/**
 * Integração do módulo do Fokus embutido no site da Vara.
 *
 * O módulo roda no site fokus do CloudPanel (Next.js + Fastify, mesmo VPS) e abre dentro do
 * iframe de trabalho. Quando FOKUS_BRIDGE_SECRET está configurado, o site atesta o
 * usuário já autenticado com uma asserção HS256 de 60 s, enviada por POST; o módulo
 * ainda exige o segundo fator TOTP antes de abrir a sessão. Sem o segredo, o iframe
 * apenas abre o endereço do módulo e o login fica a cargo dele.
 *
 * Variáveis (.env do servidor, nunca versionadas):
 *   FOKUS_MODULE_URL     origem do módulo, ex.: https://law.fokuscloud.com.br
 *   FOKUS_BRIDGE_SECRET  segredo compartilhado com LAW_LEGACY_BRIDGE_SECRET (>= 32 bytes)
 *   FOKUS_BRIDGE_ISSUER  identificador do emissor, igual a LAW_LEGACY_BRIDGE_ISSUER
 */
final class FokusModuleBridge
{
    public const AUDIENCE = 'fokus-law-legacy-bridge';
    private const LIFETIME_SECONDS = 60;

    public static function moduleUrl(): ?string
    {
        $url = trim((string) envValue('FOKUS_MODULE_URL', ''));
        if ($url === '') {
            return null;
        }
        $parts = parse_url($url);
        if (!is_array($parts) || !in_array($parts['scheme'] ?? '', ['https', 'http'], true) || empty($parts['host'])
            || isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/'
            || isset($parts['query']) || isset($parts['fragment']) || isset($parts['user'])) {
            error_log('FOKUS_MODULE_URL inválida: informe apenas a origem do módulo.');
            return null;
        }
        return rtrim($url, '/');
    }

    public static function bridgeEnabled(): bool
    {
        return strlen((string) envValue('FOKUS_BRIDGE_SECRET', '')) >= 32
            && preg_match('/^[A-Za-z0-9:._\/-]{3,255}$/', (string) envValue('FOKUS_BRIDGE_ISSUER', '')) === 1;
    }

    /**
     * Asserção compacta HS256 para o usuário já autenticado.
     *
     * @param string $cpf CPF do cadastro (com ou sem máscara)
     */
    public static function issueAssertion(string $userId, string $cpf, ?string $nome, ?int $now = null): string
    {
        if (!self::bridgeEnabled()) {
            throw new RuntimeException('Ponte do Fokus não configurada.');
        }
        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $userId)) {
            throw new InvalidArgumentException('Identificador de usuário inválido para a ponte.');
        }
        $cpfDigits = preg_replace('/\D+/', '', $cpf) ?? '';
        if (strlen($cpfDigits) !== 11) {
            throw new InvalidArgumentException('CPF do cadastro inválido para a ponte.');
        }

        $now ??= time();
        $claims = [
            'iss' => (string) envValue('FOKUS_BRIDGE_ISSUER'),
            'aud' => self::AUDIENCE,
            'sub' => $userId,
            'cpf' => $cpfDigits,
            'iat' => $now,
            'exp' => $now + self::LIFETIME_SECONDS,
            'jti' => self::base64Url(random_bytes(24)),
        ];
        $nome = $nome !== null ? trim($nome) : '';
        if ($nome !== '') {
            $claims['name'] = mb_substr($nome, 0, 160);
        }

        $body = self::base64Url(json_encode(['alg' => 'HS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR))
            . '.' . self::base64Url(json_encode($claims, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $signature = hash_hmac('sha256', $body, (string) envValue('FOKUS_BRIDGE_SECRET'), true);
        return $body . '.' . self::base64Url($signature);
    }

    private static function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
