<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/access/AccessEvaluator.php';
require_once dirname(__DIR__, 2) . '/app/access/GestaoExpedicoesPages.php';

function geNegacaoFail(string $message): void
{
    throw new RuntimeException($message);
}

function geNegacaoCopy(string $from, string $to): void
{
    if (!is_dir(dirname($to)) && !mkdir(dirname($to), 0700, true) && !is_dir(dirname($to))) {
        geNegacaoFail('Falha ao criar laboratório.');
    }
    if (!copy($from, $to)) {
        geNegacaoFail('Falha ao copiar ' . $from);
    }
}

/** @return array{status:int,out:string,err:string} */
function geNegacaoHttp(string $script, string $auth, string $profile, string $csrf, string $marker, string $method, string $origin, string $enabled = '1'): array
{
    $server = [
        'REQUEST_METHOD' => $method,
        'HTTP_HOST' => 'example.invalid',
        'HTTP_ORIGIN' => $origin,
        'HTTP_X_CSRF_TOKEN' => $csrf,
    ];
    $code = 'putenv(' . var_export('TEST_AUTH=' . $auth, true) . ');'
        . 'putenv(' . var_export('GESTAO_EXPEDICOES_ENABLED=' . $enabled, true) . ');'
        . 'putenv(' . var_export('TEST_PROFILE=' . $profile, true) . ');'
        . 'putenv(' . var_export('TEST_CSRF=synthetic-csrf', true) . ');'
        . 'putenv(' . var_export('TEST_MARKER=' . $marker, true) . ');'
        . '$_SESSION=' . var_export(['id_usuario' => 'USR-SINTETICO'], true) . ';'
        . '$_GET=[]; $_POST=[];'
        . '$_SERVER=' . var_export($server, true) . ';'
        . 'register_shutdown_function(static function (): void { fwrite(STDERR, "HTTP:" . http_response_code()); });'
        . 'require ' . var_export($script, true) . ';';
    $process = proc_open([PHP_BINARY, '-r', $code], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        geNegacaoFail('Falha ao iniciar PHP.');
    }
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    if (!is_string($out) || !is_string($err) || !preg_match('/HTTP:(\d+)/', $err, $match)) {
        geNegacaoFail('Resposta sem status em ' . $script . " exit=$exit stderr=$err stdout=$out");
    }

    return ['status' => (int) $match[1], 'out' => $out, 'err' => $err];
}

$operational = ['SERVIDOR-CARTORIO', 'ESTAGIARIO-CARTORIO', 'SERVIDOR-GABINETE', 'ESTAGIARIO-GABINETE'];
$elevated = ['ADMIN', 'CHEFIA', 'DIRETORA', 'MAGISTRADA'];
$deniedProfiles = ['ESTUDANTE', 'CONSULTOR', 'SERVIDOR-AUDIENCIAS', 'ESTAGIARIO-AUDIENCIAS', 'SERVIDOR', 'GABINETE'];
$section = 'Gestão de Expedições';

foreach (GestaoExpedicoesPages::allKeys() as $page) {
    foreach (array_merge($operational, $elevated) as $profile) {
        $allowed = in_array($page, GestaoExpedicoesPages::administrativeKeys(), true)
            ? in_array($profile, $elevated, true)
            : true;
        if (AccessEvaluator::canAccessPage($page, [$profile]) !== $allowed) {
            geNegacaoFail("Página $page perfil $profile");
        }
    }
    foreach ($deniedProfiles as $profile) {
        if (AccessEvaluator::canAccessPage($page, [$profile])) {
            geNegacaoFail("Página $page liberada para $profile");
        }
    }
    if (AccessEvaluator::canAccessPage($page, [])) {
        geNegacaoFail("Página $page liberada sem perfil");
    }
}

foreach (array_merge($operational, $elevated) as $profile) {
    if (!in_array($section, AccessEvaluator::permittedMenuSections([$profile]), true)) {
        geNegacaoFail("Menu sem seção para $profile");
    }
}
foreach (array_merge($deniedProfiles, ['ESTUDANTE']) as $profile) {
    if (in_array($section, AccessEvaluator::permittedMenuSections([$profile]), true)) {
        geNegacaoFail("Menu indevido para $profile");
    }
}

