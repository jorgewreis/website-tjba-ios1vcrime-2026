<?php
declare(strict_types=1);
require_once __DIR__ . '/../../app/services/DataJudService.php';

$numero = '00000016920208050001';
$makeHit = static fn(string $id, string $grau): array => ['_id' => $id, '_source' => [
    'numeroProcesso' => $numero, 'tribunal' => 'TJBA', 'nivelSigilo' => 0, 'grau' => $grau,
    'orgaoJulgador' => ['nome' => 'Órgão sintético'], 'classe' => ['nome' => 'Classe sintética'],
    'dataHoraUltimaAtualizacao' => '2026-01-01T00:00:00Z',
    'movimentos' => [['codigo' => 26, 'nome' => 'Movimento sintético', 'dataHora' => '2026-01-01T00:00:00Z',
        'orgaoJulgador' => ['nomeOrgao' => 'Órgão anterior sintético'], 'complementosTabelados' => [['nome' => 'NÃO EXPOR']]]],
    'partes' => [['nome' => 'NÃO EXPOR']],
]];
$body = static fn(array $hits): array => ['timed_out' => false,
    '_shards' => ['total' => 1, 'successful' => 1, 'failed' => 0, 'skipped' => 0],
    'hits' => ['total' => ['value' => count($hits), 'relation' => 'eq'], 'hits' => $hits]];
$query = static function (mixed $response) use ($numero): array {
    $calls = 0;
    $service = new DataJudService([], static function (string $url, array $request) use ($response, &$calls): array {
        $calls++;
        if (!str_ends_with($url, '/api_publica_tjba/_search') || ($request['size'] ?? null) !== 10
            || ($request['track_total_hits'] ?? null) !== true || in_array('partes', $request['_source'] ?? [], true)) {
            throw new LogicException('Busca não observou o contrato de consulta.');
        }
        return ['http_code' => 200, 'curl_error' => '', 'decoded' => $response, 'raw' => ''];
    });
    $result = $service->consultarRegistrosPublicos($numero);
    if ($calls !== 1) throw new LogicException('Busca realizou quantidade inesperada de chamadas.');
    return $result;
};
$first = $makeHit('doc-1', 'G1'); $second = $makeHit('doc-2', 'G2');
$result = $query($body([$first, $second]));
if ($result['estado'] !== 'disponivel' || count($result['registros']) !== 2
    || $result['registros'][0]['grau'] !== 'G1' || $result['registros'][1]['grau'] !== 'G2'
    || $result['registros'][0]['movimentos'][0]['codigo'] !== 26
    || $result['registros'][0]['movimentos'][0]['orgao'] !== 'Órgão anterior sintético'
    || str_contains(json_encode($result, JSON_UNESCAPED_UNICODE), 'NÃO EXPOR')) {
    throw new LogicException('Registros públicos não preservaram dados necessários ou expuseram dados indevidos.');
}
if ($query($body([])) !== ['estado' => 'indisponivel', 'registros' => []]) throw new LogicException('Vazio inválido.');
$withoutMovements = $first; unset($withoutMovements['_source']['movimentos']);
$absent = $query($body([$withoutMovements]))['registros'][0];
$emptyMovements = $first; $emptyMovements['_source']['movimentos'] = [];
$emptyList = $query($body([$emptyMovements]))['registros'][0];
if ($absent['movimentos_disponiveis'] !== false || $absent['movimentos'] !== []
    || $emptyList['movimentos_disponiveis'] !== true || $emptyList['movimentos'] !== []) {
    throw new LogicException('Ausência de movimentos confundida com lista vazia.');
}
$repeat = $query($body([$first, $second]));
if ($result['registros'][0]['identificador'] !== $repeat['registros'][0]['identificador']
    || $result['registros'][0]['identificador'] === $result['registros'][1]['identificador']) {
    throw new LogicException('Identificadores devem ser estáveis e distintos entre registros.');
}
$ten = [];
for ($i = 0; $i < 10; $i++) $ten[] = $makeHit('doc-' . $i, 'G1');
if (count($query($body($ten))['registros']) !== 10) throw new LogicException('Limite exato de dez resultados foi rejeitado.');

