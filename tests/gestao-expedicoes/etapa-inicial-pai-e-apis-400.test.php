<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/helpers/GestaoExpedicoesEstados.php';
require_once dirname(__DIR__, 2) . '/app/services/GestaoExpedicoesRegrasService.php';
require_once dirname(__DIR__, 2) . '/app/services/GestaoExpedicoesService.php';
require_once dirname(__DIR__, 2) . '/app/views/internal/gestao-expedicoes/render.php';

function geCheck(bool $ok, string $msg): void
{
    if (!$ok) {
        throw new RuntimeException($msg);
    }
}

function geCriarBanco(bool $comColunaEstadoPai): PDO
{
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->sqliteCreateFunction('NOW', static fn (): string => '2026-12-02 10:00:00');
    $pdo->sqliteCreateFunction('CONCAT_WS', static function (string $separator, mixed ...$values): string {
        return implode($separator, array_values(array_filter($values, static fn ($v): bool => $v !== null && trim((string) $v) !== '')));
    }, -1);

    $pdo->exec('CREATE TABLE usuarios (id_usuario TEXT PRIMARY KEY, nome TEXT, sobrenome TEXT)');
    $pdo->exec('CREATE TABLE classes (id TEXT PRIMARY KEY, codigo TEXT, nome TEXT)');
    $pdo->exec('CREATE TABLE processos (id TEXT PRIMARY KEY, numero_processo TEXT, id_setor_responsavel TEXT, classe_id TEXT)');
    $pdo->exec('CREATE TABLE setores (id_setor TEXT PRIMARY KEY, nome TEXT, ativo INTEGER, codigo_area TEXT)');
    $pdo->exec('CREATE TABLE usuario_setor (usuario TEXT, setor TEXT)');
    $pdo->exec('CREATE TABLE alocacoes_regras (id TEXT PRIMARY KEY, regra TEXT, descricao TEXT)');
    $pdo->exec('CREATE TABLE gestao_expedicoes_verbos (id TEXT PRIMARY KEY, nome TEXT, ordem INTEGER, ativo INTEGER, created_at TEXT, updated_at TEXT)');
    $pdo->exec('CREATE TABLE gestao_expedicoes_categorias (id TEXT PRIMARY KEY, nome TEXT, ordem INTEGER, ativo INTEGER, created_at TEXT, updated_at TEXT)');
    $pdo->exec('CREATE TABLE gestao_expedicoes_tipos_tarefa (id TEXT PRIMARY KEY, nome TEXT, ordem INTEGER, ativo INTEGER, created_at TEXT, updated_at TEXT)');
    $pdo->exec('CREATE TABLE gestao_expedicoes_destinos (id TEXT PRIMARY KEY, nome TEXT, ordem INTEGER, ativo INTEGER, created_at TEXT, updated_at TEXT)');
    $pdo->exec('CREATE TABLE gestao_expedicoes_meios (id TEXT PRIMARY KEY, nome TEXT, ordem INTEGER, ativo INTEGER, created_at TEXT, updated_at TEXT)');
    $pdo->exec('CREATE TABLE gestao_expedicoes_historico (id TEXT PRIMARY KEY, ator_id TEXT, entidade_tipo TEXT, entidade_id TEXT, evento TEXT, estado_anterior TEXT, estado_novo TEXT, campos_anteriores TEXT, campos_novos TEXT, ocorrido_em TEXT)');
    $colunaEstadoPai = $comColunaEstadoPai ? ", estado_inicial_tarefa_principal TEXT NOT NULL DEFAULT 'em_andamento'" : '';
    $pdo->exec("CREATE TABLE gestao_expedicoes_regras_tarefas (id TEXT PRIMARY KEY, categoria_id TEXT, nome TEXT, estrutura TEXT, titulo_tarefa_principal TEXT{$colunaEstadoPai}, ativo INTEGER, created_at TEXT, updated_at TEXT)");
    $pdo->exec('CREATE TABLE gestao_expedicoes_regra_etapas (id TEXT PRIMARY KEY, regra_id TEXT, ordem INTEGER, prazo_dias INTEGER, alocacao_regra_id TEXT, responsavel_id TEXT, verbo_id TEXT, tipo_tarefa_id TEXT, destino_id TEXT, meio_id TEXT, estado_inicial TEXT, prioridade_minima TEXT, area TEXT, created_at TEXT, updated_at TEXT)');
    $pdo->exec('CREATE TABLE gestao_expedicoes (id TEXT PRIMARY KEY, processo_id TEXT, categoria_id TEXT, regra_id TEXT, situacao TEXT, prioridade TEXT, criado_por TEXT, iniciada_em TEXT, concluida_em TEXT, cancelada_em TEXT, created_at TEXT, updated_at TEXT)');
    $pdo->exec('CREATE TABLE gestao_expedicoes_tarefas (id TEXT PRIMARY KEY, expedicao_id TEXT, regra_id TEXT, etapa_id TEXT, tarefa_pai_id TEXT, ordem INTEGER, natureza TEXT, titulo TEXT, verbo_id TEXT, tipo_tarefa_id TEXT, destino_id TEXT, meio_id TEXT, area TEXT, prazo_dias INTEGER, vencimento_em TEXT, prioridade_minima TEXT, prioridade TEXT, alocacao_regra_id TEXT, responsavel_id TEXT, status TEXT, iniciada_em TEXT, iniciada_por TEXT, concluida_em TEXT, concluida_por TEXT, cancelada_em TEXT, cancelada_por TEXT, created_at TEXT, updated_at TEXT)');

    $ator = 'USR-00000000000000000000000001';
    $pdo->exec("INSERT INTO usuarios VALUES ('{$ator}', 'Maria', 'Silva')");
    $pdo->exec("INSERT INTO setores VALUES ('SET-CARTORIO', 'Cartório', 1, 'CARTORIO')");
    $pdo->exec("INSERT INTO usuario_setor VALUES ('{$ator}', 'SET-CARTORIO')");
    $pdo->exec("INSERT INTO classes VALUES ('CLA-00000000000000000000000001', '283', 'Ação Penal')");
    $pdo->exec("INSERT INTO processos VALUES ('PRC-00000000000000000000000001', '0000001-00.2026.8.05.0103', 'SET-CARTORIO', 'CLA-00000000000000000000000001')");
    $pdo->exec("INSERT INTO gestao_expedicoes_categorias VALUES ('ECA-00000000000000000000000001', 'Carta', 1, 1, NULL, NULL)");
    $pdo->exec("INSERT INTO gestao_expedicoes_verbos VALUES ('EGV-00000000000000000000000001', 'Expedir', 1, 1, NULL, NULL)");
    $pdo->exec("INSERT INTO gestao_expedicoes_tipos_tarefa VALUES ('ETP-00000000000000000000000001', 'Ofício', 1, 1, NULL, NULL)");
    $pdo->exec("INSERT INTO gestao_expedicoes_destinos VALUES ('EDT-00000000000000000000000001', 'VEP', 1, 1, NULL, NULL)");
    $pdo->exec("INSERT INTO gestao_expedicoes_meios VALUES ('EME-00000000000000000000000001', 'PJe', 1, 1, NULL, NULL)");

    return $pdo;
}

