<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/views/internal/gestao-expedicoes/render.php';
require_once dirname(__DIR__, 2) . '/app/services/GestaoExpedicoesCatalogosService.php';
require_once dirname(__DIR__, 2) . '/app/services/GestaoExpedicoesRegrasService.php';

function geAdminFail(string $message): void
{
    throw new RuntimeException($message);
}

function geAdminCapturar(callable $render): string
{
    ob_start();
    $render();
    $html = ob_get_clean();
    if (!is_string($html)) {
        geAdminFail('Renderização sem HTML.');
    }

    return $html;
}

function geAdminExige(string $html, string $trecho, string $mensagem): void
{
    if (!str_contains($html, $trecho)) {
        geAdminFail($mensagem);
    }
}

function geAdminRecusa(string $html, string $trecho, string $mensagem): void
{
    if (str_contains($html, $trecho)) {
        geAdminFail($mensagem);
    }
}

$verbos = [
    ['id' => 'EGV-00000000000000000000000001', 'nome' => 'Expedir', 'ordem' => 1, 'ativo' => 1],
    ['id' => 'EGV-00000000000000000000000002', 'nome' => 'Arquivar', 'ordem' => 2, 'ativo' => 0],
];
$lista = geAdminCapturar(static function () use ($verbos): void {
    geAdminCatalogoLista([
        'titulo' => 'Ações',
        'descricao' => 'Catálogo de ações usadas na composição das tarefas.',
        'vazio' => 'Nenhuma ação cadastrada.',
        'itens' => $verbos,
        'entidade' => 'verbo',
    ]);
});
geAdminExige($lista, 'Expedir', 'REI-458 deve listar o verbo sintético ativo');
geAdminExige($lista, 'Arquivar', 'REI-458 deve listar o verbo inativo sem apagar o vínculo');
geAdminExige($lista, 'Inativo', 'REI-458 deve mostrar a situação inativa');
geAdminExige($lista, 'data-ge-desativar="EGV-00000000000000000000000001"', 'REI-458 deve oferecer desativação do item ativo');
geAdminRecusa($lista, 'data-ge-desativar="EGV-00000000000000000000000002"', 'REI-458 não deve desativar de novo um item inativo');
geAdminExige($lista, 'type="button"', 'REI-458 deve declarar o tipo dos botões');

$formVerbo = geAdminCapturar(static function (): void {
    geAdminCatalogoForm([
        'legenda' => 'Nome da ação',
        'placeholder' => 'Digite o nome da ação',
        'max' => 80,
        'criar' => '/api/gestao-expedicoes/admin/verbos-criar.php',
        'atualizar' => '/api/gestao-expedicoes/admin/verbos-atualizar.php',
        'desativar' => '/api/gestao-expedicoes/admin/verbos-desativar.php',
    ]);
});
geAdminExige($formVerbo, 'maxlength="80"', 'REI-459 deve limitar o nome ao contrato do verbo');
geAdminExige($formVerbo, 'verbos-criar.php', 'REI-459 deve gravar pela API administrativa');
geAdminExige($formVerbo, 'data-ge-url-desativar="/api/gestao-expedicoes/admin/verbos-desativar.php"', 'REI-459 deve guardar a URL de desativação fora do atributo dos botões');
geAdminRecusa($formVerbo, 'data-ge-desativar=', 'REI-459 o formulário não pode reutilizar o atributo dos botões de desativar');
geAdminExige($formVerbo, 'type="submit"', 'REI-459 deve usar submit explícito');
geAdminExige($formVerbo, 'disabled', 'REI-459 deve iniciar o cadastro desabilitado');
geAdminExige($formVerbo, 'ge-catalogo-drawer', 'O cadastro de catálogo usa o painel lateral');
geAdminExige($lista, 'ge-page', 'A listagem administrativa usa o modelo operacional');

$tipos = [
    ['id' => 'ETP-00000000000000000000000001', 'nome' => 'Ofício sintético', 'ordem' => 1, 'ativo' => 1, 'categoria_ids' => ['ECA-00000000000000000000000001'], 'categoria_rotulos' => ['Carta sintética']],
    ['id' => 'ETP-00000000000000000000000002', 'nome' => 'Tipo arquivado', 'ordem' => 2, 'ativo' => 0, 'categoria_ids' => [], 'categoria_rotulos' => []],
];
$listaTipos = geAdminCapturar(static function () use ($tipos): void {
    geAdminCatalogoLista([
        'titulo' => 'Documentos',
        'descricao' => 'Catálogo de documentos.',
        'vazio' => 'Nenhum documento cadastrado.',
        'itens' => $tipos,
        'entidade' => 'tipo',
    ]);
});
geAdminExige($listaTipos, 'Ofício sintético', 'REI-460 deve listar o tipo sintético');
geAdminExige($listaTipos, 'Tipo arquivado', 'REI-460 deve manter o tipo desativado na listagem');
geAdminExige($listaTipos, 'ge-col-vinculos', 'A listagem de documentos deve ter coluna de tipos de expedição');
geAdminExige($listaTipos, 'ge-vinculo-todos', 'Documento global deve indicar todos os tipos na tabela');
$formTipo = geAdminCapturar(static function (): void {
    geAdminCatalogoForm([
        'legenda' => 'Nome do documento',
        'placeholder' => 'Digite o nome do documento',
        'max' => 160,
        'criar' => '/api/gestao-expedicoes/admin/tipos-criar.php',
        'atualizar' => '/api/gestao-expedicoes/admin/tipos-atualizar.php',
        'desativar' => '/api/gestao-expedicoes/admin/tipos-desativar.php',
        'vinculo_categorias' => true,
        'categorias' => [['id' => 'ECA-00000000000000000000000001', 'nome' => 'Carta sintética', 'ativo' => 1]],
    ]);
});
geAdminExige($formTipo, 'maxlength="160"', 'REI-461 deve limitar o nome ao contrato do tipo');
geAdminExige($formTipo, 'tipos-criar.php', 'REI-461 deve gravar pela API administrativa');
geAdminExige($formTipo, 'id="ge-vinculo-categorias"', 'O drawer de documentos deve expor o vínculo por tipo de expedição');
geAdminExige($formTipo, 'class="ge-checkbox"', 'O vínculo deve usar opções em linha com checkbox e rótulo');

