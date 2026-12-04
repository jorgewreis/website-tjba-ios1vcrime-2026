<?php
declare(strict_types=1);

// PDO SQLite em memória; o serviço é carregado sem seus requires para impedir
// qualquer leitura de configuração/.env ou conexão fora desta fixture.
require_once __DIR__ . '/sigilo-repository.test.php';
class CartasExpedidasRepository { public function __construct(PDO $db) {} }
class CartasExpedidasSubtarefasRepository {
    public const TIPO_CADASTRO = 'cadastro_expedicao';
    public const ORDEM_CADASTRO = 0;
    public const TIPO_ASSINATURA = 'aguardando_assinatura';
    public const ORDEM_ASSINATURA = 1;
    public const TIPO_ENVIO = 'aguardando_envio';
    public const ORDEM_ENVIO = 1;
    public const TIPO_JUNTADA_TERMO_ENVIO = 'juntada_termo_envio';
    public const ORDEM_JUNTADA_TERMO_ENVIO = 2;
    public const TIPO_DEVOLUCAO = 'aguardando_devolucao';
    public const ORDEM_DEVOLUCAO = 3;
    public function __construct(PDO $db) {}
    public function create(...$args): string { return 'SUB-SYNTHETIC'; }
    public function findByCartaId(string $cartaId): array { return []; }
}
class CartasExpedidasAlocadosRepository {
    public const TIPO_RULE = 'regra';
    public function __construct(PDO $db) {}
    public function findByCartaId(string $cartaId): array { return []; }
    public function deleteRuleAlocadosByParentId(string $cartaId): void {}
    public function addAlocado(string $cartaId, string $userId, string $tipo): void {}
}
class ClassesRepository { public function __construct(PDO $db) {} public function ensureClass(...$args): string { return 'CLA-SYNTHETIC'; } }
class TribunaisRepository {
    private int $calls = 0;
    public static $beforeFailure = null;
    public function __construct(PDO $db) {}
    public function ensureTribunal(...$args): string {
        if (++$this->calls === 2) {
            if (self::$beforeFailure !== null) { (self::$beforeFailure)(); }
            throw new RuntimeException('STOP_AFTER_PROCESS');
        }
        return 'TRI-SYNTHETIC';
    }
}
class ComarcasRepository { public function __construct(PDO $db) {} public function ensureComarca(...$args): string { return 'COM-SYNTHETIC'; } }
class VarasRepository { public function __construct(PDO $db) {} public function ensureVara(...$args): string { return 'VAR-SYNTHETIC'; } }
class DataJudService {}
class TextFormatter { public static function formatProperName(string $value, int $max): string { return $value; } }
class CentralMandadosCcm { public const MESSAGE = 'synthetic'; public static function contains(...$args): bool { return false; } }
class TaskMovementEventRecorder { public function record(mixed ...$args): void {} }
class CartasExpedidasConclusionTransaction { public static function requireInnoDb(PDO $pdo): void {} }
class CartorioAlocacaoRegrasService { public function __construct(PDO $db) {} public function assignToTask(string $rule, callable $assign): bool { return false; } }
class IdempotencySchemaUnavailableException extends RuntimeException {}

$source = file_get_contents(__DIR__ . '/../../app/services/CartasExpedidasService.php');
if ($source === false) { throw new RuntimeException('Serviço indisponível.'); }
$source = preg_replace('/^\s*require_once[^;]+;\s*$/m', '', $source);
if ($source === null || str_contains($source, 'require_once')) { throw new RuntimeException('Requires inesperados no serviço.'); }
$source = preg_replace('/\A<\?php\s*declare\s*\(\s*strict_types\s*=\s*1\s*\)\s*;\s*/', '', $source);
eval('declare(strict_types=1);' . $source);

$db = new ProcessosSqlite();
$repo = new ProcessosRepository($db);
$existingCnj = '0000001-69.2020.8.05.0001';
$existingId = $repo->ensureProcess($existingCnj, null, null, true);
$inputs = [
    'ausente' => [], 'nulo' => ['nivel_sigilo' => null],
    'falso' => ['nivel_sigilo' => false], 'zero' => ['nivel_sigilo' => 0],
    'zero string' => ['nivel_sigilo' => '0'], 'verdadeiro' => ['nivel_sigilo' => true],
];
$base = ['numero_processo' => $existingCnj, 'estado' => 'SP', 'cidade' => 'Campinas', 'classe_codigo' => 'SYN', 'classe_descricao' => 'Classe sintetica'];
foreach ($inputs as $label => $extra) {
    $repo->ensureProcess($existingCnj, null, null, true);
    try { (new CartasExpedidasService($db))->create($base + $extra); throw new RuntimeException('Não atingiu a sentinela.'); }
    catch (RuntimeException $e) { if ($e->getMessage() !== 'STOP_AFTER_PROCESS') { throw $e; } }
    expectSigilo($db, $existingId, 1, $label . ' em processo existente');
}

