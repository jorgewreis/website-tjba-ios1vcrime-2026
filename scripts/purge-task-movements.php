<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

require_once __DIR__ . '/../app/helpers/Conection.php';

try {
    $pdo = Conection::getInstance()->getConnection();
    $delete = $pdo->prepare(
        'DELETE FROM tarefa_movimentacoes WHERE expires_at_utc <= UTC_TIMESTAMP(6) ORDER BY expires_at_utc, id LIMIT 5000'
    );
    $total = 0;
    do {
        $delete->execute();
        $count = $delete->rowCount();
        $total += $count;
    } while ($count === 5000);

    echo json_encode([
        'success' => true,
        'deleted' => $total,
        'cutoff_utc' => gmdate('Y-m-d\TH:i:s\Z'),
    ], JSON_UNESCAPED_SLASHES) . PHP_EOL;
    exit(0);
} catch (Throwable $exception) {
    error_log('Falha ao expurgar eventos operacionais expirados: ' . $exception->getMessage());
    fwrite(STDERR, "Falha ao expurgar eventos operacionais expirados.\n");
    exit(1);
}