$listaCategorias = geAdminCapturar(static function (): void {
    geAdminCatalogoLista([
        'titulo' => 'Tipos de expedição',
        'descricao' => 'Categorias.',
        'vazio' => 'Nenhum tipo de expedição cadastrado.',
        'itens' => [['id' => 'ECA-00000000000000000000000001', 'nome' => 'Carta sintética', 'ordem' => 1, 'ativo' => 1]],
        'entidade' => 'categoria',
    ]);
});
geAdminExige($listaCategorias, 'Carta sintética', 'A listagem de tipos de expedição deve mostrar o item sintético');
$listaDestinos = geAdminCapturar(static function (): void {
    geAdminCatalogoLista([
        'titulo' => 'Destinos',
        'descricao' => 'Catálogo de destinos.',
        'vazio' => 'Nenhum destino cadastrado.',
        'itens' => [['id' => 'EDT-00000000000000000000000001', 'nome' => 'VEP', 'ordem' => 1, 'ativo' => 1]],
        'entidade' => 'destino',
    ]);
});
geAdminExige($listaDestinos, 'VEP', 'A listagem de destinos deve mostrar o seed sintético');

$categoria = 'ECA-00000000000000000000000001';
$regrasHtml = geAdminCapturar(static function () use ($categoria): void {
    geAdminRegrasLista([
        'categorias' => [['id' => $categoria, 'nome' => 'Carta sintética']],
        'categoriaId' => $categoria,
        'regras' => [[
            'id' => 'EGR-00000000000000000000000001',
            'nome' => 'Fluxo sintético',
            'estrutura' => 'plana',
            'titulo_tarefa_principal' => null,
            'ativo' => 1,
            'etapas' => [['id' => 'EET-00000000000000000000000001']],
        ]],
    ]);
});
geAdminExige($regrasHtml, 'Carta sintética', 'REI-464 deve filtrar regras pelo tipo de expedição');
geAdminExige($regrasHtml, 'Fluxo sintético', 'REI-464 deve listar a regra sintética do tipo');
geAdminExige($regrasHtml, 'Lista plana', 'REI-464 deve mostrar a estrutura da regra');
geAdminExige($regrasHtml, 'gestaoexpedicoesregrasetapas', 'REI-464 deve levar à sequência da regra');

$formRegra = geAdminCapturar(static function () use ($categoria): void {
    geAdminRegrasForm([['id' => $categoria, 'nome' => 'Carta sintética']], $categoria);
});
geAdminExige($formRegra, 'value="plana"', 'REI-465 deve oferecer a lista plana');
geAdminExige($formRegra, 'value="hierarquica"', 'REI-465 deve oferecer a hierarquia');
geAdminExige($formRegra, 'regras-criar.php', 'REI-465 deve gravar pela API administrativa');
geAdminExige($formRegra, 'Título da tarefa agrupadora', 'REI-465 deve pedir o título da agrupadora');
geAdminExige($formRegra, 'ge-regra-titulo-bloco', 'REI-465 deve agrupar título e etapa inicial da agrupadora');
geAdminExige($formRegra, 'id="ge-regra-estado-inicial"', 'REI-465 deve permitir etapa inicial da agrupadora no cadastro');
geAdminExige($formRegra, 'value="a_fazer" selected', 'REI-465 deve sugerir A fazer como etapa inicial padrão');
geAdminExige($formRegra, 'ge-regra-drawer', 'O cadastro da regra usa o painel lateral');

$nomes = [
    'EGV-00000000000000000000000001' => 'Expedir',
    'ETP-00000000000000000000000001' => 'Ofício sintético',
];
$catalogos = [
    'verbos' => [['id' => 'EGV-00000000000000000000000001', 'nome' => 'Expedir']],
    'tipos' => [['id' => 'ETP-00000000000000000000000001', 'nome' => 'Ofício sintético']],
    'destinos' => [['id' => 'EDT-00000000000000000000000001', 'nome' => 'VEP']],
    'meios' => [['id' => 'EME-00000000000000000000000001', 'nome' => 'PJe']],
    'titulares' => [['id' => 'USR-00000000000000000000000001', 'nome' => 'Ana Ferreira', 'areas' => ['cartorio']]],
];
$etapaPendente = [
    'id' => 'EET-00000000000000000000000001',
    'ordem' => 1,
    'verbo_id' => 'EGV-00000000000000000000000001',
    'tipo_tarefa_id' => 'ETP-00000000000000000000000001',
    'estado_inicial' => 'pendente',
    'prioridade_minima' => 'alto',
    'area' => 'cartorio',
    'prazo_dias' => 5,
    'responsavel_id' => 'USR-00000000000000000000000001',
];
$etapaConcluida = $etapaPendente;
$etapaConcluida['id'] = 'EET-00000000000000000000000002';
$etapaConcluida['ordem'] = 2;
$etapaConcluida['estado_inicial'] = 'concluida';
$plana = geAdminCapturar(static function () use ($nomes, $catalogos, $etapaPendente, $etapaConcluida): void {
    geAdminSequencia([
        'id' => 'EGR-00000000000000000000000001',
        'nome' => 'Fluxo plano',
        'estrutura' => 'plana',
        'titulo_tarefa_principal' => null,
        'ativo' => 0,
        'etapas' => [$etapaPendente, $etapaConcluida],
    ], $nomes, $catalogos);
});
geAdminExige($plana, 'data-ge-modo="plana"', 'REI-466 deve marcar o modo plano');
geAdminExige($plana, 'Tarefas executáveis', 'REI-466 deve listar tarefas executáveis no modo plano');
geAdminRecusa($plana, 'id="ge-agrupadora"', 'REI-466 não deve exibir agrupadora na lista plana');
geAdminExige($plana, 'id="ge-modo-titulo-bloco" class="display-none"', 'REI-466 deve ocultar o título da agrupadora na lista plana');
geAdminExige($plana, 'Pendente', 'REI-466 deve mostrar o estado inicial Pendente');
geAdminExige($plana, 'Concluída', 'REI-466 deve mostrar o estado inicial Concluída');
geAdminExige($plana, 'value="planejada"', 'O estado inicial deve oferecer Planejada');
geAdminExige($plana, 'A fazer', 'O estado inicial deve oferecer A fazer');
geAdminExige($plana, 'Em andamento', 'O estado inicial deve oferecer Em andamento');
geAdminRecusa($plana, 'id="ge-etapa-destino_id" required', 'Destino não é obrigatório na tarefa da regra');
geAdminExige($plana, 'Alta', 'REI-466 deve mostrar a prioridade mínima');
geAdminExige($plana, 'etapas-criar.php', 'REI-466 deve incluir tarefas pela API administrativa');

