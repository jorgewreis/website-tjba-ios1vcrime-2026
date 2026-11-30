<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/services/GuiasService.php';

// SQLite isolado, sem arquivos nem rede: não prova locks/concurrency do MySQL.
final class GuiasTestePDO extends PDO
{
    public array $sqlOriginal = [];
    public array $sqlInTransaction = [];
    public function __construct()
    {
        parent::__construct('sqlite::memory:');
        $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->sqliteCreateFunction('NOW', static fn (): string => '2026-01-01 00:00:00', 0);
        $this->sqliteCreateFunction('UUID', static fn (): string => bin2hex(random_bytes(16)), 0);
        $this->sqliteCreateFunction('UTC_TIMESTAMP', static fn (int $precision = 0): string => '2026-01-01 00:00:00.000000', 1);
        $this->exec('CREATE TABLE guias (id TEXT PRIMARY KEY, numero_processo TEXT, processo_id TEXT, parte_id TEXT, denunciado TEXT, tipo TEXT, status TEXT, data_fato TEXT, dias_multa INTEGER, valor_multa REAL, updated_at TEXT)');
        $this->exec('CREATE TABLE guias_subtarefas (id TEXT PRIMARY KEY, guia_id TEXT, tipo TEXT, ordem INTEGER, status TEXT, dados_especificos TEXT, created_at TEXT, updated_at TEXT)');
        $this->exec('CREATE TABLE dashboard_conclusoes (id TEXT PRIMARY KEY, usuario_id TEXT, modulo TEXT, area TEXT, referencia_interna TEXT, concluido_em TEXT)');
        $this->exec('CREATE TABLE guias_alocados (id TEXT PRIMARY KEY, guia_id TEXT, usuario_id TEXT, tipo TEXT, created_at TEXT)');
        $this->exec('CREATE TABLE alocacoes_regras (id TEXT PRIMARY KEY, regra TEXT, descricao TEXT, usuario_id TEXT, usuario_atualiza_id TEXT, created_at TEXT, updated_at TEXT)');
        $this->exec('CREATE TABLE dashboard2_metric_coverage (metric_key TEXT PRIMARY KEY, coverage_started_at_utc TEXT)');
        $this->exec('CREATE TABLE guias_expedicao_historico (id TEXT PRIMARY KEY, guia_id TEXT, subtarefa_id TEXT, usuario_id TEXT, ocorrido_em_utc TEXT)');
        $this->exec('CREATE TABLE usuarios (id_usuario TEXT PRIMARY KEY, nome TEXT, sobrenome TEXT, email TEXT, cadastro_ativo INTEGER DEFAULT 1)');
        $this->exec("INSERT INTO usuarios (id_usuario, nome, sobrenome, email) VALUES ('USR-TESTE', 'Usuário', 'Sintético', 'usuario-sintetico@example.invalid')");
        $this->exec("INSERT INTO usuarios (id_usuario, nome, sobrenome, email) VALUES ('USR-EXPEDICAO', 'Usuário', 'Expedição', 'expedicao@example.invalid'), ('USR-ENVIO', 'Usuário', 'Envio', 'envio@example.invalid')");
        $this->exec('CREATE TABLE usuario_perfil (usuario TEXT, perfil TEXT)');
        $this->exec("INSERT INTO usuario_perfil (usuario,perfil) VALUES ('USR-TESTE','SERVIDOR'),('USR-EXPEDICAO','SERVIDOR'),('USR-ENVIO','SERVIDOR')");
        $this->exec('CREATE TABLE processos (id TEXT PRIMARY KEY)');
        $this->exec('CREATE TABLE tarefa_movimentacoes (id INTEGER PRIMARY KEY AUTOINCREMENT, entidade_tipo TEXT, entidade_id TEXT, subtarefa_id TEXT, evento TEXT, etapa TEXT, status_anterior TEXT, status_novo TEXT, usuario_id TEXT, responsavel_usuario_id TEXT, responsavel_anterior_usuario_id VARCHAR(128) NULL, processo_id TEXT, origem_alocacao VARCHAR(16) NULL, regra_alocacao VARCHAR(120) NULL, ocorrido_em_utc TEXT, expires_at_utc TEXT, chave_idempotencia TEXT UNIQUE)');
        $this->exec("INSERT INTO guias (id, numero_processo, denunciado, tipo, status) VALUES ('G1', 'synthetic', 'Sintético', 'Guia', 'em_andamento')");
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->sqlOriginal[] = $query;
        $this->sqlInTransaction[] = $this->inTransaction();
        $query = preg_replace('/\s+FOR\s+UPDATE\s*$/i', '', $query);
        $query = preg_replace('/^\s*INSERT\s+IGNORE\s+INTO\s+/i', 'INSERT OR IGNORE INTO ', $query);
        if (preg_match('/^\s*(UPDATE|DELETE)\b/i', $query)) {
            $query = preg_replace('/\s+LIMIT\s+1\s*$/i', '', $query);
        }
        return parent::prepare($query, $options);
    }
}

