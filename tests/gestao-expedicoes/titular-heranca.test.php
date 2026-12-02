<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/helpers/GestaoExpedicoesTitularCascata.php';
require_once __DIR__ . '/../../app/services/GestaoExpedicoesService.php';

function titularHerancaFail(string $message): void
{
    throw new RuntimeException($message);
}

$resolvidos = GestaoExpedicoesTitularCascata::resolverPorOrdem([
    ['responsavel_id' => null],
    ['responsavel_id' => null],
]);
if ($resolvidos !== [null, null]) {
    titularHerancaFail('Sem âncora, etapas sem titular permanecem sem titular efetivo');
}

$resolvidos = GestaoExpedicoesTitularCascata::resolverPorOrdem([
    ['responsavel_id' => 'USR-A'],
    ['responsavel_id' => null],
    ['responsavel_id' => ''],
]);
if ($resolvidos !== ['USR-A', 'USR-A', 'USR-A']) {
    titularHerancaFail('A primeira etapa com titular deve ancorar as seguintes sem titular');
}

$resolvidos = GestaoExpedicoesTitularCascata::resolverPorOrdem([
    ['responsavel_id' => null],
    ['responsavel_id' => 'USR-B'],
    ['responsavel_id' => null],
]);
if ($resolvidos !== [null, 'USR-B', 'USR-B']) {
    titularHerancaFail('Etapa intermediária com titular vira nova âncora para as seguintes');
}