$hierarquia = geAdminCapturar(static function () use ($nomes, $catalogos, $etapaPendente, $etapaConcluida): void {
    geAdminSequencia([
        'id' => 'EGR-00000000000000000000000002',
        'nome' => 'Fluxo hierárquico',
        'estrutura' => 'hierarquica',
        'titulo_tarefa_principal' => 'Expedir carta sintética',
        'estado_inicial_tarefa_principal' => 'a_fazer',
        'ativo' => 0,
        'etapas' => [$etapaPendente, $etapaConcluida],
    ], $nomes, $catalogos);
});
geAdminExige($hierarquia, 'Expedir carta sintética', 'REI-466 deve mostrar a tarefa agrupadora');
geAdminExige($hierarquia, 'Subtarefas executáveis', 'REI-466 deve listar as subtarefas executáveis');
geAdminExige($hierarquia, 'Sem execução independente', 'REI-466 deve informar que a agrupadora não é executada');
geAdminExige($hierarquia, 'id="ge-agrupadora-estado-inicial"', 'REI-466 deve permitir alterar a etapa inicial no cartão da agrupadora');
geAdminExige($hierarquia, 'form="ge-form-estrutura"', 'O select da agrupadora deve gravar com Salvar modo');
$agrupadora = strstr($hierarquia, 'id="ge-agrupadora"', true) === false
    ? substr($hierarquia, (int) strpos($hierarquia, 'id="ge-agrupadora"'))
    : substr($hierarquia, (int) strpos($hierarquia, 'id="ge-agrupadora"'), (int) strpos($hierarquia, 'id="ge-etapas"') - (int) strpos($hierarquia, 'id="ge-agrupadora"'));
if (str_contains($agrupadora, '<button')) {
    geAdminFail('REI-466 não pode oferecer ação de execução na tarefa agrupadora');
}
if (geAdminEstadoAgrupadora([$etapaPendente, $etapaConcluida], 'a_fazer') !== 'A fazer') {
    geAdminFail('REI-466 deve exibir a etapa inicial configurada da agrupadora');
}
if (geAdminEstadoAgrupadora([$etapaPendente, $etapaConcluida]) !== 'Pendente') {
    geAdminFail('REI-466 deve derivar Pendente quando alguma subtarefa está pendente (sem configuração)');
}
if (str_contains($agrupadora, 'ge-meta-label">Estado</span>')) {
    geAdminFail('REI-466 não deve exibir estado derivado (Pendente) no cartão da agrupadora');
}
if (geAdminEstadoAgrupadora([$etapaConcluida, $etapaConcluida]) !== 'Concluída') {
    geAdminFail('REI-466 deve derivar Concluída quando todas as subtarefas estão concluídas');
}

$alocacao = geAdminCapturar(static function () use ($nomes, $etapaPendente): void {
    geAdminAlocacao([
        'id' => 'EGR-00000000000000000000000001',
        'etapas' => [$etapaPendente],
    ], $nomes + ['USR-00000000000000000000000001' => 'Ana Ferreira'], [[
        'id' => 'USR-00000000000000000000000001',
        'nome' => 'Ana Ferreira',
        'areas' => ['cartorio'],
    ]]);
});
geAdminExige($alocacao, 'id="ge-alocacao"', 'REI-467 deve renderizar o editor de alocação e duração');
geAdminExige($alocacao, 'etapas-alocacao.php', 'REI-467 deve gravar o titular pela API administrativa');
geAdminExige($alocacao, 'etapas-prazo.php', 'REI-467 deve gravar a duração pela API administrativa');
geAdminExige($alocacao, 'value="5"', 'REI-467 deve mostrar a duração já configurada');
geAdminExige($alocacao, 'Ana Ferreira', 'REI-467 deve mostrar o titular já configurado');
geAdminExige($alocacao, 'name="responsavel_id"', 'A alocação da etapa escolhe o titular, não a regra de Cartório');

