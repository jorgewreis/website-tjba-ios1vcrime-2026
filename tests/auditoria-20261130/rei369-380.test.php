<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);
foreach ([
    'tools/migrate-cartorio-oficios.php',
    'database/migrations/20260330_cartorio_oficios_legacy_and_map.sql',
    'public/cadastra_usuario.php',
] as $relative) {
    if (is_file($root . '/' . $relative)) {
        throw new RuntimeException('Arquivo removido ainda presente: ' . $relative);
    }
}

require_once $root . '/app/rules/RulesAllocator.php';
$parameter = (new ReflectionMethod(RulesAllocator::class, 'tableExists'))->getParameters()[0];
if (!$parameter->getType() instanceof ReflectionNamedType || $parameter->getType()->getName() !== 'string' || !$parameter->getType()->allowsNull() || !$parameter->isDefaultValueAvailable() || $parameter->getDefaultValue() !== null) {
    throw new RuntimeException('tableExists ainda não é explicitamente anulável.');
}

require_once $root . '/app/repositories/CartasExpedidasRepository.php';
require_once $root . '/app/repositories/CartasRecebidasRepository.php';
foreach ([CartasExpedidasRepository::class, CartasRecebidasRepository::class] as $class) {
    if (!in_array('RepositoryRowById', class_uses($class), true)) {
        throw new RuntimeException($class . ' não usa o trait compartilhado.');
    }
}
foreach (['public/api/cartorio-guias/desalocar.php', 'public/api/cartorio-oficios/desalocar.php'] as $relative) {
    $source = file_get_contents($root . '/' . $relative);
    if (!is_string($source) || !str_contains($source, 'CartorioAlocacaoHttp::desalocar')) {
        throw new RuntimeException('Desalocação ainda não usa o helper: ' . $relative);
    }
}
$policy = file_get_contents($root . '/docs/90-releases/descontinuacao-v1-20261130.md');
if (!is_string($policy) || !str_contains($policy, 'REI-351') || !str_contains($policy, 'não remove')) {
    throw new RuntimeException('Critério de descontinuação da v1 ausente.');
}
echo "PASS REI-369 REI-373 REI-378 REI-379 REI-380\n";
