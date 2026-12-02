<?php
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/helpers/GestaoExpedicoesEstados.php';
require_once dirname(__DIR__, 3) . '/helpers/ClasseProcessualListagemHelper.php';
require_once dirname(__DIR__, 3) . '/helpers/GestaoExpedicoesTempoFila.php';

function geAdminH(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

/** @param list<array<string, mixed>> $etapas */
function geAdminEstadoAgrupadora(array $etapas, ?string $estadoConfigurado = null): string
{
    if ($estadoConfigurado !== null && trim($estadoConfigurado) !== '') {
        return GestaoExpedicoesEstados::rotuloInicialPai($estadoConfigurado);
    }
    if ($etapas === []) {
        return GestaoExpedicoesEstados::rotuloInicialPai('a_fazer');
    }
    foreach ($etapas as $etapa) {
        if ((string) ($etapa['estado_inicial'] ?? 'pendente') !== 'concluida') {
            return 'Pendente';
        }
    }

    return 'Concluída';
}

function geAdminRotuloEstado(string $estado): string
{
    return GestaoExpedicoesEstados::rotuloInicial($estado);
}

function geAdminClasseBadgeEstado(string $estado): string
{
    return [
        'concluida' => 'ge-badge--success',
        'em_andamento' => 'ge-badge--active',
        'pendente' => 'ge-badge--warning',
        'planejada' => 'ge-badge--warning',
        'a_fazer' => 'ge-badge--warning',
        'bloqueada' => 'ge-badge--muted',
        'cancelada' => 'ge-badge--muted',
    ][$estado] ?? 'ge-badge--muted';
}

function geAdminRotuloPrioridade(string $prioridade): string
{
    return [
        'baixo' => 'Baixa',
        'medio' => 'Média',
        'alto' => 'Alta',
        'urgente' => 'Urgente',
        'critico' => 'Crítica',
    ][$prioridade] ?? 'Média';
}

function geAdminRotuloArea(string $area): string
{
    return $area === 'gabinete' ? 'Gabinete' : 'Cartório';
}

/** @param array<string, string> $mapa */
function geAdminNome(array $mapa, mixed $id): string
{
    $chave = trim((string) $id);
    if ($chave === '') {
        return '—';
    }

    return $mapa[$chave] ?? 'Indisponível';
}

/**
 * @param list<array{id?:string,nome?:string,areas?:list<string>}> $titulares
 */
function geAdminOpcoesTitular(array $titulares, string $area, string $selecionado, ?string $rotuloSelecionado = null): void
{
    $area = $area === 'gabinete' ? 'gabinete' : 'cartorio';
    $viuSelecionado = false;
    echo '<option value="">Sem titular</option>';
    foreach ($titulares as $titular) {
        $id = (string) ($titular['id'] ?? '');
        if ($id === '') {
            continue;
        }
        $areas = is_array($titular['areas'] ?? null) ? $titular['areas'] : [];
        $areasAttr = geAdminH(implode(',', array_map('strval', $areas)));
        $compativel = $areas === [] || in_array($area, $areas, true);
        $rotulo = (string) ($titular['nome'] ?? $id);
        if (!$compativel) {
            $rotulo .= ' (outra área)';
        }
        if ($id === $selecionado) {
            $viuSelecionado = true;
        }
        echo '<option value="' . geAdminH($id) . '" data-areas="' . $areasAttr . '"'
            . ($id === $selecionado ? ' selected' : '') . '>'
            . geAdminH($rotulo) . '</option>';
    }
    if ($selecionado !== '' && !$viuSelecionado) {
        $rotuloAtual = $rotuloSelecionado !== null && $rotuloSelecionado !== ''
            ? $rotuloSelecionado . ' (titular atual, indisponível)'
            : 'Titular atual (indisponível)';
        echo '<option value="' . geAdminH($selecionado) . '" data-areas="' . geAdminH($area) . '" selected>'
            . geAdminH($rotuloAtual) . '</option>';
    }
}

function geAdminEmitirDrawer(string $html): void
{
    if (!empty($GLOBALS['geAdminPortalAtivo'])) {
        if (!isset($GLOBALS['geAdminPortalDrawers']) || !is_array($GLOBALS['geAdminPortalDrawers'])) {
            $GLOBALS['geAdminPortalDrawers'] = [];
        }
        $GLOBALS['geAdminPortalDrawers'][] = $html;
        return;
    }

    echo $html;
}

/**
 * @param array<string, string> $atalhos
 */
function geAdminAbrir(string $titulo, string $pagina, array $atalhos, string $csrf, ?string $erro): void
{
    $GLOBALS['geAdminPortalAtivo'] = true;
    $GLOBALS['geAdminPortalDrawers'] = [];
    $paginaOperacional = true;
    $cssPath = dirname(__DIR__, 4) . '/public/assets/css/modules/gestao-expedicoes/page.css';
    $cssVersion = @filemtime($cssPath) ?: time();
    ?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <title><?php echo geAdminH($titulo); ?></title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php include __DIR__ . '/../_internal_head_styles.php'; ?>
    <link rel="stylesheet" href="/assets/css/modules/gestao-expedicoes/page.css?v=<?php echo (int) $cssVersion; ?>">
    <?php if (!$paginaOperacional): ?><link rel="stylesheet" href="https://cdn-uicons.flaticon.com/3.0.0/uicons-regular-rounded/css/uicons-regular-rounded.css"><?php endif; ?>
    <?php include __DIR__ . '/../_toast_script.php'; ?>
</head>
<body class="page-internal ge-expedicoes-app<?php echo $paginaOperacional ? ' ge-expedicoes-operational' : ''; ?>">
<div class="spacing-top-page"></div>
<div class="header-page">
    <div class="location">
        <span class="all">Interno - Gestão de Expedições -</span>
        <span class="specific"><?php echo geAdminH($titulo); ?></span>
    </div>
    <h1 class="title-page"><?php echo geAdminH($titulo); ?></h1>
</div>
<div id="ge-admin" data-csrf="<?php echo geAdminH($csrf); ?>" data-page="<?php echo geAdminH($pagina); ?>"<?php echo $paginaOperacional ? ' class="ge-operational-root"' : ''; ?>>
    <?php if ($atalhos !== []): ?>
    <nav class="ge-subnav" aria-label="Páginas da Gestão de Expedições">
        <?php foreach ($atalhos as $destino => $rotulo): ?>
        <button type="button" class="btn <?php echo $destino === $pagina ? 'btn-primary ge-primary' : 'btn-secondary ge-secondary'; ?>" data-nav-href="/frame.php?page=<?php echo geAdminH($destino); ?>"<?php echo $destino === $pagina ? ' aria-current="page"' : ''; ?>><?php echo geAdminH($rotulo); ?></button>
        <?php endforeach; ?>
    </nav>
    <?php endif; ?>
<div class="ge-main">
    <?php
    if ($erro !== null && $erro !== '') {
        $erroJson = json_encode($erro, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE);
        echo '<script>document.addEventListener("DOMContentLoaded",function(){if(window.App&&window.App.Page&&typeof window.App.Page.notify==="function"){window.App.Page.notify("error","Erro",' . $erroJson . ');}else if(window.showToast){showToast({type:"error",title:"Erro",message:' . $erroJson . '});}});</script>';
    }
}

function geAdminFechar(): void
{
    $js = dirname(__DIR__, 4) . '/public/assets/js/internal/gestao-expedicoes-admin.js';
    $jsV = @filemtime($js) ?: time();
    $jsOp = dirname(__DIR__, 4) . '/public/assets/js/internal/gestao-expedicoes-operacao.js';
    $jsOpV = @filemtime($jsOp) ?: time();
    $drawersPortal = isset($GLOBALS['geAdminPortalDrawers']) && is_array($GLOBALS['geAdminPortalDrawers'])
        ? $GLOBALS['geAdminPortalDrawers']
        : [];
    $GLOBALS['geAdminPortalAtivo'] = false;
    $GLOBALS['geAdminPortalDrawers'] = [];
    ?>
</div>
</div>
<div id="ge-drawer-portal" class="ge-drawer-portal ge-operational-root" data-ge-drawer-portal="1"><?php
    foreach ($drawersPortal as $drawerHtml) {
        echo $drawerHtml;
    }
?></div>
<script src="/assets/js/internal/gestao-expedicoes-admin.js?v=<?php echo (int) $jsV; ?>"></script>
<script src="/assets/js/internal/gestao-expedicoes-operacao.js?v=<?php echo (int) $jsOpV; ?>"></script>
</body>
</html>
    <?php
}

function geAdminPlaceholder(bool $administrativa): void
{
    ?>
<main class="ge-page">
    <section class="ge-list">
        <div class="ge-empty">
            <p><?php echo $administrativa
                ? 'Manutenção dos catálogos e das regras de tarefas da Vara.'
                : 'Acompanhamento das expedições e das tarefas de Cartório e Gabinete.'; ?></p>
        </div>
    </section>
</main>
    <?php
}

/**
 * @param array{
 *   titulo:string,
 *   descricao:string,
 *   vazio:string,
 *   itens:list<array<string,mixed>>,
 *   entidade:string
 * } $config
 */
function geAdminCatalogoLista(array $config): void
{
    $itens = $config['itens'];
    $total = count($itens);
    $mostrarVinculos = ($config['entidade'] ?? '') === 'tipo';
    ?>
<main class="ge-page" aria-labelledby="ge-lista-titulo">
    <header class="ge-header">
        <div><h1 id="ge-lista-titulo"><?php echo geAdminH($config['titulo']); ?></h1><p><?php echo geAdminH($config['descricao']); ?></p></div>
        <button type="button" class="btn btn-primary ge-primary" id="ge-novo" data-ge-novo="1">Novo cadastro</button>
    </header>
    <section class="ge-list" aria-label="<?php echo geAdminH($config['titulo']); ?>">
    <p class="ge-count">Total: <?php echo (int) $total; ?></p>
    <?php if ($itens === []): ?>
    <div class="ge-empty">
        <h2><?php echo geAdminH($config['vazio']); ?></h2>
        <p>Cadastre o primeiro item para usar nas regras de tarefas.</p>
        <button type="button" class="btn btn-primary ge-primary" data-ge-novo="1">Novo cadastro</button>
    </div>
    <?php else: ?>
    <div class="ge-table-scroll" tabindex="0">
        <table class="ge-table">
            <thead><tr><th scope="col">Nome</th><?php if ($mostrarVinculos): ?><th class="ge-col-vinculos" scope="col">Tipos de expedição</th><?php endif; ?><th class="ge-col-ordem" scope="col">Ordem</th><th scope="col">Situação</th><th class="ge-actions-cell" scope="col"><span class="ge-visually-hidden">Ações</span></th></tr></thead>
            <tbody>
            <?php foreach ($itens as $item):
                $id = (string) ($item['id'] ?? '');
                $nome = (string) ($item['nome'] ?? '');
                $ativo = (int) ($item['ativo'] ?? 0) === 1;
                $categoriaIds = is_array($item['categoria_ids'] ?? null) ? $item['categoria_ids'] : [];
                $categoriaRotulos = is_array($item['categoria_rotulos'] ?? null) ? $item['categoria_rotulos'] : [];
                $vinculoRotulo = $categoriaRotulos === [] ? 'Todos os tipos' : implode(', ', $categoriaRotulos);
                $categoriaIdsJson = json_encode(array_values(array_map('strval', $categoriaIds)), JSON_UNESCAPED_UNICODE);
                ?>
            <tr data-ge-item="<?php echo geAdminH($id); ?>">
                <td><strong><?php echo geAdminH($nome); ?></strong></td>
                <?php if ($mostrarVinculos): ?>
                <td class="ge-col-vinculos"><?php if ($categoriaRotulos === []): ?><span class="ge-vinculo-todos">Todos os tipos</span><?php else: ?><?php echo geAdminH($vinculoRotulo); ?><?php endif; ?></td>
                <?php endif; ?>
                <td class="ge-col-ordem"><?php echo (int) ($item['ordem'] ?? 0); ?></td>
                <td><span class="ge-badge <?php echo $ativo ? 'ge-badge--success' : 'ge-badge--muted'; ?>"><?php echo $ativo ? 'Ativo' : 'Inativo'; ?></span></td>
                <td class="ge-actions-cell">
                    <div class="ge-table-actions">
                        <button type="button" class="btn btn-secondary-outline ge-row-link" data-ge-editar="1" data-ge-id="<?php echo geAdminH($id); ?>" data-ge-nome="<?php echo geAdminH($nome); ?>"<?php echo $mostrarVinculos ? ' data-ge-categoria-ids="' . geAdminH((string) $categoriaIdsJson) . '"' : ''; ?> title="Editar" aria-label="Editar">Editar</button>
                        <?php if ($ativo): ?>
                        <button type="button" class="btn btn-danger-outline ge-row-link ge-row-link--danger" data-ge-desativar="<?php echo geAdminH($id); ?>">Desativar</button>
                        <?php endif; ?>
                    </div>
                </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
    </section>
</main>
    <?php
}

/**
 * @param array{
 *   legenda:string,
 *   placeholder:string,
 *   max:int,
 *   criar:string,
 *   atualizar:string,
 *   desativar:string,
 *   vinculo_categorias?:bool,
 *   categorias?:list<array<string,mixed>>
 * } $config
 */
function geAdminCatalogoForm(array $config): void
{
    $comVinculo = !empty($config['vinculo_categorias']);
    $categorias = is_array($config['categorias'] ?? null) ? $config['categorias'] : [];
    ob_start();
    ?>
<dialog class="ge-drawer" id="ge-catalogo-drawer" aria-labelledby="ge-form-titulo" aria-modal="true" data-ge-drawer-portal-item="1">
    <form id="ge-form-catalogo" class="ge-drawer-form" data-ge-form="catalogo" data-ge-criar="<?php echo geAdminH($config['criar']); ?>" data-ge-atualizar="<?php echo geAdminH($config['atualizar']); ?>" data-ge-url-desativar="<?php echo geAdminH($config['desativar']); ?>"<?php echo $comVinculo ? ' data-ge-vinculo-categorias="1"' : ''; ?>>
        <header class="ge-drawer-header"><div><h2 id="ge-form-titulo">Cadastro</h2><p><?php echo geAdminH($config['legenda']); ?></p></div><button type="button" class="btn btn-secondary-outline ge-icon-button" data-ge-limpar="1" data-ge-close-drawer aria-label="Fechar painel">Fechar</button></header>
        <div class="ge-drawer-content">
        <input type="hidden" name="id" value="">
        <label class="ge-field" for="ge-nome"><span class="ge-field-label"><?php echo geAdminH($config['legenda']); ?> <span aria-hidden="true">*</span></span>
            <input type="text" id="ge-nome" name="nome" maxlength="<?php echo (int) $config['max']; ?>" required placeholder="<?php echo geAdminH($config['placeholder']); ?>">
        </label>
        <?php if ($comVinculo): ?>
        <fieldset class="ge-field" id="ge-vinculo-categorias" aria-labelledby="ge-vinculo-categorias-legenda">
            <legend id="ge-vinculo-categorias-legenda" class="ge-field-label">Tipos de expedição</legend>
            <p class="ge-field-help">Sem seleção, o documento aparece em todos os tipos. Marque um ou mais para restringir.</p>
            <?php if ($categorias === []): ?>
            <p class="ge-field-help">Cadastre tipos de expedição antes de vincular documentos.</p>
            <?php else: ?>
            <div class="ge-checkbox-list">
                <?php foreach ($categorias as $categoria):
                    if ((int) ($categoria['ativo'] ?? 0) !== 1) {
                        continue;
                    }
                    $categoriaItemId = (string) ($categoria['id'] ?? '');
                    ?>
                <label class="ge-checkbox">
                    <input type="checkbox" name="categoria_ids[]" value="<?php echo geAdminH($categoriaItemId); ?>">
                    <span><?php echo geAdminH((string) ($categoria['nome'] ?? '')); ?></span>
                </label>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </fieldset>
        <?php endif; ?>
        </div>
        <div class="ge-drawer-footer">
            <button type="button" class="btn btn-secondary ge-secondary" data-ge-limpar="1">Voltar</button>
            <button type="submit" class="btn btn-primary ge-primary" data-ge-salvar="1" disabled>Cadastrar</button>
        </div>
    </form>
</dialog>
    <?php
    geAdminEmitirDrawer((string) ob_get_clean());
}

/**
 * @param array{
 *   categorias:list<array<string,mixed>>,
 *   categoriaId:string,
 *   regras:list<array<string,mixed>>
 * } $config
 */
function geAdminRegrasLista(array $config): void
{
    $categoriaId = $config['categoriaId'];
    $regras = $config['regras'];
    ?>
<main class="ge-page" aria-labelledby="ge-regras-titulo">
    <header class="ge-header">
        <div><h1 id="ge-regras-titulo">Regras de tarefas</h1><p>Cada tipo de expedição tem regras que materializam as tarefas.</p></div>
        <button type="button" class="btn btn-primary ge-primary" data-ge-novo="1">Nova regra</button>
    </header>
    <section class="ge-filter-panel">
        <form class="ge-filters ge-filters--single" onsubmit="return false;">
            <label for="ge-filtro-categoria">Tipo de expedição
                <select id="ge-filtro-categoria" data-ge-filtro-categoria="1">
                    <option value="">Selecione o tipo de expedição</option>
                    <?php foreach ($config['categorias'] as $categoria):
                        $id = (string) ($categoria['id'] ?? '');
                        ?>
                    <option value="<?php echo geAdminH($id); ?>"<?php echo $id === $categoriaId ? ' selected' : ''; ?>><?php echo geAdminH((string) ($categoria['nome'] ?? '')); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        </form>
    </section>
    <section class="ge-list">
    <?php if ($regras !== []): ?>
    <p class="ge-count">Total: <?php echo count($regras); ?></p>
    <?php endif; ?>
    <?php if ($config['categorias'] === []): ?>
    <div class="ge-empty"><h2>Nenhum tipo de expedição ativo</h2><p>As regras usam categorias já cadastradas.</p></div>
    <?php elseif ($categoriaId === ''): ?>
    <div class="ge-empty"><h2>Selecione o tipo de expedição</h2><p>A listagem aparece depois da escolha do tipo.</p></div>
    <?php elseif ($regras === []): ?>
    <div class="ge-empty"><h2>Nenhuma regra para este tipo</h2><p>Cadastre a primeira regra para este tipo de expedição.</p></div>
    <?php else: ?>
    <div class="ge-table-scroll" tabindex="0">
        <table class="ge-table">
            <thead><tr><th scope="col">Nome</th><th scope="col">Estrutura</th><th scope="col">Etapa inicial</th><th class="ge-col-ordem" scope="col">Etapas</th><th scope="col">Situação</th><th class="ge-actions-cell" scope="col"><span class="ge-visually-hidden">Ações</span></th></tr></thead>
            <tbody>
            <?php foreach ($regras as $regra):
                $id = (string) ($regra['id'] ?? '');
                $nome = (string) ($regra['nome'] ?? '');
                $estrutura = (string) ($regra['estrutura'] ?? 'plana');
                $titulo = (string) ($regra['titulo_tarefa_principal'] ?? '');
                $estadoInicialPai = GestaoExpedicoesEstados::normalizarInicialPai($regra['estado_inicial_tarefa_principal'] ?? null);
                $ativo = (int) ($regra['ativo'] ?? 0) === 1;
                $etapas = is_array($regra['etapas'] ?? null) ? $regra['etapas'] : [];
                ?>
            <tr>
                <td><strong><?php echo geAdminH($nome); ?></strong></td>
                <td><?php echo $estrutura === 'hierarquica' ? 'Hierarquia' : 'Lista plana'; ?></td>
                <td><span class="ge-badge <?php echo geAdminH(geAdminClasseBadgeEstado($estadoInicialPai)); ?>"><?php echo geAdminH(GestaoExpedicoesEstados::rotuloInicialPai($estadoInicialPai)); ?></span></td>
                <td class="ge-col-ordem"><?php echo count($etapas); ?></td>
                <td><span class="ge-badge <?php echo $ativo ? 'ge-badge--success' : 'ge-badge--muted'; ?>"><?php echo $ativo ? 'Ativa' : 'Inativa'; ?></span></td>
                <td class="ge-actions-cell">
                    <div class="ge-table-actions">
                        <button type="button" class="btn btn-secondary-outline ge-row-link" data-ge-editar-regra="1" data-ge-id="<?php echo geAdminH($id); ?>" data-ge-categoria-id="<?php echo geAdminH((string) ($regra['categoria_id'] ?? $categoriaId)); ?>" data-ge-nome="<?php echo geAdminH($nome); ?>" data-ge-estrutura="<?php echo geAdminH($estrutura); ?>" data-ge-titulo="<?php echo geAdminH($titulo); ?>" data-ge-estado-inicial="<?php echo geAdminH($estadoInicialPai); ?>" data-ge-etapas-count="<?php echo count($etapas); ?>" data-ge-ativo="<?php echo $ativo ? '1' : '0'; ?>" title="Editar" aria-label="Editar">Editar</button>
                        <button type="button" class="btn btn-secondary-outline ge-row-link" data-nav-href="/frame.php?page=gestaoexpedicoesregrasetapas&amp;regra_id=<?php echo geAdminH($id); ?>">Etapas</button>
                        <?php if ($ativo): ?>
                        <button type="button" class="btn btn-danger-outline ge-row-link ge-row-link--danger" data-ge-desativar-regra="<?php echo geAdminH($id); ?>">Desativar</button>
                        <?php endif; ?>
                    </div>
                </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
    </section>
</main>
    <?php
}

/** @param list<array<string,mixed>> $categorias */
function geAdminRegrasForm(array $categorias, string $categoriaId): void
{
    ob_start();
    ?>
<dialog class="ge-drawer" id="ge-regra-drawer" aria-labelledby="ge-form-regra-titulo" aria-modal="true" data-ge-drawer-portal-item="1">
    <form id="ge-form-regra" class="ge-drawer-form" data-ge-form="regra" data-ge-criar="/api/gestao-expedicoes/admin/regras-criar.php" data-ge-atualizar="/api/gestao-expedicoes/admin/regras-atualizar.php" data-ge-url-desativar="/api/gestao-expedicoes/admin/regras-desativar.php">
        <header class="ge-drawer-header"><div><h2 id="ge-form-regra-titulo">Cadastro da regra</h2><p>Defina o tipo, a estrutura e o nome da regra.</p></div><button type="button" class="btn btn-secondary-outline ge-icon-button" data-ge-limpar="1" data-ge-close-drawer aria-label="Fechar painel">Fechar</button></header>
        <div class="ge-drawer-content">
        <input type="hidden" name="id" value="">
        <label class="ge-field" for="ge-regra-categoria"><span class="ge-field-label">Tipo de expedição <span aria-hidden="true">*</span></span>
            <select id="ge-regra-categoria" name="categoria_id" required>
                <option value="">Selecione o tipo de expedição</option>
                <?php foreach ($categorias as $categoria):
                    $id = (string) ($categoria['id'] ?? '');
                    ?>
                <option value="<?php echo geAdminH($id); ?>"<?php echo $id === $categoriaId ? ' selected' : ''; ?>><?php echo geAdminH((string) ($categoria['nome'] ?? '')); ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="ge-field" for="ge-regra-nome"><span class="ge-field-label">Nome <span aria-hidden="true">*</span></span>
            <input type="text" id="ge-regra-nome" name="nome" maxlength="160" required placeholder="Digite o nome da regra">
        </label>
        <fieldset class="ge-priority">
            <legend>Estrutura <span aria-hidden="true">*</span></legend>
            <div class="ge-priority-options">
            <label for="ge-estrutura-plana"><input type="radio" name="estrutura" id="ge-estrutura-plana" value="plana" required><span>Lista plana</span></label>
            <label for="ge-estrutura-hierarquica"><input type="radio" name="estrutura" id="ge-estrutura-hierarquica" value="hierarquica"><span>Hierarquia</span></label>
            </div>
        </fieldset>
        <div id="ge-regra-titulo-bloco" class="display-none">
            <label class="ge-field" for="ge-regra-titulo"><span class="ge-field-label">Título da tarefa agrupadora <span aria-hidden="true">*</span></span>
                <input type="text" id="ge-regra-titulo" name="titulo_tarefa_principal" maxlength="255" placeholder="Digite o título da tarefa agrupadora">
            </label>
            <label class="ge-field" for="ge-regra-estado-inicial"><span class="ge-field-label">Etapa inicial da tarefa agrupadora <span aria-hidden="true">*</span></span>
                <select id="ge-regra-estado-inicial" name="estado_inicial_tarefa_principal">
                    <?php foreach (GestaoExpedicoesEstados::INICIAIS as $valorEstado => $rotuloEstado): ?>
                    <option value="<?php echo geAdminH($valorEstado); ?>"<?php echo $valorEstado === 'a_fazer' ? ' selected' : ''; ?>><?php echo geAdminH($rotuloEstado); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        </div>
        <label class="ge-field" for="ge-regra-ativo"><span class="ge-field-label">Situação <span aria-hidden="true">*</span></span>
            <select id="ge-regra-ativo" name="ativo" required>
                <option value="0" selected>Inativa</option>
                <option value="1">Ativa</option>
            </select>
        </label>
        </div>
        <div class="ge-drawer-footer">
            <button type="button" class="btn btn-secondary ge-secondary" data-ge-limpar="1">Voltar</button>
            <button type="submit" class="btn btn-primary ge-primary" disabled>Cadastrar</button>
        </div>
    </form>
</dialog>
    <?php
    geAdminEmitirDrawer((string) ob_get_clean());
}

/**
 * @param array<string, mixed>|null $regra
 * @param array<string, string> $nomes
 * @param array{verbos:list<array<string,mixed>>,tipos:list<array<string,mixed>>,destinos:list<array<string,mixed>>,meios:list<array<string,mixed>>,titulares:list<array<string,mixed>>} $catalogos
 */
function geAdminSequencia(?array $regra, array $nomes, array $catalogos): void
{
    ?>
<main class="ge-page" aria-labelledby="ge-sequencia-titulo" data-ge-sequencia="1">
    <header class="ge-header">
        <div><h1 id="ge-sequencia-titulo">Etapas da regra</h1><p><?php echo $regra === null ? 'Abra uma regra pela listagem.' : geAdminH((string) ($regra['nome'] ?? '')); ?></p></div>
        <?php if ($regra !== null): ?>
        <div class="ge-header-actions">
            <button type="button" class="btn btn-secondary ge-secondary" data-nav-href="/frame.php?page=gestaoexpedicoesregras">Voltar</button>
            <button type="button" class="btn btn-primary ge-primary" data-ge-open-etapa>Nova etapa</button>
        </div>
        <?php endif; ?>
    </header>
    <?php if ($regra === null): ?>
    <section class="ge-list">
        <div class="ge-empty">
            <h2>Nenhuma regra selecionada</h2>
            <p>Abra uma regra pela listagem para definir a sequência.</p>
            <button type="button" class="btn btn-secondary ge-secondary" data-nav-href="/frame.php?page=gestaoexpedicoesregras">Voltar</button>
        </div>
    </section>
    <?php else:
        $estrutura = (string) ($regra['estrutura'] ?? 'plana');
        $estadoInicialPai = GestaoExpedicoesEstados::normalizarInicialPai($regra['estado_inicial_tarefa_principal'] ?? null);
        $etapas = is_array($regra['etapas'] ?? null) ? $regra['etapas'] : [];
        $hierarquica = $estrutura === 'hierarquica';
        ?>
    <section class="ge-filter-panel ge-section-panel" aria-label="Modo da sequência">
        <form id="ge-form-estrutura" data-ge-form="estrutura" data-ge-atualizar="/api/gestao-expedicoes/admin/regras-atualizar.php">
            <input type="hidden" name="id" value="<?php echo geAdminH((string) $regra['id']); ?>">
            <input type="hidden" name="nome" value="<?php echo geAdminH((string) $regra['nome']); ?>">
            <input type="hidden" name="ativo" value="<?php echo (int) ($regra['ativo'] ?? 0) === 1 ? '1' : '0'; ?>">
            <fieldset class="ge-priority ge-priority--inline">
                <legend>Modo da sequência</legend>
                <div class="ge-priority-options">
                    <label for="ge-modo-plana">
                        <input type="radio" name="estrutura" id="ge-modo-plana" value="plana"<?php echo $hierarquica ? '' : ' checked'; ?>>
                        <span>Lista plana de tarefas executáveis</span>
                    </label>
                    <label for="ge-modo-hierarquica">
                        <input type="radio" name="estrutura" id="ge-modo-hierarquica" value="hierarquica"<?php echo $hierarquica ? ' checked' : ''; ?>>
                        <span>Hierarquia com uma tarefa agrupadora</span>
                    </label>
                </div>
            </fieldset>
            <div id="ge-modo-titulo-bloco" class="<?php echo $hierarquica ? '' : 'display-none'; ?>">
                <label class="ge-field" for="ge-modo-titulo">
                    <span class="ge-field-label">Título da tarefa agrupadora <span aria-hidden="true">*</span></span>
                    <input type="text" id="ge-modo-titulo" name="titulo_tarefa_principal" maxlength="255" value="<?php echo geAdminH((string) ($regra['titulo_tarefa_principal'] ?? '')); ?>" placeholder="Digite o título da tarefa agrupadora">
                    <small>Obrigatório na hierarquia.</small>
                </label>
            </div>
            <div class="ge-panel-actions">
                <button type="submit" class="btn btn-primary ge-primary">Salvar modo</button>
            </div>
        </form>
    </section>
        <?php if ($hierarquica): ?>
    <section id="ge-agrupadora" class="ge-summary-card" role="group" aria-label="Tarefa agrupadora, sem execução independente">
        <div class="ge-meta-grid">
            <div class="ge-meta-item">
                <span class="ge-meta-label">Tarefa agrupadora</span>
                <span class="ge-meta-value"><?php echo geAdminH((string) ($regra['titulo_tarefa_principal'] ?? '')); ?></span>
            </div>
            <div class="ge-meta-item">
                <label class="ge-field" for="ge-agrupadora-estado-inicial">
                    <span class="ge-field-label">Estado inicial</span>
                    <select id="ge-agrupadora-estado-inicial" class="width-300 height-md" name="estado_inicial_tarefa_principal" form="ge-form-estrutura" required>
                        <?php foreach (GestaoExpedicoesEstados::INICIAIS as $valorEstado => $rotuloEstado): ?>
                        <option value="<?php echo geAdminH($valorEstado); ?>"<?php echo $valorEstado === $estadoInicialPai ? ' selected' : ''; ?>><?php echo geAdminH($rotuloEstado); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <small>Use «Salvar modo» acima para gravar.</small>
            </div>
            <div class="ge-meta-item">
                <span class="ge-meta-label">Execução</span>
                <span class="ge-meta-value">Sem execução independente.</span>
            </div>
        </div>
    </section>
        <?php endif; ?>
    <section id="ge-etapas" class="ge-list" data-ge-regra="<?php echo geAdminH((string) $regra['id']); ?>" data-ge-modo="<?php echo geAdminH($estrutura); ?>" data-ge-reordenar="/api/gestao-expedicoes/admin/etapas-reordenar.php" data-ge-excluir="/api/gestao-expedicoes/admin/etapas-excluir.php">
        <header class="ge-section-head">
            <div>
                <h2><?php echo $hierarquica ? 'Subtarefas executáveis' : 'Tarefas executáveis'; ?></h2>
            </div>
            <span class="ge-section-count">Total: <?php echo count($etapas); ?></span>
        </header>
        <?php if ($etapas === []): ?>
        <div class="ge-empty">
            <p>Nenhuma tarefa executável nesta regra.</p>
        </div>
        <?php else: ?>
        <div class="ge-table-scroll" tabindex="0">
            <table class="ge-table">
                <thead>
                    <tr>
                        <th class="ge-col-ordem" scope="col">Ordem</th>
                        <th scope="col">Tarefa</th>
                        <th scope="col">Estado inicial</th>
                        <th scope="col">Prioridade mínima</th>
                        <th scope="col">Área</th>
                        <th scope="col">Titular da etapa</th>
                        <th class="ge-actions-cell" scope="col"><span class="ge-visually-hidden">Ações</span></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($etapas as $indice => $etapa):
                    $etapaId = (string) ($etapa['id'] ?? '');
                    $estadoInicial = (string) ($etapa['estado_inicial'] ?? 'pendente');
                    $etapaEmUso = (bool) ($etapa['em_uso'] ?? false);
                    ?>
                <tr data-ge-etapa="<?php echo geAdminH($etapaId); ?>">
                    <td class="ge-col-ordem"><?php echo (int) ($etapa['ordem'] ?? ($indice + 1)); ?></td>
                    <td class="ge-task-cell"><strong><?php echo geAdminH(geAdminNome($nomes, $etapa['verbo_id'] ?? '') . ' — ' . geAdminNome($nomes, $etapa['tipo_tarefa_id'] ?? '')); ?></strong></td>
                    <td><span class="ge-badge <?php echo geAdminH(geAdminClasseBadgeEstado($estadoInicial)); ?>"><?php echo geAdminH(geAdminRotuloEstado($estadoInicial)); ?></span></td>
                    <td><?php echo geAdminH(geAdminRotuloPrioridade((string) ($etapa['prioridade_minima'] ?? 'medio'))); ?></td>
                    <td><?php echo geAdminH(geAdminRotuloArea((string) ($etapa['area'] ?? 'cartorio'))); ?></td>
                    <td><?php echo geAdminH(geAdminNome($nomes, $etapa['responsavel_id'] ?? '')); ?></td>
                    <td class="ge-actions-cell">
                        <div class="ge-table-actions">
                            <button type="button" class="btn btn-secondary-outline ge-row-link" data-ge-mover="subir"<?php echo $indice === 0 ? ' disabled' : ''; ?>>Subir</button>
                            <button type="button" class="btn btn-secondary-outline ge-row-link" data-ge-mover="descer"<?php echo $indice === count($etapas) - 1 ? ' disabled' : ''; ?>>Descer</button>
                            <button type="button" class="btn btn-danger-outline ge-row-link ge-row-link--danger" data-ge-remover="<?php echo geAdminH($etapaId); ?>"<?php echo $etapaEmUso ? ' disabled title="Esta etapa já gerou tarefas em expedições e não pode ser removida."' : ''; ?>>Remover</button>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
    <?php endif; ?>
</main>
    <?php if ($regra !== null):
        ob_start();
        ?>
<dialog class="ge-drawer" id="ge-etapa-drawer" aria-labelledby="ge-form-etapa-titulo" aria-modal="true" data-ge-drawer-portal-item="1">
    <form id="ge-form-etapa" class="ge-drawer-form" data-ge-form="etapa" data-ge-criar="/api/gestao-expedicoes/admin/etapas-criar.php">
        <header class="ge-drawer-header"><div><h2 id="ge-form-etapa-titulo">Nova etapa</h2><p>Ação, documento, destino e sistema da tarefa executável.</p></div><button type="button" class="btn btn-secondary-outline ge-icon-button" data-ge-close-drawer aria-label="Fechar painel">Fechar</button></header>
        <div class="ge-drawer-content">
        <input type="hidden" name="regra_id" value="<?php echo geAdminH((string) $regra['id']); ?>">
        <div class="ge-drawer-grid">
            <?php
            $selects = [
                ['verbo_id', 'Ação', $catalogos['verbos'], true],
                ['tipo_tarefa_id', 'Documento', $catalogos['tipos'], true],
                ['destino_id', 'Destino', $catalogos['destinos'], false],
                ['meio_id', 'Sistema', $catalogos['meios'], true],
            ];
            foreach ($selects as [$nomeCampo, $rotulo, $opcoes, $obrigatorio]): ?>
            <label class="ge-field" for="ge-etapa-<?php echo geAdminH($nomeCampo); ?>">
                <span class="ge-field-label"><?php echo geAdminH($rotulo); ?><?php echo $obrigatorio ? ' <span aria-hidden="true">*</span>' : ''; ?></span>
                <select id="ge-etapa-<?php echo geAdminH($nomeCampo); ?>" name="<?php echo geAdminH($nomeCampo); ?>"<?php echo $obrigatorio ? ' required' : ''; ?>>
                    <option value="">Selecione</option>
                    <?php foreach ($opcoes as $opcao): ?>
                    <option value="<?php echo geAdminH((string) ($opcao['id'] ?? '')); ?>"><?php echo geAdminH((string) ($opcao['nome'] ?? '')); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <?php endforeach; ?>
        </div>
        <div class="ge-drawer-grid">
            <label class="ge-field" for="ge-etapa-estado">
                <span class="ge-field-label">Estado inicial <span aria-hidden="true">*</span></span>
                <select id="ge-etapa-estado" name="estado_inicial" required>
                    <?php foreach (GestaoExpedicoesEstados::INICIAIS as $valorEstado => $rotuloEstado): ?>
                    <option value="<?php echo geAdminH($valorEstado); ?>"<?php echo $valorEstado === 'pendente' ? ' selected' : ''; ?>><?php echo geAdminH($rotuloEstado); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="ge-field" for="ge-etapa-prioridade">
                <span class="ge-field-label">Prioridade mínima <span aria-hidden="true">*</span></span>
                <select id="ge-etapa-prioridade" name="prioridade_minima" required>
                    <option value="baixo">Baixa</option>
                    <option value="medio" selected>Média</option>
                    <option value="alto">Alta</option>
                    <option value="urgente">Urgente</option>
                    <option value="critico">Crítica</option>
                </select>
            </label>
            <label class="ge-field" for="ge-etapa-area">
                <span class="ge-field-label">Área <span aria-hidden="true">*</span></span>
                <select id="ge-etapa-area" name="area" required>
                    <option value="cartorio" selected>Cartório</option>
                    <option value="gabinete">Gabinete</option>
                </select>
            </label>
            <label class="ge-field" for="ge-etapa-prazo">
                <span class="ge-field-label">Prazo em dias corridos</span>
                <input type="number" id="ge-etapa-prazo" name="prazo_dias" min="1" step="1" placeholder="Opcional">
            </label>
        </div>
        <label class="ge-field" for="ge-etapa-titular">
            <span class="ge-field-label">Titular da etapa</span>
            <select id="ge-etapa-titular" name="responsavel_id" data-ge-titular-area="ge-etapa-area">
                <?php geAdminOpcoesTitular($catalogos['titulares'] ?? [], 'cartorio', ''); ?>
            </select>
        </label>
        </div>
        <div class="ge-drawer-footer">
            <button type="button" class="btn btn-secondary ge-secondary" data-ge-close-drawer>Voltar</button>
            <button type="submit" class="btn btn-primary ge-primary">Incluir tarefa</button>
        </div>
    </form>
</dialog>
        <?php
        geAdminEmitirDrawer((string) ob_get_clean());
    endif; ?>
    <?php
}

/**
 * @param array<string, mixed>|null $regra
 * @param array<string, string> $nomes
 * @param list<array<string,mixed>> $titulares
 */
function geAdminAlocacao(?array $regra, array $nomes, array $titulares): void
{
    $etapas = is_array($regra) && is_array($regra['etapas'] ?? null) ? $regra['etapas'] : [];
    ?>
<section id="ge-alocacao" class="ge-list ge-alocacao-section" aria-labelledby="ge-alocacao-titulo">
    <header class="ge-section-head">
        <div>
            <h2 id="ge-alocacao-titulo">Titulares e prazos</h2>
            <p>O titular vale para as próximas tarefas desta regra. Expedições já criadas mantêm o responsável gravado na tarefa.</p>
        </div>
    </header>
    <?php if ($regra === null): ?>
    <div class="ge-empty">
        <p>Abra uma regra pela listagem para configurar o titular e a duração.</p>
    </div>
    <?php elseif ($etapas === []): ?>
    <div class="ge-empty">
        <p>Nenhuma tarefa executável para configurar.</p>
    </div>
    <?php else: ?>
        <?php foreach ($etapas as $etapa):
            $etapaId = (string) ($etapa['id'] ?? '');
            $prazo = $etapa['prazo_dias'] ?? null;
            $titularAtual = (string) ($etapa['responsavel_id'] ?? '');
            $areaEtapa = (string) ($etapa['area'] ?? 'cartorio');
            ?>
        <form class="ge-alocacao-row" data-ge-form="alocacao" data-ge-alocacao="/api/gestao-expedicoes/admin/etapas-alocacao.php" data-ge-prazo="/api/gestao-expedicoes/admin/etapas-prazo.php">
            <input type="hidden" name="etapa_id" value="<?php echo geAdminH($etapaId); ?>">
            <div class="ge-alocacao-task">
                <span class="ge-meta-label">Tarefa executável</span>
                <span class="ge-meta-value"><?php echo (int) ($etapa['ordem'] ?? 0); ?>. <?php echo geAdminH(geAdminNome($nomes, $etapa['verbo_id'] ?? '') . ' — ' . geAdminNome($nomes, $etapa['tipo_tarefa_id'] ?? '')); ?></span>
            </div>
            <label class="ge-field" for="ge-alocacao-<?php echo geAdminH($etapaId); ?>">Titular da etapa
                <select id="ge-alocacao-<?php echo geAdminH($etapaId); ?>" name="responsavel_id">
                    <?php geAdminOpcoesTitular($titulares, $areaEtapa, $titularAtual, geAdminNome($nomes, $titularAtual)); ?>
                </select>
            </label>
            <label class="ge-field" for="ge-prazo-<?php echo geAdminH($etapaId); ?>">Duração em dias corridos
                <input type="number" id="ge-prazo-<?php echo geAdminH($etapaId); ?>" name="prazo_dias" min="1" step="1" placeholder="Sem prazo" value="<?php echo $prazo === null || $prazo === '' ? '' : (int) $prazo; ?>">
            </label>
            <button type="submit" class="btn btn-primary ge-primary">Salvar</button>
        </form>
        <?php endforeach; ?>
    <?php endif; ?>
</section>
    <?php
}

/**
 * @param array{
 *   itens:list<array<string,mixed>>,
 *   total:int,
 *   paginaAtual:int,
 *   paginas:int,
 *   filtros:array{situacao:string,processo:string,categoria_id:string,regra_id:string,vencimento:string},
 *   categorias:list<array<string,mixed>>,
 *   regras:list<array<string,mixed>>,
 *   filas:list<array<string,mixed>>
 * } $config
 */
function geAdminListaExpedicoes(array $config): void
{
    $filtros = $config['filtros'] + [
        'situacao' => '',
        'processo' => '',
        'categoria_id' => '',
        'regra_id' => '',
        'vencimento' => '',
    ];
    $regrasFiltro = is_array($config['regras'] ?? null) ? $config['regras'] : [];
    $filas = is_array($config['filas'] ?? null) ? $config['filas'] : [];
    $query = static function (array $extra) use ($filtros): string {
        $params = array_merge(['page' => 'gestaoexpedicoes'], $filtros, $extra);

        return geAdminH(http_build_query(array_filter($params, static fn ($v) => $v !== '' && $v !== null)));
    };
    ?>
<main class="ge-page" aria-labelledby="ge-expedicoes-titulo">
    <header class="ge-header">
        <div><h1 id="ge-expedicoes-titulo">Gestão de Expedições</h1><p>Acompanhe e execute as expedições de atos e comunicações do TJBA.</p></div>
        <button type="button" class="btn btn-primary ge-primary" id="ge-open-create">Nova expedição</button>
    </header>
    <?php if ($filas !== []): ?>
    <section class="ge-queues" aria-label="Carga por regra de tarefa">
        <h2>Filas por regra</h2>
        <p>Os totais usam a regra da tarefa, sem escolher um usuário. O titular vigente aparece só como referência.</p>
        <div class="ge-queue-grid">
            <?php foreach ($filas as $fila):
                $regraFilaId = (string) ($fila['regra_id'] ?? '');
                $titularesFila = is_array($fila['titulares'] ?? null) ? $fila['titulares'] : [];
                ?>
            <article class="ge-queue-card">
                <h3><?php echo geAdminH((string) ($fila['regra_nome'] ?? '')); ?></h3>
                <p><?php echo $titularesFila === [] ? 'Sem titular vigente' : geAdminH(implode(', ', array_map('strval', $titularesFila))); ?></p>
                <dl>
                    <div><dt>Em andamento</dt><dd><?php echo (int) ($fila['processos_andamento'] ?? 0); ?></dd></div>
                    <div><dt>Prazo vencido</dt><dd><?php echo (int) ($fila['processos_vencidos'] ?? 0); ?></dd></div>
                </dl>
                <?php if ($regraFilaId !== ''): ?>
                <button type="button" class="btn btn-secondary ge-secondary" data-nav-href="/frame.php?<?php echo $query(['regra_id' => $regraFilaId, 'page_number' => 1]); ?>">Ver processos da regra</button>
                <?php endif; ?>
            </article>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>
    <section class="ge-filter-panel" aria-label="Filtros de expedições">
    <form class="ge-filters" method="get" action="/frame.php" data-ge-filtros-operacao="1">
        <input type="hidden" name="page" value="gestaoexpedicoes">
        <label for="ge-filtro-situacao">Situação
            <select id="ge-filtro-situacao" name="situacao">
                <option value="abertas"<?php echo $filtros['situacao'] === 'abertas' ? ' selected' : ''; ?>>Em aberto</option>
                <option value=""<?php echo $filtros['situacao'] === '' ? ' selected' : ''; ?>>Todas</option>
                <?php foreach (GestaoExpedicoesEstados::SITUACOES as $valor => $rotulo): ?>
                <option value="<?php echo geAdminH($valor); ?>"<?php echo $filtros['situacao'] === $valor ? ' selected' : ''; ?>><?php echo geAdminH($rotulo); ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label for="ge-filtro-processo">Processo
            <input type="search" id="ge-filtro-processo" name="processo" value="<?php echo geAdminH($filtros['processo']); ?>" placeholder="Buscar por nº do processo">
        </label>
        <label for="ge-filtro-tipo">Tipo
            <select id="ge-filtro-tipo" name="categoria_id">
                <option value="">Todos</option>
                <?php foreach ($config['categorias'] as $categoria): ?>
                <option value="<?php echo geAdminH((string) ($categoria['id'] ?? '')); ?>"<?php echo (string) ($categoria['id'] ?? '') === $filtros['categoria_id'] ? ' selected' : ''; ?>><?php echo geAdminH((string) ($categoria['nome'] ?? '')); ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label for="ge-filtro-regra">Regra
            <select id="ge-filtro-regra" name="regra_id">
                <option value="">Todas</option>
                <?php foreach ($regrasFiltro as $regraFiltro):
                    $regraFiltroId = (string) ($regraFiltro['id'] ?? '');
                    ?>
                <option value="<?php echo geAdminH($regraFiltroId); ?>"<?php echo $regraFiltroId === $filtros['regra_id'] ? ' selected' : ''; ?>><?php echo geAdminH((string) ($regraFiltro['nome'] ?? '')); ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label for="ge-filtro-vencimento">Vencimento até
            <input type="date" id="ge-filtro-vencimento" name="vencimento" value="<?php echo geAdminH($filtros['vencimento']); ?>">
        </label>
        <button type="submit" class="btn btn-secondary-outline ge-filter-submit">Filtrar</button>
    </form>
    </section>
    <section class="ge-list">
    <p class="ge-count" aria-live="polite">Total: <?php echo (int) $config['total']; ?></p>
    <?php if ($config['itens'] === []): ?>
    <div class="ge-empty">
        <h2>Nenhuma expedição encontrada</h2>
        <p><?php echo ($filtros['situacao'] !== '' || $filtros['processo'] !== '' || $filtros['categoria_id'] !== '' || $filtros['regra_id'] !== '' || $filtros['vencimento'] !== '')
                ? 'Nenhuma expedição corresponde aos filtros.'
                : 'Nenhuma expedição cadastrada para os processos da sua lotação.'; ?></p>
        <button type="button" class="btn btn-primary ge-primary" id="ge-empty-create">Nova expedição</button>
    </div>
    <?php else: ?>
    <div class="ge-table-scroll" tabindex="0" aria-label="Tabela de expedições. Use a rolagem horizontal para ver todas as colunas.">
        <table class="ge-table ge-table--operacional">
        <thead><tr><th class="ge-col-icon" scope="col">Prioridade</th><th scope="col">Processo</th><th scope="col">Etapa</th><th scope="col">Tipo</th><th scope="col">Subtarefas</th><th scope="col">Usuário</th><th scope="col">Tempo na fila</th><th class="ge-actions-cell" scope="col"><span class="ge-visually-hidden">Ações</span></th></tr></thead>
        <tbody>
        <?php foreach ($config['itens'] as $item):
            $id = (string) ($item['id'] ?? '');
            $situacao = (string) ($item['situacao'] ?? '');
            $rotuloSituacao = GestaoExpedicoesEstados::rotuloSituacao($situacao);
            $statusEtapa = (string) ($item['etapa_status'] ?? '');
            $statusIcon = GestaoExpedicoesEstados::statusIconeListagem($situacao, $statusEtapa);
            $priorityIcon = ['baixo' => 'priority-leve.png', 'medio' => 'priority-media.png', 'alto' => 'priority-alta.png', 'urgente' => 'priority-urgente.png', 'critico' => 'priority-critico.png'][(string) ($item['prioridade'] ?? 'medio')] ?? 'priority-media.png';
            $etapasTotal = (int) ($item['etapas_total'] ?? 0);
            $etapasConcluidas = (int) ($item['etapas_concluidas'] ?? 0);
            $percentual = $etapasTotal > 0 ? min(100, (int) round(($etapasConcluidas / $etapasTotal) * 100)) : 0;
            $responsavel = trim((string) ($item['responsavel_nome'] ?? ''));
            $responsavelExibicao = $responsavel === '' ? '' : GestaoExpedicoesNomeExibicao::curto($responsavel);
            $partesNome = $responsavelExibicao === '' ? [] : (preg_split('/\s+/u', $responsavelExibicao, -1, PREG_SPLIT_NO_EMPTY) ?: []);
            $iniciais = $partesNome === []
                ? '—'
                : mb_strtoupper(mb_substr($partesNome[0], 0, 1, 'UTF-8') . (count($partesNome) > 1 ? mb_substr($partesNome[count($partesNome) - 1], 0, 1, 'UTF-8') : ''), 'UTF-8');
            $referenciaFila = trim((string) ($item['fila_desde'] ?? ''));
            if ($referenciaFila === '') {
                $referenciaFila = trim((string) ($item['iniciada_em'] ?? ''));
            }
            if ($referenciaFila === '') {
                $referenciaFila = trim((string) ($item['created_at'] ?? ''));
            }
            $tempoFila = GestaoExpedicoesEstados::isSituacaoAberta($situacao)
                ? GestaoExpedicoesTempoFila::desde($referenciaFila !== '' ? $referenciaFila : null)
                : '—';
            $etapa = trim((string) ($item['etapa_atual'] ?? '')) ?: ($situacao === 'concluida' ? 'Expedição concluída' : ($situacao === 'cancelada' ? 'Expedição cancelada' : 'Sem etapa ativa'));
            $classeRaw = (string) ($item['classe_nome'] ?? '');
            $classeTxt = ClasseProcessualListagemHelper::textoListagem($classeRaw);
            $classeDestaque = ClasseProcessualListagemHelper::temDestaqueListagem($classeRaw);
            ?>
        <tr data-ge-expedicao-id="<?php echo geAdminH($id); ?>">
            <td class="ge-col-icon"><span class="ge-priority-cell" title="Prioridade: <?php echo geAdminH(geAdminRotuloPrioridade((string) ($item['prioridade'] ?? 'medio'))); ?>"><img src="/assets/icons/gestao-expedicoes/prioridade/<?php echo geAdminH($priorityIcon); ?>" alt=""></span></td>
            <td class="ge-process-cell"><strong><?php echo geAdminH((string) ($item['numero_processo'] ?? '')); ?></strong><small<?php echo $classeDestaque ? ' class="ge-classe-info"' : ''; ?>><?php echo geAdminH($classeTxt); ?></small><small><?php echo geAdminH((string) ($item['regra_nome'] ?? '')); ?></small></td>
            <td><span class="ge-status-cell"><img data-ge-status-icon src="/assets/icons/gestao-expedicoes/status/<?php echo geAdminH($statusIcon); ?>" alt=""><span><?php echo geAdminH($etapa); ?><small data-ge-situacao-rotulo><?php echo geAdminH($rotuloSituacao); ?></small></span></span></td>
            <td><?php echo geAdminH((string) ($item['categoria_nome'] ?? '')); ?></td>
            <td><span class="ge-progress" role="img" aria-label="<?php echo $etapasConcluidas; ?> de <?php echo $etapasTotal; ?> etapas concluídas"><span class="ge-progress-count"><?php echo $etapasConcluidas; ?>/<?php echo $etapasTotal; ?></span><span class="ge-progress-track" aria-hidden="true"><span class="ge-progress-fill" style="width:<?php echo $percentual; ?>%"></span></span></span></td>
            <td><span class="ge-responsible"><span class="ge-avatar" aria-hidden="true"><?php echo geAdminH($iniciais); ?></span><span class="ge-responsible-name"><?php echo geAdminH($responsavelExibicao !== '' ? $responsavelExibicao : 'Não atribuído'); ?></span></span></td>
            <td><?php echo geAdminH($tempoFila); ?></td>
            <td class="ge-actions-cell"><div class="ge-table-actions"><button type="button" class="btn btn-secondary-outline ge-row-link" data-ge-abrir-detalhe="<?php echo geAdminH($id); ?>">Abrir</button></div></td>
        </tr>
        <?php endforeach; ?>
        </tbody></table>
    </div>
    <?php endif; ?>
    <?php if ((int) $config['paginas'] > 1):
        $atual = (int) $config['paginaAtual'];
        $totalPaginas = (int) $config['paginas'];
        $inicio = max(1, min($atual - 2, $totalPaginas - 4));
        $fim = min($totalPaginas, $inicio + 4);
        ?>
    <div class="ge-list-footer">
        <span>Mostrando <?php echo min(($atual - 1) * 20 + 1, (int) $config['total']); ?>–<?php echo min($atual * 20, (int) $config['total']); ?> de <?php echo (int) $config['total']; ?></span>
        <div class="ge-pagination">
            <button type="button" <?php if ($atual > 1): ?>data-nav-href="/frame.php?<?php echo $query(['page_number' => $atual - 1]); ?>"<?php else: ?>disabled aria-disabled="true"<?php endif; ?>>Anterior</button>
            <?php for ($n = $inicio; $n <= $fim; $n++): ?>
            <button type="button"<?php if ($n !== $atual): ?> data-nav-href="/frame.php?<?php echo $query(['page_number' => $n]); ?>"<?php else: ?> disabled aria-current="page"<?php endif; ?>><?php echo $n; ?></button>
            <?php endfor; ?>
            <button type="button" <?php if ($atual < $totalPaginas): ?>data-nav-href="/frame.php?<?php echo $query(['page_number' => $atual + 1]); ?>"<?php else: ?>disabled aria-disabled="true"<?php endif; ?>>Próxima</button>
        </div>
    </div>
    <?php endif; ?>
    </section>
</main>
    <?php
    ob_start();
    ?>
<dialog class="ge-drawer" id="ge-detalhe-drawer" aria-labelledby="ge-detalhe-titulo" aria-modal="true" data-ge-drawer-portal-item="1">
    <div class="ge-drawer-form">
        <header class="ge-drawer-header"><div><h2 id="ge-detalhe-titulo">Detalhe da expedição</h2><p id="ge-detalhe-subtitulo">Tarefas, prazos e histórico.</p></div><button type="button" class="btn btn-secondary-outline ge-icon-button" data-ge-close-drawer aria-label="Fechar painel">Fechar</button></header>
        <div class="ge-drawer-content" id="ge-detalhe-conteudo" data-ge-detalhe-api="/api/gestao-expedicoes/expedicoes-detalhe.php" data-ge-url-iniciar="/api/gestao-expedicoes/tarefas-iniciar.php" data-ge-url-concluir="/api/gestao-expedicoes/tarefas-concluir.php" data-ge-url-cancelar-tarefa="/api/gestao-expedicoes/tarefas-cancelar.php" data-ge-url-cancelar-expedicao="/api/gestao-expedicoes/expedicoes-cancelar.php"></div>
    </div>
</dialog>
    <?php
    geAdminEmitirDrawer((string) ob_get_clean());
}

/**
 * @param array<string,mixed> $detalhe
 */
function geAdminDetalheExpedicao(array $detalhe, bool $podeCancelar): void
{
    $expedicao = is_array($detalhe['expedicao'] ?? null) ? $detalhe['expedicao'] : [];
    $processo = is_array($detalhe['processo'] ?? null) ? $detalhe['processo'] : [];
    $tarefas = is_array($detalhe['tarefas'] ?? null) ? $detalhe['tarefas'] : [];
    $historico = is_array($detalhe['historico'] ?? null) ? $detalhe['historico'] : [];
    $id = (string) ($expedicao['id'] ?? '');
    $situacao = (string) ($expedicao['situacao'] ?? '');
    $aberta = GestaoExpedicoesEstados::isSituacaoAberta($situacao);
    $numero = (string) ($processo['numero_processo'] ?? '');
    $classe = ClasseProcessualListagemHelper::textoListagem((string) ($processo['classe_nome'] ?? ''));
    ?>
<main class="ge-page" id="ge-detalhe-pagina-root" aria-labelledby="ge-detalhe-pagina-titulo" data-ge-detalhe-id="<?php echo geAdminH($id); ?>" data-ge-url-iniciar="/api/gestao-expedicoes/tarefas-iniciar.php" data-ge-url-concluir="/api/gestao-expedicoes/tarefas-concluir.php" data-ge-url-cancelar-tarefa="/api/gestao-expedicoes/tarefas-cancelar.php" data-ge-url-cancelar-expedicao="/api/gestao-expedicoes/expedicoes-cancelar.php">
    <header class="ge-header">
        <div>
            <h1 id="ge-detalhe-pagina-titulo">Detalhe da expedição</h1>
            <p><strong><?php echo geAdminH($numero); ?></strong> · <?php echo geAdminH($classe); ?> · <?php echo geAdminH(GestaoExpedicoesEstados::rotuloSituacao($situacao)); ?></p>
        </div>
        <div class="ge-header-actions">
            <button type="button" class="btn btn-secondary ge-secondary" data-nav-href="/frame.php?page=gestaoexpedicoes">Voltar</button>
            <?php if ($podeCancelar && $aberta): ?>
            <button type="button" class="btn btn-danger-outline ge-danger" data-ge-cancelar-expedicao-id="<?php echo geAdminH($id); ?>">Cancelar expedição</button>
            <?php endif; ?>
        </div>
    </header>
    <section class="ge-list" id="ge-detalhe-pagina">
        <?php echo geAdminHtmlTarefasDetalhe($tarefas, $podeCancelar && $aberta); ?>
        <div class="ge-detail-history">
            <h2>Histórico</h2>
            <?php echo geAdminHtmlHistoricoDetalhe($historico); ?>
        </div>
    </section>
</main>
    <?php
}

/** @param list<array<string,mixed>> $tarefas */
function geAdminHtmlTarefasDetalhe(array $tarefas, bool $podeCancelar): string
{
    if ($tarefas === []) {
        return '<div class="ge-empty"><h2>Nenhuma tarefa</h2></div>';
    }
    $agora = new DateTimeImmutable('now', new DateTimeZone('America/Bahia'));
    $execTotal = 0;
    $execConc = 0;
    foreach ($tarefas as $tarefaResumo) {
        if ((string) ($tarefaResumo['natureza'] ?? '') !== 'executavel') {
            continue;
        }
        $execTotal++;
        if ((string) ($tarefaResumo['status'] ?? '') === 'concluida') {
            $execConc++;
        }
    }
    $execPercentual = $execTotal > 0 ? min(100, (int) round(($execConc / $execTotal) * 100)) : 0;
    $html = '<ul class="ge-task-list" role="list" tabindex="0" aria-label="Tarefas da expedição">';
    foreach ($tarefas as $tarefa) {
        $id = geAdminH((string) ($tarefa['id'] ?? ''));
        $status = (string) ($tarefa['status'] ?? '');
        $natureza = (string) ($tarefa['natureza'] ?? '');
        $tituloBruto = (string) ($tarefa['titulo'] ?? '');
        $titulo = geAdminH($tituloBruto);
        $ordem = (int) ($tarefa['ordem'] ?? 0);
        $responsavelBruto = trim((string) ($tarefa['responsavel_nome'] ?? ''));
        $responsavel = $responsavelBruto === '' ? 'Não atribuído' : GestaoExpedicoesNomeExibicao::curto($responsavelBruto);
        $vencimento = trim((string) ($tarefa['vencimento_em'] ?? ''));
        $atraso = '';
        if ($vencimento === '') {
            $prazoTxt = 'Sem prazo';
        } else {
            try {
                $limite = new DateTimeImmutable($vencimento, new DateTimeZone('America/Bahia'));
                $prazoTxt = $limite->format('d/m/Y H:i');
                if (in_array($status, GestaoExpedicoesEstados::ABERTOS, true) && $limite < $agora) {
                    $atraso = ' ge-task-atrasada';
                    $prazoTxt .= ' · atrasada';
                }
            } catch (Throwable) {
                $prazoTxt = $vencimento;
            }
        }
        $rotulo = ['bloqueada' => 'Bloqueada', 'pendente' => 'Pendente', 'planejada' => 'Planejada', 'a_fazer' => 'A fazer', 'em_andamento' => 'Em andamento', 'concluida' => 'Concluída', 'cancelada' => 'Cancelada'][$status] ?? $status;
        $badgeClasse = geAdminClasseBadgeEstado($status);
        $ariaTitulo = geAdminH($tituloBruto);
        $acoes = '';
        if ($natureza === 'executavel') {
            if (in_array($status, ['pendente', 'planejada', 'a_fazer'], true)) {
                $acoes .= '<button type="button" class="btn btn-secondary-outline ge-row-link" data-ge-iniciar-tarefa="' . $id . '" aria-label="Iniciar tarefa ' . $ariaTitulo . '">Iniciar</button>';
            }
            if (in_array($status, GestaoExpedicoesEstados::CONCLUIVEIS, true)) {
                $acoes .= '<button type="button" class="btn btn-primary ge-row-link ge-row-link--primary" data-ge-concluir-tarefa="' . $id . '" aria-label="Concluir tarefa ' . $ariaTitulo . '">Concluir</button>';
            }
            if ($podeCancelar && !in_array($status, ['concluida', 'cancelada'], true)) {
                $acoes .= '<button type="button" class="btn btn-danger-outline ge-row-link ge-row-link--danger" data-ge-cancelar-tarefa="' . $id . '" aria-label="Cancelar tarefa ' . $ariaTitulo . '">Cancelar</button>';
            }
        } else {
            $acoes = '<span class="ge-progress" role="img" aria-label="' . $execConc . ' de ' . $execTotal . ' subtarefas concluídas"><span class="ge-progress-count">' . $execConc . '/' . $execTotal . '</span><span class="ge-progress-track" aria-hidden="true"><span class="ge-progress-fill" style="width:' . $execPercentual . '%"></span></span></span>'
                . '<span class="ge-badge ge-badge--muted">Agrupadora</span>';
        }
        $html .= '<li class="ge-task-card ge-task-' . geAdminH($status) . $atraso . '" role="listitem">'
            . '<div class="ge-task-card__primary">'
            . '<span class="ge-task-card__ordem" aria-label="Ordem ' . $ordem . '">' . $ordem . '</span>'
            . '<div class="ge-task-card__copy"><strong>' . $titulo . '</strong><small>' . geAdminH($responsavel) . '</small></div>'
            . '</div>'
            . '<div class="ge-task-card__meta">'
            . '<div class="ge-task-card__meta-item"><span class="ge-task-card__meta-label">Estado</span><span class="ge-badge ' . geAdminH($badgeClasse) . '">' . geAdminH($rotulo) . '</span></div>'
            . '<div class="ge-task-card__meta-item ge-task-card__prazo"><span class="ge-task-card__meta-label">Vencimento</span><span>' . geAdminH($prazoTxt) . '</span></div>'
            . '<div class="ge-task-card__actions">' . $acoes . '</div>'
            . '</div></li>';
    }

    return $html . '</ul>';
}

/** @param list<array<string,mixed>> $historico */
function geAdminHtmlHistoricoDetalhe(array $historico): string
{
    if ($historico === []) {
        return '<p class="ge-caption">Nenhuma alteração registrada.</p>';
    }
    $html = '<ol class="ge-preview ge-history-list">';
    foreach ($historico as $item) {
        $quando = (string) ($item['ocorrido_em'] ?? '');
        try {
            $quando = (new DateTimeImmutable($quando, new DateTimeZone('America/Bahia')))->format('d/m/Y H:i');
        } catch (Throwable) {
        }
        $html .= '<li class="ge-preview-step"><span class="ge-step-copy"><small>' . geAdminH($quando) . ' · ' . geAdminH((string) ($item['ator_nome'] ?? $item['ator_id'] ?? '')) . '</small><strong>' . geAdminH((string) ($item['evento'] ?? '')) . '</strong></span></li>';
    }

    return $html . '</ol>';
}

/** @param list<array<string,mixed>> $categorias */
function geAdminFormExpedicao(array $categorias, bool $emPainel = false, bool $abrirAoCarregar = false): void
{
    ob_start();
    ?>
<dialog class="ge-drawer" id="ge-expedicao-drawer" aria-labelledby="ge-nova-titulo" aria-modal="true" data-ge-drawer-portal-item="1"<?php echo $abrirAoCarregar ? ' data-ge-auto-open="true"' : ''; ?>>
    <form id="ge-form-expedicao" class="ge-drawer-form" data-ge-form="expedicao" data-ge-criar="/api/gestao-expedicoes/expedicoes-criar.php" data-ge-processo="/api/gestao-expedicoes/processos.php" data-ge-regras="/api/gestao-expedicoes/regras.php" data-ge-previsao="/api/gestao-expedicoes/previsao.php">
        <header class="ge-drawer-header"><div><h2 id="ge-nova-titulo">Nova expedição</h2><p>Crie uma nova expedição e defina as regras de execução.</p></div><button type="button" class="btn btn-secondary-outline ge-icon-button" data-ge-close-drawer aria-label="Fechar painel">Fechar</button></header>
        <div class="ge-drawer-content">
        <input type="hidden" name="processo_id" id="ge-processo-id" value="">
        <label class="ge-field" for="ge-processo-numero"><span class="ge-field-label">Processo <span aria-hidden="true">*</span></span>
            <input type="text" id="ge-processo-numero" name="processo" inputmode="numeric" placeholder="0000000-00.0000.0.00.0000" autocomplete="off" aria-describedby="ge-processo-ajuda" required>
            <small id="ge-processo-ajuda" aria-live="polite">Informe o número completo do processo.</small>
        </label>
        <label class="ge-field" for="ge-expedicao-categoria"><span class="ge-field-label">Categoria <span aria-hidden="true">*</span></span>
            <select id="ge-expedicao-categoria" name="categoria_id" required><option value="">Selecione o tipo</option><?php foreach ($categorias as $categoria): ?><option value="<?php echo geAdminH((string) ($categoria['id'] ?? '')); ?>"><?php echo geAdminH((string) ($categoria['nome'] ?? '')); ?></option><?php endforeach; ?></select>
        </label>
        <label class="ge-field" for="ge-expedicao-regra"><span class="ge-field-label">Regra de tarefas <span aria-hidden="true">*</span></span>
            <select id="ge-expedicao-regra" name="regra_id" required disabled><option value="">Selecione o tipo primeiro</option></select>
        </label>
        <fieldset class="ge-priority"><legend>Prioridade operacional</legend><div class="ge-priority-options">
            <?php foreach (['baixo' => ['Leve', 'priority-leve.png'], 'medio' => ['Média', 'priority-media.png'], 'alto' => ['Alta', 'priority-alta.png'], 'urgente' => ['Urgente', 'priority-urgente.png'], 'critico' => ['Crítica', 'priority-critico.png']] as $valor => [$rotulo, $icone]): ?>
            <label><input type="radio" name="prioridade" value="<?php echo geAdminH($valor); ?>"<?php echo $valor === 'medio' ? ' checked' : ''; ?>><img src="/assets/icons/gestao-expedicoes/prioridade/<?php echo geAdminH($icone); ?>" alt=""><span><?php echo geAdminH($rotulo); ?></span></label>
            <?php endforeach; ?>
        </div></fieldset>
        <section id="ge-previsao" class="ge-preview-wrap" hidden>
            <div class="ge-preview"><header class="ge-preview-head"><div><h3>Etapas previstas</h3><p id="ge-previsao-estado-pai"></p></div></header><ol id="ge-previsao-lista"></ol></div>
            <div class="ge-preview-due"><header class="ge-preview-head"><div><h3>Vencimentos</h3><p>Prazos estimados para as etapas.</p></div></header><ul id="ge-previsao-vencimentos"></ul></div>
            <p class="ge-preview-note">Os vencimentos são calculados a partir da liberação de cada etapa. Tarefas bloqueadas recebem prazo quando forem liberadas.</p>
        </section>
        </div>
        <footer class="ge-drawer-footer">
            <button type="button" class="btn btn-secondary ge-secondary" data-ge-close-drawer><?php echo $emPainel ? 'Cancelar' : 'Voltar'; ?></button>
            <button type="submit" class="btn btn-primary ge-primary" id="ge-expedicao-salvar" disabled>Cadastrar expedição</button>
        </footer>
    </form>
</dialog>
    <?php
    geAdminEmitirDrawer((string) ob_get_clean());
}
