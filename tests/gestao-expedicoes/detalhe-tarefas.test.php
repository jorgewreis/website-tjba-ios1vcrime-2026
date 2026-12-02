<?php
declare(strict_types=1);
require_once __DIR__ . '/../../app/services/GestaoExpedicoesService.php';
require_once __DIR__ . '/../../app/views/internal/gestao-expedicoes/render.php';

function detalheCheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->sqliteCreateFunction('NOW', static fn (): string => '2026-12-02 12:00:00');
$pdo->sqliteCreateFunction('CONCAT_WS', static function (string $separator, mixed ...$values): string {
    return implode($separator, array_values(array_filter($values, static fn ($value): bool => $value !== null && trim((string) $value) !== '')));
}, -1);
$pdo->exec('CREATE TABLE classes (id TEXT PRIMARY KEY, codigo TEXT, nome TEXT)');
$pdo->exec('CREATE TABLE processos (id TEXT PRIMARY KEY, numero_processo TEXT, classe_id TEXT)');
$pdo->exec('CREATE TABLE usuarios (id_usuario TEXT PRIMARY KEY, nome TEXT, sobrenome TEXT)');
$pdo->exec('CREATE TABLE gestao_expedicoes_categorias (id TEXT PRIMARY KEY,ativo INTEGER)');
$pdo->exec('CREATE TABLE gestao_expedicoes_regras_tarefas (id TEXT PRIMARY KEY,categoria_id TEXT,ativo INTEGER,nome TEXT,estrutura TEXT,titulo_tarefa_principal TEXT)');
$pdo->exec('CREATE TABLE gestao_expedicoes_verbos (id TEXT PRIMARY KEY,nome TEXT,ativo INTEGER)');
$pdo->exec('CREATE TABLE gestao_expedicoes_tipos_tarefa (id TEXT PRIMARY KEY,nome TEXT,ativo INTEGER)');
$pdo->exec('CREATE TABLE gestao_expedicoes_destinos (id TEXT PRIMARY KEY,nome TEXT,ativo INTEGER)');
$pdo->exec('CREATE TABLE gestao_expedicoes_meios (id TEXT PRIMARY KEY,nome TEXT,ativo INTEGER)');
$pdo->exec('CREATE TABLE gestao_expedicoes_regra_etapas (id TEXT PRIMARY KEY,regra_id TEXT,ordem INTEGER,verbo_id TEXT,tipo_tarefa_id TEXT,destino_id TEXT,meio_id TEXT,area TEXT,prazo_dias INTEGER,prioridade_minima TEXT,alocacao_regra_id TEXT,responsavel_id TEXT,estado_inicial TEXT)');
$pdo->exec('CREATE TABLE gestao_expedicoes (id TEXT PRIMARY KEY,processo_id TEXT,categoria_id TEXT,regra_id TEXT,situacao TEXT,prioridade TEXT,criado_por TEXT,iniciada_em TEXT,concluida_em TEXT,cancelada_em TEXT,created_at TEXT,updated_at TEXT)');
$pdo->exec('CREATE TABLE gestao_expedicoes_tarefas (id TEXT PRIMARY KEY,expedicao_id TEXT,regra_id TEXT,etapa_id TEXT,tarefa_pai_id TEXT,ordem INTEGER,natureza TEXT,titulo TEXT,verbo_id TEXT,tipo_tarefa_id TEXT,destino_id TEXT,meio_id TEXT,area TEXT,prazo_dias INTEGER,vencimento_em TEXT,prioridade_minima TEXT,prioridade TEXT,alocacao_regra_id TEXT,responsavel_id TEXT,status TEXT,iniciada_em TEXT,iniciada_por TEXT,concluida_em TEXT,concluida_por TEXT,cancelada_em TEXT,cancelada_por TEXT,created_at TEXT,updated_at TEXT)');
$pdo->exec('CREATE TABLE gestao_expedicoes_historico (id TEXT PRIMARY KEY,ator_id TEXT,entidade_tipo TEXT,entidade_id TEXT,evento TEXT,estado_anterior TEXT,estado_novo TEXT,campos_anteriores TEXT,campos_novos TEXT,ocorrido_em TEXT)');

$processo = 'PRC-00000000000000000000000001';
$categoria = 'ECA-00000000000000000000000001';
$regra = 'EGR-00000000000000000000000001';
$ator = 'USR-00000000000000000000000001';
$pdo->exec("INSERT INTO classes VALUES ('CLA-1','283','Ação Penal')");
$pdo->prepare('INSERT INTO processos VALUES (?,?,?)')->execute([$processo, '0000000-00.0000.0.00.0001', 'CLA-1']);
$pdo->prepare('INSERT INTO usuarios VALUES (?,?,?)')->execute([$ator, 'Ana', 'Ferreira']);
$pdo->prepare('INSERT INTO gestao_expedicoes_categorias VALUES (?,1)')->execute([$categoria]);
$pdo->prepare('INSERT INTO gestao_expedicoes_regras_tarefas VALUES (?,?,1,?,?,?)')->execute([$regra, $categoria, 'Fluxo', 'plana', null]);
$pdo->prepare('INSERT INTO gestao_expedicoes_regra_etapas VALUES (?,?,1,?,?,?,?,?,?,?,?,?,?)')->execute(['EET-00000000000000000000000001', $regra, 'Verbo', 'Tipo', 'Destino', 'Meio', 'cartorio', 1, 'medio', null, $ator, 'pendente']);
$pdo->prepare('INSERT INTO gestao_expedicoes_regra_etapas VALUES (?,?,2,?,?,?,?,?,?,?,?,?,?)')->execute(['EET-00000000000000000000000002', $regra, 'Verbo', 'Tipo', 'Destino', 'Meio', 'cartorio', 1, 'medio', null, null, 'pendente']);
$pdo->exec("INSERT INTO gestao_expedicoes_verbos VALUES ('Verbo','Assinar',1)");
$pdo->exec("INSERT INTO gestao_expedicoes_tipos_tarefa VALUES ('Tipo','Ofício',1)");
$pdo->exec("INSERT INTO gestao_expedicoes_destinos VALUES ('Destino','Vara',1)");
$pdo->exec("INSERT INTO gestao_expedicoes_meios VALUES ('Meio','PJe',1)");

