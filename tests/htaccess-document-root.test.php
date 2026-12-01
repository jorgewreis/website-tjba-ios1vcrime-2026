<?php

declare(strict_types=1);

$root = dirname(__DIR__);

if (is_file($root . '/.htaccess')) {
    fwrite(STDERR, "A raiz ainda versiona .htaccess.\n");
    exit(1);
}

if (is_file($root . '/public/.htaccess')) {
    fwrite(STDERR, "public/.htaccess não deve existir: o deploy recarrega nginx.\n");
    exit(1);
}

echo "PASS htaccess fora do document root\n";
