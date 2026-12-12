<?php
declare(strict_types=1);
require_once __DIR__ . '/../../app/DataJud/DataJudTribunalResolver.php';
require_once __DIR__ . '/../../app/services/DataJudService.php';

$states = [
    // Resolução CNJ 65/2008, Anexo VI: 8.03 Amapá, 8.04 Amazonas.
    '01' => 'ac', '02' => 'al', '03' => 'ap', '04' => 'am', '05' => 'ba', '06' => 'ce', '07' => 'df', '08' => 'es', '09' => 'go', '10' => 'ma',
    '11' => 'mt', '12' => 'ms', '13' => 'mg', '14' => 'pa', '15' => 'pb', '16' => 'pr', '17' => 'pe', '18' => 'pi', '19' => 'rj', '20' => 'rn',
    '21' => 'rs', '22' => 'ro', '23' => 'rr', '24' => 'sc', '25' => 'se', '26' => 'sp', '27' => 'to',
];
$routes = [];
foreach ($states as $code => $uf) {
    $routes[] = ['8', $code, 'tj' . ($code === '07' ? 'dft' : $uf)];
}
$electoral = $states;
foreach ($electoral as $code => $uf) $routes[] = ['6', $code, 'tre-' . ($code === '07' ? 'dft' : $uf)];
for ($i = 1; $i <= 6; $i++) $routes[] = ['4', sprintf('%02d', $i), 'trf' . $i];
for ($i = 1; $i <= 24; $i++) $routes[] = ['5', sprintf('%02d', $i), 'trt' . $i];
array_push($routes,
    ['5', '00', 'tst'], ['6', '00', 'tse'], ['3', '00', 'stj'], ['7', '00', 'stm'],
    ['9', '13', 'tjmmg'], ['9', '21', 'tjmrs'], ['9', '26', 'tjmsp']
);
if (count($routes) !== 91) throw new RuntimeException('Expected 91 public tribunal endpoints.');
foreach ($routes as [$segment, $court, $expectedAlias]) {
    $digits = str_repeat('0', 13) . $segment . $court . '0000';
    $actual = DataJudTribunalResolver::resolveAliasFromDigits($digits);
    if ($actual !== $expectedAlias) throw new RuntimeException("Wrong DataJud alias for J=$segment TR=$court: " . (string) $actual);
}
// Exercita a seleção de URL pelo serviço com CNJs sintéticos válidos e sem rede.
foreach (['03' => 'tjap', '04' => 'tjam', '05' => 'tjba'] as $court => $expectedAlias) {
    $base = '0000001' . '2020' . '8' . $court . '0001';
    $resto = 0;
    foreach (str_split($base . '00') as $digit) $resto = ($resto * 10 + (int) $digit) % 97;
    $digits = substr($base, 0, 7) . str_pad((string) (98 - $resto), 2, '0', STR_PAD_LEFT) . substr($base, 7);
    $url = '';
    $service = new DataJudService([], static function (string $target) use (&$url): array {
        $url = $target;
        return ['http_code' => 200, 'curl_error' => '', 'raw' => '', 'decoded' => [
            'timed_out' => false,
            '_shards' => ['total' => 1, 'successful' => 1, 'skipped' => 0, 'failed' => 0],
            'hits' => ['total' => ['value' => 0, 'relation' => 'eq'], 'hits' => []],
        ]];
    });
    $service->searchProcesso($digits);
    if (!str_ends_with($url, '/api_publica_' . $expectedAlias . '/_search')) {
        throw new RuntimeException("Consulta sintética 8.$court usou URL incorreta: $url");
    }
}
foreach ([['1', '00'], ['2', '00'], ['8', '00']] as [$segment, $court]) {
    $unsupported = str_repeat('0', 13) . $segment . $court . '0000';
    if (DataJudTribunalResolver::resolveAliasFromDigits($unsupported) !== null) throw new RuntimeException('Unsupported CNJ segment was routed to a DataJud endpoint.');
}
echo "PASS: 91 public endpoints route correctly; unsupported CNJ segments are rejected.\n";
