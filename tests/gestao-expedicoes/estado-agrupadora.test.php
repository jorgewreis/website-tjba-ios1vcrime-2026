<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/services/GestaoExpedicoesService.php';

function estadoAgrupadoraCheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->sqliteCreateFunction('NOW', static fn (): string => date('Y-m-d H:i:s'));

$pdo->exec('CREATE TABLE processos (id TEXT PRIMARY KEY)');
$pdo->exec('CREATE TABLE usuarios (id_usuario TEXT PRIMARY KEY)');
$pdo->exec('CREATE TABLE gestao_expedicoes_categorias (id TEXT PRIMARY KEY, ativo INTEGER)');
$pdo->exec('CREATE TABLE gestao_expedicoes_regras_tarefas (
    id TEXT PRIMARY KEY, categoria_id TEXT, nome TEXT, estrutura TEXT, titulo_tarefa_principal TEXT,
    estado_inicial_tarefa_principal TEXT NOT NULL DEFAULT "a_fazer", ativo INTEGER
)');
$pdo->exec('CREATE TABLE gestao_expedicoes_verbos (id TEXT PRIMARY KEY, nome TEXT, ativo INTEGER)');
$pdo->exec('CREATE TABLE gestao_expedicoes_tipos_tarefa (id TEXT PRIMARY KEY, nome TEXT, ativo INTEGER)');
$pdo->exec('CREATE TABLE gestao_expedicoes_destinos (id TEXT PRIMARY KEY, nome TEXT, ativo INTEGER)');
$pdo->exec('CREATE TABLE gestao_expedicoes_meios (id TEXT PRIMARY KEY, nome TEXT, ativo INTEGER)');
$pdo->exec('CREATE TABLE gestao_expedicoes_regra_etapas (
    id TEXT PRIMARY KEY, regra_id TEXT, ordem INTEGER, verbo_id TEXT, tipo_tarefa_id TEXT, destino_id TEXT, meio_id TEXT,
    area TEXT, prazo_dias INTEGER, prioridade_minima TEXT, alocacao_regra_id TEXT, responsavel_id TEXT, estado_inicial TEXT
)');
$pdo->exec('CREATE TABLE gestao_expedicoes (
    id TEXT PRIMARY KEY, processo_id TEXT, categoria_id TEXT, regra_id TEXT, situacao TEXT, prioridade TEXT,
    criado_por TEXT, iniciada_em TEXT, concluida_em TEXT, created_at TEXT, updated_at TEXT
)');
$pdo->exec('CREATE TABLE gestao_expedicoes_tarefas (
    id TEXT PRIMARY KEY, expedicao_id TEXT, regra_id TEXT, etapa_id TEXT, tarefa_pai_id TEXT, ordem INTEGER, natureza TEXT,
    titulo TEXT, verbo_id TEXT, tipo_tarefa_id TEXT, destino_id TEXT, meio_id TEXT, area TEXT, prazo_dias INTEGER,
    vencimento_em TEXT, prioridade_minima TEXT, prioridade TEXT, alocacao_regra_id TEXT, responsavel_id TEXT, status TEXT,
    concluida_em TEXT, concluida_por TEXT, cancelada_em TEXT, cancelada_por TEXT, created_at TEXT, updated_at TEXT
)');

$processo = 'PRC-00000000000000000000000001';
$categoria = 'ECA-00000000000000000000000001';
$regra = 'EGR-00000000000000000000000001';
$ator = 'USR-00000000000000000000000001';
$pdo->prepare('INSERT INTO processos VALUES (?)')->execute([$processo]);
$pdo->prepare('INSERT INTO usuarios VALUES (?)')->execute([$ator]);
$pdo->prepare('INSERT INTO gestao_expedicoes_categorias VALUES (?, 1)')->execute([$categoria]);
$pdo->prepare('INSERT INTO gestao_expedicoes_regras_tarefas (id, categoria_id, nome, estrutura, titulo_tarefa_principal, estado_inicial_tarefa_principal, ativo) VALUES (?,?,?,?,?,?,1)')
    ->execute([$regra, $categoria, 'Carta', 'hierarquica', 'Tarefa pai', 'a_fazer']);
$pdo->exec("INSERT INTO gestao_expedicoes_verbos VALUES ('EGV-00000000000000000000000001', 'Assinar', 1)");
$pdo->exec("INSERT INTO gestao_expedicoes_tipos_tarefa VALUES ('EGT-00000000000000000000000001', 'Ofício', 1)");
$pdo->exec("INSERT INTO gestao_expedicoes_destinos VALUES ('EGD-00000000000000000000000001', 'Vara', 1)");
$pdo->exec("INSERT INTO gestao_expedicoes_meios VALUES ('EGM-00000000000000000000000001', 'PJe', 1)");
$pdo->prepare('INSERT INTO gestao_expedicoes_regra_etapas VALUES (?,?,1,?,?,?,?,?,?,?,?,?,?)')
    ->execute(['EET-00000000000000000000000001', $regra, 'EGV-00000000000000000000000001', 'EGT-00000000000000000000000001', 'EGD-00000000000000000000000001', 'EGM-00000000000000000000000001', 'cartorio', null, 'medio', null, $ator, 'pendente']);

$service = new GestaoExpedicoesService($pdo);
$previsao = $service->prever($categoria, $regra);
$agrupadoraPrevista = $previsao['tarefas'][0] ?? [];
estadoAgrupadoraCheck(
    ($agrupadoraPrevista['natureza'] ?? '') === 'agrupadora' && ($agrupadoraPrevista['estado_inicial'] ?? '') === 'a_fazer',
    'Prévia deve expor A fazer na tarefa agrupadora.'
);

$criada = $service->criar($processo, $categoria, $regra, 'medio', $ator);
$agrupadora = $pdo->query("SELECT status FROM gestao_expedicoes_tarefas WHERE expedicao_id='{$criada['id']}' AND natureza='agrupadora' LIMIT 1")->fetchColumn();
estadoAgrupadoraCheck($agrupadora === 'a_fazer', 'Tarefa agrupadora materializada deve iniciar em a_fazer.');

echo "Estado da tarefa agrupadora: prévia e materialização verificadas.\n";