$listaOperacional = geAdminCapturar(static function (): void {
    geAdminListaExpedicoes([
        'itens' => [[
            'id' => 'GEX-00000000000000000000000001',
            'numero_processo' => '0000000-00.0000.0.00.0001',
            'classe_nome' => 'Ação Penal',
            'categoria_nome' => 'Carta sintética',
            'regra_nome' => 'Fluxo sintético',
            'situacao' => 'em_andamento',
            'proximo_vencimento' => '2026-12-10 23:59:00',
        ]],
        'total' => 1,
        'paginaAtual' => 1,
        'paginas' => 2,
        'filtros' => ['situacao' => 'em_andamento', 'processo' => '', 'categoria_id' => '', 'regra_id' => '', 'vencimento' => ''],
        'categorias' => [['id' => 'ECA-00000000000000000000000001', 'nome' => 'Carta sintética']],
        'regras' => [['id' => 'EGR-00000000000000000000000001', 'nome' => 'Fluxo sintético']],
        'filas' => [[
            'regra_id' => 'EGR-00000000000000000000000001',
            'regra_nome' => 'Fluxo sintético',
            'processos_andamento' => 3,
            'processos_vencidos' => 1,
            'titulares' => ['Ana Ferreira'],
        ]],
    ]);
});
geAdminExige($listaOperacional, '0000000-00.0000.0.00.0001', 'REI-475 deve listar o processo sintético');
geAdminExige($listaOperacional, 'Ação Penal', 'A coluna de processo deve mostrar a classe processual');
geAdminExige($listaOperacional, 'ge-classe-info', 'A classe processual vinculada deve receber destaque');
geAdminExige($listaOperacional, 'Fluxo sintético', 'A coluna de processo deve manter a regra abaixo da classe');
$posNumero = strpos($listaOperacional, '0000000-00.0000.0.00.0001');
$posClasse = strpos($listaOperacional, 'Ação Penal');
$posRegraAposClasse = $posClasse === false ? false : strpos($listaOperacional, 'Fluxo sintético', $posClasse);
if ($posNumero === false || $posClasse === false || $posRegraAposClasse === false || !($posNumero < $posClasse && $posClasse < $posRegraAposClasse)) {
    geAdminFail('A coluna de processo deve empilhar número, classe processual e regra');
}
$listaSemClasse = geAdminCapturar(static function (): void {
    geAdminListaExpedicoes([
        'itens' => [[
            'id' => 'GEX-00000000000000000000000002',
            'numero_processo' => '0000000-00.0000.0.00.0003',
            'classe_nome' => '',
            'categoria_nome' => 'Carta sintética',
            'regra_nome' => 'Fluxo sintético',
            'situacao' => 'em_andamento',
        ]],
        'total' => 1,
        'paginaAtual' => 1,
        'paginas' => 1,
        'filtros' => ['situacao' => 'em_andamento', 'processo' => '', 'categoria_id' => '', 'regra_id' => '', 'vencimento' => ''],
        'categorias' => [],
        'regras' => [],
        'filas' => [],
    ]);
});
geAdminExige($listaSemClasse, 'Classe não informada', 'Sem classe vinculada a listagem deve dizer que a classe não foi informada');
geAdminRecusa($listaSemClasse, 'ge-classe-info', 'Sem classe vinculada não deve destacar a linha da classe');
geAdminExige($listaOperacional, 'ge-filtro-situacao', 'REI-476 deve filtrar por estado');
geAdminExige($listaOperacional, 'ge-filtro-processo', 'REI-476 deve filtrar por processo');
geAdminExige($listaOperacional, 'ge-filtro-tipo', 'REI-476 deve filtrar por tipo');
geAdminExige($listaOperacional, 'ge-filtro-regra', 'A listagem deve filtrar pela regra da tarefa');
geAdminExige($listaOperacional, 'Filas por regra', 'A listagem deve mostrar a carga agrupada pela regra');
geAdminExige($listaOperacional, 'ge-filtro-vencimento', 'REI-476 deve filtrar por vencimento');
geAdminExige($listaOperacional, 'class="ge-pagination"', 'REI-475 deve paginar a listagem no padrão operacional');
geAdminExige($listaOperacional, 'id="ge-open-create"', 'REI-469 deve oferecer ação para criar expedição');
geAdminRecusa($listaOperacional, 'Expedições visíveis para os processos da sua lotação', 'A listagem operacional não deve exibir o texto de lotação');
geAdminRecusa($listaOperacional, 'A ordem de exibição é operacional e não representa classificação judicial.', 'A listagem operacional não deve exibir o aviso de classificação judicial');
$vazioOperacional = geAdminCapturar(static function (): void {
    geAdminListaExpedicoes([
        'itens' => [],
        'total' => 0,
        'paginaAtual' => 1,
        'paginas' => 1,
        'filtros' => ['situacao' => '', 'processo' => '', 'categoria_id' => '', 'vencimento' => ''],
        'categorias' => [],
    ]);
});
geAdminExige($vazioOperacional, 'Nenhuma expedição cadastrada', 'REI-477 deve mostrar estado vazio');
$formExpedicao = geAdminCapturar(static function (): void {
    geAdminFormExpedicao([['id' => 'ECA-00000000000000000000000001', 'nome' => 'Carta sintética']]);
});
geAdminExige($formExpedicao, 'id="ge-form-expedicao"', 'REI-468/469 devem estruturar o cadastro');
geAdminExige($formExpedicao, 'expedicoes-criar.php', 'REI-474 deve gravar pela API operacional');
geAdminExige($formExpedicao, 'ge-previsao', 'REI-472/473 devem reservar a prévia da sequência e dos vencimentos');
geAdminExige($formExpedicao, 'Cadastrar expedição', 'REI-474 deve submeter o cadastro diretamente sem etapa de revisão');
geAdminRecusa($formExpedicao, 'Confirme o cadastro', 'REI-474 não deve exibir etapa de confirmação do cadastro');
geAdminRecusa($formExpedicao, 'Revisar cadastro', 'REI-474 não deve oferecer revisão do cadastro antes do envio');
geAdminRecusa($formExpedicao, 'ge-confirmacao', 'REI-474 não deve reservar bloco de confirmação do cadastro');
geAdminRecusa($listaOperacional, 'Lista de expedições', 'A tabela operacional não deve renderizar título oculto de listagem');

