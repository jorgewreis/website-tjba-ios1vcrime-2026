<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/helpers/GestaoExpedicoesEstados.php';
require_once __DIR__ . '/../../app/services/GestaoExpedicoesService.php';

function estadoAgrupadoraCheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

estadoAgrupadoraCheck(
    GestaoExpedicoesEstados::derivarStatusAgrupadora(
        [
            ['status' => 'concluida'],
            ['status' => 'pendente'],
        ],
        'a_fazer'
    ) === 'em_andamento',
    'Com subtarefa concluída e outra aberta, agrupadora deve ficar em andamento.'
);
estadoAgrupadoraCheck(
    GestaoExpedicoesEstados::derivarStatusAgrupadora(
        [
            ['status' => 'cancelada'],
            ['status' => 'cancelada'],
        ],
        'em_andamento'
    ) === 'cancelada',
    'Com todas as executáveis canceladas, a agrupadora deve refletir cancelada.'
);
estadoAgrupadoraCheck(
    GestaoExpedicoesEstados::derivarVencimentoAgrupadora(
        [
            ['status' => 'pendente', 'vencimento_em' => '2026-12-05 23:59:00'],
            ['status' => 'concluida', 'vencimento_em' => '2026-12-01 23:59:00'],
            ['status' => 'bloqueada', 'vencimento_em' => '2026-12-10 23:59:00'],
        ]
    ) === '2026-12-10 23:59:00',
    'Vencimento da agrupadora deve ser o maior entre executáveis em aberto.'
);

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->sqliteCreateFunction('NOW', static fn (): string => '2026-12-02 10:00:00');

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
    iniciada_em TEXT, iniciada_por TEXT, concluida_em TEXT, concluida_por TEXT, cancelada_em TEXT, cancelada_por TEXT, created_at TEXT, updated_at TEXT
)');
$pdo->exec('CREATE TABLE gestao_expedicoes_historico (
    id TEXT PRIMARY KEY, ator_id TEXT, entidade_tipo TEXT, entidade_id TEXT, evento TEXT,
    estado_anterior TEXT, estado_novo TEXT, campos_anteriores TEXT, campos_novos TEXT, ocorrido_em TEXT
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
    ->execute(['EET-00000000000000000000000001', $regra, 'EGV-00000000000000000000000001', 'EGT-00000000000000000000000001', 'EGD-00000000000000000000000001', 'EGM-00000000000000000000000001', 'cartorio', 2, 'medio', null, $ator, 'pendente']);
$pdo->prepare('INSERT INTO gestao_expedicoes_regra_etapas VALUES (?,?,2,?,?,?,?,?,?,?,?,?,?)')
    ->execute(['EET-00000000000000000000000002', $regra, 'EGV-00000000000000000000000001', 'EGT-00000000000000000000000001', 'EGD-00000000000000000000000001', 'EGM-00000000000000000000000001', 'cartorio', 3, 'medio', null, null, 'pendente']);

$service = new GestaoExpedicoesService($pdo);
$previsao = $service->prever($categoria, $regra, new DateTimeImmutable('2026-12-02 10:00:00', new DateTimeZone('America/Bahia')));
$agrupadoraPrevista = $previsao['tarefas'][0] ?? [];
$ultimoVencimento = (string) ($previsao['tarefas'][2]['vencimento_em'] ?? '');
estadoAgrupadoraCheck(
    ($agrupadoraPrevista['natureza'] ?? '') === 'agrupadora'
    && ($agrupadoraPrevista['estado_inicial'] ?? '') === 'a_fazer'
    && ($agrupadoraPrevista['vencimento_em'] ?? '') === $ultimoVencimento
    && $ultimoVencimento !== '',
    'Prévia deve expor vencimento da agrupadora como o maior entre as executáveis.'
);

$criada = $service->criar($processo, $categoria, $regra, 'medio', $ator);
$expedicaoId = (string) $criada['id'];
$agrupadoraId = (string) $pdo->query("SELECT id FROM gestao_expedicoes_tarefas WHERE expedicao_id='{$expedicaoId}' AND natureza='agrupadora' LIMIT 1")->fetchColumn();
$agrupadora = $pdo->query("SELECT status, vencimento_em, responsavel_id FROM gestao_expedicoes_tarefas WHERE id='{$agrupadoraId}'")->fetch(PDO::FETCH_ASSOC);
estadoAgrupadoraCheck(
    ($agrupadora['status'] ?? '') === 'a_fazer'
    && ($agrupadora['responsavel_id'] ?? '') === $ator,
    'Tarefa agrupadora materializada deve iniciar em a_fazer já com o titular da primeira etapa.'
);
estadoAgrupadoraCheck(
    GestaoExpedicoesEstados::statusIconeListagem('em_andamento', 'a_fazer') === 'status-em-andamento.png'
    && GestaoExpedicoesEstados::statusIconeListagem('a_fazer', 'a_fazer') === 'status-planejado.png',
    'O ícone da listagem deve seguir a situação em andamento, e a_fazer continua planejado.'
);
estadoAgrupadoraCheck(
    GestaoExpedicoesEstados::derivarResponsavelAgrupadora([
        ['status' => 'concluida', 'responsavel_id' => $ator],
        ['status' => 'concluida', 'responsavel_id' => 'USR-00000000000000000000000002'],
    ]) === 'USR-00000000000000000000000002',
    'Sem executável aberta, o titular da agrupadora é o da última filha concluída.'
);

$primeiraId = (string) $pdo->query("SELECT id FROM gestao_expedicoes_tarefas WHERE expedicao_id='{$expedicaoId}' AND ordem=1")->fetchColumn();
$service->iniciarTarefa($primeiraId, $ator);
$agrupadoraIniciada = $pdo->query("SELECT status, responsavel_id FROM gestao_expedicoes_tarefas WHERE id='{$agrupadoraId}'")->fetch(PDO::FETCH_ASSOC);
$situacaoIniciada = (string) $pdo->query("SELECT situacao FROM gestao_expedicoes WHERE id='{$expedicaoId}'")->fetchColumn();
estadoAgrupadoraCheck(
    ($agrupadoraIniciada['status'] ?? '') === 'em_andamento'
    && $situacaoIniciada === 'em_andamento'
    && ($agrupadoraIniciada['responsavel_id'] ?? '') === $ator,
    'Iniciar a primeira filha deve levar agrupadora e expedição a em andamento, com titular.'
);
$service->concluirTarefa($primeiraId, $ator, new DateTimeImmutable('2026-12-02 10:00:00', new DateTimeZone('America/Bahia')));
$agrupadora = $pdo->query("SELECT status, vencimento_em FROM gestao_expedicoes_tarefas WHERE id='{$agrupadoraId}'")->fetch(PDO::FETCH_ASSOC);
$situacao = (string) $pdo->query("SELECT situacao FROM gestao_expedicoes WHERE id='{$expedicaoId}'")->fetchColumn();
$segundaVencimento = (string) $pdo->query("SELECT vencimento_em FROM gestao_expedicoes_tarefas WHERE expedicao_id='{$expedicaoId}' AND ordem=2")->fetchColumn();
estadoAgrupadoraCheck(
    ($agrupadora['status'] ?? '') === 'em_andamento'
    && $situacao === 'em_andamento'
    && ($agrupadora['vencimento_em'] ?? '') === $segundaVencimento
    && str_ends_with($segundaVencimento, '23:59:00'),
    'Ao concluir a primeira subtarefa, pai e expedição devem ficar em andamento com vencimento da etapa aberta.'
);

$service->iniciarTarefa($segundaId = (string) $pdo->query("SELECT id FROM gestao_expedicoes_tarefas WHERE expedicao_id='{$expedicaoId}' AND ordem=2")->fetchColumn(), $ator);
$agrupadora = $pdo->query("SELECT status FROM gestao_expedicoes_tarefas WHERE id='{$agrupadoraId}'")->fetchColumn();
estadoAgrupadoraCheck($agrupadora === 'em_andamento', 'Iniciar subtarefa mantém agrupadora em andamento.');

$service->concluirTarefa($segundaId, $ator, new DateTimeImmutable('2026-12-02 11:00:00', new DateTimeZone('America/Bahia')));
$agrupadoraFinal = $pdo->query("SELECT status, responsavel_id FROM gestao_expedicoes_tarefas WHERE id='{$agrupadoraId}'")->fetch(PDO::FETCH_ASSOC);
$situacaoFinal = (string) $pdo->query("SELECT situacao FROM gestao_expedicoes WHERE id='{$expedicaoId}'")->fetchColumn();
estadoAgrupadoraCheck(
    ($agrupadoraFinal['status'] ?? '') === 'concluida'
    && $situacaoFinal === 'concluida'
    && ($agrupadoraFinal['responsavel_id'] ?? '') === $ator,
    'Após as filhas concluídas, a agrupadora permanece com titular.'
);

echo "Estado da tarefa agrupadora: derivação, prévia, materialização e sincronização verificadas.\n";