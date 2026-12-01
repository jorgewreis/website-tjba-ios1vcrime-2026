<?php

declare(strict_types=1);

$directory = dirname(__DIR__, 2) . '/.github/workflows';
$files = glob($directory . '/*.yml');
if ($files === false || $files === []) {
    fwrite(STDERR, "Nenhum workflow encontrado.\n");
    exit(1);
}

$floating = [];
foreach ($files as $file) {
    $lines = file($file, FILE_IGNORE_NEW_LINES);
    if ($lines === false) {
        fwrite(STDERR, "Não foi possível ler {$file}.\n");
        exit(1);
    }
    foreach ($lines as $number => $line) {
        if (preg_match('/uses:\s*([^\s#]+)/', $line, $match) !== 1) {
            continue;
        }
        $action = $match[1];
        if (str_starts_with($action, './') || str_starts_with($action, 'docker://')) {
            continue;
        }
        if (preg_match('/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+@[0-9a-f]{40}$/', $action) !== 1) {
            $floating[] = basename($file) . ':' . ($number + 1) . ' ' . trim($line);
        }
    }
}

if ($floating !== []) {
    fwrite(STDERR, "Actions sem SHA fixo:\n" . implode("\n", $floating) . "\n");
    exit(1);
}

$dependabot = dirname(__DIR__, 2) . '/.github/dependabot.yml';
$manifest = is_file($dependabot) ? (string) file_get_contents($dependabot) : '';
if (!str_contains($manifest, 'package-ecosystem: github-actions')) {
    fwrite(STDERR, "Dependabot não cobre github-actions.\n");
    exit(1);
}

echo "PASS actions fixadas por SHA\n";
