<?php
declare(strict_types=1);

/**
 * REI-754: entrada normalizada e limitada, tabela com expiração e uma só fonte de tempo.
 *
 * Teste autocontido e sintético (CPFs de teste, IPs de documentação). Não usa o
 * sandbox atestado da suíte E2E: exige um MySQL descartável e local, informado por
 * variáveis de ambiente, e recusa qualquer banco cujo nome não comece com "rl_test".
 *
 *   RL_TEST_HOST (127.0.0.1)  RL_TEST_PORT (3306)  RL_TEST_USER (root)
 *   RL_TEST_PASSWORD          RL_TEST_DATABASE (rl_test)
 */

function rlFail(string $message): never
{
    fwrite(STDERR, 'FAIL ' . $message . PHP_EOL);
    exit(1);
}

function rlAssert(bool $condition, string $message): void
{
    if (!$condition) {
        rlFail($message);
    }
}

$host = (string) (getenv('RL_TEST_HOST') ?: '127.0.0.1');
$port = (string) (getenv('RL_TEST_PORT') ?: '3306');
$user = (string) (getenv('RL_TEST_USER') ?: 'root');
$password = (string) (getenv('RL_TEST_PASSWORD') ?: '');
$database = (string) (getenv('RL_TEST_DATABASE') ?: 'rl_test');

if (!in_array($host, ['127.0.0.1', 'localhost'], true) || !str_starts_with($database, 'rl_test')) {
    rlFail('recusado: use apenas um MySQL local descartável com banco rl_test*.');
}

