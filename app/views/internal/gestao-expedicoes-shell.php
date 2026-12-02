<?php
declare(strict_types=1);

header('Content-Type: text/html; charset=UTF-8');
Security::requireAuthentication();

require_once __DIR__ . '/gestao-expedicoes/carregar.php';
require_once dirname(__DIR__, 2) . '/access/ProfileNormalizer.php';

$pagina = isset($page) && is_string($page) ? $page : trim((string) ($_GET['page'] ?? ''));
$titulos = [
    'gestaoexpedicoes' => 'Gestão de Expedições',
    'gestaoexpedicoescreate' => 'Nova expedição',
    'gestaoexpedicoesdetalhe' => 'Detalhe da expedição',
    'gestaoexpedicoesverbos' => 'Ações',
    'gestaoexpedicoescategorias' => 'Tipos de expedição',
    'gestaoexpedicoestipos' => 'Documentos',
    'gestaoexpedicoesdestinos' => 'Destinos',
    'gestaoexpedicoesmeios' => 'Sistemas',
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
    $atalhos['gestaoexpedicoesverbos'] = 'Ações';
    $atalhos['gestaoexpedicoescategorias'] = 'Tipos de expedição';
    $atalhos['gestaoexpedicoestipos'] = 'Documentos';
    $atalhos['gestaoexpedicoesdestinos'] = 'Destinos';
    $atalhos['gestaoexpedicoesmeios'] = 'Sistemas';
    $atalhos['gestaoexpedicoesregras'] = 'Regras de tarefas';
    $atalhos['gestaoexpedicoesregrasetapas'] = 'Etapas da regra';
}
$contexto = geAdminCarregar($pagina);
if ($pagina === 'gestaoexpedicoesdetalhe' && is_array($contexto['detalhe'] ?? null)) {
    require_once dirname(__DIR__, 2) . '/access/GestaoExpedicoesRecordAccess.php';
    require_once dirname(__DIR__, 2) . '/access/ProfileNormalizer.php';
    try {
        GestaoExpedicoesRecordAccess::assertProcesso(
            Conection::getInstance()->getConnection(),
            trim((string) ($_SESSION['id_usuario'] ?? '')),
            (string) $contexto['detalhe']['expedicao']['processo_id'],
            $perfisPagina
        );
    } catch (GestaoExpedicoesRecordForbidden) {
        $contexto['detalhe'] = null;
        $contexto['erro'] = 'Acesso negado.';
    }
}
$csrf = Security::generateCSRFToken();
geAdminAbrir($titulo, $pagina, $atalhos, $csrf, $contexto['erro']);

if ($pagina === 'gestaoexpedicoesverbos') {
    geAdminCatalogoLista([
        'titulo' => 'Ações',
        'descricao' => 'Catálogo de ações usadas na composição das tarefas.',
        'vazio' => 'Nenhuma ação cadastrada.',
        'itens' => $contexto['verbos'],
        'entidade' => 'verbo',
    ]);
    geAdminCatalogoForm([
        'legenda' => 'Nome da ação',
        'placeholder' => 'Digite o nome da ação',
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
        'titulo' => 'Documentos',
        'descricao' => 'Catálogo de documentos usados na composição das tarefas. Itens desativados permanecem nos vínculos já gravados.',
        'vazio' => 'Nenhum documento cadastrado.',
        'itens' => $contexto['tipos'],
        'entidade' => 'tipo',
    ]);
    geAdminCatalogoForm([
        'legenda' => 'Nome do documento',
        'placeholder' => 'Digite o nome do documento',
        'max' => 160,
        'criar' => '/api/gestao-expedicoes/admin/tipos-criar.php',
        'atualizar' => '/api/gestao-expedicoes/admin/tipos-atualizar.php',
        'desativar' => '/api/gestao-expedicoes/admin/tipos-desativar.php',
        'vinculo_categorias' => true,
        'categorias' => $contexto['categorias'],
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
        'titulo' => 'Sistemas',
        'descricao' => 'Catálogo de sistemas das regras. Outro permanece opção da interface, fora desta lista.',
        'vazio' => 'Nenhum sistema cadastrado.',
        'itens' => $contexto['meios'],
        'entidade' => 'meio',
    ]);
    geAdminCatalogoForm([
        'legenda' => 'Nome do sistema',
        'placeholder' => 'Digite o nome do sistema',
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
        'regras' => $contexto['regras'],
        'filas' => $contexto['filas'],
    ]);
    geAdminFormExpedicao($contexto['categorias'], true);
} elseif ($pagina === 'gestaoexpedicoescreate') {
    geAdminFormExpedicao($contexto['categorias'], true, true);
} elseif ($pagina === 'gestaoexpedicoesdetalhe') {
    if (is_array($contexto['detalhe'] ?? null)) {
        geAdminDetalheExpedicao($contexto['detalhe'], ProfileNormalizer::isElevated(ProfileNormalizer::normalize($perfisPagina)));
    } else {
        geAdminPlaceholder(false);
    }
} elseif ($pagina === 'gestaoexpedicoesregras') {
    geAdminRegrasLista([
        'categorias' => $contexto['categorias'],
        'categoriaId' => $contexto['categoriaId'],
        'regras' => $contexto['regras'],
    ]);
    geAdminRegrasForm($contexto['categorias'], $contexto['categoriaId']);
} elseif ($pagina === 'gestaoexpedicoesregrasetapas') {
    $tiposEtapa = $contexto['tiposEtapa'] !== [] ? $contexto['tiposEtapa'] : geAdminSomenteAtivos($contexto['tipos']);
    $catalogosEtapa = [
        'verbos' => geAdminSomenteAtivos($contexto['verbos']),
        'tipos' => $tiposEtapa,
        'destinos' => $contexto['destinos'],
        'meios' => $contexto['meios'],
        'titulares' => $contexto['titulares'],
    ];
    geAdminSequencia($contexto['regra'], $contexto['nomes'], $catalogosEtapa);
    geAdminAlocacao($contexto['regra'], $contexto['nomes'], $contexto['titulares']);
} else {
    geAdminPlaceholder($administrativa);
}

geAdminFechar();
