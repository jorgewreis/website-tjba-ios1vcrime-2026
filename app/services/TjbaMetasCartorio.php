<?php
declare(strict_types=1);

/** O TJBA respondeu, mas sem nenhuma linha de metas para a unidade. */
final class TjbaMetasSemDadosException extends RuntimeException
{
}

/**
 * Metas de transparência da 1ª Vara Crime de Ilhéus, com cache em arquivo.
 *
 * Dados públicos. O cache existe para que requisições repetidas não gerem uma
 * chamada de saída ao TJBA cada (REI-761): uma única busca por janela de TTL,
 * protegida por trava, e a última cópia boa servida quando o TJBA falhar.
 */
final class TjbaMetasCartorio
{
    public const COD_CNJ_COMARCA = 2146;
    public const COD_CNJ_UNIDADE = 4701;
    public const TTL_SECONDS = 1800;
    public const MAX_STALE_SECONDS = 86400;
    public const FAILURE_BACKOFF_SECONDS = 60;
    private const ENDPOINT_BASE = 'https://transparencia-service-api.tjba.jus.br/metas/filtro';
    private const MAX_BYTES = 1048576;
    private const META_ORDER = [
        'meta1',
        'meta2_1Grau',
        'meta2_2Grau',
        'meta2Jeetr',
        'meta2Antigos',
        'meta4',
        'meta6',
        'meta7Indigenas',
        'meta7Quilombolas',
        'meta8Vd',
        'meta8Feminicidio',
        'meta10_1Grau',
        'meta10_2Grau',
    ];

    public static function caminhoCache(): string
    {
        return dirname(__DIR__, 2) . '/storage/cache/tjba-metas-cartorio.json';
    }

    /**
     * @param null|callable(): array $buscar Transporte injetável apenas para validação isolada.
     * @return array{payload: array, origem: string}
     */
    public static function obter(string $path, ?callable $buscar = null, ?int $agora = null): array
    {
        $buscar ??= self::buscar(...);
        $agora ??= time();

        if (!self::garantirPasta(dirname($path))) {
            // Sem pasta gravável não há cache; a rota continua exigindo sessão.
            return ['payload' => self::montarPayload($buscar()), 'origem' => 'tjba'];
        }

        $cache = self::lerCache($path);
        if ($cache !== null && $agora - $cache['gravado_em'] < self::TTL_SECONDS) {
            return ['payload' => $cache['payload'], 'origem' => 'cache'];
        }

        $lock = fopen($path . '.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('Não foi possível abrir a trava do cache de metas.');
        }

        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                // Outro processo já está buscando: serve a cópia que houver em vez de repetir a chamada.
                if ($cache !== null && $agora - $cache['gravado_em'] < self::MAX_STALE_SECONDS) {
                    return ['payload' => $cache['payload'], 'origem' => 'cache_expirado'];
                }
                if (!flock($lock, LOCK_EX)) {
                    throw new RuntimeException('Não foi possível obter a trava do cache de metas.');
                }
            }

            // Quem esperou a trava pode encontrar o cache já renovado.
            $cache = self::lerCache($path);
            if ($cache !== null && $agora - $cache['gravado_em'] < self::TTL_SECONDS) {
                return ['payload' => $cache['payload'], 'origem' => 'cache'];
            }

            $falhaEm = self::lerFalha($path);
            if ($falhaEm !== null && $agora - $falhaEm < self::FAILURE_BACKOFF_SECONDS) {
                if ($cache !== null && $agora - $cache['gravado_em'] < self::MAX_STALE_SECONDS) {
                    return ['payload' => $cache['payload'], 'origem' => 'cache_expirado'];
                }
                throw new RuntimeException('API do TJBA falhou há pouco; nova tentativa adiada.');
            }

            try {
                $payload = self::montarPayload($buscar());
            } catch (RuntimeException $exception) {
                self::gravarAtomico($path . '.falha', (string) $agora);
                if ($cache !== null && $agora - $cache['gravado_em'] < self::MAX_STALE_SECONDS) {
                    return ['payload' => $cache['payload'], 'origem' => 'cache_expirado'];
                }
                throw $exception;
            }