$ator = 'USR-00000000000000000000000001';
$categoria = 'ECA-00000000000000000000000001';
$processo = 'PRC-00000000000000000000000001';
$admin = ['ADMIN'];
$dadosEtapa = [
    'verbo_id' => 'EGV-00000000000000000000000001',
    'tipo_tarefa_id' => 'ETP-00000000000000000000000001',
    'destino_id' => 'EDT-00000000000000000000000001',
    'meio_id' => 'EME-00000000000000000000000001',
    'estado_inicial' => 'pendente',
    'prioridade_minima' => 'medio',
    'area' => 'cartorio',
    'prazo_dias' => 3,
    'responsavel_id' => $ator,
];

// 1. Banco migrado: regra hierárquica com etapa inicial "planejada"
$pdo = geCriarBanco(true);
$regras = new GestaoExpedicoesRegrasService($pdo);
$service = new GestaoExpedicoesService($pdo);
$repo = new GestaoExpedicoesRepository($pdo);

$regraHier = $regras->criarRegra($categoria, 'Carta planejada', 'hierarquica', 'Expedir carta', 1, $ator, $admin, 'planejada');
geCheck(($regraHier['estado_inicial_tarefa_principal'] ?? '') === 'planejada', 'Regra criada deve persistir estado_inicial_tarefa_principal=planejada.');
$etapa1 = $regras->criarEtapa((string) $regraHier['id'], $dadosEtapa, $ator, $admin);
$etapa2 = $regras->criarEtapa((string) $regraHier['id'], $dadosEtapa, $ator, $admin);

// Validação de estado inválido
try {
    $regras->criarRegra($categoria, 'Estado inválido', 'plana', null, 0, $ator, $admin, 'arquivada');
    geCheck(false, 'Estado inicial inválido da tarefa pai foi aceito.');
} catch (InvalidArgumentException) {
}

