<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$version = trim((string) file_get_contents($root . '/VERSION'));
if (preg_match('/^V\. \d+\.\d+\.\d+$/', $version) !== 1) {
    fwrite(STDERR, "VERSION fora do formato V. N.N.N: {$version}\n");
    exit(1);
}

$changelog = (string) file_get_contents($root . '/CHANGELOG.md');
if (preg_match('/^## (V\. \d+\.\d+\.\d+)\s*$/m', $changelog, $match) !== 1) {
    fwrite(STDERR, "CHANGELOG sem cabeçalho de versão.\n");
    exit(1);
}

if ($match[1] !== $version) {
    fwrite(STDERR, "VERSION {$version} difere do topo do CHANGELOG {$match[1]}.\n");
    exit(1);
}

echo "PASS version alignment {$version}\n";