            self::gravarAtomico($path, json_encode(
                ['gravado_em' => $agora, 'payload' => $payload],
                JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
            ));
            if (is_file($path . '.falha')) {
                @unlink($path . '.falha');
            }

            return ['payload' => $payload, 'origem' => 'tjba'];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function montarPayload(array $decoded): array
    {
        $items = self::normalizeItems($decoded);
        if ($items === []) {
            throw new TjbaMetasSemDadosException('Nenhum dado de metas retornado pela API do TJBA.');
        }

        $selected = self::selectFirstUnique($items);
        $metas = [];
        foreach (self::META_ORDER as $metaKey) {
            $metas[$metaKey] = $selected[$metaKey] ?? null;
        }

        return [
            'comarca' => (string) ($selected['comarca'] ?? ''),
            'vara' => (string) ($selected['unidade'] ?? ''),
            'codCnjComarca' => (string) ($selected['codCnjComarca'] ?? ''),
            'codCnjUnidade' => (string) ($selected['codCnjUnidade'] ?? ''),
            'ano' => (string) ($selected['ano'] ?? ''),
            'metas' => $metas,
        ];
    }

    private static function normalizeItems(array $decoded): array
    {
        if (isset($decoded['value']) && is_array($decoded['value'])) {
            return array_values(array_filter($decoded['value'], 'is_array'));
        }
        if (array_is_list($decoded)) {
            return array_values(array_filter($decoded, 'is_array'));
        }

        return [];
    }

    private static function selectFirstUnique(array $items): array
    {
        $seen = [];
        foreach ($items as $item) {
            $key = implode('|', [
                (string) ($item['codCnjComarca'] ?? ''),
                (string) ($item['codCnjUnidade'] ?? ''),
                (string) ($item['ano'] ?? ''),
            ]);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            return $item;
        }

        return $items[0];
    }

    /** @return array{gravado_em: int, payload: array}|null */
    private static function lerCache(string $path): ?array
    {
        if (!is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path, false, null, 0, self::MAX_BYTES);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || !is_int($data['gravado_em'] ?? null) || !is_array($data['payload'] ?? null)) {
            return null;
        }

        return ['gravado_em' => $data['gravado_em'], 'payload' => $data['payload']];
    }

    private static function lerFalha(string $path): ?int
    {
        $raw = is_file($path . '.falha') ? @file_get_contents($path . '.falha') : false;
        return is_string($raw) && ctype_digit(trim($raw)) ? (int) trim($raw) : null;
    }

    private static function garantirPasta(string $dir): bool
    {
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            return false;
        }

        return is_writable($dir);
    }

    private static function gravarAtomico(string $path, string $content): void
    {
        $tmp = tempnam(dirname($path), '.metas-tjba-');
        if ($tmp === false) {
            throw new RuntimeException('Não foi possível criar a cópia temporária do cache de metas.');
        }
        try {
            if (file_put_contents($tmp, $content) !== strlen($content) || !rename($tmp, $path)) {
                throw new RuntimeException('Não foi possível gravar o cache de metas.');
            }
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    private static function buscar(): array
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('cURL não está habilitado no servidor.');
        }

        $url = self::ENDPOINT_BASE . '?' . http_build_query([
            'codCnjComarca' => self::COD_CNJ_COMARCA,
            'codCnjUnidade' => self::COD_CNJ_UNIDADE,
        ]);
        $raw = '';
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$raw): int {
                if (strlen($raw) + strlen($chunk) > self::MAX_BYTES) {
                    return 0;
                }
                $raw .= $chunk;
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);

        if ($ok !== true || $raw === '') {
            throw new RuntimeException('Falha ao consultar a API do TJBA.');
        }
        if ($status >= 400) {
            throw new RuntimeException('API do TJBA retornou erro HTTP ' . $status . '.');
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Resposta inválida da API do TJBA.');
        }

        return $decoded;
    }
}
