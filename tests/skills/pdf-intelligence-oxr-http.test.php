<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);
if (!function_exists('curl_init')) throw new RuntimeException('ext-curl é necessária para o teste local do gateway.');
require_once $root . '/app/services/PdfIntelligenceOXRGateway.php';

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

/** @param list<string> $arguments @return array<string,mixed> */
function dockerInspectJson(array $arguments): array
{
    $command = array_merge(['docker'], $arguments);
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Docker CLI não está disponível para atestar o MySQL descartável.');
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0 || !is_string($stdout)) {
        throw new RuntimeException('Não foi possível verificar o container/rede do MySQL sintético: ' . trim((string) $stderr));
    }
    $decoded = json_decode($stdout, true);
    if (!is_array($decoded)) throw new RuntimeException('Docker retornou metadados inválidos do MySQL sintético.');
    return $decoded;
}

function assertDisposableMysqlContainer(string $host, string $port): void
{
    $containerId = strtolower(trim((string) getenv('PDFI_TEST_DB_CONTAINER_ID')));
    $networkName = trim((string) getenv('PDFI_TEST_DB_NETWORK'));
    $imageName = trim((string) getenv('PDFI_TEST_DB_IMAGE_NAME'));
    $imageId = strtolower(trim((string) getenv('PDFI_TEST_DB_IMAGE_ID')));
    $volumeName = strtolower(trim((string) getenv('PDFI_TEST_DB_VOLUME')));
    if (preg_match('/^[a-f0-9]{64}$/', $containerId) !== 1
        || preg_match('/^pdfi-oxr-auth-[a-zA-Z0-9-]+$/', $networkName) !== 1
        || preg_match('/^mysql:8\.4\.(?:13|7@sha256:[a-f0-9]{64})$/', $imageName) !== 1
        || preg_match('/^sha256:[a-f0-9]{64}$/', $imageId) !== 1
        || preg_match('/^[a-f0-9]{64}$/', $volumeName) !== 1) {
        throw new RuntimeException('A prova HTTP exige atestação do container MySQL descartável e da rede isolada.');
    }

    $container = dockerInspectJson(['inspect', '--format', '{{json .}}', $containerId]);
    if (!is_array($container)
        || strtolower((string) ($container['Id'] ?? '')) !== $containerId
        || ($container['State']['Status'] ?? null) !== 'running'
        || ($container['HostConfig']['AutoRemove'] ?? false) !== true
        || ($container['Config']['Image'] ?? null) !== $imageName
        || strtolower((string) ($container['Image'] ?? '')) !== $imageId
        || !empty($container['HostConfig']['Binds'])) {
        throw new RuntimeException('MySQL precisa ser container mysql 8.4 sem bind mount, ativo e configurado para remoção automática.');
    }

    $mounts = $container['Mounts'] ?? null;
    if (!is_array($mounts) || count($mounts) !== 1
        || ($mounts[0]['Type'] ?? null) !== 'volume'
        || ($mounts[0]['Destination'] ?? null) !== '/var/lib/mysql'
        || strtolower((string) ($mounts[0]['Name'] ?? '')) !== $volumeName) {
        throw new RuntimeException('MySQL deve usar somente volume anônimo descartável para seus dados.');
    }

    $networks = $container['NetworkSettings']['Networks'] ?? null;
    $mysqlIp = (string) ($networks[$networkName]['IPAddress'] ?? '');
    if (!is_array($networks) || count($networks) !== 1 || $mysqlIp === ''
        || $host !== $mysqlIp
        || (string) ($container['HostConfig']['NetworkMode'] ?? null) !== $networkName
        || !empty($container['HostConfig']['PortBindings'])
        || !empty($container['NetworkSettings']['Ports']['3306/tcp'])) {
        throw new RuntimeException('Container MySQL está conectado a uma rede inesperada.');
    }
    $network = dockerInspectJson(['network', 'inspect', '--format', '{{json .}}', $networkName]);
    if (!is_array($network)
        || ($network['Name'] ?? null) !== $networkName
        || ($network['Driver'] ?? null) !== 'bridge'
        || ($network['Internal'] ?? false) !== true
        || array_keys($network['Containers'] ?? []) !== [$containerId]) {
        throw new RuntimeException('MySQL deve usar uma rede bridge interna conectada somente ao container descartável.');
    }
}

