<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$dev = (string) file_get_contents($root . '/.github/workflows/deploy-dev.yml');
$prod = (string) file_get_contents($root . '/.github/workflows/deploy-prod.yml');

$scripts = [
    'deploy-staged-cartas-migration.sh',
    'deploy-staged-guias-migration.sh',
    'deploy-staged-task-movements-migration.sh',
    'deploy-staged-dashboard2-guias-history.sh',
    'deploy-staged-dashboard2-editais-queue.sh',
    'deploy-staged-dashboard2-pessoas-authorship.sh',
    'deploy-staged-dashboard2-consultas.sh',
    'deploy-staged-cartorio-allocation-rules.sh',
];

foreach ($scripts as $script) {
    if (substr_count($dev, $script) !== 1) {
        fwrite(STDERR, "DEV deve chamar {$script} uma vez.\n");
        exit(1);
    }
}

if (substr_count($dev, 'workflow_dispatch:') !== 1 || str_contains($dev, 'workflow_call:')) {
    fwrite(STDERR, "DEV deve continuar manual e sem workflow_call.\n");
    exit(1);
}

if (str_contains($dev, 'somente_backup_vara') || str_contains($dev, 'wireguard')) {
    fwrite(STDERR, "Guards de backup e WireGuard permanecem fora do DEV.\n");
    exit(1);
}

if (!str_contains($prod, 'deploy-staged-cartorio-allocation-rules.sh')) {
    fwrite(STDERR, "PROD deixou de listar as migrations staged.\n");
    exit(1);
}

echo "PASS deploy-dev migrations\n";
