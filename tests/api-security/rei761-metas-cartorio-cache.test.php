<?php
declare(strict_types=1);

/**
 * REI-761: metas-cartorio exige sessão e usa cache. Requisições repetidas não
 * geram uma chamada ao TJBA cada; falha do TJBA serve a última cópia boa.
 * Transporte sintético; nenhuma chamada de rede.
 */

$repo = dirname(__DIR__, 2);
require $repo . '/app/services/TjbaMetasCartorio.php';

function rei761Assert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function rei761RemoveTree(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $dir . '/' . $entry;
        is_dir($path) ? rei761RemoveTree($path) : unlink($path);
    }
    rmdir($dir);
}

$root = sys_get_temp_dir() . '/rei761-' . bin2hex(random_bytes(8));
$path = $root . '/cache/tjba-metas-cartorio.json';
$resposta = ['value' => [
    ['codCnjComarca' => 2146, 'codCnjUnidade' => 4701, 'ano' => 2026, 'comarca' => 'ILHEUS', 'unidade' => '1ª VARA CRIME', 'meta1' => 101.5],
    ['codCnjComarca' => 2146, 'codCnjUnidade' => 4701, 'ano' => 2026, 'comarca' => 'ILHEUS', 'unidade' => 'duplicada', 'meta1' => 0],
]];
$chamadas = 0;
$ok = static function () use (&$chamadas, $resposta): array {
    $chamadas++;
    return $resposta;
};
$falha = static function () use (&$chamadas): array {
    $chamadas++;
    throw new RuntimeException('TJBA fora do ar (sintético)');
};

