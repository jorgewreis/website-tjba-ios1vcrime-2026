<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$manifest = json_decode((string) file_get_contents($root . '/composer.json'), true);
if (!is_array($manifest)) {
    fwrite(STDERR, "composer.json ilegível\n");
    exit(1);
}

if (($manifest['license'] ?? '') !== 'proprietary') {
    fwrite(STDERR, "license deve ser proprietary\n");
    exit(1);
}

if (($manifest['require']['php'] ?? '') !== '^8.2') {
    fwrite(STDERR, "require.php deve ser ^8.2\n");
    exit(1);
}

if (($manifest['config']['platform']['php'] ?? '') !== '8.2.0') {
    fwrite(STDERR, "config.platform.php deve ser 8.2.0\n");
    exit(1);
}

$lock = json_decode((string) file_get_contents($root . '/composer.lock'), true);
if (!is_array($lock) || !isset($lock['content-hash']) || !is_string($lock['content-hash']) || $lock['content-hash'] === '') {
    fwrite(STDERR, "composer.lock sem content-hash\n");
    exit(1);
}

echo "PASS composer platform\n";
