<?php
/**
 * Configuração para a consulta pública do DataJud (CNJ).
 * A chave da API deve vir de variável de ambiente ou do .env local do projeto.
 */

return (static function (): array {
    $keys = ['DATAJUD_API_KEY', 'DATAJUD_BASE_URL', 'DATAJUD_DEFAULT_ALIAS'];
    $fileValues = [];
    $envPath = dirname(__DIR__, 3) . '/.env';
    if (is_file($envPath)) {
        $lines = file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }

            $eqPos = strpos($line, '=');
            if ($eqPos === false) {
                continue;
            }

            $key = trim(substr($line, 0, $eqPos));
            $value = trim(substr($line, $eqPos + 1), " \t\n\r\0\x0B\"'");
            if (!in_array($key, $keys, true)) {
                continue;
            }
            // Não alterar o ambiente global: o arquivo também pode conter opções
            // de banco, sessão ou outros módulos que já foram inicializados.
            $fileValues[$key] = $value;
        }
    }

    $getConfig = static function (string $key) use ($fileValues): string {
        $envValue = $_ENV[$key] ?? null;
        if (is_string($envValue) && $envValue !== '') {
            return $envValue;
        }
        $processValue = getenv($key);
        if (is_string($processValue) && $processValue !== '') {
            return $processValue;
        }
        return $fileValues[$key] ?? '';
    };

    $defaultAlias = $getConfig('DATAJUD_DEFAULT_ALIAS');
    $defaultAlias = trim((string) $defaultAlias);
    if ($defaultAlias === '') {
        $defaultAlias = 'tjba';
    }

    $baseUrl = $getConfig('DATAJUD_BASE_URL');
    $baseUrl = trim((string) $baseUrl);
    if ($baseUrl === '') {
        $baseUrl = 'https://api-publica.datajud.cnj.jus.br';
    }

    return [
        'base_url' => $baseUrl,
        'default_alias' => $defaultAlias,
        /** @deprecated Mantido para compat.: URL completa antiga; o serviço deriva base_url se necessário */
        'endpoint' => $baseUrl . '/api_publica_' . $defaultAlias . '/_search',
        'api_key' => $getConfig('DATAJUD_API_KEY'),
        'timeout' => 60,
        'connect_timeout' => 10,
    ];
})();
