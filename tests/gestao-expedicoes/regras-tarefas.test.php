<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/services/GestaoExpedicoesRegrasService.php';
require_once __DIR__ . '/../../app/services/GestaoExpedicoesTituloTarefa.php';

function rei427Check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->sqliteCreateFunction('NOW', static fn (): string => date('Y-m-d H:i:s'));

$pdo->exec('CREATE TABLE usuarios (id_usuario TEXT PRIMARY KEY)');
$pdo->exec('CREATE TABLE gestao_expedicoes_categorias (id TEXT PRIMARY KEY, nome TEXT, ativo INTEGER)');
$pdo->exec('CREATE TABLE gestao_expedicoes_regras_tarefas (
    id TEXT PRIMARY KEY, categoria_id TEXT NOT NULL, nome TEXT NOT NULL, estrutura TEXT NOT NULL,
    titulo_tarefa_principal TEXT NULL, ativo INTEGER NOT NULL, created_at TEXT, updated_at TEXT
)');
$pdo->exec('CREATE TABLE gestao_expedicoes_regra_etapas (
    id TEXT PRIMARY KEY, regra_id TEXT NULL, ordem INTEGER NOT NULL, prazo_dias INTEGER NULL,
    alocacao_regra_id TEXT NULL, verbo_id TEXT NULL, tipo_tarefa_id TEXT NULL, destino_id TEXT NULL,
    meio_id TEXT NULL, estado_inicial TEXT NULL, prioridade_minima TEXT NULL, area TEXT NULL,
    created_at TEXT, updated_at TEXT
)');
$pdo->exec('CREATE TABLE alocacoes_regras (id TEXT PRIMARY KEY, regra TEXT, descricao TEXT)');
$pdo->exec('CREATE TABLE gestao_expedicoes_verbos (id TEXT PRIMARY KEY, nome TEXT, ativo INTEGER)');
$pdo->exec('CREATE TABLE gestao_expedicoes_tipos_tarefa (id TEXT PRIMARY KEY, nome TEXT, ativo INTEGER)');
$pdo->exec('CREATE TABLE gestao_expedicoes_destinos (id TEXT PRIMARY KEY, nome TEXT, ativo INTEGER)');
$pdo->exec('CREATE TABLE gestao_expedicoes_meios (id TEXT PRIMARY KEY, nome TEXT, ativo INTEGER)');
$pdo->exec('CREATE TABLE gestao_expedicoes_historico (
    id TEXT PRIMARY KEY, ator_id TEXT NOT NULL, entidade_tipo TEXT NOT NULL, entidade_id TEXT NOT NULL,
    evento TEXT NOT NULL, estado_anterior TEXT NULL, estado_novo TEXT NULL,
    campos_anteriores TEXT NULL, campos_novos TEXT NULL, ocorrido_em TEXT NOT NULL
)');
$pdo->exec('CREATE TABLE gestao_expedicoes (id TEXT PRIMARY KEY, regra_id TEXT NOT NULL)');

$ator = 'USR-00000000000000000000000001';
$categoria = 'ECA-00000000000000000000000001';
$alocacao = 'ALR-00000000000000000000000001';
$pdo->prepare('INSERT INTO usuarios VALUES (?)')->execute([$ator]);
$pdo->prepare('INSERT INTO gestao_expedicoes_categorias VALUES (?, ?, 1)')->execute([$categoria, 'Carta']);
$pdo->prepare('INSERT INTO alocacoes_regras VALUES (?, ?, ?)')->execute([$alocacao, 'ALOCAR-CARTA', 'Regra sintética']);
foreach ([
    ['gestao_expedicoes_verbos', 'EGV-00000000000000000000000001', 'Expedir'],
    ['gestao_expedicoes_tipos_tarefa', 'EGT-00000000000000000000000001', 'Ofício'],
    ['gestao_expedicoes_destinos', 'EGD-00000000000000000000000001', 'Vara'],
    ['gestao_expedicoes_meios', 'EGM-00000000000000000000000001', 'PJe'],
] as [$tabela, $id, $nome]) $pdo->prepare("INSERT INTO $tabela VALUES (?, ?, 1)")->execute([$id, $nome]);

$service = new GestaoExpedicoesRegrasService($pdo);
$admin = ['ADMIN'];
$operacional = ['SERVIDOR-CARTORIO'];