$navegacao = geAdminCapturar(static function (): void {
    geAdminAbrir('Expedições', 'gestaoexpedicoes', ['gestaoexpedicoes' => 'Expedições'], 'csrf-sintetico', null);
    geAdminListaExpedicoes([
        'itens' => [],
        'total' => 0,
        'paginaAtual' => 1,
        'paginas' => 1,
        'filtros' => ['situacao' => '', 'processo' => '', 'categoria_id' => '', 'vencimento' => ''],
        'categorias' => [],
    ]);
    geAdminFechar();
});
geAdminRecusa($navegacao, 'gestaoexpedicoesverbos', 'A navegação operacional não deve exibir catálogos administrativos');
geAdminExige($navegacao, 'data-csrf="csrf-sintetico"', 'As telas administrativas devem publicar o token CSRF');
geAdminExige($navegacao, 'ge-expedicoes-app', 'Todas as páginas da Gestão de Expedições reservam o card flutuante');
$cssGe = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/css/modules/gestao-expedicoes/page.css');
geAdminExige($cssGe, 'body.ge-expedicoes-app .spacing-top-page { height: 120px; }', 'Catálogos e regras devem manter o recuo auxiliar de 120px');
geAdminExige($cssGe, '--ge-bg: #1B1028;', 'A paleta do módulo deve definir --ge-bg como #1B1028');
geAdminExige($cssGe, '--ge-surface: #0000002c;', 'A paleta do módulo deve definir --ge-surface como #0000002c');
geAdminExige($cssGe, '--ge-raised: #2B173D;', 'A paleta do módulo deve definir --ge-raised como #2B173D');
geAdminExige($cssGe, '--ge-border: #FFFFFF15;', 'A paleta do módulo deve definir --ge-border como #FFFFFF15');
geAdminExige($cssGe, '--ge-muted: #ffffff80;', 'A paleta do módulo deve definir --ge-muted como #ffffff80');
geAdminExige($cssGe, '.ge-page { min-height: 100vh; padding: 50px 30px 32px; background: var(--ge-bg);', 'A página do módulo deve usar padding superior de 50px e background var(--ge-bg)');
geAdminExige($cssGe, 'padding: 100px 30px 0;', 'A subnavegação do módulo deve ter padding superior de 100px');
geAdminExige($cssGe, 'font-weight: 500;', 'O título .ge-header h1 deve usar font-weight 500');
geAdminExige($cssGe, 'background: #0000005c;', 'Os cards .ge-queues e .ge-queue-card devem usar background #0000005c');
geAdminExige($cssGe, 'border-color: #ffffff1f;', 'Os cards .ge-queues e .ge-queue-card devem usar border-color #ffffff1f');
geAdminExige($cssGe, ".ge-queues h2 {\n  margin: 0;\n  color: #ffffff;", 'O título .ge-queues h2 deve usar cor #ffffff');
geAdminExige($cssGe, 'width: 22px;', 'Os ícones de status (.ge-status-cell img) devem ter 22px');
geAdminExige($cssGe, 'width: 18px;', 'Os ícones de prioridade (.ge-priority-cell img) devem ter 18px');
geAdminExige($cssGe, 'width: 500px;', 'Todos os drawers laterais (.ge-drawer) devem ter largura fixa de 500px');
geAdminExige($cssGe, 'height: calc(100% - 110px);', 'Todos os drawers laterais (.ge-drawer) devem usar altura calc(100% - 110px)');
geAdminExige($cssGe, 'margin-top: 95px;', 'Todos os drawers laterais (.ge-drawer) devem usar margin-top de 95px para não ficar sob a barra superior');
geAdminExige($cssGe, 'transform: translateX(100%);', 'Os drawers devem partir de translateX(100%) para deslize real');
geAdminExige($cssGe, 'transform: translateX(0);', 'Os drawers abertos devem deslizar para translateX(0)');
geAdminExige($cssGe, ':is(#ge-admin, #ge-drawer-portal).ge-operational-root', 'Os estilos de controles/botões devem alcançar drawers montados no portal');
geAdminExige($cssGe, '#ge-drawer-portal.ge-drawer-portal', 'O portal de drawers deve existir no CSS centralizado');
geAdminRecusa($cssGe, '.ge-drawer-wide', 'Nenhum drawer deve usar override divergente de largura (.ge-drawer-wide)');
$renderGe = (string) file_get_contents(dirname(__DIR__, 2) . '/app/views/internal/gestao-expedicoes/render.php');
geAdminRecusa($renderGe, 'ge-drawer-wide', 'O drawer de detalhes deve usar o mesmo contrato visual (.ge-drawer) dos demais drawers');

$exigeDrawerNoPortal = static function (string $html, string $drawerId, string $contexto): void {
    $posMainFim = strrpos($html, '</main>');
    $posPortal = strpos($html, 'id="ge-drawer-portal"');
    $posDrawer = strpos($html, 'id="' . $drawerId . '"');
    $posBodyFim = strpos($html, '</body>');
    if ($posMainFim === false || $posPortal === false || $posDrawer === false || $posBodyFim === false) {
        geAdminFail($contexto . ': estrutura esperada de main, #ge-drawer-portal e #' . $drawerId . ' ausente');
    }
    if (!($posMainFim < $posPortal && $posPortal < $posDrawer && $posDrawer < $posBodyFim)) {
        geAdminFail($contexto . ': #' . $drawerId . ' deve ser renderizado dentro de #ge-drawer-portal fora de <main> e #ge-admin');
    }
    $dentroMain = substr($html, 0, $posMainFim);
    if (str_contains($dentroMain, '<dialog')) {
        geAdminFail($contexto . ': nenhum <dialog> pode ficar dentro do fluxo de <main>');
    }
};