$invalid = [];
$duplicate = $second; $duplicate['_id'] = 'doc-1'; $invalid[] = $body([$first, $duplicate]);
$restricted = $second; $restricted['_source']['nivelSigilo'] = 1; $invalid[] = $body([$first, $restricted]);
$missing = $second; unset($missing['_source']['nivelSigilo']); $invalid[] = $body([$first, $missing]);
$wrongNumber = $second; $wrongNumber['_source']['numeroProcesso'] = '00000025420208050001'; $invalid[] = $body([$first, $wrongNumber]);
$wrongCourt = $second; $wrongCourt['_source']['tribunal'] = 'TJSP'; $invalid[] = $body([$first, $wrongCourt]);
$missingTribunal = $first; unset($missingTribunal['_source']['tribunal']); $invalid[] = $body([$missingTribunal]);
$noIdentity = $second; unset($noIdentity['_id']); $invalid[] = $body([$first, $noIdentity]);
$noDegree = $second; unset($noDegree['_source']['grau']); $invalid[] = $body([$first, $noDegree]);
$noCourt = $second; unset($noCourt['_source']['orgaoJulgador']); $invalid[] = $body([$first, $noCourt]);
$invalidMovement = $second; $invalidMovement['_source']['movimentos'][0]['codigo'] = ['x']; $invalid[] = $body([$first, $invalidMovement]);
$tooManyMovements = $second; $tooManyMovements['_source']['movimentos'] = array_fill(0, 501, ['nome' => 'X']); $invalid[] = $body([$first, $tooManyMovements]);
$shards = $body([$first, $second]); $shards['_shards']['failed'] = 1; $invalid[] = $shards;
$missingShards = $body([$first, $second]); unset($missingShards['_shards']); $invalid[] = $missingShards;
$timeout = $body([$first, $second]); $timeout['timed_out'] = true; $invalid[] = $timeout;
$terminatedEarly = $body([$first, $second]); $terminatedEarly['terminated_early'] = true; $invalid[] = $terminatedEarly;
$inexact = $body([$first, $second]); $inexact['hits']['total']['relation'] = 'gte'; $invalid[] = $inexact;
$exceeded = $body([$first, $second]); $exceeded['hits']['total']['value'] = 11; $invalid[] = $exceeded;
$partial = $body([$first]); $partial['hits']['total']['value'] = 2; $invalid[] = $partial;
foreach ($invalid as $sample) {
    try { $query($sample); throw new LogicException('Resultado parcial ou inseguro foi aceito.'); }
    catch (DataJudUpstreamException $e) { if ($e->reason !== 'incomplete') throw $e; }
}
foreach ([[401, 'authorization'], [403, 'authorization'], [429, 'throttled'], [503, 'unavailable']] as [$status, $reason]) {
    $service = new DataJudService([], static fn(): array => ['http_code' => $status, 'curl_error' => '', 'decoded' => null]);
    try { $service->consultarRegistrosPublicos($numero); throw new LogicException('Erro HTTP virou resultado.'); }
    catch (DataJudUpstreamException $e) { if ($e->reason !== $reason) throw $e; }
}
$unrepresentable = new DataJudService([], static fn(): array => [
    'http_code' => 429, 'curl_error' => '', 'decoded' => null, 'retry_after' => false,
]);
try { $unrepresentable->consultarRegistrosPublicos($numero); throw new LogicException('Espera não representável foi aceita.'); }
catch (DataJudUpstreamException $e) { if ($e->reason !== 'retry_unrepresentable') throw $e; }
$brokenTransport = new DataJudService([], static fn(): array => ['http_code' => 0, 'curl_error' => 'erro sintético', 'decoded' => null]);
try { $brokenTransport->consultarRegistrosPublicos($numero); throw new LogicException('Erro de transporte virou resultado.'); }
catch (DataJudUpstreamException $e) { if ($e->reason !== 'transport') throw $e; }
echo "PASS: múltiplos registros públicos exigem identidade e completude; nenhum dado parcial é retornado.\n";
