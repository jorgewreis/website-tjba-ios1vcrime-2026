<?php
declare(strict_types=1);

$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
if ($path === '/docs') {
    header('Content-Type: text/html; charset=UTF-8');
    echo '<!doctype html><title>OXR test service</title>';
    return;
}
if ($path !== '/v1/parse/sync' || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(404);
    exit;
}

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
