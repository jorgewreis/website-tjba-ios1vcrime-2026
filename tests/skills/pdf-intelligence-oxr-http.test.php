<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);
if (!function_exists('curl_init')) throw new RuntimeException('ext-curl é necessária para o teste local do gateway.');

function freePort(): int
{
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    if (!is_resource($socket)) throw new RuntimeException('Não foi possível reservar porta de teste.');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    return (int) substr(strrchr($address, ':'), 1);
}

function startPhpServer(string $script, int $port, array $environment): array
{
    $command = [PHP_BINARY, '-S', '127.0.0.1:' . $port, $script];
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname($script), $environment);
    if (!is_resource($process)) throw new RuntimeException('Não foi possível iniciar servidor PHP sintético.');
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    for ($attempt = 0; $attempt < 100; $attempt++) {
        $socket = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $error, 0.05);
        if (is_resource($socket)) { fclose($socket); return [$process, $pipes]; }
        usleep(50_000);
    }
    proc_terminate($process);
    throw new RuntimeException('Servidor PHP sintético não iniciou dentro do limite.');
}

function startPublicApiServer(string $publicRoot, int $port, array $environment): array
{
    $command = [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $publicRoot];
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $publicRoot, $environment);
    if (!is_resource($process)) throw new RuntimeException('Não foi possível iniciar servidor de teste das rotas privadas.');
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    for ($attempt = 0; $attempt < 100; $attempt++) {
        $socket = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $error, 0.05);
        if (is_resource($socket)) { fclose($socket); return [$process, $pipes]; }
        usleep(50_000);
    }
    proc_terminate($process);
    throw new RuntimeException('Servidor PHP de rotas privadas não iniciou dentro do limite.');
}

function stopPhpServer(array $server): void
{
    [$process, $pipes] = $server;
    proc_terminate($process);
    foreach (array_slice($pipes, 1) as $pipe) if (is_resource($pipe)) fclose($pipe);
    proc_close($process);
}

