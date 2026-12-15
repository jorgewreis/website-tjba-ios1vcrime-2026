<?php
declare(strict_types=1);

/**
 * REI-762: checkToken.php não pode devolver o hash do token de sessão
 * (token_acesso) nem detalhes de exceção. Rota real com dependências sintéticas.
 */

$repo = dirname(__DIR__, 2);
$root = sys_get_temp_dir() . '/rei762-' . bin2hex(random_bytes(8));
$created = [];

function rei762Write(string $root, string $relative, string $content, array &$created): string
{
    $path = $root . '/' . $relative;
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0700, true);
    }
    file_put_contents($path, $content);
    $created[] = $path;
    return $path;
}

function rei762Run(string $driver, string $mode): array
{
    $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $env = ['REI762_MODE' => $mode, 'PATH' => (string) getenv('PATH'), 'SystemRoot' => (string) getenv('SystemRoot')];
    $process = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=', $driver], $descriptors, $pipes, null, $env);
    if (!is_resource($process)) {
        throw new RuntimeException('Não foi possível iniciar o PHP filho.');
    }
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
    preg_match('/HTTP_STATUS:(\d+)/', $stderr, $match);
    return [(string) $stdout, (string) $stderr, (int) ($match[1] ?? 0)];
}

function rei762Assert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

try {
    $route = rei762Write($root, 'public/admin/api/checkToken.php', (string) file_get_contents($repo . '/public/admin/api/checkToken.php'), $created);
    rei762Write($root, 'app/helpers/ApiErrorReporter.php', (string) file_get_contents($repo . '/app/helpers/ApiErrorReporter.php'), $created);
    rei762Write($root, 'config/config.php', "<?php\n", $created);
    rei762Write($root, 'config/security.php', <<<'PHP'
<?php
final class Security {
    public static bool $cleared = false;
    public static function isAuthenticated(): bool { return getenv('REI762_MODE') !== 'anon'; }
    public static function getToken(): ?string { return 'synthetic-session-token'; }
    public static function getUserId(): ?string { return 'U-SINTETICO'; }
    public static function clearAuthenticatedSession(): void { self::$cleared = true; }
}
PHP, $created);
    rei762Write($root, 'app/models/Usuario.php', <<<'PHP'
<?php
final class Usuario {
    public function validarToken(string $token): ?array {
        $mode = getenv('REI762_MODE');
        if ($mode === 'boom') { throw new RuntimeException('REI762_DB_SENTINEL senha=segredo'); }
        if ($mode === 'expired') { return null; }
        // Simula o formato antigo, que ainda trazia o hash do token.
        return ['id_usuario' => 'U-SINTETICO', 'nome' => 'Usuária Sintética', 'token_acesso' => 'REI762_HASH_SENTINEL'];
    }
}
PHP, $created);
    $driver = rei762Write($root, 'driver.php', "<?php register_shutdown_function(static function (): void { fwrite(STDERR, 'HTTP_STATUS:' . http_response_code()); }); require " . var_export($route, true) . ";\n", $created);

    [$out, $err, $status] = rei762Run($driver, 'ok');
    $json = json_decode($out, true);
    rei762Assert($status === 200, 'Sessão válida deveria responder 200: ' . $status . ' ' . $err);
    rei762Assert(is_array($json) && ($json['valid'] ?? null) === true && ($json['success'] ?? null) === true, 'Consumidores leem valid/success: ' . $out);
    rei762Assert(array_keys($json['user'] ?? []) === ['id_usuario', 'nome'], 'user deveria ter só id_usuario e nome: ' . $out);
    rei762Assert(!str_contains($out, 'token_acesso') && !str_contains($out, 'REI762_HASH_SENTINEL'), 'token_acesso vazou na resposta: ' . $out);

    [$out, $err, $status] = rei762Run($driver, 'anon');
    rei762Assert($status === 401 && str_contains($out, '"success":false'), 'Sem sessão deveria ser 401: ' . $status . ' ' . $out);

    [$out, $err, $status] = rei762Run($driver, 'expired');
    rei762Assert($status === 401 && !str_contains($out, 'token_acesso'), 'Token expirado deveria ser 401: ' . $status . ' ' . $out);

    [$out, $err, $status] = rei762Run($driver, 'boom');
    rei762Assert($status === 500, 'Falha inesperada deveria ser 500: ' . $status);
    rei762Assert(!str_contains($out . $err, 'REI762_DB_SENTINEL') && !str_contains($out . $err, 'segredo'), 'Detalhe da exceção vazou: ' . $out . $err);
    rei762Assert(str_contains($err, 'api_internal_error endpoint=public/admin/api/checkToken.php exception=RuntimeException'), 'Falha deveria ir ao log limitado: ' . $err);

    // O modelo também não seleciona mais o hash para devolver ao chamador.
    $model = (string) file_get_contents($repo . '/app/models/Usuario.php');
    rei762Assert(preg_match('/function validarToken.*?SELECT\s+([^\n]+)\n/s', $model, $select) === 1, 'validarToken não encontrado.');
    rei762Assert(!str_contains($select[1], 'token_acesso'), 'validarToken ainda seleciona token_acesso: ' . $select[1]);

    echo "PASS REI-762 checkToken sem token_acesso e sem detalhe de exceção\n";
} finally {
    foreach (array_reverse($created) as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
    foreach (['public/admin/api', 'public/admin', 'public', 'app/helpers', 'app/models', 'app', 'config'] as $dir) {
        if (is_dir($root . '/' . $dir)) {
            rmdir($root . '/' . $dir);
        }
    }
    if (is_dir($root)) {
        rmdir($root);
    }
}
