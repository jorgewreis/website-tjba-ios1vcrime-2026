<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/helpers/GestaoExpedicoesEstados.php';
require_once dirname(__DIR__, 2) . '/app/services/GestaoExpedicoesService.php';
require_once dirname(__DIR__, 2) . '/app/services/GestaoExpedicoesCatalogosService.php';
require_once dirname(__DIR__, 2) . '/app/services/GestaoExpedicoesRegrasService.php';

function geOpFail(string $message): void
{
    throw new RuntimeException($message);
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->sqliteCreateFunction('NOW', static fn (): string => '2026-12-01 12:00:00');
$pdo->sqliteCreateFunction('CONCAT_WS', static function (string $separator, mixed ...$values): string {
    return implode($separator, array_values(array_filter($values, static fn ($value): bool => $value !== null && trim((string) $value) !== '')));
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
$pdo->exec('CREATE TABLE gestao_expedicoes_regras_tarefas (id TEXT PRIMARY KEY, categoria_id TEXT, nome TEXT, estrutura TEXT, titulo_tarefa_principal TEXT, ativo INTEGER, created_at TEXT, updated_at TEXT)');
$pdo->exec('CREATE TABLE gestao_expedicoes_regra_etapas (id TEXT PRIMARY KEY, regra_id TEXT, ordem INTEGER, prazo_dias INTEGER, alocacao_regra_id TEXT, responsavel_id TEXT, verbo_id TEXT, tipo_tarefa_id TEXT, destino_id TEXT, meio_id TEXT, estado_inicial TEXT, prioridade_minima TEXT, area TEXT, created_at TEXT, updated_at TEXT)');
$pdo->exec('CREATE TABLE gestao_expedicoes (id TEXT PRIMARY KEY, processo_id TEXT, categoria_id TEXT, regra_id TEXT, situacao TEXT, prioridade TEXT, criado_por TEXT, iniciada_em TEXT, concluida_em TEXT, cancelada_em TEXT, created_at TEXT, updated_at TEXT)');
$pdo->exec('CREATE TABLE gestao_expedicoes_tarefas (id TEXT PRIMARY KEY, expedicao_id TEXT, regra_id TEXT, etapa_id TEXT, tarefa_pai_id TEXT, ordem INTEGER, natureza TEXT, titulo TEXT, verbo_id TEXT, tipo_tarefa_id TEXT, destino_id TEXT, meio_id TEXT, area TEXT, prazo_dias INTEGER, vencimento_em TEXT, prioridade_minima TEXT, prioridade TEXT, alocacao_regra_id TEXT, responsavel_id TEXT, status TEXT, concluida_em TEXT, concluida_por TEXT, created_at TEXT, updated_at TEXT)');

$ator = 'USR-00000000000000000000000001';
$pdo->exec("INSERT INTO usuarios (id_usuario) VALUES ('{$ator}')");
$pdo->exec("INSERT INTO setores VALUES ('SET-CARTORIO', 'Cartório', 1, 'CARTORIO')");
$pdo->exec("INSERT INTO usuario_setor VALUES ('{$ator}', 'SET-CARTORIO')");
$pdo->exec("INSERT INTO classes VALUES ('CLA-00000000000000000000000001', '283', 'Ação Penal')");
$pdo->exec("INSERT INTO processos VALUES ('PRC-00000000000000000000000001', '0000000-00.0000.0.00.0001', 'SET-CARTORIO', 'CLA-00000000000000000000000001')");
$pdo->exec("INSERT INTO processos VALUES ('PRC-00000000000000000000000002', '0000000-00.0000.0.00.0002', 'SET-GABINETE', NULL)");
$pdo->exec("INSERT INTO gestao_expedicoes_verbos VALUES ('EGV-00000000000000000000000001', 'Expedir', 1, 1, NULL, NULL)");
$pdo->exec("INSERT INTO gestao_expedicoes_tipos_tarefa VALUES ('ETP-00000000000000000000000001', 'Ofício sintético', 1, 1, NULL, NULL)");
$pdo->exec("INSERT INTO gestao_expedicoes_destinos VALUES ('EDT-00000000000000000000000001', 'VEP', 1, 1, NULL, NULL)");
$pdo->exec("INSERT INTO gestao_expedicoes_meios VALUES ('EME-00000000000000000000000001', 'PJe', 1, 1, NULL, NULL)");
$pdo->exec("INSERT INTO gestao_expedicoes_categorias VALUES ('ECA-00000000000000000000000001', 'Carta sintética', 1, 1, NULL, NULL)");

$regras = new GestaoExpedicoesRegrasService($pdo);
$regra = $regras->criarRegra('ECA-00000000000000000000000001', 'Fluxo sintético', 'plana', null, 1, $ator, ['ADMIN']);
$regras->criarEtapa($regra['id'], [
    'verbo_id' => 'EGV-00000000000000000000000001',
    'tipo_tarefa_id' => 'ETP-00000000000000000000000001',
    'destino_id' => 'EDT-00000000000000000000000001',
    'meio_id' => 'EME-00000000000000000000000001',
    'estado_inicial' => 'pendente',
    'prioridade_minima' => 'medio',
    'area' => 'cartorio',
    'prazo_dias' => 2,
    'responsavel_id' => $ator,
], $ator, ['ADMIN']);
$regras->criarEtapa($regra['id'], [
    'verbo_id' => 'EGV-00000000000000000000000001',
    'tipo_tarefa_id' => 'ETP-00000000000000000000000001',
    'destino_id' => 'EDT-00000000000000000000000001',
    'meio_id' => 'EME-00000000000000000000000001',
    'estado_inicial' => 'pendente',
    'prioridade_minima' => 'medio',
    'area' => 'cartorio',
    'prazo_dias' => 3,
    'responsavel_id' => $ator,
], $ator, ['ADMIN']);

$service = new GestaoExpedicoesService($pdo);
$agora = new DateTimeImmutable('2026-12-01 10:00:00', new DateTimeZone('America/Bahia'));
$previsao = $service->prever('ECA-00000000000000000000000001', $regra['id'], $agora);
if (count($previsao['tarefas']) !== 2) {
    geOpFail('REI-472 deve pré-visualizar as tarefas da regra');
}
if (($previsao['tarefas'][0]['titulo'] ?? '') !== 'Expedir — Ofício sintético — VEP — PJe') {
    geOpFail('REI-472 deve compor o título da prévia');
}
if (($previsao['tarefas'][0]['vencimento_em'] ?? '') === '' || ($previsao['tarefas'][1]['vencimento_em'] ?? '') === '') {
    geOpFail('REI-473 deve estimar vencimentos na prévia');
}

$criada = $service->criar('PRC-00000000000000000000000001', 'ECA-00000000000000000000000001', $regra['id'], 'medio', $ator);
if (!str_starts_with((string) ($criada['id'] ?? ''), 'GEX-') || ($criada['situacao'] ?? '') !== 'a_fazer') {
    geOpFail('REI-474 deve criar a expedição sintética com etapa inicial padrão A fazer');
}
$repo = new GestaoExpedicoesRepository($pdo);
$pdo->prepare('UPDATE usuarios SET nome = ?, sobrenome = ? WHERE id_usuario = ?')->execute(['Ana', 'Ferreira', $ator]);
$tarefaResponsavel = $pdo->query("SELECT id, responsavel_id FROM gestao_expedicoes_tarefas WHERE expedicao_id = " . $pdo->quote((string) $criada['id']) . " AND natureza = 'executavel' ORDER BY ordem LIMIT 1")->fetch(PDO::FETCH_ASSOC);
if (!is_array($tarefaResponsavel) || ($tarefaResponsavel['responsavel_id'] ?? '') !== $ator) {
    geOpFail('A materialização deve copiar o titular vigente da etapa para a tarefa');
}
$outro = 'USR-00000000000000000000000002';
$pdo->prepare('INSERT INTO usuarios (id_usuario, nome, sobrenome) VALUES (?, ?, ?)')->execute([$outro, 'Bruno', 'Lima']);
$regras->configurarAlocacaoEtapa(
    (string) $pdo->query("SELECT etapa_id FROM gestao_expedicoes_tarefas WHERE id = " . $pdo->quote((string) $tarefaResponsavel['id']))->fetchColumn(),
    $outro,
    $ator,
    ['ADMIN']
);
$aindaSnapshot = (string) $pdo->query("SELECT responsavel_id FROM gestao_expedicoes_tarefas WHERE id = " . $pdo->quote((string) $tarefaResponsavel['id']))->fetchColumn();
if ($aindaSnapshot !== $ator) {
    geOpFail('Trocar o titular da regra não pode alterar tarefas já materializadas');
}
$visiveis = $repo->listarVisiveis($ator, ['situacao' => 'abertas'], 20, 0);
if (count($visiveis) !== 1 || ($visiveis[0]['numero_processo'] ?? '') !== '0000000-00.0000.0.00.0001') {
    geOpFail('REI-475/476 devem listar somente o processo da lotação');
}
if (($visiveis[0]['classe_nome'] ?? '') !== 'Ação Penal') {
    geOpFail('A listagem deve trazer a classe processual do processo');
}
if ((int) ($visiveis[0]['etapas_total'] ?? 0) !== 2 || (int) ($visiveis[0]['etapas_concluidas'] ?? 0) !== 0
    || ($visiveis[0]['etapa_atual'] ?? '') === '' || ($visiveis[0]['responsavel_nome'] ?? '') !== 'Ana Ferreira') {
    geOpFail('A lista deve fornecer etapa ativa, progresso e responsável para as colunas do modelo visual');
}
$ocultas = $repo->listarVisiveis($ator, ['processo' => '0000000-00.0000.0.00.0002'], 20, 0);
if ($ocultas !== []) {
    geOpFail('REI-476 não deve listar processo de outra lotação');
}
$processo = $repo->encontrarProcessoPorNumero('0000000-00.0000.0.00.0001');
if ($processo === null || $processo['id'] !== 'PRC-00000000000000000000000001') {
    geOpFail('O cadastro deve resolver o processo pelo número');
}

$catalogos = new GestaoExpedicoesCatalogosService($pdo);
$catalogos->desativarCategoria('ECA-00000000000000000000000001', $ator, ['ADMIN']);
if ($regras->listarRegrasAtivasSelecionaveis('ECA-00000000000000000000000001') !== []) {
    geOpFail('Categoria inativa não pode oferecer regras no cadastro');
}
try {
    $service->criar('PRC-00000000000000000000000001', 'ECA-00000000000000000000000001', $regra['id'], 'alto', $ator);
    geOpFail('Categoria inativa não pode gerar nova expedição');
} catch (InvalidArgumentException $exception) {
    if (!str_contains($exception->getMessage(), 'Regra ativa')) {
        geOpFail('Cadastro recusado deve explicar a regra/categoria inativa');
    }
}

$js = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/js/internal/gestao-expedicoes-operacao.js');
if (str_contains($js, 'Confirmar cadastro') || str_contains($js, 'Revisar cadastro') || str_contains($js, 'ge-confirmacao')) {
    geOpFail('REI-474 o cadastro não deve exigir etapa extra de revisão');
}
if (!str_contains($js, 'data-ge-previsao') || !str_contains($js, 'data-ge-criar')) {
    geOpFail('REI-474 a interface deve enviar o cadastro com prévia sem revisão extra');
}
if (!str_contains($js, 'agendarFiltros') || !str_contains($js, '2000')) {
    geOpFail('A listagem operacional deve aplicar filtros automaticamente após debounce');
}
if (!str_contains($js, 'data-ge-filtros-operacao') || !str_contains($js, 'resolverProcessoAsync')) {
    geOpFail('A operação deve localizar o processo no submit e filtrar pelo formulário marcado');
}
if (!str_contains($js, 'processoEstaLocalizado') || !str_contains($js, 'processoDigitosResolvido')) {
    geOpFail('O cadastro deve memorizar a resolução do processo para evitar falso positivo no submit');
}
if (!str_contains($js, 'processoResolucaoPromessa')) {
    geOpFail('O cadastro deve reutilizar a mesma resolução de processo em blur e submit');
}
if (!str_contains($js, 'enviarCadastroExpedicao')) {
    geOpFail('O submit deve reutilizar processo já localizado sem nova validação destrutiva');
}
if (!str_contains($js, 'atualizarProgressoLinha') || !str_contains($js, 'htmlBarraSubtarefas') || !str_contains($js, 'data-ge-status-icon')) {
    geOpFail('A listagem deve sincronizar barra, ícone e situação da tarefa pai após ações no detalhe');
}
if (!str_contains($js, "document.addEventListener('click'") || !str_contains($js, ', true)')) {
    geOpFail('Nova expedição e Abrir devem escutar o clique em captura no documento');
}
if (!str_contains($js, 'processoResolvidoPorId') || !str_contains($js, 'void dialogo.offsetWidth')) {
    geOpFail('Processo localizado por id e drawer visível no mesmo turno do showModal');
}
if (!str_contains($js, 'enviando') || !str_contains($js, 'pedido !== pedidoProcesso')) {
    geOpFail('O cadastro precisa bloquear reenvio e ignorar consulta atrasada de processo');
}
if (!str_contains($js, 'window.GeDrawerPortal') || !str_contains($js, 'ge-drawer-portal')
    || !str_contains($js, 'garantirDrawerNoPortal') || !str_contains($js, 'setCloseHandler')) {
    geOpFail('Os drawers operacionais devem montar e animar via portal fora do fluxo da página');
}
if (!str_contains($js, 'abrirPainelCadastro') || !str_contains($js, 'ge-open-create')) {
    geOpFail('O cadastro operacional deve ligar Nova expedição mesmo com portal fora do fluxo');
}
if (!str_contains($js, 'abrirDetalheExpedicao') || !str_contains($js, "button[data-ge-abrir-detalhe]")) {
    geOpFail('A listagem deve abrir o drawer de detalhe por delegação de clique');
}
if (!str_contains($js, 'requestAnimationFrame')) {
    geOpFail('O fallback do drawer deve aplicar ge-drawer-open após showModal');
}
if (GestaoExpedicoesEstados::iconeListagemStatus('a_fazer') !== 'status-planejado.png') {
    geOpFail('A fazer deve usar ícone planejado na listagem, não pendente');
}
if (GestaoExpedicoesEstados::iconeListagemStatus('pendente') !== 'status-pendente.png') {
    geOpFail('Pendente deve manter ícone próprio na listagem');
}
$view = (string) file_get_contents(dirname(__DIR__, 2) . '/app/views/internal/gestao-expedicoes/render.php');
if (!str_contains($view, 'GestaoExpedicoesEstados::statusIconeListagem')) {
    geOpFail('A listagem deve mapear ícones pela situação da expedição quando ela já está em andamento');
}
if (!str_contains($view, 'dirname(__DIR__, 4)')) {
    geOpFail('O cache bust de CSS e JS da operação deve usar a raiz do repositório');
}
if (str_contains($view, "'a_fazer' => 'status-pendente.png'")) {
    geOpFail('A fazer não pode reutilizar o ícone de pendente na listagem');
}
if (!str_contains($view, 'ge-previsao-vencimentos') || !str_contains($view, 'ge-open-create')
    || !str_contains($view, 'Subtarefas') || !str_contains($view, 'Tempo na fila')
    || !str_contains($view, 'Filas por regra') || !str_contains($view, 'ge-filtro-regra')
    || !str_contains($view, 'ge-classe-info') || !str_contains($view, 'ClasseProcessualListagemHelper')
    || !str_contains($view, 'data-ge-abrir-detalhe') || !str_contains($view, 'ge-detalhe-drawer')) {
    geOpFail('REI-468 a REI-477 devem renderizar a lista e o cadastro no padrão visual operacional');
}
if (str_contains($view, 'Lista de expedições') || str_contains($view, 'ge-confirmacao') || str_contains($view, 'Revisar cadastro')) {
    geOpFail('A listagem e o cadastro não devem exibir título oculto nem etapa de revisão');
}
if (!str_contains($view, 'GestaoExpedicoesTempoFila') || !str_contains($view, 'GestaoExpedicoesNomeExibicao')) {
    geOpFail('A listagem deve usar helpers de tempo na fila e nome curto do responsável');
}
if (!str_contains($view, 'GestaoExpedicoesEstados::isSituacaoAberta')) {
    geOpFail('O tempo na fila deve aparecer para expedições em aberto, não só em_andamento');
}
if (!str_contains($view, 'data-ge-expedicao-id') || !str_contains($view, 'data-ge-filtros-operacao')) {
    geOpFail('A listagem deve expor identificadores da linha e marcar o formulário de filtros operacional');
}
if (!str_contains($view, "item['created_at']")) {
    geOpFail('O tempo na fila deve usar created_at da expedição como último fallback');
}
if (!str_contains($js, 'idGeNormalizar')) {
    geOpFail('A operação deve normalizar identificadores antes de chamar APIs');
}
if (!str_contains($view, 'Cadastrar expedição')) {
    geOpFail('O botão de cadastro deve submeter diretamente sem etapa de revisão');
}
$filas = $repo->resumirFilasVisiveis($ator, $agora);
if ($filas === [] || (string) ($filas[0]['regra_id'] ?? '') !== $regra['id'] || (int) ($filas[0]['processos_andamento'] ?? 0) !== 0) {
    geOpFail('A carga operacional agrupa pela regra, e Em andamento não conta expedição que ainda está a fazer');
}
$cssOp = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/css/modules/gestao-expedicoes/page.css');
if (!str_contains($cssOp, '.ge-drawer[data-ge-drawer-ready="1"]:not([open])') || !str_contains($cssOp, '.ge-drawer[open]')) {
    geOpFail('O drawer aberto deve usar translateX(0) pelo atributo open, e o 100% só enquanto está fechado');
}
if (!preg_match('/\.ge-progress-fill\s*\{[^}]*display:\s*block;/s', $cssOp)) {
    geOpFail('A barra de subtarefas precisa de display block para a largura percentual aparecer');
}
$filtradas = $repo->listarVisiveis($ator, ['situacao' => 'abertas', 'regra_id' => $regra['id']], 20, 0);
if (count($filtradas) !== 1) {
    geOpFail('O filtro por regra deve listar os processos da fila sem exigir titular');
}

require_once dirname(__DIR__, 2) . '/app/views/internal/gestao-expedicoes/render.php';
$_GET['page'] = 'gestaoexpedicoes';
ob_start();
geAdminAbrir('Gestão de Expedições', 'gestaoexpedicoes', ['gestaoexpedicoes' => 'Expedições'], 'csrf-sintetico', null);
geAdminListaExpedicoes([
    'itens' => [[
        'id' => 'GEX-00000000000000000000000001',
        'situacao' => 'a_fazer',
        'etapa_status' => 'a_fazer',
        'prioridade' => 'medio',
        'numero_processo' => '0000000-00.0000.0.00.0001',
        'classe_nome' => 'Ação Penal',
        'regra_nome' => 'Citação',
        'categoria_nome' => 'Citação',
        'etapas_total' => 2,
        'etapas_concluidas' => 0,
        'responsavel_nome' => 'José Álvares',
        'fila_desde' => '2026-12-01 09:15:00',
        'etapa_atual' => 'Expedir',
        'created_at' => '2026-12-01 09:15:00',
    ]],
    'total' => 1,
    'paginaAtual' => 1,
    'paginas' => 1,
    'filtros' => ['situacao' => 'abertas', 'processo' => '', 'categoria_id' => '', 'regra_id' => '', 'vencimento' => ''],
    'categorias' => [['id' => 'ECA-00000000000000000000000001', 'nome' => 'Citação']],
    'regras' => [['id' => 'EGR-00000000000000000000000001', 'nome' => 'Citação padrão']],
    'filas' => [],
]);
geAdminFormExpedicao([['id' => 'ECA-00000000000000000000000001', 'nome' => 'Citação']], true);
geAdminFechar();
$htmlLista = (string) ob_get_clean();
$posForm = strpos($htmlLista, 'data-ge-filtros-operacao="1"');
$posScript = strpos($htmlLista, 'gestao-expedicoes-operacao.js');
if ($posForm === false || $posScript === false || $posScript < $posForm) {
    geOpFail('A listagem com responsável deve entregar o script de filtros depois do formulário');
}
if (!str_contains($htmlLista, 'ge-filter-submit') || !str_contains($htmlLista, '>JÁ</span>')) {
    geOpFail('A listagem deve manter o botão Filtrar e as iniciais do responsável');
}
if (!str_contains($js, 'form[data-ge-filtros-operacao="1"]') || !str_contains($js, 'ligarFiltrosOperacao')) {
    geOpFail('O script operacional deve ligar o debounce no formulário marcado');
}

echo "PASS interface operacional da Gestão de Expedições\n";
