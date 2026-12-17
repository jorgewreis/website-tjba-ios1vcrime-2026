<?php
declare(strict_types=1);
require_once __DIR__ . '/../../app/services/DashboardResumoService.php';

// SQLite em memória; adapta apenas a descoberta de tabelas, sem banco externo.
final class DashboardSqlite extends PDO
{
    public bool $falharGuias = false;
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if (str_contains($query, 'INFORMATION_SCHEMA.TABLES')) {
            $query = "SELECT 1 FROM sqlite_master WHERE type='table' AND name=?";
        }
        if ($this->falharGuias && str_contains($query, 'FROM `guias_subtarefas`')) {
            throw new PDOException('falha sintética');
        }
        return parent::prepare($query, $options);
    }
}
function verificar(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }
$db = new DashboardSqlite('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->sqliteCreateCollation('utf8mb4_unicode_ci', static fn($a, $b) => strcmp($a, $b));
$db->exec('CREATE TABLE usuarios (id_usuario TEXT PRIMARY KEY, nome TEXT, sobrenome TEXT)');
$db->exec('CREATE TABLE alocacoes_regras (regra TEXT PRIMARY KEY, usuario_id TEXT)');
$db->exec("INSERT INTO usuarios VALUES ('u1','Ana','Souza'),('u2','Bruno','Lima')");
$db->exec("INSERT INTO alocacoes_regras VALUES ('ALLOCATE-GUIAS','u1'),('ALLOCATE-GUIAS-EXPEDICAO','u1'),('ALLOCATE-GUIAS-ENVIO','u2'),('ALLOCATE-CARTORIOOFICIOS','u2')");
$db->exec('ALTER TABLE usuarios ADD COLUMN cadastro_ativo INTEGER DEFAULT 1');
$db->exec('CREATE TABLE usuario_perfil (usuario TEXT, perfil TEXT)');
$db->exec("INSERT INTO usuario_perfil VALUES ('u1','SERVIDOR')");
$db->exec("INSERT INTO alocacoes_regras VALUES ('ALLOCATE-CARTAS-EXPEDIDAS-ENVIO','u1')");
foreach (['id','descricao','usuario_atualiza_id','created_at','updated_at'] as $column) {
    $db->exec("ALTER TABLE alocacoes_regras ADD COLUMN `$column` TEXT");
}
$modules = [
    ['cartas_expedidas','cartas_expedidas_subtarefas','carta_expedida_id'],
    ['cartas_recebidas','cartas_recebidas_subtarefas','carta_recebida_id'],
    ['guias','guias_subtarefas','guia_id'],
    ['editais','editais_subtarefas','edital_id'],
    ['oficios_cartorio','oficios_cartorio_subtarefas','oficio_cartorio_id'],
];
foreach ($modules as [$parent, $child, $fk]) {
    $extra = $parent === 'cartas_expedidas' ? ', prazo_dias INTEGER' : '';
    $db->exec("CREATE TABLE `$parent` (id TEXT PRIMARY KEY, status TEXT, created_at TEXT{$extra})");
    $db->exec("CREATE TABLE `$child` (id TEXT PRIMARY KEY, `$fk` TEXT, tipo TEXT, ordem INTEGER, status TEXT, updated_at TEXT)");
}
$db->exec("INSERT INTO guias VALUES ('aberta','em_andamento','2026-01-01'),('pendente','pendente','2026-01-01'),('concluida','concluída','2026-01-01'),('cancelada','cancelada','2026-01-01')");
$insert = $db->prepare('INSERT INTO guias_subtarefas VALUES (?,?,?,?,?,?)');
$steps = ['detalhamento_informacoes','calculo_pena_multa','expedicao_guia','aguardando_assinatura','juntada_automatica','gerar_pdf','envio_guia','juntada_termo_envio'];
foreach ($steps as $i => $type) {
    $insert->execute(['a'.$i,'aberta',$type,$i+1,$i === 0 ? 'em_andamento' : 'pendente','2026-01-01']);
    $insert->execute(['c'.$i,'concluida',$type,$i+1,'concluida','2026-01-01']);
    $insert->execute(['n'.$i,'pendente',$type,$i+1,$i === 0 ? 'em_andamento' : 'pendente','2026-01-01']);
}
$insert->execute(['x','cancelada','detalhamento_informacoes',1,'em_andamento','2026-01-01']);
$service = new DashboardResumoService($db);
$result = $service->resumo('usuario', ['CARTORIO']);
verificar(($result['setor']['responsaveis_regras'] ?? null) === ['cartas_expedidas_envio'=>'Ana Souza','cartas_expedidas_vencidas'=>'Ana Souza','guias'=>'Ana Souza','guias_expedicao'=>'Ana Souza','guias_envio'=>'Ana Souza','oficios'=>'Bruno Lima'], 'O resumo usa a regra de expedição também para o responsável de guias aguardando envio.');
verificar(($result['setor']['responsaveis_proprios'] ?? null) === ['cartas_expedidas_envio'=>false,'cartas_expedidas_vencidas'=>false,'guias'=>false,'guias_expedicao'=>false,'guias_envio'=>false,'oficios'=>false], 'Pessoa diferente não deve ser identificada como usuário ativo.');
$result = $service->resumo('u1', ['CARTORIO']);
verificar(($result['setor']['responsaveis_proprios'] ?? null) === ['cartas_expedidas_envio'=>true,'cartas_expedidas_vencidas'=>true,'guias'=>true,'guias_expedicao'=>true,'guias_envio'=>true,'oficios'=>false], 'A identidade de guias aguardando envio segue a regra de expedição.');
$strict = new DashboardResumoService($db, true);
$guideSendD2 = $strict->resumo('u1', ['CARTORIO'])['pendencias_cartorio']['detalhes']['guias_envio']['responsaveis'] ?? null;
verificar($guideSendD2 === [['nome'=>'Ana Souza','proprio'=>true,'vinculo'=>'regra_alocacao']], 'Dashboard 2 deve reutilizar para envio o responsável da regra de expedição.');
$mine = $strict->resumo('u1', ['CARTORIO'])['pendencias_cartorio']['detalhes']['cartas_expedidas_envio']['responsaveis'] ?? null;
verificar($mine === [['nome'=>'Ana Souza','proprio'=>true,'vinculo'=>'regra_envio']], 'Responsável deve indicar vínculo da regra e usuário ativo.');
$other = $strict->resumo('u2', ['CARTORIO'])['pendencias_cartorio']['detalhes']['cartas_expedidas_envio']['responsaveis'] ?? null;
verificar($other === [['nome'=>'Ana Souza','proprio'=>false,'vinculo'=>'regra_envio']], 'Outro usuário não deve receber destaque próprio.');
$hidden = $strict->resumo('u1', ['GABINETE'])['pendencias_cartorio']['detalhes'] ?? null;
verificar($hidden === [], 'Não expor responsáveis do cartório a outro setor.');
$db->exec("UPDATE alocacoes_regras SET usuario_id='u2' WHERE regra='ALLOCATE-GUIAS'");
$db->exec("UPDATE alocacoes_regras SET usuario_id='u1' WHERE regra='ALLOCATE-GUIAS-EXPEDICAO'");
$db->exec("DELETE FROM alocacoes_regras WHERE regra='ALLOCATE-CARTORIOOFICIOS'");
$result = $service->resumo('usuario', ['CARTORIO']);
verificar(($result['setor']['responsaveis_regras'] ?? null) === ['cartas_expedidas_envio'=>'Ana Souza','cartas_expedidas_vencidas'=>'Ana Souza','guias'=>'Bruno Lima','guias_expedicao'=>'Ana Souza','guias_envio'=>'Ana Souza'], 'Alteração e remoção de regra devem refletir no resumo legado seguinte.');
$result = $service->resumo('usuario', ['GABINETE']);
verificar(($result['setor']['responsaveis_regras'] ?? null) === [], 'Gabinete não deve receber responsáveis do Cartório.');
verificar(($result['setor']['responsaveis_proprios'] ?? null) === [], 'Gabinete não deve receber identidade da regra do Cartório.');
$db->exec("INSERT INTO guias VALUES ('futura-invalida','em_andamento','2026-01-01')");
$insert->execute(['f1','futura-invalida','detalhamento_informacoes',1,'em_andamento','2026-01-01']);
$insert->execute(['f2','futura-invalida','etapa_inexistente',2,'pendente','2026-01-01']);
$result = $service->resumo('usuario', ['CARTORIO']);
$queue = array_values(array_filter($result['geral']['filas'], static fn($q) => ($q['key'] ?? '') === 'guias'));
verificar($result['geral']['tarefas_abertas'] === null && $result['fila_parcial'] && ($queue[0]['error'] ?? false), 'Tipo desconhecido em etapa futura deve tornar fila indisponível');
$db->exec("DELETE FROM guias_subtarefas WHERE guia_id='futura-invalida'");
$db->exec("DELETE FROM guias WHERE id='futura-invalida'");
$db->exec("INSERT INTO guias VALUES ('futura-duplicada','em_andamento','2026-01-01')");
$insert->execute(['d1','futura-duplicada','detalhamento_informacoes',1,'em_andamento','2026-01-01']);
$insert->execute(['d2','futura-duplicada','calculo_pena_multa',2,'pendente','2026-01-01']);
$insert->execute(['d3','futura-duplicada','calculo_pena_multa',2,'pendente','2026-01-01']);
$result = $service->resumo('usuario', ['CARTORIO']);
$queue = array_values(array_filter($result['geral']['filas'], static fn($q) => ($q['key'] ?? '') === 'guias'));
verificar($result['geral']['tarefas_abertas'] === null && $result['fila_parcial'] && ($queue[0]['error'] ?? false), 'Empate em etapa futura deve tornar fila indisponível');
$db->exec("DELETE FROM guias_subtarefas WHERE guia_id='futura-duplicada'");
$db->exec("DELETE FROM guias WHERE id='futura-duplicada'");
foreach ($steps as $i => $type) {
    if ($i > 0) $db->exec("UPDATE guias_subtarefas SET status='concluida' WHERE id='a" . ($i-1) . "'");
    $result = $service->resumo('usuario', ['CARTORIO']);
    $queue = array_values(array_filter($result['geral']['filas'], static fn($q) => ($q['key'] ?? '') === 'guias' && ($q['type'] ?? '') === $type));
    $expectedExecutable = in_array($type, ['detalhamento_informacoes','expedicao_guia'], true) ? 2 : 1;
    verificar(count($queue) === 1 && $queue[0]['count'] === $expectedExecutable, 'Etapa executável incorreta: '.$type);
    $expedicao = array_values(array_filter($result['geral']['filas'], static fn($q) => ($q['key'] ?? '') === 'guias' && ($q['type'] ?? '') === 'expedicao_guia'));
    $expectedExpeditionPending = $i >= 3 ? 1 : 2;
    verificar(count($expedicao) === 1 && $expedicao[0]['count'] === $expectedExpeditionPending, 'O card de expedição deve acompanhar o marco operacional das guias.');
    $envio = array_values(array_filter($result['geral']['filas'], static fn($q) => ($q['key'] ?? '') === 'guias' && ($q['type'] ?? '') === 'envio_guia'));
    $expectedSendingPending = ($i >= 3 && $i <= 6) ? 1 : 0;
    verificar(count($envio) === 1 && $envio[0]['count'] === $expectedSendingPending, 'Guias aguardando envio somam assinatura, juntada, PDF e envio (passo '.$i.').');
    verificar($result['geral']['tarefas_abertas'] === 2 && !$result['fila_parcial'], 'Total não reflete as etapas abertas');
}
$result = $service->resumo('usuario', ['CARTORIO']);
$queue = array_values(array_filter($result['geral']['filas'], static fn($q) => ($q['key'] ?? '') === 'guias' && ($q['type'] ?? '') === 'expedicao_guia'));
verificar(count($queue) === 1 && $queue[0]['count'] === 1, 'O card de expedição deve contar a guia ainda aguardando esse marco, mesmo sem etapa ativa.');
$db->exec("UPDATE guias_subtarefas SET status='concluida' WHERE guia_id='pendente'");
$db->exec("UPDATE guias SET status='concluída' WHERE id='pendente'");
$db->exec("UPDATE guias_subtarefas SET status='concluida' WHERE guia_id='aberta'");
$db->exec("UPDATE guias SET status='concluída' WHERE id='aberta'");
$result = $service->resumo('usuario', ['CARTORIO']);
verificar($result['geral']['tarefas_abertas'] === 0 && !$result['fila_parcial'], 'Guia concluída deve sair da fila');
$db->exec("INSERT INTO guias VALUES ('pulada','em_andamento','2026-01-01')");
$insert->execute(['p1','pulada','detalhamento_informacoes',1,'pulada','2026-01-01']);
$insert->execute(['p2','pulada','calculo_pena_multa',2,'pendente','2026-01-01']);
$insert->execute(['pul-exp','pulada','expedicao_guia',3,'pendente','2026-01-01']);
$insert->execute(['pul4','pulada','aguardando_assinatura',4,'pendente','2026-01-01']);
$insert->execute(['pul5','pulada','juntada_automatica',5,'pendente','2026-01-01']);
$insert->execute(['pul6','pulada','gerar_pdf',6,'pendente','2026-01-01']);
$insert->execute(['pul-env','pulada','envio_guia',7,'pendente','2026-01-01']);
$insert->execute(['pul8','pulada','juntada_termo_envio',8,'pendente','2026-01-01']);
$result = $service->resumo('usuario', ['CARTORIO']);
$queue = array_values(array_filter($result['geral']['filas'], static fn($q) => ($q['key'] ?? '') === 'guias' && ($q['type'] ?? '') === 'calculo_pena_multa'));
verificar(count($queue) === 1 && $queue[0]['type'] === 'calculo_pena_multa' && $queue[0]['count'] === 1, 'Etapas puladas não bloqueiam a próxima');
$insert->execute(['p3','pulada','calculo_pena_multa',2,'em_andamento','2026-01-01']);
$result = $service->resumo('usuario', ['CARTORIO']);
$queue = array_values(array_filter($result['geral']['filas'], static fn($q) => ($q['key'] ?? '') === 'guias'));
verificar($result['geral']['tarefas_abertas'] === null && $result['fila_parcial'] && (bool)array_filter($queue, static fn($q) => $q['error'] ?? false), 'Empate na ordem deve tornar fila indisponível');
$db->exec("DELETE FROM guias_subtarefas WHERE id='p3'");
$db->exec("UPDATE guias_subtarefas SET tipo='etapa_inexistente' WHERE id='p2'");
$result = $service->resumo('usuario', ['CARTORIO']);
$queue = array_values(array_filter($result['geral']['filas'], static fn($q) => ($q['key'] ?? '') === 'guias'));
verificar($result['geral']['tarefas_abertas'] === null && $result['fila_parcial'] && (bool)array_filter($queue, static fn($q) => $q['error'] ?? false), 'Tipo ativo desconhecido deve tornar fila indisponível');
$db->exec("UPDATE guias_subtarefas SET tipo='calculo_pena_multa' WHERE id='p2'");
$db->exec("UPDATE guias_subtarefas SET ordem=NULL WHERE id='p2'");
$result = $service->resumo('usuario', ['CARTORIO']);
$queue = array_values(array_filter($result['geral']['filas'], static fn($q) => ($q['key'] ?? '') === 'guias'));
verificar($result['geral']['tarefas_abertas'] === null && $result['fila_parcial'] && (bool)array_filter($queue, static fn($q) => $q['error'] ?? false), 'Etapa ativa sem ordem deve tornar fila indisponível');
$db->exec("UPDATE guias_subtarefas SET ordem=2 WHERE id='p2'");
$db->exec("INSERT INTO guias VALUES ('ordem-invalida','em_andamento','2026-01-01')");
$insert->execute(['o1','ordem-invalida','expedicao_guia',2,'em_andamento','2026-01-01']);
$result = $service->resumo('usuario', ['CARTORIO']);
$queue = array_values(array_filter($result['geral']['filas'], static fn($q) => ($q['key'] ?? '') === 'guias'));
verificar($result['geral']['tarefas_abertas'] === null && $result['fila_parcial'] && (bool)array_filter($queue, static fn($q) => $q['error'] ?? false), 'Tipo e ordem incompatíveis devem tornar fila indisponível');
$db->exec("DELETE FROM guias_subtarefas WHERE guia_id='ordem-invalida'");
$db->exec("DELETE FROM guias WHERE id='ordem-invalida'");
$db->exec("INSERT INTO guias VALUES ('status-invalido','em_andamento','2026-01-01')");
$insert->execute(['s1','status-invalido','expedicao_guia',3,'em_revisao','2026-01-01']);
$result = $service->resumo('usuario', ['CARTORIO']);
$queue = array_values(array_filter($result['geral']['filas'], static fn($q) => ($q['key'] ?? '') === 'guias'));
verificar($result['geral']['tarefas_abertas'] === null && $result['fila_parcial'] && (bool)array_filter($queue, static fn($q) => $q['error'] ?? false), 'Status desconhecido deve tornar fila indisponível');
$db->exec("DELETE FROM guias_subtarefas WHERE guia_id='status-invalido'");
$db->exec("DELETE FROM guias WHERE id='status-invalido'");
$db->falharGuias = true;
$result = $service->resumo('usuario', ['CARTORIO']);
$queue = array_values(array_filter($result['geral']['filas'], static fn($q) => ($q['key'] ?? '') === 'guias'));
verificar($result['geral']['tarefas_abertas'] === null && $result['fila_parcial'] && (bool)array_filter($queue, static fn($q) => ($q['error'] ?? false) && $q['count'] === null), 'Falha da fila deve tornar total indisponível');
echo "PASS: oito etapas, conclusão, total e falha de guias em SQLite sintético\n";