try {
    $service->criarRegra($categoria, 'Negada', 'plana', null, 1, $ator, $operacional);
    throw new RuntimeException('Perfil operacional criou regra.');
} catch (GestaoExpedicoesRegrasForbidden) {
}

$regra = $service->criarRegra($categoria, '  Carta  padrão ', 'hierarquica', '  Expedição de carta ', '1', $ator, $admin);
rei427Check(
    preg_match('/^EGR-[A-F0-9]{26}$/', (string) $regra['id']) === 1
    && $regra['nome'] === 'Carta padrão'
    && $regra['estrutura'] === 'hierarquica'
    && $regra['titulo_tarefa_principal'] === 'Expedição de carta'
    && (int) $regra['ativo'] === 1,
    'REI-427 deve criar regra com nome e estado normalizados'
);

$regraEtapas = $service->criarRegra($categoria, 'Etapas ordenadas', 'plana', null, 0, $ator, $admin);
$dadosEtapa = ['verbo_id'=>'EGV-00000000000000000000000001','tipo_tarefa_id'=>'EGT-00000000000000000000000001','destino_id'=>'EGD-00000000000000000000000001','meio_id'=>'EGM-00000000000000000000000001'];
$primeira = $service->criarEtapa($regraEtapas['id'], $dadosEtapa, $ator, $admin);
$segunda = $service->criarEtapa($regraEtapas['id'], $dadosEtapa, $ator, $admin);
$ordenadas = $service->reordenarEtapas($regraEtapas['id'], [$segunda['id'], $primeira['id']], $ator, $admin);
rei427Check((int)$ordenadas[0]['ordem'] === 1 && $ordenadas[0]['id'] === $segunda['id'], 'REI-432 deve reordenar etapas');
$service->excluirEtapa($segunda['id'], $ator, $admin);
rei427Check((int)$service->consultarRegra($regraEtapas['id'])['etapas'][0]['ordem'] === 1, 'REI-432 deve renumerar após exclusão');
rei427Check($service->validarProntidaoRegra($regraEtapas['id'])['pronta'] === true, 'REI-433/435 deve validar componentes ativos');
$semDestino = $service->criarEtapa($regraEtapas['id'], [
    'verbo_id' => 'EGV-00000000000000000000000001',
    'tipo_tarefa_id' => 'EGT-00000000000000000000000001',
    'meio_id' => 'EGM-00000000000000000000000001',
    'estado_inicial' => 'a_fazer',
], $ator, $admin);
rei427Check(
    ($semDestino['destino_id'] ?? null) === null && ($semDestino['estado_inicial'] ?? '') === 'a_fazer',
    'A etapa pode ser cadastrada sem destino e com estado A fazer'
);
rei427Check($service->validarProntidaoRegra($regraEtapas['id'])['pronta'] === true, 'Regra com etapa sem destino permanece pronta');
$snapshot = $service->obterSnapshotConfiguracao($regraEtapas['id']);
$service->configurarPrazoEtapa($primeira['id'], 3, $ator, $admin);
rei427Check($snapshot['etapas'][0]['prazo_dias'] === null, 'REI-434 deve devolver snapshot imutável');
try { $service->criarEtapa($regraEtapas['id'], $dadosEtapa, $ator, $operacional); throw new RuntimeException('Perfil operacional alterou etapas.'); } catch (GestaoExpedicoesRegrasForbidden) {}
rei427Check(count($service->listarRegrasPorCategoria($categoria)) >= 1, 'REI-427 deve consultar a regra por categoria');

foreach (['x', 2, null] as $estadoInvalido) {
    try {
        $service->criarRegra($categoria, 'Estado inválido ' . json_encode($estadoInvalido), 'plana', null, $estadoInvalido, $ator, $admin);
        throw new RuntimeException('Estado inválido foi aceito.');
    } catch (InvalidArgumentException) {
    }
}
try {
    $service->criarRegra($categoria, 'Carta padrão', 'plana', null, 1, $ator, $admin);
    throw new RuntimeException('Nome duplicado foi aceito.');
} catch (InvalidArgumentException) {
}

