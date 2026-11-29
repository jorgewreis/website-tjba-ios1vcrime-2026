<?php
declare(strict_types=1);

/** Private, fail-closed proxy for the self-hosted OXR parsing API. */
final class PdfIntelligenceOXRGateway
{
    public const MAX_UPLOAD_BYTES = 20 * 1024 * 1024;
    public const MAX_PAGES = 300;
    private const CONNECT_TIMEOUT_SECONDS = 3;
    private const REQUEST_TIMEOUT_SECONDS = 180;
    private const MAX_RESPONSE_BYTES = 32 * 1024 * 1024;

    /** @return array{enabled: bool, base_url: string, api_key: string}|null */
    public static function configuration(): ?array
    {
        if (getenv('PDF_INTELLIGENCE_OXR_ENABLED') !== '1') {
            return null;
        }

        $baseUrl = trim((string) (getenv('OXR_PRIVATE_BASE_URL') ?: ''));
        $apiKey = trim((string) (getenv('OXR_PRIVATE_API_KEY') ?: 'dummy'));
        if (!self::isPrivateBaseUrl($baseUrl) || $apiKey === '' || strlen($apiKey) > 512) {
            return null;
        }

        return ['enabled' => true, 'base_url' => rtrim($baseUrl, '/'), 'api_key' => $apiKey];
    }

    /** Only literal private IPv4 addresses are accepted, avoiding DNS rebinding and public SSRF. */
    public static function isPrivateBaseUrl(string $url): bool
    {
        if ($url === '' || strlen($url) > 512) return false;
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query'])
            || isset($parts['fragment'])) return false;

        $scheme = strtolower((string) $parts['scheme']);
        $host = trim((string) $parts['host'], '[]');
        $path = rtrim((string) ($parts['path'] ?? ''), '/');
        if (!in_array($scheme, ['http', 'https'], true) || !in_array($path, ['', '/v1'], true)) return false;
        if (isset($parts['port']) && ((int) $parts['port'] < 1 || (int) $parts['port'] > 65535)) return false;

        $ip = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4);
        if ($ip === false) return false;
        $octets = array_map('intval', explode('.', $ip));
        $loopback = $octets[0] === 127;
        $private = $octets[0] === 10
            || ($octets[0] === 172 && $octets[1] >= 16 && $octets[1] <= 31)
            || ($octets[0] === 192 && $octets[1] === 168);
        return ($loopback || ($scheme === 'https' && $private));
    }

    /** @return array{available: bool} */
    public static function health(): array
    {
        $config = self::configuration();
        if ($config === null || !function_exists('curl_init')) return ['available' => false];
        $base = str_ends_with($config['base_url'], '/v1')
            ? substr($config['base_url'], 0, -3)
            : $config['base_url'];
        $url = rtrim($base, '/') . '/docs';
        $handle = curl_init($url);
        if ($handle === false) return ['available' => false];

        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
            CURLOPT_TIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_HTTPGET => true,
            CURLOPT_WRITEFUNCTION => static fn ($curl, string $data): int => strlen($data),
            CURLOPT_HTTPHEADER => ['Accept: text/html'],
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ]);
        $ok = curl_exec($handle) !== false && curl_getinfo($handle, CURLINFO_RESPONSE_CODE) === 200;
        curl_close($handle);
        return ['available' => $ok];
    }

    /** @return array{status: int, payload: array<string,mixed>} */
    public static function parseUploadedPdf(array $upload): array
    {
        $config = self::configuration();
        if ($config === null || !function_exists('curl_init') || !class_exists('CURLFile')) {
            return self::error(503, 'O processamento OXR privado está indisponível.');
        }
        if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
            || !isset($upload['tmp_name']) || !is_string($upload['tmp_name'])
            || !is_uploaded_file($upload['tmp_name'])) {
            return self::error(400, 'Envie um arquivo PDF válido.');
        }

        $path = $upload['tmp_name'];
        $size = filesize($path);
        if ($size === false || $size < 8 || $size > self::MAX_UPLOAD_BYTES) {
            return self::error(413, 'O PDF excede o limite de 20 MB ou está vazio.');
        }
        $header = file_get_contents($path, false, null, 0, 1024);
        if (!is_string($header) || strpos($header, '%PDF-') === false) {
            return self::error(415, 'O arquivo enviado não é um PDF válido.');
        }

        $fields = [
            'file' => new CURLFile($path, 'application/pdf', 'document.pdf'),
            'api_key' => $config['api_key'],
            'output_formats' => 'json',
        ];
        $url = self::apiBase($config) . '/parse/sync';
        $handle = curl_init($url);
        if ($handle === false) return self::error(503, 'O processamento OXR privado está indisponível.');

        $response = '';
        $tooLarge = false;
        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $fields,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
            CURLOPT_TIMEOUT => self::REQUEST_TIMEOUT_SECONDS,
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$response, &$tooLarge): int {
                if (strlen($response) + strlen($chunk) > self::MAX_RESPONSE_BYTES) {
                    $tooLarge = true;
                    return 0;
                }
                $response .= $chunk;
                return strlen($chunk);
            },
        ]);
        $executed = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);

        if ($executed === false || $tooLarge || $status < 200 || $status >= 300) {
            return self::error(502, 'O gateway OXR não concluiu o processamento do PDF.');
        }
        $payload = json_decode($response, true);
        $pages = $payload['data']['result']['outputs']['json']['pages'] ?? null;
        if (!is_array($payload) || (int) ($payload['code'] ?? -1) !== 0 || !is_array($pages)) {
            return self::error(502, 'O gateway OXR retornou uma resposta inválida.');
        }
        if (count($pages) > self::MAX_PAGES) {
            return self::error(413, 'O PDF excede o limite de 300 páginas.');
        }
        return ['status' => 200, 'payload' => $payload];
    }

    private static function apiBase(array $config): string
    {
        return str_ends_with($config['base_url'], '/v1') ? $config['base_url'] : $config['base_url'] . '/v1';
    }

    /** @return array{status: int, payload: array<string,mixed>} */
    private static function error(int $status, string $message): array
    {
        return ['status' => $status, 'payload' => ['error' => $message]];
    }
}