$service = new GestaoExpedicoesService($pdo);
$nova = $service->criar($processo, $categoria, $regra, 'medio', $ator);
$detalhe = $service->detalhar($nova['id']);
detalheCheck(($detalhe['processo']['classe_nome'] ?? '') === 'Ação Penal', 'REI-478 deve trazer a classe processual no detalhe.');
detalheCheck(count($detalhe['tarefas']) === 2, 'REI-479 deve listar a sequência de tarefas.');
detalheCheck(($detalhe['tarefas'][0]['status'] ?? '') === 'pendente' && ($detalhe['tarefas'][1]['status'] ?? '') === 'bloqueada', 'REI-480 deve distinguir pendente e bloqueada.');

$html = '';
ob_start();
geAdminDetalheExpedicao($detalhe, true);
$html = (string) ob_get_clean();
detalheCheck(str_contains($html, 'ge-task-list') && str_contains($html, 'ge-task-card__meta'), 'O detalhe deve listar tarefas em cartões compactos (duas linhas).');
detalheCheck(str_contains($html, 'data-ge-iniciar-tarefa'), 'REI-481 deve oferecer Iniciar na tarefa liberada.');
detalheCheck(str_contains($html, 'data-ge-concluir-tarefa'), 'REI-481 deve oferecer Concluir.');
detalheCheck(str_contains($html, 'Cancelar expedição'), 'REI-485 deve oferecer cancelamento elevado.');
detalheCheck(str_contains($html, 'Histórico'), 'REI-486 deve exibir o bloco de histórico.');

$primeira = (string) $detalhe['tarefas'][0]['id'];
$service->iniciarTarefa($primeira, $ator);
$aposInicio = $service->detalhar($nova['id']);
detalheCheck(($aposInicio['tarefas'][0]['status'] ?? '') === 'em_andamento', 'REI-481 Iniciar deve ir para em andamento.');
detalheCheck($aposInicio['historico'] !== [], 'REI-486 deve registrar o início no histórico.');

$service->concluirTarefa($primeira, $ator);
$aposConclusao = $service->detalhar($nova['id']);
detalheCheck(($aposConclusao['tarefas'][0]['status'] ?? '') === 'concluida', 'REI-482 a primeira tarefa conclui.');
detalheCheck(($aposConclusao['tarefas'][1]['status'] ?? '') === 'pendente', 'REI-482 a próxima tarefa é liberada.');

$segundaExpedicao = $service->criar($processo, $categoria, $regra, 'medio', $ator);
$service->cancelarExpedicao($segundaExpedicao['id'], $ator);
$cancelada = $service->detalhar($segundaExpedicao['id']);
detalheCheck(($cancelada['expedicao']['situacao'] ?? '') === 'cancelada', 'REI-485 cancelar a expedição é terminal.');
foreach ($cancelada['tarefas'] as $tarefa) {
    detalheCheck(in_array((string) ($tarefa['status'] ?? ''), ['cancelada', 'concluida'], true), 'REI-485 tarefas abertas são canceladas.');
}

$view = (string) file_get_contents(__DIR__ . '/../../app/views/internal/gestao-expedicoes/render.php');
detalheCheck(str_contains($view, 'ge-detalhe-drawer') && str_contains($view, 'data-ge-abrir-detalhe'), 'REI-478 o detalhe abre em modal na listagem.');
detalheCheck(str_contains($view, 'ge-catalogo-drawer') && str_contains($view, 'ge-regra-drawer') && str_contains($view, 'ge-etapa-drawer'), 'Cadastros administrativos usam o mesmo modelo de modal.');
detalheCheck(str_contains($view, 'ge-task-list') && str_contains($view, 'tabindex="0"'), 'REI-487 a listagem de tarefas no detalhe deve ser alcançável pelo teclado.');
$js = (string) file_get_contents(__DIR__ . '/../../public/assets/js/internal/gestao-expedicoes-operacao.js');
detalheCheck(str_contains($js, 'data-ge-iniciar-tarefa') && str_contains($js, 'showModal'), 'REI-481/487 o detalhe inicia tarefas no painel modal.');
detalheCheck(str_contains($js, 'htmlCardTarefaDetalhe') && str_contains($js, 'ge-task-list'), 'REI-481/487 o detalhe em modal usa o cartão compacto de tarefas.');
detalheCheck(str_contains($js, 'abrirDetalheExpedicao'), 'O detalhe na listagem deve carregar e abrir o drawer via abrirDetalheExpedicao.');
fwrite(STDOUT, "REI-478 a REI-487: detalhe, sequência, iniciar/concluir, cancelar e histórico verificados.\n");
