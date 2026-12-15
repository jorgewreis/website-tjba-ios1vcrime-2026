<?php
declare(strict_types=1);

/**
 * REI-753: escritas em sessão autenticada exigem o token CSRF da sessão além
 * da mesma origem. Cobre ausência, troca e token de outra sessão; o guard real
 * em processo filho; a rotação do token no login; e a injeção no <head>.
 * Dados sintéticos; sem banco e sem rede.
 */

$repo = dirname(__DIR__, 2);

function rei753Assert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

// ---------------------------------------------------------------------------
// 1) Helper real em cópia isolada (Conection/Autoload sintéticos).
$root = sys_get_temp_dir() . '/rei753-' . bin2hex(random_bytes(8));
$files = [];
$put = static function (string $path, string $content) use ($root, &$files): void {
    $target = $root . '/' . $path;
    if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0700, true) && !is_dir(dirname($target))) {
        throw new RuntimeException('Falha ao criar laboratório.');
    }
    file_put_contents($target, $content);
    $files[] = $target;
};

try {
    foreach (['app/helpers/BootstrapHelper.php', 'app/helpers/ApiAccessGuard.php', 'app/helpers/ApiErrorReporter.php', 'app/helpers/UserAccessHelper.php', 'app/access/AccessEvaluator.php', 'app/access/ProfileNormalizer.php', 'app/access/PageAccessRegistry.php', 'app/access/AccessAreas.php', 'app/access/AccessPolicyVersion.php'] as $path) {
        $put($path, (string) file_get_contents($repo . '/' . $path));
    }
    $put('app/helpers/AutoloadHelper.php', '<?php');
    $put('app/helpers/Conection.php', '<?php function appIsHttpsRequest(): bool { return false; } final class Conection {}');
    $put('config/security.php', '<?php final class Security { public static function isAuthenticated(): bool { return true; } }');
    $put('app/helpers/UsuarioPerfisAutorizacao.php', '<?php final class UsuarioPerfisAutorizacao { public static function perfisDoUsuario(string $id): array { return ["SERVIDOR-CARTORIO"]; } }');

    require $root . '/app/helpers/BootstrapHelper.php';

    $token = str_repeat('a1', 16);
    $outraSessao = str_repeat('b2', 16);
    $request = static function (array $session, array $server, array $post = []): bool {
        $_SESSION = $session;
        $_SERVER = array_merge(['REQUEST_METHOD' => 'POST', 'HTTP_HOST' => 'vara.example.invalid', 'HTTP_ORIGIN' => 'http://vara.example.invalid'], $server);
        $_POST = $post;
        return bootstrapRequireTrustedPostRequest();
    };
    $logado = ['id_usuario' => 'U-SINTETICO', 'csrf_token' => $token];

    rei753Assert($request($logado, ['HTTP_X_CSRF_TOKEN' => $token]) === true, 'Token correto no header deveria passar.');
    rei753Assert($request($logado, [], ['csrf_token' => $token]) === true, 'Token correto no campo csrf_token deveria passar.');
    rei753Assert($request($logado, []) === false, 'Ausência de token deveria ser recusada.');
    rei753Assert($request($logado, ['HTTP_X_CSRF_TOKEN' => '']) === false, 'Token vazio deveria ser recusado.');
    rei753Assert($request($logado, ['HTTP_X_CSRF_TOKEN' => $outraSessao]) === false, 'Token de outra sessão deveria ser recusado.');
    rei753Assert($request($logado, ['HTTP_X_CSRF_TOKEN' => substr($token, 0, -1) . 'b']) === false, 'Token trocado deveria ser recusado.');
    rei753Assert($request($logado, [], ['csrf_token' => ['array']]) === false, 'Token não textual deveria ser recusado.');
    rei753Assert($request(['id_usuario' => 'U-SINTETICO'], ['HTTP_X_CSRF_TOKEN' => $token]) === false, 'Sessão autenticada sem token deveria falhar fechada.');
    rei753Assert($request(['id_usuario' => 'U-SINTETICO', 'csrf_token' => ''], ['HTTP_X_CSRF_TOKEN' => '']) === false, 'Token de sessão vazio não pode casar com header vazio.');
    // Mesma origem continua obrigatória (defesa em profundidade).
    rei753Assert($request($logado, ['HTTP_X_CSRF_TOKEN' => $token, 'HTTP_ORIGIN' => 'http://evil.invalid']) === false, 'Outra origem com token deveria ser recusada.');
    rei753Assert($request($logado, ['HTTP_X_CSRF_TOKEN' => $token, 'REQUEST_METHOD' => 'GET']) === false, 'GET não é escrita confiável.');
    // Sem usuário na sessão (cadastro público): só a origem.
    rei753Assert($request([], []) === true, 'Requisição anônima de mesma origem deveria seguir só com a origem.');
    rei753Assert($request(['csrf_token' => $token], []) === true, 'Sessão anônima com token não exige header.');
    rei753Assert($request([], ['HTTP_ORIGIN' => 'http://evil.invalid']) === false, 'Anônima de outra origem deveria ser recusada.');

    // Após session_write_close() o $_SESSION segue preenchido: a regra continua valendo.
    rei753Assert(session_status() !== PHP_SESSION_ACTIVE, 'Este teste não deveria ter sessão ativa.');
    rei753Assert($request($logado, []) === false, 'Sem sessão ativa, o $_SESSION autenticado ainda exige token.');

    // ---------------------------------------------------------------------------
    // 2) Guard real em processo filho: mensagens e status.
    $endpoint = $root . '/endpoint.php';
    $put('endpoint.php', "<?php require __DIR__ . '/app/helpers/ApiAccessGuard.php'; ApiAccessGuard::requireAccess(['consultaprocessosedit'], true); http_response_code(200); echo json_encode(['ok' => true]);\n");
    $guardCases = [
        // [header, origem, status, mensagem]
        [$token, 'http://vara.example.invalid', 200, null],
        [null, 'http://vara.example.invalid', 403, 'A página expirou. Recarregue a página e tente novamente.'],
        [$outraSessao, 'http://vara.example.invalid', 403, 'A página expirou. Recarregue a página e tente novamente.'],
        [$token, 'http://evil.invalid', 403, 'Requisição inválida.'],
    ];
    foreach ($guardCases as [$header, $origin, $expected, $message]) {
        $server = ['REQUEST_METHOD' => 'POST', 'HTTP_HOST' => 'vara.example.invalid', 'HTTP_ORIGIN' => $origin];
        if ($header !== null) {
            $server['HTTP_X_CSRF_TOKEN'] = $header;
        }
        $code = '$_SESSION=' . var_export($logado, true) . '; $_SERVER=array_merge($_SERVER,' . var_export($server, true) . '); register_shutdown_function(function(){fwrite(STDERR,"HTTP:".http_response_code());}); require ' . var_export($endpoint, true) . ';';
        $proc = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-r', $code], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        rei753Assert(str_contains($err, 'HTTP:' . $expected), "Guard: status inesperado ($expected): $out $err");
        if ($message !== null) {
            rei753Assert((json_decode($out, true)['error'] ?? null) === $message, "Guard: mensagem inesperada: $out");
        }
    }
} finally {
    foreach (array_reverse($files) as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
    foreach (['app/access', 'app/helpers', 'app', 'config'] as $dir) {
        if (is_dir($root . '/' . $dir)) {
            rmdir($root . '/' . $dir);
        }
    }
    if (is_dir($root)) {
        rmdir($root);
    }
}

// ---------------------------------------------------------------------------
// 3) Rotação do token no login (Security real, em processo filho).
$code = 'require ' . var_export($repo . '/config/security.php', true) . '; $_SESSION=["csrf_token"=>"token-da-tela-de-login"]; '
    . 'Security::initializeAuthenticatedSession("U-SINTETICO", "SERVIDOR", "tok-sintetico", "Nome"); $a=$_SESSION["csrf_token"]; '
    . 'Security::initializeAuthenticatedSession("U-SINTETICO", "SERVIDOR", "tok-sintetico-2", "Nome"); $b=$_SESSION["csrf_token"]; '
    . 'echo json_encode(["a"=>$a,"b"=>$b,"gen"=>Security::generateCSRFToken(),"ok"=>Security::verifyCSRFToken($b),"old"=>Security::verifyCSRFToken("token-da-tela-de-login")]);';
$proc = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-r', $code], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
fclose($pipes[0]);
$out = (string) stream_get_contents($pipes[1]);
$err = (string) stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
proc_close($proc);
$rot = json_decode($out, true);
rei753Assert(is_array($rot), 'Rotação: saída inválida: ' . $out . $err);
rei753Assert(preg_match('/^[0-9a-f]{32}$/', (string) $rot['a']) === 1, 'Rotação: token novo deveria ter 128 bits em hex.');
rei753Assert($rot['a'] !== 'token-da-tela-de-login' && $rot['a'] !== $rot['b'], 'Rotação: o token deveria mudar a cada login.');
rei753Assert($rot['gen'] === $rot['b'] && $rot['ok'] === true && $rot['old'] === false, 'Rotação: token antigo não pode valer depois do login.');

// ---------------------------------------------------------------------------
// 4) Injeção no <head> das telas internas.
require $repo . '/app/helpers/CsrfHeadInjector.php';
$html = "<!DOCTYPE html>\n<html><HEAD lang=\"pt\">\n<script src=\"/x.js\"></script></head><body><header>cab</header></body></html>";
$injected = CsrfHeadInjector::inject($html, 'tok"<x>', 7, ['Content-Type: text/html; charset=UTF-8']);
$metaPos = strpos($injected, '<meta name="csrf-token" content="tok&quot;&lt;x&gt;">');
$scriptPos = strpos($injected, '<script src="/assets/js/shared/csrf-fetch.js?v=7"></script>');
rei753Assert($metaPos !== false && $scriptPos !== false, 'Injeção: meta/script ausentes ou sem escape: ' . $injected);
rei753Assert($metaPos > strpos($injected, '<HEAD') && $scriptPos < strpos($injected, '/x.js'), 'Injeção: deveria vir antes dos demais scripts do head.');
rei753Assert(substr_count($injected, 'csrf-fetch.js') === 1, 'Injeção: deveria ocorrer uma única vez.');
rei753Assert(CsrfHeadInjector::inject('{"json":true}', 'tok', 1) === '{"json":true}', 'Injeção: sem <head> deveria ficar intacto.');
rei753Assert(CsrfHeadInjector::inject($html, 'tok', 1, ['Content-Type: text/plain']) === $html, 'Injeção: texto puro deveria ficar intacto.');
rei753Assert(CsrfHeadInjector::inject('<header>x</header>', 'tok', 1) === '<header>x</header>', 'Injeção: <header> não é <head>.');
rei753Assert(CsrfHeadInjector::inject($html, '', 1) === $html, 'Injeção: sem token não injeta.');

// frame.php usa o injetor e o liga antes de carregar a tela.
$frame = (string) file_get_contents($repo . '/public/frame.php');
$obPos = strpos($frame, 'CsrfHeadInjector::inject(');
$requirePos = strrpos($frame, 'require $resolved;');
rei753Assert($obPos !== false && $requirePos !== false && $obPos < $requirePos, 'frame.php deveria ligar a injeção antes de require $resolved.');
rei753Assert(str_contains((string) file_get_contents($repo . '/public/home.php'), '/assets/js/shared/csrf-fetch.js'), 'home.php deveria carregar csrf-fetch.js.');

echo "PASS REI-753 token CSRF: ausência/troca/outra sessão recusadas, guard, rotação no login e injeção\n";
