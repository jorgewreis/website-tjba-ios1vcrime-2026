<?php
declare(strict_types=1);
require_once __DIR__ . '/../../app/services/DjenService.php';

$now = strtotime('Fri, 27 Nov 2026 17:00:00 GMT');
foreach (['7200' => 7200, '0' => 0, 'Fri, 27 Nov 2026 19:00:00 GMT' => 7200,
    '9007199254740992' => false, 'inválido' => null] as $header => $expected) {
    if (DjenService::retryAfter((string) $header, $now) !== $expected) throw new RuntimeException('Retry-After não respeitado: ' . $header);
}

$number = '80077264520268050103';
$item = static fn(int $id, string $date): array => [
    'id' => $id, 'numero_processo' => $number, 'data_disponibilizacao' => $date,
    'nomeClasse' => 'Classe pública', 'codigoClasse' => 300, 'nomeOrgao' => 'Órgão público', 'siglaTribunal' => 'TJBA',
    'texto' => 'NÃO EXPOR', 'destinatarios' => ['NÃO EXPOR'], 'ativo' => true,
];
$check = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$page1 = array_map(static fn(int $i): array => $item($i, '2026-01-01'), range(1, 50));
$page2 = [$item(51, '2026-02-01')];
$calls = 0;
$service = new DjenService(static function ($n, $p, $size) use ($number, $page1, $page2, &$calls, $check): array {
    $calls++;
    $check($n === $number && $size === 50, 'parâmetros de consulta');
    return ['status'=>200, 'body'=>['count'=>51, 'items'=>$p === 1 ? $page1 : $page2]];
});
$result = $service->consultar($number);
$check($calls === 2 && $result['publicacao']['data'] === '2026-02-01', 'paginação e publicação mais recente');
$check($result['publicacao']['codigo_classe'] === '300', 'código para resolver catálogo canônico');
$check(!str_contains(json_encode($result), 'NÃO EXPOR'), 'não expor texto ou destinatários');
$empty = new DjenService(static fn() => ['status'=>200, 'body'=>['count'=>0, 'items'=>[]]]);
$check($empty->consultar($number)['estado'] === 'sem_publicacoes', 'resultado vazio');
$expect = static function (array $pages, string $reason) use ($number, $check): void {
    $service = new DjenService(static fn($n, $page) => $pages[$page - 1] ?? []);
    try { $service->consultar($number); throw new RuntimeException('falha esperada não lançada'); }
    catch (DjenUpstreamException $error) { $check($error->reason === $reason, 'classificação de erro'); }
};
$expect([['status'=>429]], 'throttled');
foreach ([null => 60, 0 => 60, 1 => 60, 59 => 60, 60 => 60, 7200 => 7200] as $retry => $expected) {
    $retry = $retry === '' ? null : (int) $retry;
    $limited = new DjenService(static fn() => ['status' => 429, 'retry_after' => $retry]);
    try { $limited->consultar($number); throw new RuntimeException('limite esperado não lançado'); }
    catch (DjenUpstreamException $error) {
        $check($error->reason === 'throttled' && $error->retryAfter === $expected, 'espera mínima e Retry-After maior');
    }
}
$expect([['status'=>429, 'retry_after'=>false]], 'retry_unrepresentable');
$expect([['status'=>0, 'transport_error'=>true]], 'transport');
$expect([['status'=>200, 'body'=>['count'=>51, 'items'=>$page1]], ['status'=>503]], 'unavailable');
// Mudanças entre páginas tornam a busca inconclusiva, mesmo com HTTP 200.
$expect([
    ['status'=>200, 'body'=>['count'=>51, 'items'=>$page1]],
    ['status'=>200, 'body'=>['count'=>52, 'items'=>[$item(51, '2026-02-01'), $item(52, '2026-02-01')]]],
], 'incomplete');
$expect([
    ['status'=>200, 'body'=>['count'=>51, 'items'=>$page1]],
    ['status'=>200, 'body'=>['count'=>51, 'items'=>[$item(1, '2026-02-01')]]],
], 'incomplete');
$expect([['status'=>200, 'body'=>['count'=>501, 'items'=>$page1]]], 'incomplete');
// O cancelamento de uma comunicação é avaliado novamente a cada consulta.
$cancelled = $item(51, '2026-02-01'); $cancelled['ativo'] = false;
$prior = $item(50, '2026-01-01');
$freshnessCalls = 0;
$refresh = new DjenService(static function () use (&$freshnessCalls, $prior, $cancelled, $item): array {
    $freshnessCalls++;
    $newest = $freshnessCalls === 1 ? $item(51, '2026-02-01') : $cancelled;
    return ['status'=>200, 'body'=>['count'=>2, 'items'=>[$prior, $newest]]];
});
$check($refresh->consultar($number)['publicacao']['data'] === '2026-02-01', 'publicação ativa mais recente');
$check($refresh->consultar($number)['publicacao']['data'] === '2026-01-01', 'cancelamento impede uso da publicação na nova consulta');
$allCancelled = new DjenService(static fn() => ['status'=>200, 'body'=>['count'=>1, 'items'=>[$cancelled]]]);
$check($allCancelled->consultar($number)['estado'] === 'sem_publicacoes', 'sem publicações ativas não implica ausência de histórico');
$wrong = $item(1, '2026-01-01'); $wrong['numero_processo'] = '80079574820218050103';
$expect([['status'=>200, 'body'=>['count'=>1, 'items'=>[$wrong]]]], 'incomplete');
$expect([['status'=>200, 'body'=>['count'=>2, 'items'=>[$item(1, '2026-01-01')]]]], 'incomplete');
$second = $item(2, '2026-01-01'); $second['nomeOrgao'] = 'Outro órgão';
$expect([['status'=>200, 'body'=>['count'=>2, 'items'=>[$item(1, '2026-01-01'), $second]]]], 'incomplete');
$badDate = $item(1, '2026-02-30');
$expect([['status'=>200, 'body'=>['count'=>1, 'items'=>[$badDate]]]], 'incomplete');
$unknownActive = $item(1, '2026-01-01'); unset($unknownActive['ativo']);
$expect([['status'=>200, 'body'=>['count'=>1, 'items'=>[$unknownActive]]]], 'incomplete');
echo "DJEN service tests: PASS\n";
