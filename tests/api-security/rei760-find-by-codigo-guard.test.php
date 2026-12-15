<?php
declare(strict_types=1);

/**
 * REI-760: assuntos/classes find-by-codigo rejeitam sessão não validada no banco
 * (token revogado, conta desativada, expirada) com o mesmo 401 das demais APIs,
 * e exigem perfil com acesso à consulta de processos. Guard e regras de acesso
 * reais em cópia isolada; sessão, perfis e banco são sintéticos.
 */

$source = dirname(__DIR__, 2);
$root = sys_get_temp_dir() . '/rei760-' . bin2hex(random_bytes(10));
$files = [];
$put = static function (string $path, string $content) use ($root, &$files): void {
    $target = $root . '/' . $path;
    if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0700, true) && !is_dir(dirname($target))) {
        throw new RuntimeException('Falha ao criar laboratório.');
    }
    if (file_put_contents($target, $content, LOCK_EX) === false) {
        throw new RuntimeException('Falha ao criar fixture.');
    }
    $files[] = $target;
};

try {
    $endpoints = ['public/api/assuntos/find-by-codigo.php', 'public/api/classes/find-by-codigo.php'];
    foreach ($endpoints as $path) {
        $put($path, (string) file_get_contents($source . '/' . $path));
    }
    foreach (['app/helpers/ApiAccessGuard.php', 'app/helpers/ApiErrorReporter.php', 'app/helpers/BootstrapHelper.php', 'app/helpers/UserAccessHelper.php', 'app/access/AccessEvaluator.php', 'app/access/ProfileNormalizer.php', 'app/access/PageAccessRegistry.php', 'app/access/AccessAreas.php', 'app/access/AccessPolicyVersion.php'] as $path) {
        $put($path, (string) file_get_contents($source . '/' . $path));
    }
    $put('app/helpers/AutoloadHelper.php', '<?php');
    $put('app/helpers/Conection.php', '<?php function appIsHttpsRequest(): bool { return false; } final class Conection { public static function getInstance(): self { file_put_contents(getenv("TEST_MARKER"), "attempt"); throw new RuntimeException("DB_SENTINEL"); } }');
    // isAuthenticated() representa a validação no banco (token, expiração, cadastro_ativo, inatividade).
    $put('config/security.php', '<?php final class Security { public static function isAuthenticated(): bool { return getenv("TEST_AUTH") === "1"; } }');
    $put('app/helpers/UsuarioPerfisAutorizacao.php', '<?php final class UsuarioPerfisAutorizacao { public static function perfisDoUsuario(string $id): array { return [getenv("TEST_PROFILE")]; } }');
    foreach (['AssuntosRepository', 'ClassesRepository'] as $repo) {
        $put('app/repositories/' . $repo . '.php', '<?php final class ' . $repo . ' { public function __construct(PDO $pdo) {} public static function normalizeCodigo(string $c): string { return preg_replace("/\\D/", "", $c) ?? ""; } }');
    }

    // [auth, perfil, status esperado, deve tentar o banco]
    $cases = [
        // Sessão com id_usuario, mas token revogado/conta desativada: antes passava.
        ['0', 'SERVIDOR-CARTORIO', 401, false],
        ['0', 'ADMIN', 401, false],
        // Sessão válida sem perfil para consulta de processos.
        ['1', 'ESTUDANTE', 403, false],
        ['1', 'CONSULTOR', 403, false],
        // Sessão válida com perfil: chega ao repositório (banco sintético falha => 500 genérico).
        ['1', 'SERVIDOR-CARTORIO', 500, true],
        ['1', 'SERVIDOR-GABINETE', 500, true],
        ['1', 'ADMIN', 500, true],
    ];

    foreach ($endpoints as $endpoint) {
        foreach ($cases as [$auth, $profile, $expected, $reachesDb]) {
            $marker = $root . '/connection-marker';
            if (is_file($marker)) {
                unlink($marker);
            }
            $code = 'putenv(' . var_export('TEST_AUTH=' . $auth, true) . '); putenv(' . var_export('TEST_PROFILE=' . $profile, true) . '); putenv(' . var_export('TEST_MARKER=' . $marker, true) . '); $_SESSION=["id_usuario"=>"U-SINTETICO"]; $_SERVER["REQUEST_METHOD"]="GET"; $_GET=["codigo"=>"3372"]; register_shutdown_function(function(){fwrite(STDERR,"HTTP:".http_response_code());}); require ' . var_export($root . '/' . $endpoint, true) . ';';
            $proc = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-r', $code], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (!is_resource($proc)) {
                throw new RuntimeException('Falha ao iniciar PHP.');
            }
            fclose($pipes[0]);
            $out = (string) stream_get_contents($pipes[1]);
            $err = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $status = proc_close($proc);
            $context = "$endpoint/$profile/auth=$auth: status=$status; stdout=$out; stderr=$err";
            if ($status !== 0 || !str_contains($err, 'HTTP:' . $expected)) {
                throw new RuntimeException('Status inesperado em ' . $context);
            }
            if (is_file($marker) !== $reachesDb) {
                throw new RuntimeException(($reachesDb ? 'Não chegou' : 'Chegou indevidamente') . ' ao banco em ' . $context);
            }
            if (str_contains($out . $err, 'DB_SENTINEL')) {
                throw new RuntimeException('Detalhe interno vazou em ' . $context);
            }
            $json = json_decode($out, true);
            if ($expected === 401 && ($json['error'] ?? null) !== 'Sessão expirada ou não autenticada.') {
                throw new RuntimeException('401 diferente do padrão das demais APIs em ' . $context);
            }
        }
    }

    echo "PASS REI-760 find-by-codigo exige sessão validada no banco e perfil de consulta\n";
} finally {
    foreach (array_reverse($files) as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
    if (is_file($root . '/connection-marker')) {
        unlink($root . '/connection-marker');
    }
    $dirs = [];
    foreach ($files as $file) {
        for ($dir = dirname($file); strlen($dir) > strlen($root); $dir = dirname($dir)) {
            $dirs[$dir] = strlen($dir);
        }
    }
    arsort($dirs);
    foreach (array_keys($dirs) as $dir) {
        if (is_dir($dir)) {
            @rmdir($dir);
        }
    }
    if (is_dir($root)) {
        @rmdir($root);
    }
}