function deveTravarGuiaAntesDaPrimeiraEscrita(GuiasTestePDO $db): void
{
    $lock = $write = null;
    foreach ($db->sqlOriginal as $index => $sql) {
        if ($lock === null && preg_match('/^\s*SELECT\b.*\bFROM\s+`?guias`?\b.*\bFOR\s+UPDATE\s*$/is', $sql)) {
            $lock = $index;
        }
        if ($write === null && preg_match('/^\s*(UPDATE|INSERT|DELETE)\b/i', $sql)) {
            $write = $index;
        }
    }
    if ($lock === null || $write === null || $lock >= $write || ($db->sqlInTransaction[$lock] ?? false) !== true) {
        throw new RuntimeException('A inicialização deve travar a guia dentro da transação antes da primeira escrita.');
    }
}

function guiasFixture(int $current): GuiasTestePDO
{
    $db = new GuiasTestePDO();
    $names = ['detalhamento_informacoes', 'calculo_pena_multa', 'expedicao_guia', 'aguardando_assinatura', 'juntada_automatica', 'gerar_pdf', 'envio_guia', 'juntada_termo_envio'];
    $insert = $db->prepare('INSERT INTO guias_subtarefas (id, guia_id, tipo, ordem, status, dados_especificos) VALUES (?, ?, ?, ?, ?, ?)');
    foreach ($names as $i => $name) {
        $n = $i + 1;
        $insert->execute(['ST' . $n, 'G1', $name, $n, $n < $current ? 'concluida' : ($n === $current ? 'em_andamento' : 'pendente'), null]);
    }
    return $db;
}