try {
    $t0 = 1_800_000_000;

    // Primeira chamada vai ao TJBA e cria a pasta do cache.
    $r = TjbaMetasCartorio::obter($path, $ok, $t0);
    rei761Assert($r['origem'] === 'tjba' && $chamadas === 1, 'Primeira chamada deveria buscar no TJBA.');
    rei761Assert($r['payload']['vara'] === '1ª VARA CRIME' && $r['payload']['metas']['meta1'] === 101.5, 'Payload normalizado incorreto.');
    rei761Assert(array_key_exists('meta10_2Grau', $r['payload']['metas']), 'Todas as metas deveriam estar presentes.');

    // Repetições dentro do TTL não chamam o TJBA.
    for ($i = 1; $i <= 50; $i++) {
        $r = TjbaMetasCartorio::obter($path, $ok, $t0 + $i * 10);
        rei761Assert($r['origem'] === 'cache', 'Dentro do TTL deveria servir cache.');
    }
    rei761Assert($chamadas === 1, 'Requisições repetidas geraram chamadas ao TJBA: ' . $chamadas);

    // Após o TTL, uma nova busca.
    $t1 = $t0 + TjbaMetasCartorio::TTL_SECONDS + 1;
    $r = TjbaMetasCartorio::obter($path, $ok, $t1);
    rei761Assert($r['origem'] === 'tjba' && $chamadas === 2, 'Após o TTL deveria renovar.');

    // TJBA falha com cache expirado: serve a cópia antiga.
    $t2 = $t1 + TjbaMetasCartorio::TTL_SECONDS + 1;
    $r = TjbaMetasCartorio::obter($path, $falha, $t2);
    rei761Assert($r['origem'] === 'cache_expirado' && $r['payload']['metas']['meta1'] === 101.5, 'Falha deveria servir cópia antiga.');
    rei761Assert($chamadas === 3, 'A falha deveria ter tentado uma vez.');

    // Logo após a falha, não insiste no TJBA (espera o intervalo).
    $r = TjbaMetasCartorio::obter($path, $falha, $t2 + 5);
    rei761Assert($r['origem'] === 'cache_expirado' && $chamadas === 3, 'Intervalo após falha não foi respeitado.');

    // Passado o intervalo, tenta de novo e recupera.
    $r = TjbaMetasCartorio::obter($path, $ok, $t2 + TjbaMetasCartorio::FAILURE_BACKOFF_SECONDS + 1);
    rei761Assert($r['origem'] === 'tjba' && $chamadas === 4, 'Deveria recuperar após o intervalo.');

    // Trava ocupada por outro processo: serve a cópia sem chamar o TJBA.
    $t3 = $t2 + TjbaMetasCartorio::FAILURE_BACKOFF_SECONDS + 1 + TjbaMetasCartorio::TTL_SECONDS + 1;
    $lock = fopen($path . '.lock', 'c');
    rei761Assert(flock($lock, LOCK_EX | LOCK_NB), 'Não obteve a trava de teste.');
    try {
        $r = TjbaMetasCartorio::obter($path, $ok, $t3);
        rei761Assert($r['origem'] === 'cache_expirado' && $chamadas === 4, 'Com trava ocupada deveria servir cópia.');
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    // Sem cache e com TJBA fora: erro, e a repetição imediata também não chama o TJBA.
    $vazio = $root . '/vazio/tjba-metas-cartorio.json';
    $erro = false;
    try {
        TjbaMetasCartorio::obter($vazio, $falha, $t0);
    } catch (RuntimeException) {
        $erro = true;
    }
    rei761Assert($erro && $chamadas === 5, 'Sem cache, a falha deveria propagar.');
    $erro = false;
    try {
        TjbaMetasCartorio::obter($vazio, $falha, $t0 + 1);
    } catch (RuntimeException) {
        $erro = true;
    }
    rei761Assert($erro && $chamadas === 5, 'Falhas repetidas sem cache não podem chamar o TJBA a cada requisição.');

    // Resposta sem linhas: exceção específica.
    $semDados = false;
    try {
        TjbaMetasCartorio::obter($root . '/sem-dados/c.json', static fn(): array => ['value' => []], $t0);
    } catch (TjbaMetasSemDadosException) {
        $semDados = true;
    }
    rei761Assert($semDados, 'Resposta vazia deveria gerar TjbaMetasSemDadosException.');

    // Cache corrompido é ignorado e substituído.
    file_put_contents($path, '{corrompido');
    $r = TjbaMetasCartorio::obter($path, $ok, $t0);
    rei761Assert($r['origem'] === 'tjba' && is_array(json_decode((string) file_get_contents($path), true)), 'Cache corrompido deveria ser refeito.');

    // A rota exige sessão antes de qualquer chamada de saída.
    $route = (string) file_get_contents($repo . '/public/api/tjba/metas-cartorio.php');
    $authPos = strpos($route, 'Security::isAuthenticated()');
    $fetchPos = strpos($route, 'TjbaMetasCartorio::obter(');
    rei761Assert($authPos !== false && $fetchPos !== false && $authPos < $fetchPos, 'A rota deveria autenticar antes de buscar metas.');
    rei761Assert(!str_contains($route, 'curl_init'), 'A rota não deveria fazer chamada de saída direta.');

    // Execução real da rota com dependências sintéticas: anônimo = 401 sem buscar.
    $site = $root . '/site';
    foreach (['public/api/tjba', 'app/helpers', 'app/services', 'config'] as $dir) {
        mkdir($site . '/' . $dir, 0700, true);
    }
    copy($repo . '/public/api/tjba/metas-cartorio.php', $site . '/public/api/tjba/metas-cartorio.php');
    copy($repo . '/app/helpers/ApiErrorReporter.php', $site . '/app/helpers/ApiErrorReporter.php');
    file_put_contents($site . '/app/helpers/BootstrapHelper.php', "<?php\n");
    file_put_contents($site . '/config/security.php', '<?php final class Security { public static function isAuthenticated(): bool { return getenv("REI761_AUTH") === "1"; } }');
    file_put_contents($site . '/app/services/TjbaMetasCartorio.php', <<<'PHP'
<?php
final class TjbaMetasSemDadosException extends RuntimeException {}
final class TjbaMetasCartorio {
    public static function caminhoCache(): string { return ''; }
    public static function obter(string $path): array {
        fwrite(STDERR, 'REI761_FETCH_CALLED');
        return ['payload' => ['vara' => 'sintética', 'metas' => []], 'origem' => 'cache'];
    }
}
PHP);
    $driver = $site . '/driver.php';
    file_put_contents($driver, "<?php register_shutdown_function(static function (): void { fwrite(STDERR, 'HTTP_STATUS:' . http_response_code()); }); require " . var_export($site . '/public/api/tjba/metas-cartorio.php', true) . ";\n");
    foreach (['0' => 401, '1' => 200] as $auth => $expected) {
        $process = proc_open([PHP_BINARY, $driver], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, [
            'REI761_AUTH' => (string) $auth, 'PATH' => (string) getenv('PATH'), 'SystemRoot' => (string) getenv('SystemRoot'),
        ]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        rei761Assert(str_contains($stderr, 'HTTP_STATUS:' . $expected), 'Status inesperado (auth=' . $auth . '): ' . $stdout . $stderr);
        rei761Assert(str_contains($stderr, 'REI761_FETCH_CALLED') === ($expected === 200), 'Busca indevida ou ausente (auth=' . $auth . ').');
    }

    echo "PASS REI-761 metas-cartorio: sessão obrigatória, cache, trava e cópia em falha\n";
} finally {
    rei761RemoveTree($root);
}
