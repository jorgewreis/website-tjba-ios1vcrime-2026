<?php
declare(strict_types=1);

header('Content-Type: text/html; charset=UTF-8');
Security::requireAuthentication();

require_once __DIR__ . '/gestao-expedicoes/carregar.php';

$pagina = isset($page) && is_string($page) ? $page : trim((string) ($_GET['page'] ?? ''));
$titulos = [
    'gestaoexpedicoes' => 'Gestão de Expedições',
    'gestaoexpedicoescreate' => 'Nova expedição',
    'gestaoexpedicoesdetalhe' => 'Detalhe da expedição',
    'gestaoexpedicoesverbos' => 'Verbos',
    'gestaoexpedicoescategorias' => 'Tipos de expedição',
    'gestaoexpedicoestipos' => 'Tipos de tarefa',
    'gestaoexpedicoesdestinos' => 'Destinos',
    'gestaoexpedicoesmeios' => 'Meios',
    'gestaoexpedicoesregras' => 'Regras de tarefas',
    'gestaoexpedicoesregrasetapas' => 'Etapas da regra',
];
$titulo = $titulos[$pagina] ?? 'Gestão de Expedições';
$administrativa = isset(GestaoExpedicoesPages::ADMINISTRATIVE[$pagina]);
$perfisPagina = (isset($userPerfils) && is_array($userPerfils)) ? $userPerfils : [];
$podeOperar = AccessEvaluator::canAccessPage('gestaoexpedicoes', $perfisPagina);
$podeAdministrar = AccessEvaluator::canAccessPage('gestaoexpedicoesverbos', $perfisPagina);
$atalhos = [];
if ($podeOperar) {
    $atalhos['gestaoexpedicoes'] = 'Expedições';
    $atalhos['gestaoexpedicoescreate'] = 'Nova expedição';
}
if ($podeAdministrar) {
    $atalhos['gestaoexpedicoesverbos'] = 'Verbos';
    $atalhos['gestaoexpedicoescategorias'] = 'Tipos de expedição';
    $atalhos['gestaoexpedicoestipos'] = 'Tipos de tarefa';
    $atalhos['gestaoexpedicoesdestinos'] = 'Destinos';
    $atalhos['gestaoexpedicoesmeios'] = 'Meios';
    $atalhos['gestaoexpedicoesregras'] = 'Regras de tarefas';
    $atalhos['gestaoexpedicoesregrasetapas'] = 'Etapas da regra';
}
$contexto = geAdminCarregar($pagina);
$csrf = Security::generateCSRFToken();
geAdminAbrir($titulo, $pagina, $atalhos, $csrf, $contexto['erro']);