$paginaListaCompleta = geAdminCapturar(static function (): void {
    geAdminAbrir('Expedições', 'gestaoexpedicoes', ['gestaoexpedicoes' => 'Expedições'], 'csrf-sintetico', null);
    geAdminListaExpedicoes([
        'itens' => [],
        'total' => 0,
        'paginaAtual' => 1,
        'paginas' => 1,
        'filtros' => ['situacao' => '', 'processo' => '', 'categoria_id' => '', 'vencimento' => ''],
        'categorias' => [],
    ]);
    geAdminFormExpedicao([['id' => 'ECA-00000000000000000000000001', 'nome' => 'Carta sintética']], true);
    geAdminFechar();
});
$exigeDrawerNoPortal($paginaListaCompleta, 'ge-detalhe-drawer', 'Listagem de expedições');
$exigeDrawerNoPortal($paginaListaCompleta, 'ge-expedicao-drawer', 'Listagem de expedições');

$paginaCatalogoCompleta = geAdminCapturar(static function (): void {
    geAdminAbrir('Ações', 'gestaoexpedicoesverbos', ['gestaoexpedicoesverbos' => 'Ações'], 'csrf-sintetico', null);
    geAdminCatalogoLista(['titulo' => 'Ações', 'descricao' => 'Desc', 'vazio' => 'Vazio', 'itens' => [], 'entidade' => 'verbo']);
    geAdminCatalogoForm(['legenda' => 'Nome', 'placeholder' => 'Nome', 'max' => 80, 'criar' => '/a', 'atualizar' => '/b', 'desativar' => '/c']);
    geAdminFechar();
});
$exigeDrawerNoPortal($paginaCatalogoCompleta, 'ge-catalogo-drawer', 'Catálogo administrativo');

$paginaRegrasCompleta = geAdminCapturar(static function () use ($categoria): void {
    geAdminAbrir('Regras', 'gestaoexpedicoesregras', ['gestaoexpedicoesregras' => 'Regras'], 'csrf-sintetico', null);
    geAdminRegrasLista(['categorias' => [['id' => $categoria, 'nome' => 'Carta']], 'categoriaId' => $categoria, 'regras' => []]);
    geAdminRegrasForm([['id' => $categoria, 'nome' => 'Carta']], $categoria);
    geAdminFechar();
});
$exigeDrawerNoPortal($paginaRegrasCompleta, 'ge-regra-drawer', 'Regras de tarefas');

$paginaEtapasCompleta = geAdminCapturar(static function () use ($nomes, $catalogos, $etapaPendente): void {
    geAdminAbrir('Etapas', 'gestaoexpedicoesregrasetapas', ['gestaoexpedicoesregrasetapas' => 'Etapas'], 'csrf-sintetico', null);
    geAdminSequencia([
        'id' => 'EGR-00000000000000000000000001',
        'nome' => 'Fluxo plano',
        'estrutura' => 'plana',
        'titulo_tarefa_principal' => null,
        'ativo' => 0,
        'etapas' => [$etapaPendente],
    ], $nomes, $catalogos);
    geAdminFechar();
});
$exigeDrawerNoPortal($paginaEtapasCompleta, 'ge-etapa-drawer', 'Etapas da regra');

$adminNav = geAdminCapturar(static function (): void {
    geAdminAbrir('Ações', 'gestaoexpedicoesverbos', ['gestaoexpedicoesverbos' => 'Ações'], 'csrf-sintetico', null);
    geAdminFechar();
});
geAdminExige($adminNav, 'ge-expedicoes-app', 'As páginas administrativas compartilham o recuo do card flutuante');
geAdminExige($adminNav, 'ge-expedicoes-operational', 'Catálogos, regras e etapas usam o mesmo modelo visual das expedições');