$resolvidos = GestaoExpedicoesTitularCascata::resolverPorOrdem([
    ['responsavel_id' => 'USR-A'],
    ['responsavel_id' => null],
    ['responsavel_id' => 'USR-C'],
    ['responsavel_id' => null],
]);
if ($resolvidos !== ['USR-A', 'USR-A', 'USR-C', 'USR-C']) {
    titularHerancaFail('Âncora deve atualizar quando uma etapa intermediária define outro titular');
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->sqliteCreateFunction('NOW', static fn (): string => '2026-12-01 12:00:00');
$pdo->exec('CREATE TABLE processos (id TEXT PRIMARY KEY)');
$pdo->exec('CREATE TABLE usuarios (id_usuario TEXT PRIMARY KEY)');
$pdo->exec('CREATE TABLE gestao_expedicoes_categorias (id TEXT PRIMARY KEY, ativo INTEGER)');
$pdo->exec('CREATE TABLE gestao_expedicoes_regras_tarefas (id TEXT PRIMARY KEY, categoria_id TEXT, ativo INTEGER)');
$pdo->exec('CREATE TABLE gestao_expedicoes_verbos (id TEXT PRIMARY KEY, nome TEXT, ativo INTEGER)');
$pdo->exec('CREATE TABLE gestao_expedicoes_tipos_tarefa (id TEXT PRIMARY KEY, nome TEXT, ativo INTEGER)');
$pdo->exec('CREATE TABLE gestao_expedicoes_destinos (id TEXT PRIMARY KEY, nome TEXT, ativo INTEGER)');
$pdo->exec('CREATE TABLE gestao_expedicoes_meios (id TEXT PRIMARY KEY, nome TEXT, ativo INTEGER)');
$pdo->exec('CREATE TABLE gestao_expedicoes_regra_etapas (id TEXT PRIMARY KEY, regra_id TEXT, ordem INTEGER, verbo_id TEXT, tipo_tarefa_id TEXT, destino_id TEXT, meio_id TEXT, area TEXT, prazo_dias INTEGER, prioridade_minima TEXT, alocacao_regra_id TEXT, responsavel_id TEXT, estado_inicial TEXT)');
$pdo->exec('CREATE TABLE gestao_expedicoes (id TEXT PRIMARY KEY, processo_id TEXT, categoria_id TEXT, regra_id TEXT, situacao TEXT, prioridade TEXT, criado_por TEXT, iniciada_em TEXT, concluida_em TEXT, created_at TEXT, updated_at TEXT)');
$pdo->exec('CREATE TABLE gestao_expedicoes_tarefas (id TEXT PRIMARY KEY, expedicao_id TEXT, regra_id TEXT, etapa_id TEXT, tarefa_pai_id TEXT, ordem INTEGER, natureza TEXT, titulo TEXT, verbo_id TEXT, tipo_tarefa_id TEXT, destino_id TEXT, meio_id TEXT, area TEXT, prazo_dias INTEGER, vencimento_em TEXT, prioridade_minima TEXT, prioridade TEXT, alocacao_regra_id TEXT, responsavel_id TEXT, status TEXT, concluida_em TEXT, concluida_por TEXT, cancelada_em TEXT, cancelada_por TEXT, created_at TEXT, updated_at TEXT)');
$pdo->exec('CREATE TABLE gestao_expedicoes_historico (id TEXT PRIMARY KEY, ator_id TEXT, entidade_tipo TEXT, entidade_id TEXT, evento TEXT, estado_anterior TEXT, estado_novo TEXT, campos_anteriores TEXT, campos_novos TEXT, ocorrido_em TEXT)');

$processo = 'PRC-00000000000000000000000001';
$categoria = 'ECA-00000000000000000000000001';
$regra = 'EGR-00000000000000000000000001';
$atorA = 'USR-00000000000000000000000001';
$atorC = 'USR-00000000000000000000000003';
$pdo->prepare('INSERT INTO processos VALUES (?)')->execute([$processo]);
$pdo->prepare('INSERT INTO usuarios VALUES (?)')->execute([$atorA]);
$pdo->prepare('INSERT INTO usuarios VALUES (?)')->execute([$atorC]);
$pdo->prepare('INSERT INTO gestao_expedicoes_categorias VALUES (?, 1)')->execute([$categoria]);
$pdo->prepare('INSERT INTO gestao_expedicoes_regras_tarefas VALUES (?, ?, 1)')->execute([$regra, $categoria]);
$pdo->prepare('INSERT INTO gestao_expedicoes_regra_etapas VALUES (?,?,1,?,?,?,?,?,?,?,?,?,?)')->execute([
    'EET-00000000000000000000000001', $regra, 'Verbo', 'Tipo', 'Destino', 'Meio', 'cartorio', null, 'medio', null, $atorA, 'pendente',
]);
$pdo->prepare('INSERT INTO gestao_expedicoes_regra_etapas VALUES (?,?,2,?,?,?,?,?,?,?,?,?,?)')->execute([
    'EET-00000000000000000000000002', $regra, 'Verbo', 'Tipo', 'Destino', 'Meio', 'cartorio', 1, 'medio', null, null, 'pendente',
]);
$pdo->prepare('INSERT INTO gestao_expedicoes_regra_etapas VALUES (?,?,3,?,?,?,?,?,?,?,?,?,?)')->execute([
    'EET-00000000000000000000000003', $regra, 'Verbo', 'Tipo', 'Destino', 'Meio', 'cartorio', 1, 'medio', null, $atorC, 'pendente',
]);
$pdo->prepare('INSERT INTO gestao_expedicoes_regra_etapas VALUES (?,?,4,?,?,?,?,?,?,?,?,?,?)')->execute([
    'EET-00000000000000000000000004', $regra, 'Verbo', 'Tipo', 'Destino', 'Meio', 'cartorio', 1, 'medio', null, null, 'pendente',
]);
$pdo->exec("INSERT INTO gestao_expedicoes_verbos VALUES ('Verbo', 'Assinar', 1)");
$pdo->exec("INSERT INTO gestao_expedicoes_tipos_tarefa VALUES ('Tipo', 'Ofício', 1)");
$pdo->exec("INSERT INTO gestao_expedicoes_destinos VALUES ('Destino', 'Vara', 1)");
$pdo->exec("INSERT INTO gestao_expedicoes_meios VALUES ('Meio', 'PJe', 1)");

$criada = (new GestaoExpedicoesService($pdo))->criar($processo, $categoria, $regra, 'medio', $atorA);
$tarefas = $pdo->query(
    "SELECT ordem, responsavel_id FROM gestao_expedicoes_tarefas WHERE expedicao_id = "
    . $pdo->quote((string) $criada['id'])
    . " ORDER BY ordem"
)->fetchAll(PDO::FETCH_ASSOC);
if (count($tarefas) !== 4) {
    titularHerancaFail('Deve materializar quatro tarefas executáveis na expedição de teste');
}
$esperado = [$atorA, $atorA, $atorC, $atorC];
foreach ($tarefas as $idx => $tarefa) {
    if (($tarefa['responsavel_id'] ?? null) !== $esperado[$idx]) {
        titularHerancaFail('A materialização deve persistir o titular efetivo em cascata na tarefa da ordem ' . ($idx + 1));
    }
}

echo "Titular em cascata: helper e materialização verificados.\n";