$pdo = null;
for ($attempt = 0; $attempt < 30 && $pdo === null; $attempt++) {
    try {
        $pdo = new PDO("mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4", $user, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    } catch (Throwable $e) {
        usleep(1000000);
    }
}
if ($pdo === null) {
    rlFail('MySQL de teste indisponível.');
}
$currentDatabase = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
rlAssert(str_starts_with($currentDatabase, 'rl_test'), 'banco inesperado: ' . $currentDatabase);

define('LOGIN_RATE_LIMIT_MAX_ATTEMPTS', 5);
define('LOGIN_RATE_LIMIT_WINDOW_SECONDS', 900);
define('LOGIN_RATE_LIMIT_BASE_LOCK_SECONDS', 900);
define('LOGIN_RATE_LIMIT_MAX_LOCK_SECONDS', 28800);

require dirname(__DIR__, 2) . '/app/services/LoginRateLimiter.php';

function rlReset(PDO $pdo): void
{
    $pdo->exec('DROP TABLE IF EXISTS login_rate_limits');
    $pdo->exec((string) file_get_contents(dirname(__DIR__, 2) . '/database/migrations/20261109_create_login_rate_limits.sql'));
}

function rlRows(PDO $pdo): array
{
    return $pdo->query('SELECT scope_type, scope_value, attempt_count, lock_level, locked_until FROM login_rate_limits ORDER BY scope_type, scope_value')->fetchAll();
}

$cpfSintetico = '529.982.247-25';
$cpfDigitos = '52998224725';
$ipDoc = '203.0.113.10';

/* 1. CPF fora do padrão não grava linha de CPF; só o escopo de IP é usado. */
rlReset($pdo);
$limiter = new LoginRateLimiter($pdo);
foreach (['', '123', '1234567890', '123456789012', str_repeat('9', 5000), 'abc'] as $cpfInvalido) {
    $limiter->registerFailure($cpfInvalido, $ipDoc);
}
$rows = rlRows($pdo);
rlAssert(count($rows) === 1 && $rows[0]['scope_type'] === 'ip' && $rows[0]['scope_value'] === $ipDoc, 'CPF inválido deve gerar somente a linha de IP.');
rlAssert((int) $rows[0]['attempt_count'] === 0 && (int) $rows[0]['lock_level'] === 1, 'Seis falhas de IP devem ter bloqueado o IP (5 tentativas, depois bloqueio ativo).');

/* 2. IP inválido ou grande demais vira escopo único; nenhuma linha com valor grande. */
rlReset($pdo);
$limiter = new LoginRateLimiter($pdo);
foreach ([str_repeat('1', 400), 'não-é-ip', '', '999.999.999.999', "203.0.113.10\n<script>"] as $ipInvalido) {
    $limiter->registerFailure($cpfSintetico, $ipInvalido);
}
$tipos = [];
foreach (rlRows($pdo) as $row) {
    rlAssert(strlen($row['scope_value']) <= 45, 'Valor de escopo acima de 45 caracteres.');
    $tipos[$row['scope_type'] . ':' . $row['scope_value']] = true;
}
rlAssert(isset($tipos['ip:0.0.0.0'], $tipos['cpf:' . $cpfDigitos]) && count($tipos) === 2, 'IP inválido deve cair em 0.0.0.0 e o CPF válido deve ter uma única linha.');

/* 3. IPv6 é canonizado: formas equivalentes dividem a mesma linha. */
rlReset($pdo);
$limiter = new LoginRateLimiter($pdo);
$limiter->registerFailure($cpfSintetico, '2001:0DB8:0000:0000:0000:0000:0000:0001');
$limiter->registerFailure($cpfSintetico, '2001:db8::1');
$ipRows = array_values(array_filter(rlRows($pdo), static fn(array $r): bool => $r['scope_type'] === 'ip'));
rlAssert(count($ipRows) === 1 && $ipRows[0]['scope_value'] === '2001:db8::1' && (int) $ipRows[0]['attempt_count'] === 2, 'IPv6 equivalentes devem compartilhar uma linha canônica.');

/* 4. CPF formatado e só dígitos são o mesmo escopo; bloqueio e mensagem. */
rlReset($pdo);
$limiter = new LoginRateLimiter($pdo);
$limiter->registerFailure($cpfSintetico, $ipDoc);
$limiter->registerFailure($cpfDigitos, $ipDoc);
$cpfRows = array_values(array_filter(rlRows($pdo), static fn(array $r): bool => $r['scope_type'] === 'cpf'));
rlAssert(count($cpfRows) === 1 && (int) $cpfRows[0]['attempt_count'] === 2, 'CPF formatado e numérico devem ser o mesmo escopo.');
for ($i = 0; $i < 3; $i++) {
    $status = $limiter->registerFailure($cpfDigitos, $ipDoc);
}
rlAssert(($status['allowed'] ?? true) === false && $status['retryAfter'] === 900, 'Quinta falha deve bloquear por 15 minutos.');
$gate = $limiter->canAttempt($cpfDigitos, $ipDoc);
rlAssert($gate['allowed'] === false && $gate['retryAfter'] >= 899 && $gate['retryAfter'] <= 900, 'canAttempt deve refletir o bloqueio ativo.');

/* 5. Uma só fonte de tempo: o resultado não depende do fuso nem do relógio do PHP. */
foreach (['America/Bahia', 'Pacific/Kiritimati', 'Pacific/Pago_Pago'] as $zona) {
    date_default_timezone_set($zona);
    rlReset($pdo);
    $limiter = new LoginRateLimiter($pdo);
    $limiter->registerFailure($cpfDigitos, $ipDoc);
    $pdo->exec("UPDATE login_rate_limits SET locked_until = DATE_ADD(NOW(), INTERVAL 120 SECOND), attempt_count = 0, lock_level = 1");
    $gate = $limiter->canAttempt($cpfDigitos, $ipDoc);
    rlAssert($gate['allowed'] === false && $gate['retryAfter'] >= 118 && $gate['retryAfter'] <= 121, "Bloqueio de 120 s deve valer no fuso {$zona}.");
    $pdo->exec("UPDATE login_rate_limits SET locked_until = DATE_SUB(NOW(), INTERVAL 5 SECOND)");
    rlAssert($limiter->canAttempt($cpfDigitos, $ipDoc)['allowed'] === true, "Bloqueio vencido deve liberar no fuso {$zona}.");
    // Janela vencida segundo o banco: a contagem reinicia independentemente do fuso do PHP.
    $pdo->exec("UPDATE login_rate_limits SET attempt_count = 4, lock_level = 0, locked_until = NULL, window_started_at = DATE_SUB(NOW(), INTERVAL 901 SECOND)");
    $status = $limiter->registerFailure($cpfDigitos, $ipDoc);
    rlAssert($status['allowed'] === true, "Janela vencida deve reiniciar a contagem no fuso {$zona}.");
    $pdo->exec("UPDATE login_rate_limits SET attempt_count = 4, lock_level = 0, locked_until = NULL, window_started_at = DATE_SUB(NOW(), INTERVAL 800 SECOND)");
    $status = $limiter->registerFailure($cpfDigitos, $ipDoc);
    rlAssert($status['allowed'] === false, "Janela vigente deve bloquear na quinta falha no fuso {$zona}.");
}
date_default_timezone_set('America/Bahia');

/* 6. Expiração: só some o que já não afeta decisões. */
rlReset($pdo);
$limiter = new LoginRateLimiter($pdo);
$insert = $pdo->prepare('INSERT INTO login_rate_limits (id_rate_limit, scope_type, scope_value, attempt_count, lock_level, window_started_at, last_attempt_at, locked_until) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
$agora = (string) $pdo->query('SELECT NOW()')->fetchColumn();
$dias2 = (string) $pdo->query('SELECT DATE_SUB(NOW(), INTERVAL 2 DAY)')->fetchColumn();
$futuro = (string) $pdo->query('SELECT DATE_ADD(NOW(), INTERVAL 1 HOUR)')->fetchColumn();
$passado = (string) $pdo->query('SELECT DATE_SUB(NOW(), INTERVAL 3 DAY)')->fetchColumn();
$insert->execute(['RLT-T1', 'cpf', '11111111111', 2, 0, $dias2, $dias2, null]);       // antiga, sem bloqueio: expira
$insert->execute(['RLT-T2', 'cpf', '22222222222', 0, 2, $dias2, $dias2, $passado]);   // antiga, bloqueio vencido: expira
$insert->execute(['RLT-T3', 'cpf', '33333333333', 0, 3, $dias2, $dias2, $futuro]);    // antiga, mas bloqueio ativo: fica
$insert->execute(['RLT-T4', 'cpf', '44444444444', 1, 0, $agora, $agora, null]);       // recente: fica
$removidas = $limiter->purgeExpired();
rlAssert($removidas === 2, 'purgeExpired deve remover exatamente 2 linhas, removeu ' . $removidas . '.');
$restantes = array_column(rlRows($pdo), 'scope_value');
sort($restantes);
rlAssert($restantes === ['33333333333', '44444444444'], 'Devem restar a linha com bloqueio ativo e a recente.');

/* 7. clear remove IP e CPF e nada além disso. */
rlReset($pdo);
$limiter = new LoginRateLimiter($pdo);
$limiter->registerFailure($cpfDigitos, $ipDoc);
$limiter->registerFailure('11144477735', '203.0.113.99');
$limiter->clear($cpfSintetico, $ipDoc);
$restantes = array_map(static fn(array $r): string => $r['scope_type'] . ':' . $r['scope_value'], rlRows($pdo));
sort($restantes);
rlAssert($restantes === ['cpf:11144477735', 'ip:203.0.113.99'], 'clear deve remover só os escopos do par informado.');

/* 8. A trava de admissão do login usa só os escopos válidos e devolve o resultado do callback. */
rlReset($pdo);
$limiter = new LoginRateLimiter($pdo);
$resultado = $limiter->withLoginAttemptLock('lixo', $ipDoc, static fn(): string => 'ok');
rlAssert($resultado === 'ok', 'withLoginAttemptLock deve funcionar com CPF inválido (somente IP).');
$resultado = $limiter->withLoginAttemptLock($cpfDigitos, $ipDoc, static fn(): string => 'ok2');
rlAssert($resultado === 'ok2', 'withLoginAttemptLock deve funcionar com CPF válido.');

$pdo->exec('DROP TABLE IF EXISTS login_rate_limits');
echo "PASS login-rate-limiter-scopes\n";