function estado(PDO $db): string
{
    return json_encode([
        $db->query('SELECT * FROM guias')->fetchAll(PDO::FETCH_ASSOC),
        $db->query('SELECT * FROM guias_subtarefas ORDER BY ordem')->fetchAll(PDO::FETCH_ASSOC),
        $db->query('SELECT * FROM dashboard_conclusoes ORDER BY referencia_interna')->fetchAll(PDO::FETCH_ASSOC),
        $db->query('SELECT * FROM guias_alocados ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
        $db->query('SELECT * FROM guias_expedicao_historico ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
        $db->query('SELECT * FROM dashboard2_metric_coverage ORDER BY metric_key')->fetchAll(PDO::FETCH_ASSOC),
        $db->query('SELECT * FROM tarefa_movimentacoes ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
    ], JSON_THROW_ON_ERROR);
}

function aplicarRegraEtapa(GuiasService $service, PDO $db, string $guiaId): void
{
    $method = new ReflectionMethod(GuiasService::class, 'applyRuleForCurrentStage');
    $method->setAccessible(true);
    $db->beginTransaction();
    try {
        $method->invoke($service, $guiaId, 'USR-TESTE', null);
        $db->commit();
    } catch (Throwable $exception) {
        if ($db->inTransaction()) $db->rollBack();
        throw $exception;
    }
}

function deveRecusar(PDO $db, string $subtarefa, ?string $payload): void
{
    $antes = estado($db);
    try {
        (new GuiasService($db))->concluirSubtarefa($subtarefa, $payload);
        throw new RuntimeException('Operação deveria ser recusada: ' . $subtarefa);
    } catch (InvalidArgumentException $exception) {
        if ($db->inTransaction() || estado($db) !== $antes) {
            throw new RuntimeException('Recusa alterou a guia ou as etapas.', 0, $exception);
        }
    }
}

$_SESSION = [];
deveRecusar(guiasFixture(1), 'ST1', '{"data_fato":"2999-01-01","dias_multa":3}');
deveRecusar(guiasFixture(1), 'ST1', '{"data_fato":"2025-02-30","dias_multa":3}');
deveRecusar(guiasFixture(3), 'ST3', '{}');
deveRecusar(guiasFixture(3), 'ST3', '{"tipo_guia":"inválido"}');
deveRecusar(guiasFixture(5), 'ST5', '{}');
deveRecusar(guiasFixture(5), 'ST5', '{"tipo_juntada":"inválido"}');
deveRecusar(guiasFixture(6), 'ST6', '{}');
deveRecusar(guiasFixture(6), 'ST6', '{"qtd_docs":3}');
deveRecusar(guiasFixture(7), 'ST7', '{}');
deveRecusar(guiasFixture(7), 'ST7', '{"tipo_envio":"invalid","destinatario":"invalid"}');
deveRecusar(guiasFixture(1), 'ST8', '{}');

$db = guiasFixture(6);
(new GuiasService($db))->concluirSubtarefa('ST6', '{"qtd_docs":4}', 'USR-TESTE');
if ($db->query("SELECT status FROM guias_subtarefas WHERE id='ST6'")->fetchColumn() !== 'concluida'
    || $db->query("SELECT status FROM guias_subtarefas WHERE id='ST7'")->fetchColumn() !== 'em_andamento') {
    throw new RuntimeException('Valid document count did not advance the guide.');
}
$db = guiasFixture(7);
(new GuiasService($db))->concluirSubtarefa('ST7', '{"tipo_envio":"PJe","destinatario":"VEP"}', 'USR-TESTE');
if ($db->query("SELECT status FROM guias_subtarefas WHERE id='ST7'")->fetchColumn() !== 'concluida'
    || $db->query("SELECT status FROM guias_subtarefas WHERE id='ST8'")->fetchColumn() !== 'em_andamento') {
    throw new RuntimeException('Valid dispatch details did not advance the guide.');
}

$db = guiasFixture(3);
$service = new GuiasService($db);
$db->sqlOriginal = [];
$service->concluirSubtarefa('ST3', '{"tipo_guia":"Guia de Execução Definitiva"}', 'USR-TESTE');
$lock = $write = null;
foreach ($db->sqlOriginal as $index => $sql) {
    if ($lock === null && preg_match('/^\s*SELECT\b.*\bFROM\s+`?guias`?\b.*\bFOR\s+UPDATE\s*$/is', $sql)) $lock = $index;
    if ($write === null && preg_match('/^\s*(UPDATE|INSERT|DELETE)\b/i', $sql)) $write = $index;
}
if ($lock === null || $write === null || $lock >= $write) {
    throw new RuntimeException('SQL de bloqueio da guia deve ser preparado antes da primeira escrita.');
}
if ($db->query("SELECT status FROM guias_subtarefas WHERE id='ST3'")->fetchColumn() !== 'concluida'
    || $db->query("SELECT status FROM guias_subtarefas WHERE id='ST4'")->fetchColumn() !== 'em_andamento'
    || $db->query("SELECT tipo FROM guias WHERE id='G1'")->fetchColumn() !== 'Guia de Execução Definitiva') {
    throw new RuntimeException('Conclusão válida não avançou a etapa e o tipo.');
}
if ((int) $db->query("SELECT COUNT(*) FROM tarefa_movimentacoes WHERE entidade_tipo='guia' AND entidade_id='G1' AND evento='stage_completed' AND subtarefa_id='ST3'")->fetchColumn() !== 1) {
    throw new RuntimeException('Conclusão válida não registrou a movimentação operacional da guia.');
}
$antesRepeticao = estado($db);
$service->concluirSubtarefa('ST3', '{"tipo_guia":"Guia de Recolhimento Definitiva"}', 'USR-TESTE');
if ($db->inTransaction() || estado($db) !== $antesRepeticao) {
    throw new RuntimeException('Retentativa alterou uma etapa já concluída.');
}

$db = guiasFixture(1);
(new GuiasService($db))->concluirSubtarefa('ST1', '{}', 'USR-TESTE');
if ($db->query("SELECT status FROM guias_subtarefas WHERE id='ST2'")->fetchColumn() !== 'pulada'
    || $db->query("SELECT status FROM guias_subtarefas WHERE id='ST3'")->fetchColumn() !== 'em_andamento') {
    throw new RuntimeException('Detalhamento opcional não avançou corretamente.');
}

$db = guiasFixture(1);
(new GuiasService($db))->cancelarSubtarefa('ST1', 'USR-TESTE');
if ($db->query("SELECT status FROM guias_subtarefas WHERE id='ST1'")->fetchColumn() !== 'cancelada'
    || $db->query("SELECT status FROM guias_subtarefas WHERE id='ST2'")->fetchColumn() !== 'pulada'
    || $db->query("SELECT status FROM guias_subtarefas WHERE id='ST3'")->fetchColumn() !== 'em_andamento') {
    throw new RuntimeException('Cancellation did not advance the sequence atomically.');
}

$db = guiasFixture(8);
$service = new GuiasService($db);
$result = $service->concluirSubtarefa('ST8', '{}', 'USR-TESTE');
if (($result['tarefa_principal_concluida'] ?? null) !== true
    || $db->query("SELECT status FROM guias WHERE id='G1'")->fetchColumn() !== 'concluída') {
    throw new RuntimeException('Conclusão final não encerrou a guia.');
}

$antesRepeticao = estado($db);
$result = $service->concluirSubtarefa('ST8', '{}', 'USR-TESTE');
if (($result['tarefa_principal_concluida'] ?? null) !== true
    || ($result['tarefa_principal_mensagem'] ?? '') !== 'A guia já foi concluída.'
    || estado($db) !== $antesRepeticao
    || (int) $db->query('SELECT COUNT(*) FROM dashboard_conclusoes')->fetchColumn() !== 1) {
    throw new RuntimeException('Retentativa da conclusão final não foi idempotente.');
}

$db = guiasFixture(7);
$db->exec("INSERT INTO alocacoes_regras (id,regra,descricao,usuario_id) VALUES ('rule-expedition','ALLOCATE-GUIAS-EXPEDICAO','Expedição','USR-EXPEDICAO'),('rule-send','ALLOCATE-GUIAS-ENVIO','Envio','USR-ENVIO')");
$db->exec("INSERT INTO guias_alocados (id,guia_id,usuario_id,tipo,created_at) VALUES ('previous-rule','G1','USR-TESTE','rule','2026-01-01'),('manual-owner','G1','USR-TESTE','specific','2026-01-01')");
aplicarRegraEtapa(new GuiasService($db), $db, 'G1');
$guideAssignments = $db->query("SELECT usuario_id,tipo FROM guias_alocados ORDER BY tipo,usuario_id")->fetchAll(PDO::FETCH_ASSOC);
if ($guideAssignments !== [['usuario_id'=>'USR-ENVIO','tipo'=>'rule'], ['usuario_id'=>'USR-TESTE','tipo'=>'specific']]) {
    throw new RuntimeException('Etapa de envio deve usar a regra de envio e preservar alocações manuais: ' . json_encode($guideAssignments));
}

$db = guiasFixture(7);
$db->exec("INSERT INTO guias_alocados (id,guia_id,usuario_id,tipo,created_at) VALUES ('stale-rule','G1','USR-TESTE','rule','2026-01-01'),('manual-owner','G1','USR-TESTE','specific','2026-01-01')");
aplicarRegraEtapa(new GuiasService($db), $db, 'G1');
$guideAssignments = $db->query("SELECT usuario_id,tipo FROM guias_alocados ORDER BY tipo")->fetchAll(PDO::FETCH_ASSOC);
if ($guideAssignments !== [['usuario_id'=>'USR-TESTE','tipo'=>'specific']]) {
    throw new RuntimeException('Etapa sem regra deve remover responsável automático anterior e preservar a alocação manual.');
}

$db = guiasFixture(3);
$antes = estado($db);
$db->exec("CREATE TRIGGER falha_etapa BEFORE UPDATE ON guias WHEN NEW.tipo = 'Guia de Execução Definitiva' BEGIN SELECT RAISE(ABORT, 'falha induzida'); END");
try {
    (new GuiasService($db))->concluirSubtarefa('ST3', '{"tipo_guia":"Guia de Execução Definitiva"}', 'USR-TESTE');
    throw new RuntimeException('Falha induzida não ocorreu.');
} catch (PDOException $exception) {
    if (!str_contains($exception->getMessage(), 'falha induzida') || $db->inTransaction() || estado($db) !== $antes) {
        throw new RuntimeException('Falha após escrita não reverteu a operação.', 0, $exception);
    }
}

$db = guiasFixture(3);
$antes = estado($db);
$db->exec("CREATE TRIGGER falha_alocacao BEFORE INSERT ON guias_alocados BEGIN SELECT RAISE(ABORT, 'falha de alocação induzida'); END");
try {
    (new GuiasService($db))->concluirSubtarefa('ST3', '{"tipo_guia":"Guia de Execução Definitiva","usuario_id":"USR-TESTE"}', 'USR-TESTE');
    throw new RuntimeException('Falha induzida de alocação não ocorreu.');
} catch (PDOException $exception) {
    if (!str_contains($exception->getMessage(), 'falha de alocação induzida') || $db->inTransaction() || estado($db) !== $antes) {
        throw new RuntimeException('Falha de alocação não reverteu a conclusão.', 0, $exception);
    }
}

$db = guiasFixture(3);
$service = new GuiasService($db);
$service->concluirSubtarefa('ST3', '{"tipo_guia":"Guia de Execução Definitiva"}', 'USR-TESTE');
$eventos = $db->query('SELECT usuario_id, modulo, area, referencia_interna FROM dashboard_conclusoes')->fetchAll(PDO::FETCH_ASSOC);
if ($eventos !== [['usuario_id' => 'USR-TESTE', 'modulo' => 'guias', 'area' => 'CARTORIO', 'referencia_interna' => 'ST3']]) {
    throw new RuntimeException('Conclusão não registrou o evento esperado no dashboard.');
}
$service->concluirSubtarefa('ST3', '{"tipo_guia":"Guia de Recolhimento Definitiva"}', 'USR-TESTE');
if ((int) $db->query('SELECT COUNT(*) FROM dashboard_conclusoes')->fetchColumn() !== 1) {
    throw new RuntimeException('Retentativa duplicou o evento do dashboard.');
}

$db = guiasFixture(3);
$antes = estado($db);
$db->exec("CREATE TRIGGER falha_dashboard BEFORE INSERT ON dashboard_conclusoes BEGIN SELECT RAISE(ABORT, 'falha no dashboard'); END");
try {
    (new GuiasService($db))->concluirSubtarefa('ST3', '{"tipo_guia":"Guia de Execução Definitiva"}', 'USR-TESTE');
    throw new RuntimeException('Falha no dashboard não ocorreu.');
} catch (PDOException $exception) {
    if (!str_contains($exception->getMessage(), 'falha no dashboard') || $db->inTransaction()
        || estado($db) !== $antes || (int) $db->query('SELECT COUNT(*) FROM dashboard_conclusoes')->fetchColumn() !== 0) {
        throw new RuntimeException('Falha no dashboard não reverteu a conclusão.', 0, $exception);
    }
}

// A inicialização das subtarefas compartilha o lock da guia com concluir/cancelar.
$db = new GuiasTestePDO();
$db->sqlOriginal = [];
$db->sqlInTransaction = [];
(new GuiasService($db))->criarPrimeiraSubtarefa('G1', 'USR-TESTE');
deveTravarGuiaAntesDaPrimeiraEscrita($db);
if ((int) $db->query('SELECT COUNT(*) FROM guias_subtarefas')->fetchColumn() !== 8
    || $db->query('SELECT status FROM guias_subtarefas WHERE ordem=1')->fetchColumn() !== 'em_andamento'
    || $db->query('SELECT status FROM guias_subtarefas WHERE ordem=2')->fetchColumn() !== 'pendente'
    || $db->query("SELECT status FROM guias WHERE id='G1'")->fetchColumn() !== 'pendente'
    || $db->inTransaction()) {
    throw new RuntimeException('Inicialização da guia sem etapas não criou estado consistente e atômico.');
}

$db = guiasFixture(3);
$db->sqlOriginal = [];
$db->sqlInTransaction = [];
(new GuiasService($db))->criarPrimeiraSubtarefa('G1', 'USR-TESTE');
deveTravarGuiaAntesDaPrimeiraEscrita($db);
if ((int) $db->query('SELECT COUNT(*) FROM guias_subtarefas')->fetchColumn() !== 8
    || $db->query("SELECT status FROM guias_subtarefas WHERE id='ST1'")->fetchColumn() !== 'concluida'
    || $db->query("SELECT status FROM guias_subtarefas WHERE id='ST2'")->fetchColumn() !== 'concluida'
    || $db->query("SELECT status FROM guias_subtarefas WHERE id='ST3'")->fetchColumn() !== 'em_andamento'
    || $db->inTransaction()) {
    throw new RuntimeException('Inicialização repetida alterou etapas avançadas ou duplicou subtarefas.');
}

foreach (['cancelada', 'concluída'] as $terminal) {
    $db = guiasFixture(1);
    $db->prepare('UPDATE guias SET status=:status WHERE id=:id')->execute([':status' => $terminal, ':id' => 'G1']);
    $antes = estado($db);
    try {
        (new GuiasService($db))->criarPrimeiraSubtarefa('G1', 'USR-TESTE');
        throw new RuntimeException('Inicialização deveria recusar guia encerrada: ' . $terminal);
    } catch (InvalidArgumentException) {
        if ($db->inTransaction() || estado($db) !== $antes) {
            throw new RuntimeException('Recusa de guia encerrada alterou dados ou deixou transação aberta.');
        }
    }
}

$db = new GuiasTestePDO();
$db->exec("CREATE TRIGGER falha_inicializacao BEFORE INSERT ON guias_subtarefas WHEN NEW.ordem=4 BEGIN SELECT RAISE(ABORT, 'falha de inicialização induzida'); END");
$antes = estado($db);
try {
    (new GuiasService($db))->criarPrimeiraSubtarefa('G1', 'USR-TESTE');
    throw new RuntimeException('Falha sintética na inicialização não ocorreu.');
} catch (PDOException $exception) {
    if (!str_contains($exception->getMessage(), 'falha de inicialização induzida')
        || $db->inTransaction()
        || estado($db) !== $antes) {
        throw new RuntimeException('Falha na inicialização deixou gravação parcial ou transação aberta.', 0, $exception);
    }
}

echo "PASS conclusão de guias: recusa, sequência, retentativa e rollback (SQLite em memória)\n";
