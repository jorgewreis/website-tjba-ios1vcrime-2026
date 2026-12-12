<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/services/DataJudService.php';

$numero = '00000016920208050001';
$consultar = static function (mixed $nivel) use ($numero): array {
    $source = [
        'numeroProcesso' => $numero,
        'nivelSigilo' => $nivel,
        'assuntos' => [['codigo' => 42, 'nome' => 'Assunto sintético']],
        'movimentos' => [['nome' => 'Movimento sintético', 'dataHora' => '2026-01-01T00:00:00']],
    ];
    $body = ['timed_out' => false, '_shards' => ['total' => 1, 'successful' => 1, 'skipped' => 0, 'failed' => 0],
        'hits' => ['total' => ['value' => 1, 'relation' => 'eq'], 'hits' => [['_source' => $source]]]];
    $service = new DataJudService([], static fn(): array => ['http_code' => 200, 'curl_error' => '', 'decoded' => $body]);
    return $service->searchProcesso($numero, true);
};

foreach (['não está sem sigilo', 'sem sigilo: não', 'sem sigilo 1', 0.5, '0.5', '1e-999', '-1e-999'] as $nivel) {
    $resultado = $consultar($nivel);
    if (($resultado['sigilo_restrito'] ?? null) !== true
        || ($resultado['sigilo_ausencia_verificada'] ?? null) !== false
        || ($resultado['fonte_confirmada_para_sincronizacao'] ?? null) !== false
        || ($resultado['movimentos'] ?? null) !== []) {
        throw new RuntimeException('Nível ambíguo foi tratado como público: ' . var_export($nivel, true));
    }
}
foreach ([0, ' 00 ', ' sem sigilo ', 'SEM SIGILO'] as $nivel) {
    $resultado = $consultar($nivel);
    if (($resultado['sigilo_restrito'] ?? null) !== false
        || ($resultado['sigilo_ausencia_verificada'] ?? null) !== true
        || ($resultado['fonte_confirmada_para_sincronizacao'] ?? null) !== true) {
        throw new RuntimeException('Nível público explícito foi rejeitado: ' . var_export($nivel, true));
    }
}
foreach ([0.0, '0.0', ' .00 '] as $nivel) {
    $resultado = $consultar($nivel);
    if (($resultado['sigilo_restrito'] ?? null) !== false
        || ($resultado['sigilo_ausencia_verificada'] ?? null) !== false
        || ($resultado['fonte_confirmada_para_sincronizacao'] ?? null) !== false) {
        throw new RuntimeException('Zero numérico deve continuar legível sem autorizar escrita: ' . var_export($nivel, true));
    }
}
echo "PASS: somente níveis explicitamente públicos autorizam sincronização.\n";