// Previsão expõe etapa inicial da tarefa pai e aplica na agrupadora
$previsao = $service->prever($categoria, (string) $regraHier['id']);
geCheck(($previsao['regra']['estado_inicial_tarefa_principal'] ?? '') === 'planejada', 'Previsão deve expor estado_inicial_tarefa_principal.');
geCheck(($previsao['tarefas'][0]['natureza'] ?? '') === 'agrupadora' && ($previsao['tarefas'][0]['estado_inicial'] ?? '') === 'planejada', 'Tarefa agrupadora na previsão deve refletir estado_inicial_tarefa_principal.');

// Criação aplica estado_inicial_tarefa_principal na expedição e na tarefa agrupadora
$expHier = $service->criar($processo, $categoria, (string) $regraHier['id'], 'medio', $ator);
geCheck(($expHier['situacao'] ?? '') === 'planejada', 'Expedição criada deve iniciar com situacao=planejada.');
$detalhe = $service->detalhar((string) $expHier['id'], $ator);
geCheck(($detalhe['tarefas'][0]['natureza'] ?? '') === 'agrupadora' && ($detalhe['tarefas'][0]['status'] ?? '') === 'planejada', 'Tarefa agrupadora persistida deve iniciar como planejada.');
geCheck(($detalhe['tarefas'][1]['status'] ?? '') === 'pendente', 'Subtarefa executável deve manter seu próprio estado_inicial.');

// Listagem com filtro "abertas" e filtro específico "planejada"
$listaAbertas = $repo->listarVisiveis($ator, ['situacao' => 'abertas'], 20, 0);
geCheck(count($listaAbertas) === 1 && ($listaAbertas[0]['situacao'] ?? '') === 'planejada', 'Filtro abertas deve incluir expedição planejada.');
$listaPlanejadas = $repo->listarVisiveis($ator, ['situacao' => 'planejada'], 20, 0);
geCheck(count($listaPlanejadas) === 1, 'Filtro planejada deve listar a expedição planejada.');

// Cancelar tarefa agrupadora deve ser rejeitado (HTTP 400 / InvalidArgumentException)
try {
    $service->cancelarTarefa((string) $detalhe['tarefas'][0]['id'], $ator);
    geCheck(false, 'Cancelamento de tarefa agrupadora deveria ser bloqueado.');
} catch (InvalidArgumentException) {
}

// Cancelar subtarefa executável e depois cancelar expedição aberta em "planejada"
$service->cancelarTarefa((string) $detalhe['tarefas'][2]['id'], $ator);
$detalheAposCancelTarefa = $service->detalhar((string) $expHier['id'], $ator);
geCheck(($detalheAposCancelTarefa['tarefas'][2]['status'] ?? '') === 'cancelada', 'Subtarefa executável deve ser cancelada.');

$service->cancelarExpedicao((string) $expHier['id'], $ator);
$detalheCancelada = $service->detalhar((string) $expHier['id'], $ator);
geCheck(($detalheCancelada['expedicao']['situacao'] ?? '') === 'cancelada', 'Expedição aberta em planejada deve permitir cancelamento.');
geCheck(($detalheCancelada['tarefas'][0]['status'] ?? '') === 'cancelada', 'Cancelamento da expedição deve cancelar também a tarefa agrupadora.');

// 2. Exclusão de etapa em uso vs etapa livre (fix HTTP 400 etapas-excluir)
$regraConsultada = $regras->consultarRegra((string) $regraHier['id']);
geCheck(($regraConsultada['etapas'][0]['em_uso'] ?? false) === true, 'Etapa que já gerou tarefas deve ser marcada com em_uso=true.');
try {
    $regras->excluirEtapa((string) $etapa1['id'], $ator, $admin);
    geCheck(false, 'Etapa já usada em expedição não pode ser removida.');
} catch (InvalidArgumentException $e) {
    geCheck(str_contains($e->getMessage(), 'já gerou tarefas'), 'Mensagem de etapa em uso deve orientar o usuário.');
}
$etapaLivre = $regras->criarEtapa((string) $regraHier['id'], $dadosEtapa, $ator, $admin);
$regras->excluirEtapa((string) $etapaLivre['id'], $ator, $admin);