/** @return array{PDO,string,array<string,string>} */
function createSyntheticAuthDatabase(): array
{
    $host = strtolower(trim((string) getenv('PDFI_TEST_DB_HOST')));
    $port = trim((string) getenv('PDFI_TEST_DB_PORT'));
    $databasePrefix = trim((string) getenv('PDFI_TEST_DB_NAME'));
    $user = (string) getenv('PDFI_TEST_DB_USER');
    $password = (string) getenv('PDFI_TEST_DB_PASS');
    if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false
        || $port === '' || !ctype_digit($port) || (int) $port < 1 || (int) $port > 65535
        || preg_match('/^pdfi_oxr_test(?:_[a-zA-Z0-9]+)?$/', $databasePrefix) !== 1
        || $user === '' || $password === '' || getenv('PDFI_TEST_DB_PASS') === false) {
        throw new RuntimeException('PDFI_TEST_DB_HOST/PORT/NAME/USER/PASS devem apontar para o MySQL sintético local e usar prefixo pdfi_oxr_test; a prova positiva não pode ser ignorada.');
    }
    assertDisposableMysqlContainer($host, $port);

    $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
    try {
        $admin = new PDO('mysql:host=' . $host . ';port=' . $port . ';charset=utf8mb4', $user, $password, $options);
    } catch (Throwable $exception) {
        throw new RuntimeException('Não foi possível conectar ao MySQL sintético local.', 0, $exception);
    }
    $database = $databasePrefix . '_' . bin2hex(random_bytes(8));
    $admin->exec('CREATE DATABASE `' . $database . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $environment = [
        'APP_ENV' => 'local',
        'DB_HOST' => $host,
        'DB_PORT' => $port,
        'DB_NAME' => $database,
        'DB_USER' => $user,
        'DB_PASS' => $password,
        'DB_CHARSET' => 'utf8mb4',
    ];

    try {
        $db = new PDO('mysql:host=' . $host . ';port=' . $port . ';dbname=' . $database . ';charset=utf8mb4', $user, $password, $options);
        $db->exec("CREATE TABLE usuarios (
            id_usuario VARCHAR(64) NOT NULL PRIMARY KEY,
            token_acesso CHAR(64) NOT NULL,
            token_expira DATETIME NOT NULL,
            cadastro_ativo TINYINT(1) NOT NULL DEFAULT 1
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $db->exec("CREATE TABLE usuario_perfil (
            usuario VARCHAR(64) NOT NULL,
            perfil VARCHAR(64) NOT NULL,
            PRIMARY KEY (usuario, perfil)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $userId = 'PDFI-TEST-' . bin2hex(random_bytes(8));
        $token = bin2hex(random_bytes(24));
        $statement = $db->prepare('INSERT INTO usuarios (id_usuario, token_acesso, token_expira, cadastro_ativo) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 1 HOUR), 1)');
        $statement->execute([$userId, hash('sha256', $token)]);
        $statement = $db->prepare('INSERT INTO usuario_perfil (usuario, perfil) VALUES (?, ?)');
        $statement->execute([$userId, 'SERVIDOR-CARTORIO']);
        return [$admin, $database, $environment + ['PDFI_SYNTHETIC_USER_ID' => $userId, 'PDFI_SYNTHETIC_TOKEN' => $token]];
    } catch (Throwable $exception) {
        try {
            $admin->exec('DROP DATABASE IF EXISTS `' . $database . '`');
            $statement = $admin->prepare('SELECT COUNT(*) FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = ?');
            $statement->execute([$database]);
            if ((int) $statement->fetchColumn() !== 0) throw new RuntimeException('Base sintética ainda existe após a remoção.');
        } catch (Throwable $cleanupException) {
            throw new RuntimeException('Falha ao remover a base MySQL criada para a sessão sintética.', 0, $cleanupException);
        }
        throw new RuntimeException('Não foi possível preparar o esquema sintético de autenticação.', 0, $exception);
    }
}

function seedSyntheticSession(string $sessionDirectory, string $sessionId, array $values): void
{
    if (!is_dir($sessionDirectory) && !mkdir($sessionDirectory, 0700, true) && !is_dir($sessionDirectory)) {
        throw new RuntimeException('Não foi possível criar o diretório temporário de sessão sintética.');
    }
    $realDirectory = realpath($sessionDirectory);
    if ($realDirectory === false || is_link($sessionDirectory)) throw new RuntimeException('Diretório de sessão sintética não é confiável.');
    session_save_path($realDirectory);
    session_id($sessionId);
    if (!session_start()) throw new RuntimeException('Não foi possível iniciar a sessão sintética.');
    $_SESSION = $values;
    session_write_close();
}

/** @return array<string,int> */
function readUpstreamStats(string $path): array
{
    $decoded = json_decode((string) @file_get_contents($path), true);
    return is_array($decoded) ? array_map('intval', $decoded) : [];
}

/** @param list<string> $errors */
function cleanupAttempt(array &$errors, string $resource, callable $cleanup): void
{
    try {
        $cleanup();
    } catch (Throwable) {
        $errors[] = $resource;
    }
}

function stopPhpServer(array $server): void
{
    [$process, $pipes] = $server;
    proc_terminate($process);
    $stopped = false;
    for ($attempt = 0; $attempt < 50; $attempt++) {
        $status = proc_get_status($process);
        if (!is_array($status) || ($status['running'] ?? false) !== true) {
            $stopped = true;
            break;
        }
        usleep(10_000);
    }
    foreach (array_slice($pipes, 1) as $pipe) if (is_resource($pipe)) fclose($pipe);
    proc_close($process);
    if (!$stopped) throw new RuntimeException('Servidor PHP sintético continuou ativo após o término solicitado.');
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
$statsFile = $temp . DIRECTORY_SEPARATOR . 'upstream-stats.json';
$sessionDirectory = $temp . DIRECTORY_SEPARATOR . 'sessions';
$sessionId = 'pdfitest' . bin2hex(random_bytes(12));
$syntheticAdmin = null;
$syntheticDatabase = null;
$upstreamPort = 0;
$bridgePort = 0;
$upstream = null;
$bridge = null;
$unavailableDbBridge = null;
$publicApi = null;
try {
    if (file_put_contents($fixture, "%PDF-1.4\n% fixture fictício de teste\n%%EOF\n") === false
        || file_put_contents($modeFile, 'ok') === false
        || file_put_contents($statsFile, '{}') === false) {
        throw new RuntimeException('Não foi possível preparar os arquivos sintéticos temporários.');
    }
    $upstreamPort = freePort();
    $bridgePort = freePort();
    $baseEnvironment = getenv();
    if (!is_array($baseEnvironment)) $baseEnvironment = [];
    $baseEnvironment['OXR_TEST_MODE_FILE'] = $modeFile;
    $baseEnvironment['OXR_TEST_STATS_FILE'] = $statsFile;
    $upstream = startPhpServer(__DIR__ . '/pdf-intelligence-oxr-fake-upstream.php', $upstreamPort, $baseEnvironment);
    [$syntheticAdmin, $syntheticDatabase, $syntheticDbEnvironment] = createSyntheticAuthDatabase();
    $dbEnvironment = array_intersect_key($syntheticDbEnvironment, array_flip(['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASS', 'DB_CHARSET']));
    $bridgeEnvironment = $baseEnvironment;
    $bridgeEnvironment = array_merge($bridgeEnvironment, $dbEnvironment);
    $bridgeEnvironment['PDF_INTELLIGENCE_OXR_ENABLED'] = '1';
    $bridgeEnvironment['OXR_PRIVATE_BASE_URL'] = 'http://127.0.0.1:' . $upstreamPort;
    $bridgeEnvironment['OXR_PRIVATE_API_KEY'] = 'test-key';
    $bridgeEnvironment['HTTP_PROXY'] = 'http://127.0.0.1:1';
    $bridgeEnvironment['HTTPS_PROXY'] = 'http://127.0.0.1:1';
    $bridgeEnvironment['ALL_PROXY'] = 'http://127.0.0.1:1';
    $bridgeEnvironment['NO_PROXY'] = '';
    $bridge = startPhpServer(__DIR__ . '/pdf-intelligence-oxr-http-bridge.php', $bridgePort, $bridgeEnvironment);
    $unavailableDbPort = freePort();
    $unavailableDbEnvironment = $bridgeEnvironment;
    $unavailableDbEnvironment['DB_NAME'] = $syntheticDatabase . '_missing';
    $unavailableDbBridge = startPhpServer(__DIR__ . '/pdf-intelligence-oxr-http-bridge.php', $unavailableDbPort, $unavailableDbEnvironment);
    $publicApiPort = freePort();
    $publicEnvironment = $baseEnvironment;
    $publicEnvironment = array_merge($publicEnvironment, $syntheticDbEnvironment);
    $publicEnvironment['APP_SESSION_PATH'] = $sessionDirectory;
    $publicEnvironment['PDF_INTELLIGENCE_OXR_ENABLED'] = '1';
    $publicEnvironment['OXR_PRIVATE_BASE_URL'] = 'http://127.0.0.1:' . $upstreamPort;
    $publicEnvironment['OXR_PRIVATE_API_KEY'] = 'test-key';
    $sessionToken = (string) $syntheticDbEnvironment['PDFI_SYNTHETIC_TOKEN'];
    $sessionUserId = (string) $syntheticDbEnvironment['PDFI_SYNTHETIC_USER_ID'];
    unset($publicEnvironment['PDFI_SYNTHETIC_TOKEN'], $publicEnvironment['PDFI_SYNTHETIC_USER_ID']);
    seedSyntheticSession($sessionDirectory, $sessionId, [
        'id_usuario' => $sessionUserId,
        'token' => $sessionToken,
        'csrf_token' => 'csrf-' . bin2hex(random_bytes(16)),
        'last_activity_at' => time(),
    ]);
    $csrfToken = (string) (function () use ($sessionDirectory, $sessionId): string {
        session_save_path(realpath($sessionDirectory));
        session_id($sessionId);
        if (!session_start()) throw new RuntimeException('Não foi possível recuperar token CSRF sintético.');
        $token = (string) ($_SESSION['csrf_token'] ?? '');
        session_write_close();
        return $token;
    })();
    $publicApi = startPublicApiServer($root . '/public', $publicApiPort, $publicEnvironment);

    $healthUrl = 'http://127.0.0.1:' . $publicApiPort . '/api/internal/pdf-intelligence/oxr/health.php';
    [$status] = httpRequest($healthUrl);
    if ($status !== 401) throw new RuntimeException('A rota real de health deve negar acesso sem sessão (HTTP ' . $status . ').');
    $parseUrl = 'http://127.0.0.1:' . $publicApiPort . '/api/internal/pdf-intelligence/oxr/parse.php';
    [$status] = httpRequest($parseUrl, ['path' => $fixture], ['Origin: http://127.0.0.1:' . $publicApiPort]);
    if ($status !== 401) throw new RuntimeException('A rota real de parse deve negar upload sem sessão mesmo com origem confiável.');

    $sessionCookie = 'Cookie: PHPSESSID=' . $sessionId;
    [$status, $payload] = httpRequest($healthUrl, null, [$sessionCookie]);
    if ($status !== 200 || ($payload['available'] ?? false) !== true) {
        throw new RuntimeException('Health real com sessão sintética autorizada não alcançou o upstream falso.');
    }
    if ((readUpstreamStats($statsFile)['docs'] ?? 0) !== 1) throw new RuntimeException('Health autorizado não foi confirmado no upstream falso.');

    $originHeader = 'Origin: http://127.0.0.1:' . $publicApiPort;
    [$status] = httpRequest($parseUrl, ['path' => $fixture], [$sessionCookie, $originHeader]);
    if ($status !== 403 || (readUpstreamStats($statsFile)['parse'] ?? 0) !== 0) {
        throw new RuntimeException('POST sem CSRF deve retornar 403 antes de chamar o upstream.');
    }
    [$status] = httpRequest($parseUrl, ['path' => $fixture], [$sessionCookie, $originHeader, 'X-CSRF-Token: token-invalido']);
    if ($status !== 403 || (readUpstreamStats($statsFile)['parse'] ?? 0) !== 0) {
        throw new RuntimeException('POST com CSRF inválido deve retornar 403 sem chamar o upstream.');
    }
    [$status, $payload] = httpRequest($parseUrl, ['path' => $fixture], [$sessionCookie, $originHeader, 'X-CSRF-Token: ' . $csrfToken]);
    if ($status !== 200 || (int) ($payload['code'] ?? -1) !== 0
        || count($payload['data']['result']['outputs']['json']['pages'] ?? []) !== 1
        || (readUpstreamStats($statsFile)['parse'] ?? 0) !== 1) {
        throw new RuntimeException('POST autorizado com CSRF válido não encaminhou PDF sintético à rota real/gateway falso.');
    }

    $lockStatement = $syntheticAdmin->prepare('SELECT GET_LOCK(?, 0)');
    $lockStatement->execute([PdfIntelligenceOXRGateway::CONCURRENCY_LOCK_NAME]);
    if ((int) $lockStatement->fetchColumn() !== 1) throw new RuntimeException('Não foi possível reservar o named lock para o teste de concorrência.');
    try {
        $parseCountBeforeBusy = readUpstreamStats($statsFile)['parse'] ?? 0;
        [$status, $payload] = httpRequest($parseUrl, ['path' => $fixture], [$sessionCookie, $originHeader, 'X-CSRF-Token: ' . $csrfToken]);
        if ($status !== 429 || !isset($payload['error'])
            || (readUpstreamStats($statsFile)['parse'] ?? 0) !== $parseCountBeforeBusy) {
            throw new RuntimeException('O gateway deve recusar com 429 sem chamar o upstream enquanto outro parse possui o named lock.');
        }
    } finally {
        $releaseLock = $syntheticAdmin->prepare('SELECT RELEASE_LOCK(?)');
        $releaseLock->execute([PdfIntelligenceOXRGateway::CONCURRENCY_LOCK_NAME]);
        if ((int) $releaseLock->fetchColumn() !== 1) throw new RuntimeException('O named lock sintético não foi liberado após o caso ocupado.');
    }

    [$status, $payload] = httpRequest($parseUrl, ['path' => $fixture], [$sessionCookie, $originHeader, 'X-CSRF-Token: ' . $csrfToken]);
    if ($status !== 200 || (int) ($payload['code'] ?? -1) !== 0
        || (readUpstreamStats($statsFile)['parse'] ?? 0) !== 2) {
        throw new RuntimeException('O gateway não retomou o processamento após liberação do named lock.');
    }

    [$healthStatus, $health] = httpRequest('http://127.0.0.1:' . $bridgePort . '/health');
    if ($healthStatus !== 200 || ($health['available'] ?? false) !== true) throw new RuntimeException('Health sintético do serviço local falhou.');
    [$status, $payload] = httpRequest('http://127.0.0.1:' . $bridgePort . '/parse', ['path' => $fixture]);
    if ($status !== 200 || (int) ($payload['code'] ?? -1) !== 0 || count($payload['data']['result']['outputs']['json']['pages'] ?? []) !== 1) {
        throw new RuntimeException('Encaminhamento multipart ao OXR sintético não preservou o envelope esperado.');
    }

    $parseCountBeforeDatabaseFailure = readUpstreamStats($statsFile)['parse'] ?? 0;
    [$status, $payload] = httpRequest('http://127.0.0.1:' . $unavailableDbPort . '/parse', ['path' => $fixture]);
    if ($status !== 503 || !isset($payload['error'])
        || (readUpstreamStats($statsFile)['parse'] ?? 0) !== $parseCountBeforeDatabaseFailure) {
        throw new RuntimeException('Falha do MySQL/named lock deve falhar fechada sem encaminhar o PDF ao upstream.');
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

    file_put_contents($modeFile, 'ok');
    [$status, $payload] = httpRequest('http://127.0.0.1:' . $bridgePort . '/parse', ['path' => $fixture]);
    if ($status !== 200 || (int) ($payload['code'] ?? -1) !== 0) {
        throw new RuntimeException('Falhas do upstream não devem manter ocupado o named lock OXR.');
    }

    $invalid = $temp . DIRECTORY_SEPARATOR . 'invalid.pdf';
    file_put_contents($invalid, 'texto fictício não PDF');
    [$status] = httpRequest('http://127.0.0.1:' . $bridgePort . '/parse', ['path' => $invalid]);
    if ($status !== 415) throw new RuntimeException('O gateway deve recusar upload sem assinatura PDF.');
} finally {
    $cleanupErrors = [];
    foreach ([['servidor HTTP das rotas', $publicApi], ['bridge MySQL indisponível', $unavailableDbBridge], ['bridge HTTP de teste', $bridge], ['upstream falso', $upstream]] as [$label, $server]) {
        if (is_array($server)) cleanupAttempt($cleanupErrors, $label, static function () use ($server): void { stopPhpServer($server); });
    }

    $sessionFile = $sessionDirectory . DIRECTORY_SEPARATOR . 'sess_' . $sessionId;
    cleanupAttempt($cleanupErrors, 'sessões PHP temporárias', static function () use ($sessionDirectory, $sessionFile): void {
        if (is_link($sessionDirectory)) throw new RuntimeException('Diretório de sessões inesperadamente simbólico.');
        foreach (glob($sessionDirectory . DIRECTORY_SEPARATOR . '*') ?: [] as $path) {
            if (is_link($path) || !is_file($path) || !str_starts_with(basename($path), 'sess_')) {
                throw new RuntimeException('Artefato inesperado no diretório isolado de sessões.');
            }
            if (!unlink($path)) throw new RuntimeException('Não foi possível remover uma sessão temporária.');
        }
        if (file_exists($sessionFile) || (is_dir($sessionDirectory) && !rmdir($sessionDirectory)) || is_dir($sessionDirectory)) {
            throw new RuntimeException('O diretório isolado de sessões ainda existe.');
        }
    });

    if ($syntheticAdmin instanceof PDO && is_string($syntheticDatabase)) {
        cleanupAttempt($cleanupErrors, 'base MySQL aleatória', static function () use ($syntheticAdmin, $syntheticDatabase): void {
            if (preg_match('/^pdfi_oxr_test_[a-f0-9]{16}$/', $syntheticDatabase) !== 1) throw new RuntimeException('Nome de base temporária fora do padrão.');
            $syntheticAdmin->exec('DROP DATABASE IF EXISTS `' . $syntheticDatabase . '`');
            $statement = $syntheticAdmin->prepare('SELECT COUNT(*) FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = ?');
            $statement->execute([$syntheticDatabase]);
            if ((int) $statement->fetchColumn() !== 0) throw new RuntimeException('A base temporária ainda existe.');
        });
    }
    cleanupAttempt($cleanupErrors, 'arquivos sintéticos', static function () use ($temp): void {
        foreach (glob($temp . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            if (is_dir($file) && !is_link($file)) throw new RuntimeException('Artefato temporário inesperado; limpeza recursiva recusada.');
            if (!unlink($file)) throw new RuntimeException('Não foi possível remover artefato temporário.');
        }
        if (!rmdir($temp) || is_dir($temp)) throw new RuntimeException('O diretório temporário do teste ainda existe.');
    });

    if ($cleanupErrors !== []) throw new RuntimeException('Falha na limpeza de recursos do teste: ' . implode(', ', $cleanupErrors));
}

echo "PASS PDF Intelligence OXR local HTTP gateway with synthetic fixtures\n";
