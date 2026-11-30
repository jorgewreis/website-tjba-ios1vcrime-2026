<?php
declare(strict_types=1);

$mysql = getenv('D2OFFICES_TEST_DISPOSABLE') === '1';
$app = $mysql ? '/repo/app' : __DIR__ . '/../../app';
require_once $app . '/services/DashboardResumoService.php';
require_once $app . '/helpers/Dashboard2Payload.php';
require_once $app . '/access/AccessEvaluator.php';

// MySQL só aceita o socket e a sentinela descartável criados pelo runner isolado.
if ($mysql) {
    $runId = (string) getenv('D2OFFICES_TEST_RUN_ID');
    $marker = (string) getenv('D2OFFICES_TEST_DISPOSABLE_MARKER');
    $dsn = (string) getenv('D2OFFICES_MYSQL_DSN');
    if (!preg_match('/^[a-f0-9]{32}$/', $runId) || !preg_match('/^[a-f0-9]{64}$/', $marker)
        || $dsn !== 'mysql:unix_socket=/var/run/mysqld/mysqld.sock;dbname=d2offices_test;charset=utf8mb4'
        || getenv('D2OFFICES_MYSQL_USER') !== 'root') throw new RuntimeException('Disposable MySQL configuration invalid.');
    $db = new PDO($dsn, 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $guard = $db->prepare('SELECT COUNT(*) FROM d2offices_disposable_guard WHERE run_id=? AND marker=?');
    $guard->execute([$runId, $marker]);
    if ((int) $guard->fetchColumn() !== 1) throw new RuntimeException('Disposable MySQL marker mismatch.');
} else {
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}
$db->exec('CREATE TABLE sala_audiencias_pauta (id_pauta VARCHAR(40) PRIMARY KEY, ativo INTEGER, data_audiencia DATE, hora_audiencia TIME, status VARCHAR(40))');
$db->exec('CREATE TABLE sala_audiencias_pauta_parte (id_parte VARCHAR(40) PRIMARY KEY, pauta VARCHAR(40), ativo INTEGER, cumprimento VARCHAR(40))');
$run = static function (bool $authorized = true) use ($db): array {
    $method = new ReflectionMethod(DashboardResumoService::class, 'strictHearingReadiness');
    return $method->invoke(new DashboardResumoService($db, true, $authorized), $authorized);
};
$check = static function (bool $value, string $message): void { if (!$value) throw new RuntimeException($message); };
$now = new DateTimeImmutable('now', new DateTimeZone('America/Bahia'));
$future = $now->modify('+1 day')->format('Y-m-d');
$past = $now->modify('-1 day')->format('Y-m-d');
$hearing = $db->prepare('INSERT INTO sala_audiencias_pauta VALUES (?, ?, ?, ?, ?)');
$party = $db->prepare('INSERT INTO sala_audiencias_pauta_parte VALUES (?, ?, ?, ?)');
$empty = $run();
$check($empty['disponivel'] && $empty['total_partes'] === 0 && $empty['percentual_cumprido'] === null, 'Empty future denominator must not be 0%.');
$hearing->execute(['future', 1, $future, '09:00:00', 'designada']);
foreach (['cumprido', 'pendente', 'nao_cumprido', 'parcial'] as $i => $state) $party->execute(['p' . $i, 'future', 1, $state]);
$party->execute(['inactive', 'future', 0, 'cumprido']);
$hearing->execute(['future-second', 1, $future, '10:00:00', 'agendada']);
$party->execute(['second-party', 'future-second', 1, 'cumprido']);
foreach (['cancelada', 'redesignada', 'adiada', 'finalizada', 'realizada'] as $i => $status) {
    $hearing->execute(['terminal' . $i, 1, $future, '09:00:00', $status]);
    $party->execute(['terminal-party' . $i, 'terminal' . $i, 1, 'cumprido']);
}
$hearing->execute(['past', 1, $past, '09:00:00', 'designada']);
$party->execute(['past-party', 'past', 1, 'cumprido']);
$hearing->execute(['inactive', 0, $future, '09:00:00', 'designada']);
$party->execute(['inactive-hearing-party', 'inactive', 1, 'cumprido']);
$result = $run();
$check($result['disponivel'] && $result['total_partes'] === 5 && $result['partes_cumpridas'] === 2 && $result['partes_nao_concluidas'] === 3 && $result['percentual_cumprido'] === 40.0, 'Parties must each be counted once across multiple future hearings.');
$payload = Dashboard2Payload::fromResumo(['agenda' => ['prontidao' => $result]], 30);
$check(json_decode(json_encode($payload, JSON_THROW_ON_ERROR), true)['agenda']['prontidao']['partes_cumpridas'] === 2, 'Readiness must survive payload and JSON.');
$check(!$run(false)['disponivel'] && $run(false)['total_partes'] === null, 'Denied access must not expose counts.');
$check(!AccessEvaluator::canAccessPage('salapauta', ['SERVIDOR-CARTORIO']) && AccessEvaluator::canAccessPage('salapauta', ['SERVIDOR-AUDIENCIAS']), 'Access gate must follow hearing page policy.');
$db->exec("UPDATE sala_audiencias_pauta SET status='desconhecido' WHERE id_pauta='future'");
$check(!$run()['disponivel'], 'Unknown hearing status must fail closed.');
$db->exec("UPDATE sala_audiencias_pauta SET status='designada', hora_audiencia=NULL WHERE id_pauta='future'");
$check(!$run()['disponivel'], 'Unknown scheduled time must fail closed.');
$db->exec("UPDATE sala_audiencias_pauta SET hora_audiencia='09:00:00', data_audiencia=NULL WHERE id_pauta='future'");
$check(!$run()['disponivel'], 'Unknown scheduled date must fail closed.');
$db->prepare("UPDATE sala_audiencias_pauta SET data_audiencia=?, status='em_andamento' WHERE id_pauta='future'")->execute([$future]);
$check(!$run()['disponivel'], 'In-progress status on a future date violates hearing lifecycle.');
$db->exec("UPDATE sala_audiencias_pauta SET status='agendada' WHERE id_pauta='future'");
$db->exec("UPDATE sala_audiencias_pauta_parte SET cumprimento='desconhecido' WHERE id_parte='p0'");
$check(!$run()['disponivel'], 'Unknown fulfillment must fail closed.');
$db->exec("UPDATE sala_audiencias_pauta_parte SET cumprimento='cumprido', ativo=NULL WHERE id_parte='p0'");
$check(!$run()['disponivel'], 'Unknown active party state must fail closed.');
$db->exec('DROP TABLE sala_audiencias_pauta_parte');
$check(!$run()['disponivel'], 'Missing source must fail closed.');
echo 'PASS: synthetic readiness calculation and authorization (' . ($mysql ? 'isolated MySQL' : 'SQLite in memory') . ")\n";
