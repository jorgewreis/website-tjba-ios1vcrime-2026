<?php
declare(strict_types=1);

$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
function recordOXRTestRequest(string $name): void
{
    $path = (string) getenv('OXR_TEST_STATS_FILE');
    if ($path === '') return;
    $handle = fopen($path, 'c+');
    if (!is_resource($handle)) return;
    try {
        if (!flock($handle, LOCK_EX)) return;
        $raw = stream_get_contents($handle);
        $stats = json_decode(is_string($raw) ? $raw : '', true);
        if (!is_array($stats)) $stats = [];
        $stats[$name] = (int) ($stats[$name] ?? 0) + 1;
        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, json_encode($stats, JSON_UNESCAPED_SLASHES));
        fflush($handle);
        flock($handle, LOCK_UN);
    } finally {
        fclose($handle);
    }
}
if ($path === '/docs') {
    recordOXRTestRequest('docs');
    header('Content-Type: text/html; charset=UTF-8');
    echo '<!doctype html><title>OXR test service</title>';
    return;
}
if ($path !== '/v1/parse/sync' || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(404);
    exit;
}
recordOXRTestRequest('parse');

$modeFile = (string) getenv('OXR_TEST_MODE_FILE');
$mode = is_file($modeFile) ? trim((string) file_get_contents($modeFile)) : 'ok';
if ($mode === 'redirect') {
    http_response_code(302);
    header('Location: /docs');
    exit;
}
if ($mode === 'bad-json') {
    header('Content-Type: application/json');
    echo '{invalid';
    exit;
}
if (($_POST['api_key'] ?? '') !== 'test-key'
    || !isset($_FILES['file']['tmp_name'])
    || !is_uploaded_file($_FILES['file']['tmp_name'])) {
    http_response_code(400);
    echo '{}';
    exit;
}
$header = file_get_contents($_FILES['file']['tmp_name'], false, null, 0, 1024);
if (!is_string($header) || strpos($header, '%PDF-') === false) {
    http_response_code(415);
    echo '{}';
    exit;
}

$pageCount = $mode === 'too-many-pages' ? 301 : 1;
$pages = [];
for ($index = 0; $index < $pageCount; $index++) {
    $pages[] = ['page_num' => $index, 'page_size' => ['w' => 100, 'h' => 200], 'blocks' => []];
}
header('Content-Type: application/json; charset=UTF-8');
echo json_encode(['code' => 0, 'data' => ['result' => ['outputs' => ['json' => ['pages' => $pages]]]]]);
