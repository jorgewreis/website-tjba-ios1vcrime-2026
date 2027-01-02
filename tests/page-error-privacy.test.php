<?php
declare(strict_types=1);

// Um erro inesperado numa página não mostra caminho, consulta nem argumento, como o CPF de quem entra.
// Uso: php tests/page-error-privacy.test.php (sem rede externa e sem banco)

$root = dirname(__DIR__);
$dir = sys_get_temp_dir() . '/page-error-' . bin2hex(random_bytes(6));
mkdir($dir);
file_put_contents($dir . '/index.php', '<?php require ' . var_export($root . '/config/config.php', true) . ";\n"
    . 'function entrar(string $cpf): void { throw new RuntimeException("SELECT segredo FROM tabela"); } entrar("52998224725");');
$port = random_int(20000, 40000);
$env = ['APP_ENV' => 'local', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '1', 'DB_NAME' => 'fixture', 'DB_USER' => 'fixture', 'DB_PASS' => 'fixture', 'PATH' => (string) getenv('PATH')];
$server = proc_open([PHP_BINARY, '-d', 'display_errors=1', '-d', 'html_errors=1', '-d', 'zend.exception_ignore_args=0', '-S', "127.0.0.1:$port", '-t', $dir], [1 => ['file', "$dir/out", 'w'], 2 => ['file', "$dir/err", 'w']], $pipes, $dir, $env);
try {
    $body = false;
    for ($i = 0; $i < 50 && $body === false; $i++) {
        usleep(100_000);
        $body = @file_get_contents("http://127.0.0.1:$port/", false, stream_context_create(['http' => ['ignore_errors' => true]]));
    }
    $status = $http_response_header[0] ?? '';
    $log = (string) file_get_contents("$dir/err");
    $failures = [];
    if (!is_string($body) || !str_contains($body, 'Não foi possível concluir a operação.')) $failures[] = 'sem a mensagem genérica';
    if (!str_contains($status, '500')) $failures[] = "situação $status";
    foreach (['52998224725', 'segredo', 'RuntimeException', $root] as $private) {
        if (str_contains((string) $body, $private)) $failures[] = "a página mostra $private";
    }
    if (!str_contains($log, 'page_internal_error exception=RuntimeException')) $failures[] = 'o erro não foi registrado';
    if (str_contains($log, '52998224725') || str_contains($log, 'segredo')) $failures[] = 'o registro traz dado privado';
} finally {
    proc_terminate($server);
    array_map('unlink', glob("$dir/*") ?: []);
    rmdir($dir);
}
if ($failures !== []) { fwrite(STDERR, implode("\n", $failures) . "\n"); exit(1); }
echo "OK: erro de página sem dados na tela\n";