$frame = (string) file_get_contents(dirname(__DIR__, 2) . '/public/frame.php');
$home = (string) file_get_contents(dirname(__DIR__, 2) . '/public/home.php');
if (!str_contains($frame, 'GestaoExpedicoesPages::viewPaths()')) {
    geNegacaoFail('Rotas do módulo ausentes no frame.');
}
foreach (GestaoExpedicoesPages::viewPaths() as $view) {
    if (!is_file(dirname(__DIR__, 2) . '/app/views/internal/' . $view)) {
        geNegacaoFail('View ausente: ' . $view);
    }
}
$geMenuAdminVisivel = ['gestaoexpedicoesregras'];
foreach ($geMenuAdminVisivel as $page) {
    if (!preg_match("/target: '" . preg_quote($page, '/') . "', allowedPerfis: \['ADMIN', 'CHEFIA'\]/", $home)) {
        geNegacaoFail('Menu administrativo visível ausente: ' . $page);
    }
}
$geMenuAdminOculto = array_values(array_diff(GestaoExpedicoesPages::administrativeKeys(), $geMenuAdminVisivel));
foreach ($geMenuAdminOculto as $page) {
    if (preg_match("/target: '" . preg_quote($page, '/') . "'/", $home)) {
        geNegacaoFail('Catálogo administrativo ainda no menu lateral: ' . $page);
    }
}
if (preg_match("/icon:\\s*'[^']*',\\s*label:\\s*'Expedições'/", $home) || preg_match("/icon:\\s*'[^']*',\\s*label:\\s*'Regras de tarefas'/", $home)) {
    geNegacaoFail('Itens visíveis da Gestão de Expedições não devem exibir ícone no menu lateral.');
}
if (!str_contains($home, "target: 'gestaoexpedicoes'")) {
    geNegacaoFail('Atalho operacional ausente no menu.');
}
$homeNormalizado = str_replace("\r\n", "\n", $home);
if (!str_contains($homeNormalizado, "sections.push('Gestão de Expedições');") || !str_contains($homeNormalizado, "else {\n                        sections.push('Sala de Audiências');")) {
    geNegacaoFail('Audiências não pode herdar a seção do módulo.');
}