$js = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/js/internal/gestao-expedicoes-admin.js');
geAdminExige($js, 'payload.error', 'A interface deve exibir a mensagem de validação devolvida pelo servidor');
geAdminExige($js, 'pageApi.notify', 'A validação do servidor deve usar App.Page.notify');
geAdminExige($js, "avisar('error'", 'A validação do servidor deve usar toast de erro');
geAdminExige($js, 'estado_inicial_tarefa_principal', 'O formulário de regras deve enviar a etapa inicial da tarefa pai');
geAdminExige($js, 'button[data-ge-desativar]', 'A desativação do catálogo só pode partir do botão');
geAdminExige($js, 'categoria_id.disabled = true', 'A edição da regra não oferece troca de categoria');
geAdminRecusa($js, 'categoria_id: valor(formRegra', 'A atualização não envia uma categoria nova');
$jsOp = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/js/internal/gestao-expedicoes-operacao.js');
geAdminExige($jsOp, 'button[data-ge-cancelar-tarefa]', 'Cancelamento de tarefa só pode partir do botão específico');
geAdminExige($jsOp, 'data-ge-url-cancelar-tarefa', 'URL de cancelamento não pode colidir com o atributo do botão');
geAdminExige($jsOp, 'pageApi.notify', 'A operação deve usar App.Page.notify');
geAdminExige($formRegra, 'name="estado_inicial_tarefa_principal"', 'O formulário da regra deve permitir escolher a etapa inicial da tarefa pai');
geAdminExige($regrasHtml, 'Etapa inicial', 'A listagem de regras deve exibir a etapa inicial configurada');
geAdminExige($js, 'window.GeDrawerPortal', 'O JS administrativo deve expor o controlador GeDrawerPortal');
geAdminExige($js, 'document.body.appendChild(portal)', 'O portal de drawers deve ser anexado diretamente ao body');
geAdminExige($js, 'data-ge-drawer-ready', 'O portal deve preparar os drawers para deslize real');
geAdminExige($js, 'ge-drawer-open', 'O portal deve alternar a classe ge-drawer-open para deslizar o drawer');
geAdminExige($js, 'requestAnimationFrame', 'O portal deve aplicar ge-drawer-open após showModal para o deslize ficar visível');
geAdminExige($js, 'prefers-reduced-motion: reduce', 'O portal deve respeitar prefers-reduced-motion');
geAdminExige($js, "document.addEventListener('click'", 'Cliques de limpar/fechar nos drawers teleportados devem continuar funcionando fora de #ge-admin');
$shell = (string) file_get_contents(dirname(__DIR__, 2) . '/app/views/internal/gestao-expedicoes-shell.php');
geAdminExige($shell, "canAccessPage('gestaoexpedicoesverbos'", 'A visibilidade administrativa continua na política de acesso');
foreach ([
    'gestaoexpedicoesverbos' => 'Ações',
    'gestaoexpedicoescategorias' => 'Tipos de expedição',
    'gestaoexpedicoestipos' => 'Documentos',
    'gestaoexpedicoesdestinos' => 'Destinos',
    'gestaoexpedicoesmeios' => 'Sistemas',
    'gestaoexpedicoesregras' => 'Regras de tarefas',
    'gestaoexpedicoesregrasetapas' => 'Etapas da regra',
] as $paginaAtalho => $rotulo) {
    geAdminExige($shell, "\$atalhos['" . $paginaAtalho . "'] = '" . $rotulo . "';", 'A subnav administrativa deve listar ' . $rotulo);
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->sqliteCreateFunction('NOW', static fn (): string => '2026-12-01 12:00:00');
$pdo->exec('CREATE TABLE usuarios (id_usuario TEXT PRIMARY KEY)');
$pdo->exec('CREATE TABLE gestao_expedicoes_verbos (id TEXT PRIMARY KEY, nome TEXT NOT NULL UNIQUE, ordem INTEGER NOT NULL, ativo INTEGER NOT NULL, created_at TEXT, updated_at TEXT)');
$pdo->exec('CREATE TABLE gestao_expedicoes_categorias (id TEXT PRIMARY KEY, nome TEXT NOT NULL, ordem INTEGER NOT NULL, ativo INTEGER NOT NULL, created_at TEXT, updated_at TEXT)');
$pdo->exec('CREATE TABLE gestao_expedicoes_tipos_tarefa (id TEXT PRIMARY KEY, nome TEXT NOT NULL UNIQUE, ordem INTEGER NOT NULL, ativo INTEGER NOT NULL, created_at TEXT, updated_at TEXT)');
$pdo->exec('CREATE TABLE gestao_expedicoes_destinos (id TEXT PRIMARY KEY, nome TEXT NOT NULL, ordem INTEGER NOT NULL, ativo INTEGER NOT NULL, created_at TEXT, updated_at TEXT)');
$pdo->exec('CREATE TABLE gestao_expedicoes_meios (id TEXT PRIMARY KEY, nome TEXT NOT NULL, ordem INTEGER NOT NULL, ativo INTEGER NOT NULL, created_at TEXT, updated_at TEXT)');
$pdo->exec('CREATE TABLE gestao_expedicoes_historico (id TEXT PRIMARY KEY, ator_id TEXT NOT NULL, entidade_tipo TEXT NOT NULL, entidade_id TEXT NOT NULL, evento TEXT NOT NULL, estado_anterior TEXT NULL, estado_novo TEXT NULL, campos_anteriores TEXT NULL, campos_novos TEXT NULL, ocorrido_em TEXT NOT NULL)');
$pdo->exec('CREATE TABLE gestao_expedicoes_regras_tarefas (id TEXT PRIMARY KEY, categoria_id TEXT NOT NULL, nome TEXT NOT NULL, estrutura TEXT NOT NULL, titulo_tarefa_principal TEXT NULL, ativo INTEGER NOT NULL, created_at TEXT, updated_at TEXT)');
$pdo->exec('CREATE TABLE gestao_expedicoes_regra_etapas (id TEXT PRIMARY KEY, regra_id TEXT, ordem INTEGER, prazo_dias INTEGER, alocacao_regra_id TEXT, responsavel_id TEXT, verbo_id TEXT, tipo_tarefa_id TEXT, destino_id TEXT, meio_id TEXT, estado_inicial TEXT, prioridade_minima TEXT, area TEXT, created_at TEXT, updated_at TEXT)');
$ator = 'USR-00000000000000000000000001';
$admin = ['ADMIN'];
$operacional = ['SERVIDOR-CARTORIO'];
$pdo->prepare('INSERT INTO usuarios VALUES (?)')->execute([$ator]);
$pdo->prepare('INSERT INTO gestao_expedicoes_categorias VALUES (?, ?, 1, 1, NULL, NULL)')->execute([$categoria, 'Carta sintética']);
$pdo->prepare('INSERT INTO gestao_expedicoes_verbos VALUES (?, ?, 1, 1, NULL, NULL)')->execute(['EGV-00000000000000000000000001', 'Expedir']);
$pdo->prepare('INSERT INTO gestao_expedicoes_tipos_tarefa VALUES (?, ?, 1, 1, NULL, NULL)')->execute(['ETP-00000000000000000000000001', 'Ofício sintético']);
$pdo->prepare('INSERT INTO gestao_expedicoes_tipos_tarefa VALUES (?, ?, 2, 0, NULL, NULL)')->execute(['ETP-00000000000000000000000002', 'Tipo arquivado']);
$pdo->prepare('INSERT INTO gestao_expedicoes_destinos VALUES (?, ?, 1, 1, NULL, NULL)')->execute(['EDT-00000000000000000000000001', 'VEP']);
$pdo->prepare('INSERT INTO gestao_expedicoes_meios VALUES (?, ?, 1, 1, NULL, NULL)')->execute(['EME-00000000000000000000000001', 'PJe']);
$catalogosService = new GestaoExpedicoesCatalogosService($pdo);
$tiposPersistidos = $catalogosService->listarTiposTarefa();
if (array_column($tiposPersistidos, 'nome') !== ['Ofício sintético', 'Tipo arquivado']) {
    geAdminFail('REI-460 deve consultar tipos ativos e inativos');
}
foreach (['', str_repeat('a', 81)] as $nomeInvalido) {
    try {
        $catalogosService->criarVerbo($nomeInvalido, $ator, $admin);
        geAdminFail('REI-459 aceitou nome de verbo inválido.');
    } catch (InvalidArgumentException $exception) {
        if ($exception->getMessage() === '') {
            geAdminFail('REI-459 deve devolver a mensagem de validação do verbo');
        }
    }
}
try {
    $catalogosService->criarVerbo('Expedir', $ator, $operacional);
    geAdminFail('Perfil operacional alterou o catálogo.');
} catch (GestaoExpedicoesCatalogosForbidden) {
}
try {
    $catalogosService->criarTipoTarefa('  ', $ator, $admin);
    geAdminFail('REI-461 aceitou tipo vazio.');
} catch (InvalidArgumentException) {
}
try {
    $catalogosService->criarTipoTarefa('Ofício sintético', $ator, $admin);
    geAdminFail('REI-461 aceitou tipo duplicado.');
} catch (InvalidArgumentException $exception) {
    geAdminExige($exception->getMessage(), 'Já existe um documento', 'REI-461 deve explicar a duplicidade');
}

$regrasService = new GestaoExpedicoesRegrasService($pdo);
try {
    $regrasService->criarRegra($categoria, 'Sem título', 'hierarquica', '   ', 0, $ator, $admin);
    geAdminFail('REI-465 aceitou hierarquia sem título.');
} catch (InvalidArgumentException $exception) {
    geAdminExige($exception->getMessage(), 'tarefa agrupadora', 'REI-465 deve exigir o título da agrupadora');
}
try {
    $regrasService->criarRegra($categoria, 'Modo inválido', 'documento', null, 0, $ator, $admin);
    geAdminFail('REI-465 aceitou estrutura inválida.');
} catch (InvalidArgumentException) {
}
$regraPlana = $regrasService->criarRegra($categoria, 'Fluxo plano', 'plana', null, 0, $ator, $admin);
$regraHierarquica = $regrasService->criarRegra($categoria, 'Fluxo hierárquico', 'hierarquica', 'Expedir carta sintética', 0, $ator, $admin);
if ($regraPlana['estrutura'] !== 'plana' || $regraHierarquica['titulo_tarefa_principal'] !== 'Expedir carta sintética') {
    geAdminFail('REI-465/466 devem persistir os dois modos com dados sintéticos');
}
$dadosEtapa = [
    'verbo_id' => 'EGV-00000000000000000000000001',
    'tipo_tarefa_id' => 'ETP-00000000000000000000000001',
    'destino_id' => 'EDT-00000000000000000000000001',
    'meio_id' => 'EME-00000000000000000000000001',
    'estado_inicial' => 'pendente',
    'prioridade_minima' => 'alto',
    'area' => 'cartorio',
    'prazo_dias' => 5,
    'responsavel_id' => $ator,
];
try {
    $regrasService->criarEtapa($regraPlana['id'], ['verbo_id' => ''], $ator, $admin);
    geAdminFail('REI-466 aceitou etapa sem componentes.');
} catch (InvalidArgumentException $exception) {
    geAdminExige($exception->getMessage(), 'Componentes ausentes', 'REI-466 deve mostrar a validação dos componentes');
}
$etapa = $regrasService->criarEtapa($regraHierarquica['id'], $dadosEtapa, $ator, $admin);
$semDestino = $dadosEtapa;
unset($semDestino['destino_id']);
$semDestino['estado_inicial'] = 'planejada';
$etapaSemDestino = $regrasService->criarEtapa($regraPlana['id'], $semDestino, $ator, $admin);
if (($etapaSemDestino['destino_id'] ?? null) !== null && ($etapaSemDestino['destino_id'] ?? '') !== '') {
    geAdminFail('A etapa da regra deve aceitar destino vazio.');
}
if (($etapaSemDestino['estado_inicial'] ?? '') !== 'planejada') {
    geAdminFail('A etapa da regra deve gravar estado inicial Planejada.');
}
try {
    $regrasService->criarEtapa($regraPlana['id'], array_merge($semDestino, ['estado_inicial' => 'arquivada']), $ator, $admin);
    geAdminFail('Estado inicial inválido foi aceito.');
} catch (InvalidArgumentException $exception) {
    geAdminExige($exception->getMessage(), 'Estado inicial inválido', 'O cadastro da etapa deve recusar estado inicial fora da lista');
}
try {
    $regrasService->configurarPrazoEtapa($etapa['id'], 0, $ator, $admin);
    geAdminFail('REI-467 aceitou duração zero.');
} catch (InvalidArgumentException $exception) {
    geAdminExige($exception->getMessage(), 'prazo', 'REI-467 deve recusar duração inválida');
}
try {
    $regrasService->configurarAlocacaoEtapa($etapa['id'], 'USR-00000000000000000000000099', $ator, $admin);
    geAdminFail('REI-467 aceitou titular inexistente.');
} catch (InvalidArgumentException) {
}
try {
    $regrasService->configurarPrazoEtapa($etapa['id'], 3, $ator, $operacional);
    geAdminFail('Perfil operacional alterou a duração.');
} catch (GestaoExpedicoesRegrasForbidden) {
}
$salva = $regrasService->configurarAlocacaoEtapa($etapa['id'], $ator, $ator, $admin);
$salva = $regrasService->configurarPrazoEtapa($salva['id'], 3, $ator, $admin);
if ((int) $salva['prazo_dias'] !== 3 || (string) $salva['responsavel_id'] !== $ator) {
    geAdminFail('REI-467 deve persistir titular e duração sintéticos');
}
if ((string) ($salva['regra_id'] ?? '') === '') {
    geAdminFail('REI-466 a tarefa executável precisa permanecer vinculada à regra');
}

echo "PASS telas administrativas da Gestão de Expedições\n";
