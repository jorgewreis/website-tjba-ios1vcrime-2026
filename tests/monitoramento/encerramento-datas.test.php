<?php
declare(strict_types=1);
require_once __DIR__ . '/../../app/services/GabineteMonitoramentoEletronicoService.php';
final class MonitoramentoDatePDO extends PDO
{
    public function __construct() {
        parent::__construct('sqlite::memory:');
        $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->sqliteCreateFunction('NOW', static fn (): string => '2026-01-01 00:00:00');
        $this->exec('CREATE TABLE processos (id TEXT, classe_id TEXT)');
        $this->exec('CREATE TABLE classes (id TEXT, nome TEXT)');
        $this->exec("CREATE TABLE usuarios (id_usuario TEXT PRIMARY KEY, nome TEXT, sobrenome TEXT, email TEXT)");
        $this->exec("INSERT INTO usuarios VALUES ('synthetic-user','Teste','Usuário','')");
        $this->exec('CREATE TABLE tarefa_movimentacoes (id INTEGER PRIMARY KEY AUTOINCREMENT, entidade_tipo TEXT, entidade_id TEXT, subtarefa_id TEXT, evento TEXT, etapa TEXT, status_anterior TEXT, status_novo TEXT, usuario_id TEXT, responsavel_usuario_id TEXT, responsavel_anterior_usuario_id VARCHAR(128) NULL, processo_id TEXT, origem_alocacao VARCHAR(16) NULL, regra_alocacao VARCHAR(120) NULL, ocorrido_em_utc TEXT, expires_at_utc TEXT, chave_idempotencia TEXT UNIQUE)');
        $this->exec('CREATE TABLE gabinete_monitoramento_eletronico (id TEXT, processo_id TEXT, status TEXT, data_inicio TEXT, data_encerramento TEXT, atualizado_por TEXT, updated_at TEXT)');
        $this->exec('CREATE TABLE gabinete_monitoramento_eletronico_subtarefas (id TEXT, monitoramento_id TEXT, tipo TEXT, ordem INTEGER, status TEXT, updated_at TEXT)');
    }
    public function prepare(string $query, array $options = []): PDOStatement|false {
        if (preg_match('/^\s*UPDATE/i', $query)) $query = preg_replace('/\s+LIMIT\s+1\s*$/i', '', $query);
        return parent::prepare($query, $options);
    }
}
date_default_timezone_set('America/Bahia');
$today = new DateTimeImmutable('today');
foreach ([$today->modify('-1 day')->format('Y-m-d'), $today->format('Y-m-d'), $today->modify('+1 day')->format('Y-m-d'), '2024-02-30', ''] as $start) {
    $db = new MonitoramentoDatePDO();
    $db->prepare('INSERT INTO gabinete_monitoramento_eletronico (id,status,data_inicio) VALUES (?,?,?)')->execute(['M1','em_andamento',$start]);
    $db->exec("INSERT INTO gabinete_monitoramento_eletronico_subtarefas VALUES ('S1','M1','encerrar_monitoramento',2,'em_andamento',NULL)");
    $service = new GabineteMonitoramentoEletronicoService($db);
    if ($start === '' || $start === '2024-02-30') {
        try { $service->concluirSubtarefa('S1', null, 'synthetic-user'); throw new RuntimeException('Início inválido foi aceito.'); }
        catch (InvalidArgumentException $error) { /* esperado */ }
        $status = $db->query("SELECT status FROM gabinete_monitoramento_eletronico_subtarefas WHERE id='S1'")->fetchColumn();
        if ($status !== 'em_andamento') throw new RuntimeException('Dados alterados em rejeição.');
        continue;
    }
    $service->concluirSubtarefa('S1', null, 'synthetic-user');
    $row = $db->query("SELECT status,data_inicio,data_encerramento FROM gabinete_monitoramento_eletronico WHERE id='M1'")->fetch(PDO::FETCH_ASSOC);
    if ($row['status'] !== 'finalizada' || $row['data_encerramento'] !== max($start, $today->format('Y-m-d'))) {
        throw new RuntimeException('Data final inesperada para ' . $start);
    }
    if ((int) $db->query("SELECT COUNT(*) FROM tarefa_movimentacoes WHERE evento='stage_completed' AND usuario_id='synthetic-user'")->fetchColumn() !== 1
        || (int) $db->query("SELECT COUNT(*) FROM tarefa_movimentacoes WHERE evento='status_changed'")->fetchColumn() !== 1) {
        throw new RuntimeException('Etapa final/status não foram registrados com o ator autenticado.');
    }
}
$db = new MonitoramentoDatePDO();
$db->exec("INSERT INTO gabinete_monitoramento_eletronico (id,status) VALUES ('M2','pendente')");
$db->exec("INSERT INTO gabinete_monitoramento_eletronico_subtarefas VALUES ('S2','M2','iniciar_monitoramento',1,'em_andamento',NULL), ('S3','M2','encerrar_monitoramento',2,'pendente',NULL)");
(new GabineteMonitoramentoEletronicoService($db))->concluirSubtarefa('S2', $today->format('Y-m-d'), 'synthetic-user');
$movementCounts = $db->query("SELECT evento, COUNT(*) AS total FROM tarefa_movimentacoes GROUP BY evento")->fetchAll(PDO::FETCH_KEY_PAIR);
if (($movementCounts['stage_completed'] ?? 0) !== 1 || ($movementCounts['stage_started'] ?? 0) !== 1 || ($movementCounts['status_changed'] ?? 0) !== 1) {
    throw new RuntimeException('A inicialização não registrou conclusão, entrada da próxima etapa e mudança de estado.');
}
echo "PASS datas de encerramento e rejeições (SQLite em memória)\n";