if ($pagina === 'gestaoexpedicoesverbos') {
    geAdminCatalogoLista([
        'titulo' => 'Verbos',
        'descricao' => 'Catálogo de verbos usados na composição das tarefas.',
        'vazio' => 'Nenhum verbo cadastrado.',
        'itens' => $contexto['verbos'],
        'entidade' => 'verbo',
    ]);
    geAdminCatalogoForm([
        'legenda' => 'Nome do verbo',
        'placeholder' => 'Digite o nome do verbo',
        'max' => 80,
        'criar' => '/api/gestao-expedicoes/admin/verbos-criar.php',
        'atualizar' => '/api/gestao-expedicoes/admin/verbos-atualizar.php',
        'desativar' => '/api/gestao-expedicoes/admin/verbos-desativar.php',
    ]);
} elseif ($pagina === 'gestaoexpedicoescategorias') {
    geAdminCatalogoLista([
        'titulo' => 'Tipos de expedição',
        'descricao' => 'Categorias administrativas do fluxo. Cadastre o tipo antes de configurar as regras.',
        'vazio' => 'Nenhum tipo de expedição cadastrado.',
        'itens' => $contexto['categorias'],
        'entidade' => 'categoria',
    ]);
    geAdminCatalogoForm([
        'legenda' => 'Nome do tipo de expedição',
        'placeholder' => 'Digite o nome do tipo de expedição',
        'max' => 160,
        'criar' => '/api/gestao-expedicoes/admin/categorias-criar.php',
        'atualizar' => '/api/gestao-expedicoes/admin/categorias-atualizar.php',
        'desativar' => '/api/gestao-expedicoes/admin/categorias-desativar.php',
    ]);
} elseif ($pagina === 'gestaoexpedicoestipos') {
    geAdminCatalogoLista([
        'titulo' => 'Tipos de tarefa',
        'descricao' => 'Catálogo de tipos usados na composição das tarefas. Itens desativados permanecem nos vínculos já gravados.',
        'vazio' => 'Nenhum tipo de tarefa cadastrado.',
        'itens' => $contexto['tipos'],
        'entidade' => 'tipo',
    ]);
    geAdminCatalogoForm([
        'legenda' => 'Nome do tipo de tarefa',
        'placeholder' => 'Digite o nome do tipo de tarefa',
        'max' => 160,
        'criar' => '/api/gestao-expedicoes/admin/tipos-criar.php',
        'atualizar' => '/api/gestao-expedicoes/admin/tipos-atualizar.php',
        'desativar' => '/api/gestao-expedicoes/admin/tipos-desativar.php',
    ]);
} elseif ($pagina === 'gestaoexpedicoesdestinos') {
    geAdminCatalogoLista([
        'titulo' => 'Destinos',
        'descricao' => 'Catálogo de destinos das regras. Outro permanece opção da interface, fora desta lista.',
        'vazio' => 'Nenhum destino cadastrado.',
        'itens' => $contexto['destinos'],
        'entidade' => 'destino',
    ]);
    geAdminCatalogoForm([
        'legenda' => 'Nome do destino',
        'placeholder' => 'Digite o nome do destino',
        'max' => 160,
        'criar' => '/api/gestao-expedicoes/admin/destinos-criar.php',
        'atualizar' => '/api/gestao-expedicoes/admin/destinos-atualizar.php',
        'desativar' => '/api/gestao-expedicoes/admin/destinos-desativar.php',
    ]);
} elseif ($pagina === 'gestaoexpedicoesmeios') {
    geAdminCatalogoLista([
        'titulo' => 'Meios',
        'descricao' => 'Catálogo de meios das regras. Outro permanece opção da interface, fora desta lista.',
        'vazio' => 'Nenhum meio cadastrado.',
        'itens' => $contexto['meios'],
        'entidade' => 'meio',
    ]);
    geAdminCatalogoForm([
        'legenda' => 'Nome do meio',
        'placeholder' => 'Digite o nome do meio',
        'max' => 160,
        'criar' => '/api/gestao-expedicoes/admin/meios-criar.php',
        'atualizar' => '/api/gestao-expedicoes/admin/meios-atualizar.php',
        'desativar' => '/api/gestao-expedicoes/admin/meios-desativar.php',
    ]);
} elseif ($pagina === 'gestaoexpedicoes') {
    geAdminListaExpedicoes([
        'itens' => $contexto['expedicoes'],
        'total' => $contexto['total'],
        'paginaAtual' => $contexto['paginaAtual'],
        'paginas' => $contexto['paginas'],
        'filtros' => $contexto['filtros'],
        'categorias' => $contexto['categorias'],
    ]);
    geAdminFormExpedicao($contexto['categorias'], true);
} elseif ($pagina === 'gestaoexpedicoescreate') {
    geAdminFormExpedicao($contexto['categorias'], true, true);
} elseif ($pagina === 'gestaoexpedicoesregras') {
    geAdminRegrasLista([
        'categorias' => $contexto['categorias'],
        'categoriaId' => $contexto['categoriaId'],
        'regras' => $contexto['regras'],
    ]);
    geAdminRegrasForm($contexto['categorias'], $contexto['categoriaId']);
} elseif ($pagina === 'gestaoexpedicoesregrasetapas') {
    $catalogosEtapa = [
        'verbos' => geAdminSomenteAtivos($contexto['verbos']),
        'tipos' => geAdminSomenteAtivos($contexto['tipos']),
        'destinos' => $contexto['destinos'],
        'meios' => $contexto['meios'],
        'alocacoes' => $contexto['alocacoes'],
    ];
    geAdminSequencia($contexto['regra'], $contexto['nomes'], $catalogosEtapa);
    geAdminAlocacao($contexto['regra'], $contexto['nomes'], $contexto['alocacoes']);
} else {
    geAdminPlaceholder($administrativa);
}

geAdminFechar();
