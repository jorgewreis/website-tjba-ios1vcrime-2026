<?php

declare(strict_types=1);

// Endereço do módulo Fokus e regra de acesso da página. Não há mais ponte de identidade:
// o Fokus Cloud é o emissor único (REI-505). Sem config.php para não exigir banco.

$root = dirname(__DIR__, 2);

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

$_ENV['FOKUS_MODULE_URL'] = 'https://law.fokuscloud.com.br/caminho';
if (FokusModuleBridge::moduleUrl() !== null) fail('URL com caminho deveria ser recusada');

$_ENV['FOKUS_MODULE_URL'] = 'https://law.fokuscloud.com.br/?x=1';
if (FokusModuleBridge::moduleUrl() !== null) fail('URL com query deveria ser recusada');

$_ENV['FOKUS_MODULE_URL'] = 'http://law.fokuscloud.com.br';
if (FokusModuleBridge::moduleUrl() !== null) fail('origem HTTP deveria ser recusada (conteúdo misto)');

$_ENV['FOKUS_MODULE_URL'] = 'javascript:alert(1)';
if (FokusModuleBridge::moduleUrl() !== null) fail('esquema inválido deveria ser recusado');

$_ENV['FOKUS_MODULE_URL'] = 'https://law.fokuscloud.com.br/';
if (FokusModuleBridge::moduleUrl() !== 'https://law.fokuscloud.com.br') fail('origem do módulo');

$rule = PageAccessRegistry::ruleForPage('fokusexpedicoes');
if (($rule['kind'] ?? null) !== 'all_internal') fail('regra de acesso da página fokusexpedicoes');

echo "PASS endereço do módulo Fokus e regra de acesso\n";
