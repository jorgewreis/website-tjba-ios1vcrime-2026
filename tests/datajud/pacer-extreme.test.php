<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/services/DataJudService.php';

$clock = strtotime('Fri, 27 Nov 2026 17:00:00 GMT');
foreach ([
    ['90', 90],
    ['00000000000000090', 90],
    ['1000000000000', 1000000000000],
    ['9000000000000', 9000000000000],
    ['9000000000001', false],
    [str_repeat('9', 40), false],
    ['invalido', null],
    ['Fri, 27 Nov 2026 17:03:00 GMT', 180],
] as [$input, $expected]) {
    if (DataJudRequestPacer::retryAfter($input, $clock) !== $expected) {
        throw new RuntimeException('Interpretação de Retry-After inesperada.');
    }
}

$number = '00000016920208050001';
$service = new DataJudService([], static fn(): array => [
    'http_code' => 429, 'retry_after' => false, 'decoded' => null, 'curl_error' => '', 'raw' => '',
]);
try {
    $service->searchProcesso($number);
    throw new RuntimeException('Espera irrepresentável aceita como consulta ou ausência.');
} catch (DataJudUpstreamException $e) {
    if ($e->reason !== 'retry_unrepresentable' || $e->retryAfter !== null) {
        throw new RuntimeException('Espera irrepresentável perdeu sua classificação.');
    }
}

// Um double do Redis confirma o contrato PHP; o teste dos scripts Lua em Redis é separado.
if (!class_exists('Redis', false)) {
    class Redis {
        public array $calls = [];
        public int $response = 0;
        public function eval(string $script, array $args, int $numKeys): int {
            $this->calls[] = [$script, $args, $numKeys];
            return $this->response;
        }
    }
    $redis = new Redis();
    $ctor = new ReflectionClass(DataJudRequestPacer::class);
    $pacer = $ctor->newInstanceWithoutConstructor();
    $ctor->getConstructor()->invoke($pacer, $redis, 'key-synthetic');
    if ($pacer->finish('token-synthetic', true, false) !== false
        || $redis->calls[0][1][2] !== '429_unrepresentable') {
        throw new RuntimeException('Espera irrepresentável não foi registrada como bloqueio.');
    }
    $redis->response = -2;
    try {
        $pacer->acquire();
        throw new RuntimeException('Bloqueio de frequência foi ignorado.');
    } catch (DataJudUpstreamException $e) {
        if ($e->reason !== 'pace_unavailable') throw $e;
    }
}

echo "PASS: Retry-After numérico e espera irrepresentável são preservados.\n";