$atualizada = $service->atualizarRegra((string) $regra['id'], 'Carta urgente', 'plana', 'Ignorado', true, $ator, ['CHEFIA']);
rei427Check(
    $atualizada['nome'] === 'Carta urgente' && $atualizada['estrutura'] === 'plana' && $atualizada['titulo_tarefa_principal'] === null,
    'REI-428 deve atualizar a regra sem título agrupador em estrutura plana'
);

$etapa = 'EET-00000000000000000000000001';
$pdo->prepare('INSERT INTO gestao_expedicoes_regra_etapas
    (id, regra_id, ordem, prazo_dias, alocacao_regra_id) VALUES (?, ?, 1, NULL, NULL)')
    ->execute([$etapa, $regra['id']]);
$pdo->prepare('INSERT INTO gestao_expedicoes VALUES (?, ?)')->execute(['GEX-00000000000000000000000001', $regra['id']]);
$inativa = $service->desativarRegra((string) $regra['id'], $ator, $admin);
rei427Check((int) $inativa['ativo'] === 0, 'REI-428 deve desativar logicamente a regra');
rei427Check(
    $pdo->query("SELECT regra_id FROM gestao_expedicoes WHERE id = 'GEX-00000000000000000000000001'")->fetchColumn() === $regra['id'],
    'REI-428 deve preservar referência de expedição já criada'
);
rei427Check(
    $service->listarRegrasAtivasSelecionaveis($categoria) === [],
    'REI-428 não pode retornar regra inativa para nova seleção'
);

$titulo = GestaoExpedicoesTituloTarefa::compor([
    'verbo' => '  Assinar ',
    'tipo' => 'Ofício',
    'destino' => 'VEP',
    'meio' => 'PJe',
]);
rei427Check($titulo === 'Assinar — Ofício — VEP — PJe', 'REI-429 deve respeitar ordem e travessões');
rei427Check(
    GestaoExpedicoesTituloTarefa::compor([
        'verbo' => 'Enviar',
        'tipo' => 'Mandado',
        'destino' => '',
        'destino_outro' => 'Núcleo regional',
        'meio' => '',
    ]) === 'Enviar — Mandado — Núcleo regional',
    'REI-429 deve omitir vazios e priorizar Outro'
);
$tituloMaterializado = $titulo;
$tituloRegraAlterada = GestaoExpedicoesTituloTarefa::compor([
    'verbo' => 'Protocolar',
    'tipo' => 'Ofício',
    'destino' => 'VEP',
    'meio' => 'PJe',
]);
rei427Check(
    $tituloMaterializado === 'Assinar — Ofício — VEP — PJe' && $tituloRegraAlterada === 'Protocolar — Ofício — VEP — PJe',
    'REI-429 deve manter o título já materializado imutável'
);

$regraExecutavel = $service->criarRegra($categoria, 'Carta executável', 'plana', null, 1, $ator, $admin);
$etapaExecutavel = 'EET-00000000000000000000000002';
$pdo->prepare('INSERT INTO gestao_expedicoes_regra_etapas
    (id, regra_id, ordem, prazo_dias, alocacao_regra_id) VALUES (?, ?, 1, NULL, NULL)')
    ->execute([$etapaExecutavel, $regraExecutavel['id']]);

$alocada = $service->configurarAlocacaoEtapa($etapaExecutavel, $alocacao, $ator, $admin);
rei427Check($alocada['alocacao_regra_id'] === $alocacao, 'REI-430 deve configurar alocação por etapa');
rei427Check(
    $service->consultarRegra((string) $regraExecutavel['id'])['etapas'][0]['alocacao_regra_id'] === $alocacao,
    'REI-430 deve exibir alocação na leitura da regra'
);

$semPrazo = $service->configurarPrazoEtapa($etapaExecutavel, '', $ator, $admin);
rei427Check($semPrazo['prazo_dias'] === null, 'REI-431 deve aceitar prazo vazio como sem prazo');
$umDia = $service->configurarPrazoEtapa($etapaExecutavel, '1', $ator, $admin);
rei427Check((int) $umDia['prazo_dias'] === 1, 'REI-431 deve aceitar um dia corrido');
rei427Check(
    $service->calcularVencimento(new DateTimeImmutable('2026-12-04 10:00:00'), 1)->format('Y-m-d') === '2026-12-05',
    'REI-431 deve contar fim de semana como dia corrido'
);
rei427Check(
    $service->calcularVencimento(new DateTimeImmutable('2026-12-24 10:00:00'), 1)->format('Y-m-d') === '2026-12-25',
    'REI-431 deve contar feriado como dia corrido'
);

foreach ([0, -1, '1.5', 'abc'] as $prazoInvalido) {
    try {
        $service->configurarPrazoEtapa($etapaExecutavel, $prazoInvalido, $ator, $admin);
        throw new RuntimeException('Prazo inválido foi aceito.');
    } catch (InvalidArgumentException) {
    }
}

$agrupadora = 'EET-00000000000000000000000003';
$pdo->prepare('INSERT INTO gestao_expedicoes_regra_etapas
    (id, regra_id, ordem, prazo_dias, alocacao_regra_id) VALUES (?, NULL, 1, NULL, NULL)')
    ->execute([$agrupadora]);
try {
    $service->configurarPrazoEtapa($agrupadora, 1, $ator, $admin);
    throw new RuntimeException('Tarefa agrupadora recebeu prazo independente.');
} catch (InvalidArgumentException) {
}

rei427Check(
    (int) $pdo->query("SELECT COUNT(*) FROM gestao_expedicoes_historico
                       WHERE evento IN ('regra_criada', 'regra_atualizada', 'regra_desativada', 'etapa_alocacao_configurada', 'etapa_prazo_configurado')")
        ->fetchColumn() >= 6,
    'REI-427 a REI-431 devem registrar as mutações em histórico'
);

$prontidao = $service->validarProntidaoRegra((string) $regraExecutavel['id']);
rei427Check($prontidao['pronta'] === false && count($prontidao['falhas']) === 1
    && $prontidao['falhas'][0]['id'] === $etapaExecutavel
    && in_array('verbo', $prontidao['falhas'][0]['componentes'], true),
    'REI-433/435 devem identificar etapa e componente ausente');
$snapshot = $service->obterSnapshotConfiguracao((string) $regraExecutavel['id']);
$prazoSnapshot = $snapshot['etapas'][0]['prazo_dias'];
$service->configurarPrazoEtapa($etapaExecutavel, 4, $ator, $admin);
rei427Check($snapshot['etapas'][0]['prazo_dias'] === $prazoSnapshot
    && (int) $service->consultarRegra((string) $regraExecutavel['id'])['etapas'][0]['prazo_dias'] === 4,
    'REI-434 deve manter snapshot desvinculado da persistência');
try {
    $service->configurarPrazoEtapa($etapaExecutavel, 5, $ator, $operacional);
    throw new RuntimeException('Perfil operacional alterou configuração.');
} catch (GestaoExpedicoesRegrasForbidden) {
}
$incompleta = $service->criarRegra($categoria, 'Regra incompleta', 'plana', null, 0, $ator, $admin);
$incompletaEtapa = 'EET-00000000000000000000000004';
$pdo->prepare('INSERT INTO gestao_expedicoes_regra_etapas
    (id, regra_id, ordem, prazo_dias, alocacao_regra_id, verbo_id, tipo_tarefa_id, destino_id, meio_id)
    VALUES (?, ?, 1, NULL, NULL, NULL, NULL, NULL, NULL)')
    ->execute([$incompletaEtapa, $incompleta['id']]);
try {
    $service->atualizarRegra((string) $incompleta['id'], 'Regra incompleta', 'plana', null, 1, $ator, $admin);
    throw new RuntimeException('Regra incompleta foi ativada.');
} catch (InvalidArgumentException $exception) {
    rei427Check(str_contains($exception->getMessage(), 'incompleta'), 'REI-435 deve impedir ativação incompleta');
}
try {
    $service->criarEtapa((string) $regraExecutavel['id'], [
        'verbo_id' => 'EGV-99999999999999999999999999',
        'tipo_tarefa_id' => 'EGT-00000000000000000000000001',
        'destino_id' => 'EGD-00000000000000000000000001',
        'meio_id' => 'EGM-00000000000000000000000001',
    ], $ator, $operacional);
    throw new RuntimeException('Perfil operacional criou etapa.');
} catch (GestaoExpedicoesRegrasForbidden) {
}

echo "REI-427 a REI-431: regras, títulos, alocação e prazos validados em SQLite memória.\n";