$newCnj = '0000002-54.2020.8.05.0001';
foreach ([false, true] as $value) {
    $db->exec("DELETE FROM processos WHERE numero_processo = '0000002-54.2020.8.05.0001'");
    try { (new CartasExpedidasService($db))->create(array_merge($base, ['numero_processo' => $newCnj, 'nivel_sigilo' => $value])); throw new RuntimeException('Não atingiu a sentinela.'); }
    catch (RuntimeException $e) { if ($e->getMessage() !== 'STOP_AFTER_PROCESS') { throw $e; } }
    $new = $repo->findByNumero($newCnj);
    if ($new !== null || $db->inTransaction()) { throw new RuntimeException('Falha na carta deixou processo novo parcial ou transação aberta.'); }
}

$db = new ProcessosSqlite();
$repo = new ProcessosRepository($db);
$existingId = $repo->ensureProcess($existingCnj, null, null, true);
$db->beginTransaction();
$db->exec('SAVEPOINT cartas_expedidas_create');
$repo->ensureProcess($existingCnj, 'OUTER-CLASS', null, null);
try {
    (new CartasExpedidasService($db))->create($base);
    throw new RuntimeException('Não atingiu a sentinela na transação externa.');
} catch (RuntimeException $e) {
    if ($e->getMessage() !== 'STOP_AFTER_PROCESS') { throw $e; }
}
$outerState = $repo->findById($existingId);
if (!$db->inTransaction() || $outerState === null || $outerState['classe_id'] !== 'OUTER-CLASS') {
    throw new RuntimeException('A falha da carta desfez alterações externas ou encerrou a transação do chamador.');
}
$db->exec('ROLLBACK TO SAVEPOINT cartas_expedidas_create');
$afterOuterRollback = $repo->findById($existingId);
if ($afterOuterRollback === null || $afterOuterRollback['classe_id'] !== null || !$db->inTransaction()) {
    throw new RuntimeException('O savepoint anterior do chamador foi substituído pela criação da carta.');
}
$db->rollBack();

// Inspeciona a gravação dentro da transação antes de provocar rollback.
// Não prova commit do serviço, concorrência ou comportamento MySQL.
foreach ([0, 1] as $initial) {
    foreach ([true, false] as $withClass) {
        foreach ([null, false, true] as $requested) {
            $db = new ProcessosSqlite();
            $repo = new ProcessosRepository($db);
            $id = $repo->ensureProcess($existingCnj, null, null, (bool) $initial);
            $payload = $base;
            if (!$withClass) { unset($payload['classe_codigo'], $payload['classe_descricao']); }
            if ($requested !== null) { $payload['nivel_sigilo'] = $requested; }
            $observed = false;
            TribunaisRepository::$beforeFailure = static function () use ($db, $id, $initial, &$observed): void {
                expectSigilo($db, $id, $initial, 'carta preserva processo existente antes do rollback');
                $observed = true;
            };
            try { (new CartasExpedidasService($db))->create($payload); throw new RuntimeException('Não atingiu a sentinela.'); }
            catch (RuntimeException $e) { if ($e->getMessage() !== 'STOP_AFTER_PROCESS') { throw $e; } }
            if (!$observed || $db->inTransaction()) { throw new RuntimeException('Observação ou rollback ausente.'); }
            expectSigilo($db, $id, $initial, 'processo existente após rollback');
        }
    }
}
foreach ([[true, false, 0], [true, true, 1], [false, false, 1]] as [$withClass, $requested, $expected]) {
    $db = new ProcessosSqlite();
    $repo = new ProcessosRepository($db);
    $payload = array_merge($base, ['numero_processo' => $newCnj, 'nivel_sigilo' => $requested]);
    if (!$withClass) { unset($payload['classe_codigo'], $payload['classe_descricao']); }
    $observed = false;
    TribunaisRepository::$beforeFailure = static function () use ($repo, $newCnj, $expected, &$observed): void {
        $process = $repo->findByNumero($newCnj);
        if ($process === null || (int) $process['sigiloso'] !== $expected) { throw new RuntimeException('Sigilo inicial incorreto.'); }
        $observed = true;
    };
    try { (new CartasExpedidasService($db))->create($payload); throw new RuntimeException('Não atingiu a sentinela.'); }
    catch (RuntimeException $e) { if ($e->getMessage() !== 'STOP_AFTER_PROCESS') { throw $e; } }
    if (!$observed || $repo->findByNumero($newCnj) !== null || $db->inTransaction()) { throw new RuntimeException('Rollback do processo novo falhou.'); }
}
TribunaisRepository::$beforeFailure = null;
echo "PASS create de carta e sigilo (SQLite em memória; periféricos simulados)\n";