$source = dirname(__DIR__, 2);
$root = sys_get_temp_dir() . '/gestao-expedicoes-negacao-' . bin2hex(random_bytes(8));
try {
    $apiFrom = $source . '/public/api/gestao-expedicoes';
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($apiFrom, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if (!$file->isFile()) {
            continue;
        }
        $relative = substr($file->getPathname(), strlen($apiFrom) + 1);
        geNegacaoCopy($file->getPathname(), $root . '/public/api/gestao-expedicoes/' . $relative);
    }
    foreach ([
        'app/helpers/ApiAccessGuard.php',
        'app/helpers/BootstrapHelper.php',
        'app/helpers/ApiErrorReporter.php',
        'app/helpers/UserAccessHelper.php',
        'app/helpers/IdGenerator.php',
        'app/helpers/GestaoExpedicoesHistoricoSchema.php',
        'app/helpers/GestaoExpedicoesEstados.php',
        'app/helpers/GestaoExpedicoesTitularCascata.php',
        'app/helpers/ProcessoSetorAuthorization.php',
        'app/helpers/ProcessResponsibleSectorDefault.php',
        'app/access/AccessEvaluator.php',
        'app/access/ProfileNormalizer.php',
        'app/access/PageAccessRegistry.php',
        'app/access/AccessAreas.php',
        'app/access/AccessPolicyVersion.php',
        'app/access/GestaoExpedicoesPages.php',
        'app/access/GestaoExpedicoesRecordAccess.php',
        'app/access/GestaoExpedicoesScope.php',
        'app/services/GestaoExpedicoesCatalogosService.php',
        'app/services/GestaoExpedicoesRegrasService.php',
        'app/services/GestaoExpedicoesService.php',
        'app/services/GestaoExpedicoesTituloTarefa.php',
        'app/repositories/GestaoExpedicoesCatalogosRepository.php',
        'app/repositories/GestaoExpedicoesRegrasRepository.php',
        'app/repositories/GestaoExpedicoesRepository.php',
        'app/helpers/CnjValidator.php',
    ] as $path) {
        geNegacaoCopy($source . '/' . $path, $root . '/' . $path);
    }
    foreach (['app/services', 'app/repositories'] as $copiedDir) {
        $copiedPhp = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $copiedDir, FilesystemIterator::SKIP_DOTS));
        foreach ($copiedPhp as $copied) {
            if (!$copied->isFile() || $copied->getExtension() !== 'php') {
                continue;
            }
            $contents = (string) file_get_contents($copied->getPathname());
            if (preg_match_all("/require_once __DIR__ \\. '([^']+)'/", $contents, $requires) < 1) {
                continue;
            }
            foreach ($requires[1] as $relative) {
                $target = $copied->getPath() . '/' . $relative;
                if (!is_file($target)) {
                    geNegacaoFail('Laboratório sem ' . $relative . ' exigido por ' . $copied->getFilename());
                }
            }
        }
    }
    foreach ([$root . '/app/helpers', $root . '/config'] as $directory) {
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            geNegacaoFail('Falha ao criar laboratório.');
        }
    }
    file_put_contents($root . '/app/helpers/AutoloadHelper.php', "<?php\n");
    file_put_contents($root . '/app/helpers/Conection.php', <<<'PHP'
<?php
function appIsHttpsRequest(): bool { return false; }
final class Conection {
    public static function getInstance(): self {
        file_put_contents((string) getenv('TEST_MARKER'), 'attempt');
        throw new RuntimeException('DB_SENTINEL');
    }
}
PHP);
    file_put_contents($root . '/config/security.php', <<<'PHP'
<?php
final class Security {
    public static function isAuthenticated(): bool { return getenv('TEST_AUTH') === '1'; }
    public static function verifyCSRFToken(?string $token): bool {
        $expected = getenv('TEST_CSRF');
        return is_string($token) && is_string($expected) && $expected !== '' && hash_equals($expected, $token);
    }
}
PHP);
    file_put_contents($root . '/app/helpers/UsuarioPerfisAutorizacao.php', <<<'PHP'
<?php
final class UsuarioPerfisAutorizacao {
    public static function perfisDoUsuario(string $id): array {
        $profile = getenv('TEST_PROFILE');
        return is_string($profile) && $profile !== '' ? [$profile] : [];
    }
}
PHP);

    $endpoints = [];
    $found = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/public/api/gestao-expedicoes', FilesystemIterator::SKIP_DOTS));
    foreach ($found as $file) {
        if (!$file->isFile() || $file->getFilename() === '_bootstrap.php') {
            continue;
        }
        $contents = (string) file_get_contents($file->getPathname());
        if (!preg_match('/gestaoExpedicoesGuard\(\s*\[([^\]]+)\]\s*,\s*(true|false)\s*\)/', $contents, $match)) {
            geNegacaoFail('Endpoint sem guarda: ' . $file->getFilename());
        }
        preg_match_all("/'([^']+)'/", $match[1], $pages);
        $endpoints[] = [
            'path' => $file->getPathname(),
            'name' => substr($file->getPathname(), strlen($root . '/public/api/gestao-expedicoes/')),
            'pages' => $pages[1],
            'write' => $match[2] === 'true',
        ];
    }
    if (count($endpoints) < 20) {
        geNegacaoFail('Matriz incompleta: ' . count($endpoints) . ' endpoints.');
    }

    $roles = [
        ['auth' => '0', 'profile' => 'ESTUDANTE', 'kind' => 'anon'],
        ['auth' => '1', 'profile' => 'ESTUDANTE', 'kind' => 'denied'],
        ['auth' => '1', 'profile' => 'CONSULTOR', 'kind' => 'denied'],
        ['auth' => '1', 'profile' => 'SERVIDOR-AUDIENCIAS', 'kind' => 'denied'],
        ['auth' => '1', 'profile' => 'ESTAGIARIO-AUDIENCIAS', 'kind' => 'denied'],
        ['auth' => '1', 'profile' => 'SERVIDOR', 'kind' => 'denied'],
        ['auth' => '1', 'profile' => 'SERVIDOR-CARTORIO', 'kind' => 'ops'],
        ['auth' => '1', 'profile' => 'ESTAGIARIO-CARTORIO', 'kind' => 'ops'],
        ['auth' => '1', 'profile' => 'SERVIDOR-GABINETE', 'kind' => 'ops'],
        ['auth' => '1', 'profile' => 'ESTAGIARIO-GABINETE', 'kind' => 'ops'],
        ['auth' => '1', 'profile' => 'ADMIN', 'kind' => 'admin'],
        ['auth' => '1', 'profile' => 'CHEFIA', 'kind' => 'admin'],
        ['auth' => '1', 'profile' => 'DIRETORA', 'kind' => 'admin'],
        ['auth' => '1', 'profile' => 'MAGISTRADA', 'kind' => 'admin'],
    ];

    $cases = 0;
    foreach ($endpoints as $endpoint) {
        $adminOnly = $endpoint['pages'] !== [] && count(array_intersect($endpoint['pages'], GestaoExpedicoesPages::administrativeKeys())) === count($endpoint['pages']);
        foreach ($roles as $role) {
            $marker = tempnam(sys_get_temp_dir(), 'ge-marker-');
            if ($marker === false) {
                geNegacaoFail('Falha ao criar marcador.');
            }
            file_put_contents($marker, '');
            $result = geNegacaoHttp(
                $endpoint['path'],
                $role['auth'],
                $role['profile'],
                'synthetic-csrf',
                $marker,
                $endpoint['write'] ? 'POST' : 'GET',
                'http://example.invalid'
            );
            $markerHit = trim((string) file_get_contents($marker)) !== '';
            unlink($marker);
            $allowed = $role['kind'] === 'admin' || ($role['kind'] === 'ops' && !$adminOnly);
            $expected = $role['kind'] === 'anon' ? 401 : ($allowed ? null : 403);
            $label = $endpoint['name'] . ' ' . $role['profile'] . ($role['auth'] === '0' ? ' anônimo' : '');
            if (str_contains($result['out'] . $result['err'], 'DB_SENTINEL') || ($markerHit && !$allowed)) {
                geNegacaoFail("Negação chegou ao banco: $label");
            }
            if ($expected !== null && $result['status'] !== $expected) {
                geNegacaoFail("$label status {$result['status']} esperado $expected; {$result['out']}");
            }
            if ($allowed && in_array($result['status'], [401, 403], true)) {
                geNegacaoFail("$label foi negado com {$result['status']}");
            }
            if ($allowed && !in_array($result['status'], [400, 500], true)) {
                geNegacaoFail("$label passou da guarda com status inesperado {$result['status']}; {$result['out']}");
            }
            $cases++;
        }
        if ($endpoint['write']) {
            $marker = tempnam(sys_get_temp_dir(), 'ge-csrf-');
            if ($marker === false) {
                geNegacaoFail('Falha ao criar marcador.');
            }
            file_put_contents($marker, '');
            $csrfDenied = geNegacaoHttp($endpoint['path'], '1', 'ADMIN', 'token-errado', $marker, 'POST', 'http://example.invalid');
            $originDenied = geNegacaoHttp($endpoint['path'], '1', 'CHEFIA', 'synthetic-csrf', $marker, 'POST', 'http://evil.invalid');
            $markerHit = trim((string) file_get_contents($marker)) !== '';
            unlink($marker);
            if ($csrfDenied['status'] !== 403 || $originDenied['status'] !== 403 || $markerHit || str_contains($csrfDenied['out'] . $originDenied['out'], 'DB_SENTINEL')) {
                geNegacaoFail('CSRF ou origem falhou em ' . $endpoint['name'] . ' csrf=' . $csrfDenied['status'] . ' origem=' . $originDenied['status']);
            }
            $cases += 2;
        }
    }

    // REI-543: com o módulo desativado, nenhum endpoint responde nem chega ao banco.
    foreach ($endpoints as $endpoint) {
        $marker = tempnam(sys_get_temp_dir(), 'ge-off-');
        if ($marker === false) {
            geNegacaoFail('Falha ao criar marcador.');
        }
        $result = geNegacaoHttp(
            $endpoint['path'],
            '1',
            'ADMIN',
            'synthetic-csrf',
            $marker,
            $endpoint['write'] ? 'POST' : 'GET',
            'http://example.invalid',
            '0'
        );
        $markerHit = trim((string) file_get_contents($marker)) !== '';
        unlink($marker);
        if ($result['status'] !== 404 || $markerHit) {
            geNegacaoFail('Módulo desativado respondeu em ' . $endpoint['name'] . ' status=' . $result['status']);
        }
        $cases++;
    }
    foreach (['GestaoExpedicoesPages::enabled()', 'GESTAO_EXPEDICOES_ATIVA'] as $trecho) {
        if (!str_contains($frame . $home, $trecho)) {
            geNegacaoFail('Bloqueio de página ou menu ausente: ' . $trecho);
        }
    }

    echo "PASS matriz de negação da Gestão de Expedições ({$cases} casos HTTP, " . count(GestaoExpedicoesPages::allKeys()) . " rotas)\n";
} finally {
    if (is_dir($root)) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($root);
    }
}
