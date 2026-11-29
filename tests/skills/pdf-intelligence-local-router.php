<?php
declare(strict_types=1);

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if (!in_array($method, ['GET', 'HEAD'], true)) {
    http_response_code(405);
    header('Allow: GET, HEAD');
    exit;
}

$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
if (!is_string($path) || str_contains($path, "\0")) {
    http_response_code(400);
    exit;
}

$projectRoot = realpath(__DIR__ . '/../..');
if ($projectRoot === false) {
    http_response_code(500);
    exit;
}

if (str_starts_with($path, '/assets/')) {
    $root = realpath($projectRoot . '/public');
    $relative = substr($path, 1);
} elseif (str_starts_with($path, '/tests/skills/')) {
    $root = realpath($projectRoot . '/tests/skills');
    $relative = substr($path, strlen('/tests/skills/'));
} else {
    http_response_code(404);
    exit;
}

if ($root === false) {
    http_response_code(404);
    exit;
}

$segments = explode('/', $relative);
$candidate = $root;
foreach ($segments as $segment) {
    if ($segment === '' || $segment === '.' || $segment === '..') {
        http_response_code(404);
        exit;
    }
    $candidate .= DIRECTORY_SEPARATOR . $segment;
    if (is_link($candidate)) {
        http_response_code(404);
        exit;
    }
}

$file = realpath($candidate);
$prefix = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
if ($file === false || stripos($file, $prefix) !== 0 || !is_file($file)) {
    http_response_code(404);
    exit;
}

$types = [
    'bcmap' => 'application/octet-stream',
    'css' => 'text/css; charset=utf-8',
    'gz' => 'application/gzip',
    'html' => 'text/html; charset=utf-8',
    'js' => 'text/javascript; charset=utf-8',
    'json' => 'application/json; charset=utf-8',
    'mjs' => 'text/javascript; charset=utf-8',
    'pfb' => 'application/octet-stream',
    'ttf' => 'font/ttf',
    'wasm' => 'application/wasm',
];
$extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
header('Content-Type: ' . ($types[$extension] ?? 'application/octet-stream'));
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if ($method === 'GET') {
    readfile($file);
}