// 3. Atualização de estado_inicial_tarefa_principal para "a_fazer" e conclusão automática da agrupadora
$regras->atualizarRegra((string) $regraHier['id'], 'Carta a fazer', 'hierarquica', 'Expedir carta', 1, $ator, $admin, 'a_fazer');
$expAFazer = $service->criar($processo, $categoria, (string) $regraHier['id'], 'medio', $ator);
geCheck(($expAFazer['situacao'] ?? '') === 'a_fazer', 'Expedição atualizada deve iniciar como a_fazer.');
$detAFazer = $service->detalhar((string) $expAFazer['id'], $ator);
foreach ($detAFazer['tarefas'] as $t) {
    if (($t['natureza'] ?? '') === 'executavel') {
        $service->concluirTarefa((string) $t['id'], $ator);
    }
}
$detConcluida = $service->detalhar((string) $expAFazer['id'], $ator);
geCheck(($detConcluida['expedicao']['situacao'] ?? '') === 'concluida', 'Concluir todas as executáveis deve concluir a expedição iniciada em a_fazer.');
geCheck(($detConcluida['tarefas'][0]['status'] ?? '') === 'concluida', 'Concluir expedição deve concluir também a tarefa agrupadora.');

// 4. Tarefa pai "concluida" com executável aberta não pode nascer concluída (Codex P2)
$regraConcluida = $regras->criarRegra($categoria, 'Carta já concluída', 'plana', null, 1, $ator, $admin, 'concluida');
$regras->criarEtapa((string) $regraConcluida['id'], $dadosEtapa, $ator, $admin);
$expConcluidaAberta = $service->criar($processo, $categoria, (string) $regraConcluida['id'], 'medio', $ator);
geCheck(($expConcluidaAberta['situacao'] ?? '') === 'em_andamento', 'Pai concluída com executável pendente deve nascer em_andamento.');
geCheck(($expConcluidaAberta['concluida_em'] ?? null) === null, 'Expedição aberta não pode registrar concluida_em.');
$detConcluidaAberta = $service->detalhar((string) $expConcluidaAberta['id'], $ator);
geCheck(($detConcluidaAberta['tarefas'][0]['status'] ?? '') === 'pendente', 'Executável pendente deve permanecer pendente na expedição aberta.');
$service->cancelarExpedicao((string) $expConcluidaAberta['id'], $ator);

$regraTudoConcluido = $regras->criarRegra($categoria, 'Carta totalmente concluída', 'plana', null, 1, $ator, $admin, 'concluida');
$regras->criarEtapa((string) $regraTudoConcluido['id'], array_merge($dadosEtapa, ['estado_inicial' => 'concluida']), $ator, $admin);
$expConcluida = $service->criar($processo, $categoria, (string) $regraTudoConcluido['id'], 'medio', $ator);
geCheck(($expConcluida['situacao'] ?? '') === 'concluida', 'Pai concluída com todas as executáveis concluídas deve nascer concluida.');
geCheck(($expConcluida['concluida_em'] ?? null) !== null, 'Expedição criada como concluida deve registrar concluida_em.');

// 5. Fallback de compatibilidade em banco sem a coluna estado_inicial_tarefa_principal
$pdoLegado = geCriarBanco(false);
$regrasLegado = new GestaoExpedicoesRegrasService($pdoLegado);
$regraLegada = $regrasLegado->criarRegra($categoria, 'Regra legada', 'plana', null, 1, $ator, $admin);
geCheck(($regraLegada['estado_inicial_tarefa_principal'] ?? '') === 'em_andamento', 'Banco legado deve assumir em_andamento como fallback.');
try {
    $regrasLegado->criarRegra($categoria, 'Regra legada planejada', 'plana', null, 0, $ator, $admin, 'planejada');
    geCheck(false, 'Salvar estado diferente de em_andamento sem migração deveria avisar.');
} catch (RuntimeException) {
}

// 6. Renderização do detalhe: zero colisão de data-ge-cancelar-tarefa no contêiner
ob_start();
geAdminDetalheExpedicao($detAFazer, true);
$htmlDetalhe = (string) ob_get_clean();
geCheck(str_contains($htmlDetalhe, 'data-ge-url-cancelar-tarefa="/api/gestao-expedicoes/tarefas-cancelar.php"'), 'Detalhe deve usar data-ge-url-cancelar-tarefa no contêiner.');
geCheck(!str_contains($htmlDetalhe, 'data-ge-cancelar-tarefa="/api/gestao-expedicoes/tarefas-cancelar.php"'), 'Contêiner não pode colidir com data-ge-cancelar-tarefa dos botões.');
geCheck(str_contains($htmlDetalhe, 'data-ge-cancelar-expedicao-id="'), 'Expedição aberta em a_fazer deve oferecer botão Cancelar expedição.');

echo "PASS etapa inicial da tarefa pai e correções HTTP 400 verificadas\n";