function httpRequest(string $url, ?array $upload = null, array $headers = []): array
{
    $handle = curl_init($url);
    $options = [CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*', CURLOPT_TIMEOUT => 10];
    if ($upload !== null) {
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = ['file' => new CURLFile($upload['path'], 'application/pdf', 'ficticio.pdf')];
    }
    if ($headers !== []) $options[CURLOPT_HTTPHEADER] = $headers;
    curl_setopt_array($handle, $options);
    $body = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    $error = curl_error($handle);
    curl_close($handle);
    if (!is_string($body)) throw new RuntimeException('Falha no HTTP sintético do gateway: ' . $error);
    return [$status, json_decode($body, true)];
}

$temp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pdfi-oxr-' . bin2hex(random_bytes(6));
if (!mkdir($temp, 0700)) throw new RuntimeException('Não foi possível criar a área de teste.');
$fixture = $temp . DIRECTORY_SEPARATOR . 'fictional.pdf';
$modeFile = $temp . DIRECTORY_SEPARATOR . 'mode';
file_put_contents($fixture, "%PDF-1.4\n% fixture fictício de teste\n%%EOF\n");
file_put_contents($modeFile, 'ok');
$upstreamPort = freePort();
$bridgePort = freePort();
$upstream = null;
$bridge = null;
$publicApi = null;
try {
    $baseEnvironment = getenv();
    if (!is_array($baseEnvironment)) $baseEnvironment = [];
    $baseEnvironment['OXR_TEST_MODE_FILE'] = $modeFile;
    $upstream = startPhpServer(__DIR__ . '/pdf-intelligence-oxr-fake-upstream.php', $upstreamPort, $baseEnvironment);
    $bridgeEnvironment = $baseEnvironment;
    $bridgeEnvironment['PDF_INTELLIGENCE_OXR_ENABLED'] = '1';
    $bridgeEnvironment['OXR_PRIVATE_BASE_URL'] = 'http://127.0.0.1:' . $upstreamPort;
    $bridgeEnvironment['OXR_PRIVATE_API_KEY'] = 'test-key';
    $bridgeEnvironment['HTTP_PROXY'] = 'http://127.0.0.1:1';
    $bridgeEnvironment['HTTPS_PROXY'] = 'http://127.0.0.1:1';
    $bridgeEnvironment['ALL_PROXY'] = 'http://127.0.0.1:1';
    $bridgeEnvironment['NO_PROXY'] = '';
    $bridge = startPhpServer(__DIR__ . '/pdf-intelligence-oxr-http-bridge.php', $bridgePort, $bridgeEnvironment);
    $publicApiPort = freePort();
    $publicEnvironment = $baseEnvironment;
    $publicEnvironment['DB_HOST'] = '127.0.0.1';
    $publicEnvironment['DB_NAME'] = 'pdfi_synthetic_unused';
    $publicEnvironment['DB_USER'] = 'pdfi_synthetic_unused';
    $publicEnvironment['DB_PASS'] = 'pdfi_synthetic_unused';
    $publicApi = startPublicApiServer($root . '/public', $publicApiPort, $publicEnvironment);

    $healthUrl = 'http://127.0.0.1:' . $publicApiPort . '/api/internal/pdf-intelligence/oxr/health.php';
    [$status] = httpRequest($healthUrl);
    if ($status !== 401) throw new RuntimeException('A rota real de health deve negar acesso sem sessão (HTTP ' . $status . ').');
    $parseUrl = 'http://127.0.0.1:' . $publicApiPort . '/api/internal/pdf-intelligence/oxr/parse.php';
    [$status] = httpRequest($parseUrl, ['path' => $fixture], ['Origin: http://127.0.0.1:' . $publicApiPort]);
    if ($status !== 401) throw new RuntimeException('A rota real de parse deve negar upload sem sessão mesmo com origem confiável.');

    [$healthStatus, $health] = httpRequest('http://127.0.0.1:' . $bridgePort . '/health');
    if ($healthStatus !== 200 || ($health['available'] ?? false) !== true) throw new RuntimeException('Health sintético do serviço local falhou.');
    [$status, $payload] = httpRequest('http://127.0.0.1:' . $bridgePort . '/parse', ['path' => $fixture]);
    if ($status !== 200 || (int) ($payload['code'] ?? -1) !== 0 || count($payload['data']['result']['outputs']['json']['pages'] ?? []) !== 1) {
        throw new RuntimeException('Encaminhamento multipart ao OXR sintético não preservou o envelope esperado.');
    }

    file_put_contents($modeFile, 'redirect');
    [$status] = httpRequest('http://127.0.0.1:' . $bridgePort . '/parse', ['path' => $fixture]);
    if ($status !== 502) throw new RuntimeException('O gateway não recusou redirect do serviço upstream.');

    file_put_contents($modeFile, 'bad-json');
    [$status, $payload] = httpRequest('http://127.0.0.1:' . $bridgePort . '/parse', ['path' => $fixture]);
    if ($status !== 502 || !isset($payload['error']) || str_contains((string) $payload['error'], 'invalid')) {
        throw new RuntimeException('Resposta upstream malformada deve produzir erro sanitizado.');
    }

    file_put_contents($modeFile, 'too-many-pages');
    [$status, $payload] = httpRequest('http://127.0.0.1:' . $bridgePort . '/parse', ['path' => $fixture]);
    if ($status !== 413 || !isset($payload['error'])) throw new RuntimeException('Limite de páginas OXR não foi aplicado.');

    $invalid = $temp . DIRECTORY_SEPARATOR . 'invalid.pdf';
    file_put_contents($invalid, 'texto fictício não PDF');
    [$status] = httpRequest('http://127.0.0.1:' . $bridgePort . '/parse', ['path' => $invalid]);
    if ($status !== 415) throw new RuntimeException('O gateway deve recusar upload sem assinatura PDF.');
} finally {
    if ($publicApi !== null) stopPhpServer($publicApi);
    if ($bridge !== null) stopPhpServer($bridge);
    if ($upstream !== null) stopPhpServer($upstream);
    foreach (glob($temp . DIRECTORY_SEPARATOR . '*') ?: [] as $file) if (is_file($file)) unlink($file);
    rmdir($temp);
}

echo "PASS PDF Intelligence OXR local HTTP gateway with synthetic fixtures\n";
