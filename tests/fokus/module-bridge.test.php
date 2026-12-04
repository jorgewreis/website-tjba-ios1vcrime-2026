<?php

declare(strict_types=1);

// Asserção da ponte do módulo Fokus: formato HS256, claims e validade de 60 s.
// O verificador correspondente está em jorgewreis/fokus apps/law-api/src/legacy-bridge.ts.

$root = dirname(__DIR__, 2);
// Sem config.php (exige banco): envValue mínimo, lendo só $_ENV.
function envValue(string $key, ?string $default = null): ?string
{
    return $_ENV[$key] ?? $default;
}
require_once $root . '/app/services/FokusModuleBridge.php';
require_once $root . '/app/access/PageAccessRegistry.php';

function fail(string $message): never
{
    fwrite(STDERR, "FAIL $message\n");
    exit(1);
}

$_ENV['FOKUS_MODULE_URL'] = '';
if (FokusModuleBridge::moduleUrl() !== null) fail('módulo deveria estar desligado sem URL');
$_ENV['FOKUS_MODULE_URL'] = 'https://fokus-dev.exemplo.test/caminho';
if (FokusModuleBridge::moduleUrl() !== null) fail('URL com caminho deveria ser recusada');
$_ENV['FOKUS_MODULE_URL'] = 'https://fokus-dev.exemplo.test/';
if (FokusModuleBridge::moduleUrl() !== 'https://fokus-dev.exemplo.test') fail('origem do módulo');

$_ENV['FOKUS_BRIDGE_SECRET'] = 'curto';
$_ENV['FOKUS_BRIDGE_ISSUER'] = 'urn:ios1vcrime:legado';
if (FokusModuleBridge::bridgeEnabled()) fail('segredo curto não pode ligar a ponte');

$secret = str_repeat('s', 40);
$_ENV['FOKUS_BRIDGE_SECRET'] = $secret;
if (!FokusModuleBridge::bridgeEnabled()) fail('ponte deveria ligar');

$now = 1_800_000_000;
$token = FokusModuleBridge::issueAssertion('42', '529.982.247-25', 'Servidora Sintética', $now);
[$h, $p, $s] = explode('.', $token);
$decode = static fn (string $v): string => base64_decode(strtr($v, '-_', '+/') . str_repeat('=', (4 - strlen($v) % 4) % 4), true);
$expected = rtrim(strtr(base64_encode(hash_hmac('sha256', "$h.$p", $secret, true)), '+/', '-_'), '=');
if (!hash_equals($expected, $s)) fail('assinatura HS256');
$header = json_decode($decode($h), true, 512, JSON_THROW_ON_ERROR);
$claims = json_decode($decode($p), true, 512, JSON_THROW_ON_ERROR);
if ($header !== ['alg' => 'HS256', 'typ' => 'JWT']) fail('cabeçalho');
if ($claims['iss'] !== 'urn:ios1vcrime:legado' || $claims['aud'] !== FokusModuleBridge::AUDIENCE) fail('emissor/audiência');
if ($claims['sub'] !== '42' || $claims['cpf'] !== '52998224725' || $claims['name'] !== 'Servidora Sintética') fail('identidade');
if ($claims['iat'] !== $now || $claims['exp'] !== $now + 60) fail('validade');
if (!preg_match('/^[A-Za-z0-9_-]{16,128}$/', $claims['jti'])) fail('jti');
if (FokusModuleBridge::issueAssertion('42', '52998224725', null, $now) === $token) fail('jti deve ser único');

try {
    FokusModuleBridge::issueAssertion('42 OR 1', '52998224725', null);
    fail('sujeito inválido aceito');
} catch (InvalidArgumentException) {
}

$rule = PageAccessRegistry::ruleForPage('fokusexpedicoes');
if (($rule['kind'] ?? null) !== 'all_internal') fail('regra de acesso da página fokusexpedicoes');

echo "PASS ponte do módulo Fokus\n";
