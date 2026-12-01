<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
$removed = [
    'scripts/patch-guias-legacy.php',
    'scripts/patch-guias-legacy2.php',
    'scripts/patch-guias-legacy-cartorio.php',
    'scripts/patch-guias-service.php',
    'scripts/patch-guias2.php',
    'scripts/patch-helper-session.php',
    'scripts/patch-lancamentos-repo.php',
    'scripts/patch-service-final.php',
    'scripts/patch-apis-mirror.php',
    'scripts/fix-registry.php',
    'scripts/debug-glob.php',
    'tools/_replace-width-classes.php',
    'tools/_revert-status-height-sm.php',
    'tools/patch-internal-head-styles.php',
];

foreach ($removed as $relative) {
    if (is_file($root . '/' . $relative)) {
        fwrite(STDERR, "Script descartável ainda versionado: {$relative}\n");
        exit(1);
    }
}

echo "PASS scripts descartáveis ausentes\n";
