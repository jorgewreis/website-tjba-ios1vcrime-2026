<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
$manifest = require $root . '/scripts/schema-migrate-manifest.php';
$groups = ['deployed', 'guarded', 'archived'];
$seen = [];
foreach ($groups as $group) {
    foreach ($manifest[$group] ?? [] as $filename) {
        if (!is_string($filename) || isset($seen[$filename])) {
            fwrite(STDERR, "Classificação duplicada ou inválida: {$filename}\n");
            exit(1);
        }
        $seen[$filename] = $group;
        if (!is_file($root . '/scripts/' . $filename)) {
            fwrite(STDERR, "Migração classificada não existe: {$filename}\n");
            exit(1);
        }
    }
}

$actual = [];
foreach (glob($root . '/scripts/migrate-*.php') ?: [] as $path) {
    $actual[] = basename($path);
}
sort($actual);
$classified = array_keys($seen);
sort($classified);
if ($actual !== $classified) {
    fwrite(STDERR, "Há migração PHP sem classificação única no manifesto.\n");
    exit(1);
}

$workflow = (string) file_get_contents($root . '/.github/workflows/deploy-prod.yml');
if (substr_count($workflow, 'php scripts/schema-migrate.php --apply-deployed') !== 1) {
    fwrite(STDERR, "O deploy de produção deve chamar o runner uma vez.\n");
    exit(1);
}
foreach ($manifest['deployed'] as $filename) {
    if (preg_match('/php scripts\/' . preg_quote($filename, '/') . '/', $workflow) === 1) {
        fwrite(STDERR, "O deploy ainda chama diretamente {$filename}.\n");
        exit(1);
    }
}
foreach ($manifest['archived'] as $filename) {
    if (str_contains($workflow, 'scripts/' . $filename)) {
        fwrite(STDERR, "O deploy referencia migração arquivada {$filename}.\n");
        exit(1);
    }
}
foreach ([
    'scripts/migrate-processo-djen-vinculo.php',
    'scripts/migrate-cartas-expedidas-prioridade.php',
    'scripts/migrate-process-responsible-sector.php',
    '--restore-confirmed',
] as $guard) {
    if (!str_contains($workflow, $guard)) {
        fwrite(STDERR, "Proteção ausente no deploy: {$guard}\n");
        exit(1);
    }
}

$runner = (string) file_get_contents($root . '/scripts/schema-migrate.php');
if (!str_contains($runner, 'CREATE TABLE IF NOT EXISTS schema_migrations') || !str_contains($runner, 'count($argv) !== 2')) {
    fwrite(STDERR, "O runner não registra o controle nem recusa argumentos extras.\n");
    exit(1);
}

echo "PASS runner de migrações classifica os scripts e não reaplica os arquivados\n";
