<?php
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/helpers/GestaoExpedicoesEstados.php';
require_once dirname(__DIR__, 3) . '/helpers/ClasseProcessualListagemHelper.php';

function geAdminH(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

/** @param list<array<string, mixed>> $etapas */
function geAdminEstadoAgrupadora(array $etapas): string
{
    if ($etapas === []) {
        return 'Pendente';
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
function geAdminOpcoesTitular(array $titulares, string $area, string $selecionado): void
{
    $area = $area === 'gabinete' ? 'gabinete' : 'cartorio';
    echo '<option value="">Sem titular</option>';
    foreach ($titulares as $titular) {
        $id = (string) ($titular['id'] ?? '');
        if ($id === '') {
            continue;
        }
        $areas = is_array($titular['areas'] ?? null) ? $titular['areas'] : [];
        $areasAttr = geAdminH(implode(',', array_map('strval', $areas)));
        $compativel = $areas === [] || in_array($area, $areas, true);
        if (!$compativel && $id !== $selecionado) {
            continue;
        }
        $rotulo = (string) ($titular['nome'] ?? $id);
        if (!$compativel) {
            $rotulo .= ' (outra área)';
        }
        echo '<option value="' . geAdminH($id) . '" data-areas="' . $areasAttr . '"'
            . ($id === $selecionado ? ' selected' : '') . '>'
            . geAdminH($rotulo) . '</option>';
    }
}

/**
 * @param array<string, string> $atalhos
 */
function geAdminAbrir(string $titulo, string $pagina, array $atalhos, string $csrf, ?string $erro): void
{
    $paginaOperacional = in_array($pagina, ['gestaoexpedicoes', 'gestaoexpedicoescreate'], true);
    $cssPath = dirname(__DIR__, 3) . '/public/assets/css/modules/gestao-expedicoes/page.css';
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
    <nav class="display-flex row row-full flex-wrap gap-y-md padding-x-md padding-y-md" aria-label="Páginas da Gestão de Expedições">
        <?php foreach ($atalhos as $destino => $rotulo): ?>
        <button type="button" class="btn <?php echo $destino === $pagina ? 'btn-primary' : 'btn-secondary-outline'; ?> height-md" data-nav-href="/frame.php?page=<?php echo geAdminH($destino); ?>"><?php echo geAdminH($rotulo); ?></button>
        <?php endforeach; ?>
    </nav>
    <?php endif; ?>
<main>
    <?php
    if ($erro !== null && $erro !== '') {
        $erroJson = json_encode($erro, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE);
        echo '<script>document.addEventListener("DOMContentLoaded",function(){if(window.showToast){showToast({type:"error",title:"Erro",message:' . $erroJson . '});}});</script>';
    }
}

function geAdminFechar(): void
{
    $js = dirname(__DIR__, 3) . '/public/assets/js/internal/gestao-expedicoes-admin.js';
    $jsV = @filemtime($js) ?: time();
    $jsOp = dirname(__DIR__, 3) . '/public/assets/js/internal/gestao-expedicoes-operacao.js';
    $jsOpV = @filemtime($jsOp) ?: time();
    ?>
</main>
</div>
<script src="/assets/js/internal/gestao-expedicoes-admin.js?v=<?php echo (int) $jsV; ?>"></script>
<script src="/assets/js/internal/gestao-expedicoes-operacao.js?v=<?php echo (int) $jsOpV; ?>"></script>
</body>
</html>
    <?php
}

function geAdminPlaceholder(bool $administrativa): void
{
    ?>
<main class="container-full card-page">
    <p><?php echo $administrativa
        ? 'Manutenção dos catálogos e das regras de tarefas da Vara.'
        : 'Acompanhamento das expedições e das tarefas de Cartório e Gabinete.'; ?></p>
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
    ?>
<section class="container-full card-page" aria-labelledby="ge-lista-titulo">
    <div class="card-title">
        <div class="display-flex col col-fit justify-start">
            <h2 id="ge-lista-titulo" class="title-page"><?php echo geAdminH($config['titulo']); ?></h2>
        </div>
        <div class="display-flex row row-fit justify-end align-center">
            <button type="button" class="btn btn-primary height-md" id="ge-novo" data-ge-novo="1">Novo cadastro</button>
        </div>
    </div>
    <div class="display-flex row row-full padding-x-lg padding-y-md border-bottom">
        <p><?php echo geAdminH($config['descricao']); ?></p>
    </div>
    <div class="display-flex col col-full register border-bottom">
        <div class="display-flex row row-full padding-x-sm padding-y-sm">
            <span class="padding-y-md major-info">Total: <?php echo (int) $total; ?></span>
        </div>
    </div>
    <?php if ($itens === []): ?>
    <div class="display-flex col col-full register border-bottom">
        <div class="display-flex row row-full padding-x-sm padding-y-sm">
            <span class="padding-y-md major-info"><?php echo geAdminH($config['vazio']); ?></span>
        </div>
    </div>
    <?php else: ?>
        <?php foreach ($itens as $item):
            $id = (string) ($item['id'] ?? '');
            $nome = (string) ($item['nome'] ?? '');
            $ativo = (int) ($item['ativo'] ?? 0) === 1;
            ?>
        <div class="display-flex col col-full register border-bottom" data-ge-item="<?php echo geAdminH($id); ?>">
            <div class="display-flex row row-full justify-between padding-x-sm padding-y-sm align-center flex-wrap gap-y-sm">
                <div class="display-flex row row-fit justify-start gap-y-sm align-center flex-wrap">
                    <div class="col width-500">
                        <span class="minor-info">Nome</span>
                        <span class="major-info"><?php echo geAdminH($nome); ?></span>
                    </div>
                    <div class="col width-300">
                        <span class="minor-info">Ordem</span>
                        <span class="major-info"><?php echo (int) ($item['ordem'] ?? 0); ?></span>
                    </div>
                    <div class="col width-300">
                        <span class="minor-info">Situação</span>
                        <span class="major-info"><?php echo $ativo ? 'Ativo' : 'Inativo'; ?></span>
                    </div>
                </div>
                <div class="display-flex row row-fit justify-end gap-y-sm align-center">
                    <button type="button" class="btn btn-editar" data-ge-editar="1" data-ge-id="<?php echo geAdminH($id); ?>" data-ge-nome="<?php echo geAdminH($nome); ?>" title="Editar" aria-label="Editar"><i class="fi fi-rr-pen-square" aria-hidden="true"></i></button>
                    <?php if ($ativo): ?>
                    <button type="button" class="btn btn-danger-outline height-md" data-ge-desativar="<?php echo geAdminH($id); ?>">Desativar</button>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    <?php endif; ?>
</section>
    <?php
}

/**
 * @param array{legenda:string,placeholder:string,max:int,criar:string,atualizar:string,desativar:string} $config
 */
function geAdminCatalogoForm(array $config): void
{
    ?>
<section class="container-full card-page" aria-labelledby="ge-form-titulo">
    <div class="display-flex row row-full align-center padding-x-md padding-y-md border-bottom">
        <h2 id="ge-form-titulo">Cadastro</h2>
    </div>
    <form id="ge-form-catalogo" data-ge-form="catalogo" data-ge-criar="<?php echo geAdminH($config['criar']); ?>" data-ge-atualizar="<?php echo geAdminH($config['atualizar']); ?>" data-ge-url-desativar="<?php echo geAdminH($config['desativar']); ?>">
        <input type="hidden" name="id" value="">
        <div class="display-flex row row-full padding-x-md padding-y-md border-bottom">
            <div class="col">
                <label for="ge-nome"><?php echo geAdminH($config['legenda']); ?> <span class="label-hint-obrigatorio">*obrigatório</span></label>
                <input type="text" class="width-500 height-md" id="ge-nome" name="nome" maxlength="<?php echo (int) $config['max']; ?>" required placeholder="<?php echo geAdminH($config['placeholder']); ?>">
            </div>
        </div>
        <div class="display-flex row row-full justify-end gap-y-md padding-x-md padding-y-md border-top">
            <button type="button" class="btn btn-secondary height-md" data-ge-limpar="1">Voltar</button>
            <button type="submit" class="btn btn-primary height-md" data-ge-salvar="1" disabled>Cadastrar</button>
        </div>
    </form>
</section>
    <?php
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
<section class="container-full card-page" aria-labelledby="ge-regras-titulo">
    <div class="card-title">
        <div class="display-flex col col-fit justify-start">
            <h2 id="ge-regras-titulo" class="title-page">Regras por tipo de expedição</h2>
        </div>
        <div class="display-flex row row-fit justify-end align-center">
            <button type="button" class="btn btn-primary height-md" data-ge-novo="1">Novo cadastro</button>
        </div>
    </div>
    <div class="display-flex row row-full justify-between padding-x-lg padding-y-md border-bottom flex-wrap gap-y-md">
        <div class="col">
            <label for="ge-filtro-categoria">Tipo de expedição</label>
            <select class="width-400 height-md" id="ge-filtro-categoria" data-ge-filtro-categoria="1">
                <option value="">Selecione o tipo de expedição</option>
                <?php foreach ($config['categorias'] as $categoria):
                    $id = (string) ($categoria['id'] ?? '');
                    ?>
                <option value="<?php echo geAdminH($id); ?>"<?php echo $id === $categoriaId ? ' selected' : ''; ?>><?php echo geAdminH((string) ($categoria['nome'] ?? '')); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
    </div>
    <?php if ($config['categorias'] === []): ?>
    <div class="display-flex col col-full register border-bottom">
        <div class="display-flex row row-full padding-x-sm padding-y-sm">
            <span class="padding-y-md major-info">Nenhum tipo de expedição ativo. As regras usam categorias já cadastradas.</span>
        </div>
    </div>
    <?php elseif ($categoriaId === ''): ?>
    <div class="display-flex col col-full register border-bottom">
        <div class="display-flex row row-full padding-x-sm padding-y-sm">
            <span class="padding-y-md major-info">Selecione o tipo de expedição para listar as regras.</span>
        </div>
    </div>
    <?php elseif ($regras === []): ?>
    <div class="display-flex col col-full register border-bottom">
        <div class="display-flex row row-full padding-x-sm padding-y-sm">
            <span class="padding-y-md major-info">Nenhuma regra para este tipo.</span>
        </div>
    </div>
    <?php else: ?>
        <?php foreach ($regras as $regra):
            $id = (string) ($regra['id'] ?? '');
            $nome = (string) ($regra['nome'] ?? '');
            $estrutura = (string) ($regra['estrutura'] ?? 'plana');
            $titulo = (string) ($regra['titulo_tarefa_principal'] ?? '');
            $ativo = (int) ($regra['ativo'] ?? 0) === 1;
            $etapas = is_array($regra['etapas'] ?? null) ? $regra['etapas'] : [];
            ?>
        <div class="display-flex col col-full register border-bottom">
            <div class="display-flex row row-full justify-between padding-x-sm padding-y-sm align-center flex-wrap gap-y-sm">
                <div class="display-flex row row-fit justify-start gap-y-sm align-center flex-wrap">
                    <div class="col width-500">
                        <span class="minor-info">Nome</span>
                        <span class="major-info"><?php echo geAdminH($nome); ?></span>
                    </div>
                    <div class="col width-300">
                        <span class="minor-info">Estrutura</span>
                        <span class="major-info"><?php echo $estrutura === 'hierarquica' ? 'Hierarquia' : 'Lista plana'; ?></span>
                    </div>
                    <div class="col width-300">
                        <span class="minor-info">Etapas</span>
                        <span class="major-info"><?php echo count($etapas); ?></span>
                    </div>
                    <div class="col width-300">
                        <span class="minor-info">Situação</span>
                        <span class="major-info"><?php echo $ativo ? 'Ativa' : 'Inativa'; ?></span>
                    </div>
                </div>
                <div class="display-flex row row-fit justify-end gap-y-sm align-center flex-wrap">
                    <button type="button" class="btn btn-editar" data-ge-editar-regra="1" data-ge-id="<?php echo geAdminH($id); ?>" data-ge-nome="<?php echo geAdminH($nome); ?>" data-ge-estrutura="<?php echo geAdminH($estrutura); ?>" data-ge-titulo="<?php echo geAdminH($titulo); ?>" data-ge-ativo="<?php echo $ativo ? '1' : '0'; ?>" title="Editar" aria-label="Editar"><i class="fi fi-rr-pen-square" aria-hidden="true"></i></button>
                    <button type="button" class="btn btn-secondary-outline height-md" data-nav-href="/frame.php?page=gestaoexpedicoesregrasetapas&amp;regra_id=<?php echo geAdminH($id); ?>">Sequência</button>
                    <button type="button" class="btn btn-secondary-outline height-md" data-nav-href="/frame.php?page=gestaoexpedicoesregrasetapas&amp;regra_id=<?php echo geAdminH($id); ?>#ge-alocacao">Alocação e duração</button>
                    <?php if ($ativo): ?>
                    <button type="button" class="btn btn-danger-outline height-md" data-ge-desativar-regra="<?php echo geAdminH($id); ?>">Desativar</button>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    <?php endif; ?>
</section>
    <?php
}

/** @param list<array<string,mixed>> $categorias */
function geAdminRegrasForm(array $categorias, string $categoriaId): void
{
    ?>
<section class="container-full card-page" aria-labelledby="ge-form-regra-titulo">
    <div class="display-flex row row-full align-center padding-x-md padding-y-md border-bottom">
        <h2 id="ge-form-regra-titulo">Cadastro da regra</h2>
    </div>
    <form id="ge-form-regra" data-ge-form="regra" data-ge-criar="/api/gestao-expedicoes/admin/regras-criar.php" data-ge-atualizar="/api/gestao-expedicoes/admin/regras-atualizar.php" data-ge-url-desativar="/api/gestao-expedicoes/admin/regras-desativar.php">
        <input type="hidden" name="id" value="">
        <div class="display-flex row row-full padding-x-md padding-y-md border-bottom gap-y-md flex-wrap">
            <div class="col">
                <label for="ge-regra-categoria">Tipo de expedição <span class="label-hint-obrigatorio">*obrigatório</span></label>
                <select class="width-400 height-md" id="ge-regra-categoria" name="categoria_id" required>
                    <option value="">Selecione o tipo de expedição</option>
                    <?php foreach ($categorias as $categoria):
                        $id = (string) ($categoria['id'] ?? '');
                        ?>
                    <option value="<?php echo geAdminH($id); ?>"<?php echo $id === $categoriaId ? ' selected' : ''; ?>><?php echo geAdminH((string) ($categoria['nome'] ?? '')); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col">
                <label for="ge-regra-nome">Nome <span class="label-hint-obrigatorio">*obrigatório</span></label>
                <input type="text" class="width-500 height-md" id="ge-regra-nome" name="nome" maxlength="160" required placeholder="Digite o nome da regra">
            </div>
        </div>
        <fieldset class="display-flex row row-full padding-x-md padding-y-md border-bottom gap-y-md flex-wrap">
            <legend>Estrutura <span class="label-hint-obrigatorio">*obrigatório</span></legend>
            <label class="inline display-flex align-center gap-y-sm" for="ge-estrutura-plana">
                <input type="radio" name="estrutura" id="ge-estrutura-plana" value="plana" required>
                <span>Lista plana de tarefas executáveis</span>
            </label>
            <label class="inline display-flex align-center gap-y-sm" for="ge-estrutura-hierarquica">
                <input type="radio" name="estrutura" id="ge-estrutura-hierarquica" value="hierarquica">
                <span>Hierarquia com uma tarefa agrupadora</span>
            </label>
        </fieldset>
        <div id="ge-regra-titulo-bloco" class="display-none">
            <div class="display-flex row row-full padding-x-md padding-y-md border-bottom">
                <div class="col">
                    <label for="ge-regra-titulo">Título da tarefa agrupadora <span class="label-hint-obrigatorio">*obrigatório na hierarquia</span></label>
                    <input type="text" class="width-700 height-md" id="ge-regra-titulo" name="titulo_tarefa_principal" maxlength="255" placeholder="Digite o título da tarefa agrupadora">
                </div>
            </div>
        </div>
        <div class="display-flex row row-full padding-x-md padding-y-md border-bottom">
            <div class="col">
                <label for="ge-regra-ativo">Situação <span class="label-hint-obrigatorio">*obrigatório</span></label>
                <select class="width-300 height-md" id="ge-regra-ativo" name="ativo" required>
                    <option value="0" selected>Inativa</option>
                    <option value="1">Ativa</option>
                </select>
            </div>
        </div>
        <div class="display-flex row row-full justify-end gap-y-md padding-x-md padding-y-md border-top">
            <button type="button" class="btn btn-secondary height-md" data-ge-limpar="1">Voltar</button>
            <button type="submit" class="btn btn-primary height-md" disabled>Cadastrar</button>
        </div>
    </form>
</section>
    <?php
}

/**
 * @param array<string, mixed>|null $regra
 * @param array<string, string> $nomes
 * @param array{verbos:list<array<string,mixed>>,tipos:list<array<string,mixed>>,destinos:list<array<string,mixed>>,meios:list<array<string,mixed>>,titulares:list<array<string,mixed>>} $catalogos
 */
function geAdminSequencia(?array $regra, array $nomes, array $catalogos): void
{
    ?>
<section class="container-full card-page" aria-labelledby="ge-sequencia-titulo" data-ge-sequencia="1">
    <div class="display-flex row row-full align-center padding-x-md padding-y-md border-bottom">
        <h2 id="ge-sequencia-titulo">Sequência de tarefas</h2>
    </div>
    <?php if ($regra === null): ?>
    <div class="display-flex row row-full padding-x-md padding-y-md">
        <p>Abra uma regra pela listagem para definir a sequência.</p>
        <button type="button" class="btn btn-secondary height-md" data-nav-href="/frame.php?page=gestaoexpedicoesregras">Voltar</button>
    </div>
    <?php else:
        $estrutura = (string) ($regra['estrutura'] ?? 'plana');
        $etapas = is_array($regra['etapas'] ?? null) ? $regra['etapas'] : [];
        $hierarquica = $estrutura === 'hierarquica';
        ?>
    <form id="ge-form-estrutura" data-ge-form="estrutura" data-ge-atualizar="/api/gestao-expedicoes/admin/regras-atualizar.php">
        <input type="hidden" name="id" value="<?php echo geAdminH((string) $regra['id']); ?>">
        <input type="hidden" name="nome" value="<?php echo geAdminH((string) $regra['nome']); ?>">
        <input type="hidden" name="ativo" value="<?php echo (int) ($regra['ativo'] ?? 0) === 1 ? '1' : '0'; ?>">
        <fieldset class="display-flex row row-full padding-x-md padding-y-md border-bottom gap-y-md flex-wrap">
            <legend>Modo da sequência</legend>
            <label class="inline display-flex align-center gap-y-sm" for="ge-modo-plana">
                <input type="radio" name="estrutura" id="ge-modo-plana" value="plana"<?php echo $hierarquica ? '' : ' checked'; ?>>
                <span>Lista plana de tarefas executáveis</span>
            </label>
            <label class="inline display-flex align-center gap-y-sm" for="ge-modo-hierarquica">
                <input type="radio" name="estrutura" id="ge-modo-hierarquica" value="hierarquica"<?php echo $hierarquica ? ' checked' : ''; ?>>
                <span>Hierarquia com uma tarefa agrupadora</span>
            </label>
        </fieldset>
        <div id="ge-modo-titulo-bloco" class="<?php echo $hierarquica ? '' : 'display-none'; ?>">
            <div class="display-flex row row-full padding-x-md padding-y-md border-bottom">
                <div class="col">
                    <label for="ge-modo-titulo">Título da tarefa agrupadora <span class="label-hint-obrigatorio">*obrigatório na hierarquia</span></label>
                    <input type="text" class="width-700 height-md" id="ge-modo-titulo" name="titulo_tarefa_principal" maxlength="255" value="<?php echo geAdminH((string) ($regra['titulo_tarefa_principal'] ?? '')); ?>" placeholder="Digite o título da tarefa agrupadora">
                </div>
            </div>
        </div>
        <div class="display-flex row row-full justify-end gap-y-md padding-x-md padding-y-md border-bottom">
            <button type="submit" class="btn btn-primary height-md">Salvar modo</button>
        </div>
    </form>
        <?php if ($hierarquica): ?>
    <div id="ge-agrupadora" class="display-flex col col-full register border-bottom" role="group" aria-label="Tarefa agrupadora, sem execução independente">
        <div class="display-flex row row-full padding-x-sm padding-y-sm flex-wrap gap-y-sm">
            <div class="col width-700">
                <span class="minor-info">Tarefa agrupadora</span>
                <span class="major-info"><?php echo geAdminH((string) ($regra['titulo_tarefa_principal'] ?? '')); ?></span>
            </div>
            <div class="col width-300">
                <span class="minor-info">Estado</span>
                <span class="major-info"><?php echo geAdminH(geAdminEstadoAgrupadora($etapas)); ?></span>
            </div>
            <div class="col width-700">
                <span class="minor-info">Execução</span>
                <span class="major-info">Sem execução independente. O estado acompanha as subtarefas.</span>
            </div>
        </div>
    </div>
        <?php endif; ?>
    <div id="ge-etapas" data-ge-regra="<?php echo geAdminH((string) $regra['id']); ?>" data-ge-modo="<?php echo geAdminH($estrutura); ?>" data-ge-reordenar="/api/gestao-expedicoes/admin/etapas-reordenar.php" data-ge-excluir="/api/gestao-expedicoes/admin/etapas-excluir.php">
        <div class="display-flex row row-full padding-x-md padding-y-md border-bottom">
            <h3><?php echo $hierarquica ? 'Subtarefas executáveis' : 'Tarefas executáveis'; ?></h3>
        </div>
        <?php if ($etapas === []): ?>
        <div class="display-flex col col-full register border-bottom">
            <div class="display-flex row row-full padding-x-sm padding-y-sm">
                <span class="padding-y-md major-info">Nenhuma tarefa executável nesta regra.</span>
            </div>
        </div>
        <?php else: ?>
            <?php foreach ($etapas as $indice => $etapa):
                $etapaId = (string) ($etapa['id'] ?? '');
                ?>
        <div class="display-flex col col-full register border-bottom" data-ge-etapa="<?php echo geAdminH($etapaId); ?>">
            <div class="display-flex row row-full justify-between padding-x-sm padding-y-sm align-center flex-wrap gap-y-sm">
                <div class="display-flex row row-fit justify-start gap-y-sm align-center flex-wrap">
                    <div class="col width-300">
                        <span class="minor-info">Ordem</span>
                        <span class="major-info"><?php echo (int) ($etapa['ordem'] ?? ($indice + 1)); ?></span>
                    </div>
                    <div class="col width-700">
                        <span class="minor-info">Tarefa</span>
                        <span class="major-info"><?php echo geAdminH(geAdminNome($nomes, $etapa['verbo_id'] ?? '') . ' — ' . geAdminNome($nomes, $etapa['tipo_tarefa_id'] ?? '')); ?></span>
                    </div>
                    <div class="col width-300">
                        <span class="minor-info">Estado inicial</span>
                        <span class="major-info"><?php echo geAdminH(geAdminRotuloEstado((string) ($etapa['estado_inicial'] ?? 'pendente'))); ?></span>
                    </div>
                    <div class="col width-300">
                        <span class="minor-info">Prioridade mínima</span>
                        <span class="major-info"><?php echo geAdminH(geAdminRotuloPrioridade((string) ($etapa['prioridade_minima'] ?? 'medio'))); ?></span>
                    </div>
                    <div class="col width-300">
                        <span class="minor-info">Área</span>
                        <span class="major-info"><?php echo geAdminH(geAdminRotuloArea((string) ($etapa['area'] ?? 'cartorio'))); ?></span>
                    </div>
                    <div class="col width-300">
                        <span class="minor-info">Titular da etapa</span>
                        <span class="major-info"><?php echo geAdminH(geAdminNome($nomes, $etapa['responsavel_id'] ?? '')); ?></span>
                    </div>
                </div>
                <div class="display-flex row row-fit justify-end gap-y-sm align-center">
                    <button type="button" class="btn btn-secondary-outline height-sm" data-ge-mover="subir"<?php echo $indice === 0 ? ' disabled' : ''; ?>>Subir</button>
                    <button type="button" class="btn btn-secondary-outline height-sm" data-ge-mover="descer"<?php echo $indice === count($etapas) - 1 ? ' disabled' : ''; ?>>Descer</button>
                    <button type="button" class="btn btn-danger-outline height-sm" data-ge-remover="<?php echo geAdminH($etapaId); ?>">Remover</button>
                </div>
            </div>
        </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
    <form id="ge-form-etapa" data-ge-form="etapa" data-ge-criar="/api/gestao-expedicoes/admin/etapas-criar.php">
        <input type="hidden" name="regra_id" value="<?php echo geAdminH((string) $regra['id']); ?>">
        <div class="display-flex row row-full padding-x-md padding-y-md border-bottom">
            <h3>Nova tarefa executável</h3>
        </div>
        <div class="display-flex row row-full padding-x-md padding-y-md border-bottom gap-y-md flex-wrap">
            <?php
            $selects = [
                ['verbo_id', 'Ação', $catalogos['verbos'], true],
                ['tipo_tarefa_id', 'Documento', $catalogos['tipos'], true],
                ['destino_id', 'Destino', $catalogos['destinos'], false],
                ['meio_id', 'Sistema', $catalogos['meios'], true],
            ];
            foreach ($selects as [$nomeCampo, $rotulo, $opcoes, $obrigatorio]): ?>
            <div class="col">
                <label for="ge-etapa-<?php echo geAdminH($nomeCampo); ?>"><?php echo geAdminH($rotulo); ?><?php echo $obrigatorio ? ' <span class="label-hint-obrigatorio">*obrigatório</span>' : ''; ?></label>
                <select class="width-300 height-md" id="ge-etapa-<?php echo geAdminH($nomeCampo); ?>" name="<?php echo geAdminH($nomeCampo); ?>"<?php echo $obrigatorio ? ' required' : ''; ?>>
                    <option value="">Selecione</option>
                    <?php foreach ($opcoes as $opcao): ?>
                    <option value="<?php echo geAdminH((string) ($opcao['id'] ?? '')); ?>"><?php echo geAdminH((string) ($opcao['nome'] ?? '')); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endforeach; ?>
        </div>
        <div class="display-flex row row-full padding-x-md padding-y-md border-bottom gap-y-md flex-wrap">
            <div class="col">
                <label for="ge-etapa-estado">Estado inicial <span class="label-hint-obrigatorio">*obrigatório</span></label>
                <select class="width-300 height-md" id="ge-etapa-estado" name="estado_inicial" required>
                    <?php foreach (GestaoExpedicoesEstados::INICIAIS as $valorEstado => $rotuloEstado): ?>
                    <option value="<?php echo geAdminH($valorEstado); ?>"<?php echo $valorEstado === 'pendente' ? ' selected' : ''; ?>><?php echo geAdminH($rotuloEstado); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col">
                <label for="ge-etapa-prioridade">Prioridade mínima <span class="label-hint-obrigatorio">*obrigatório</span></label>
                <select class="width-300 height-md" id="ge-etapa-prioridade" name="prioridade_minima" required>
                    <option value="baixo">Baixa</option>
                    <option value="medio" selected>Média</option>
                    <option value="alto">Alta</option>
                    <option value="urgente">Urgente</option>
                    <option value="critico">Crítica</option>
                </select>
            </div>
            <div class="col">
                <label for="ge-etapa-area">Área <span class="label-hint-obrigatorio">*obrigatório</span></label>
                <select class="width-300 height-md" id="ge-etapa-area" name="area" required>
                    <option value="cartorio" selected>Cartório</option>
                    <option value="gabinete">Gabinete</option>
                </select>
            </div>
            <div class="col">
                <label for="ge-etapa-prazo">Prazo em dias corridos</label>
                <input type="number" class="width-300 height-md" id="ge-etapa-prazo" name="prazo_dias" min="1" step="1" placeholder="Opcional">
            </div>
            <div class="col">
                <label for="ge-etapa-titular">Titular da etapa</label>
                <select class="width-400 height-md" id="ge-etapa-titular" name="responsavel_id" data-ge-titular-area="ge-etapa-area">
                    <?php geAdminOpcoesTitular($catalogos['titulares'] ?? [], 'cartorio', ''); ?>
                </select>
            </div>
        </div>
        <div class="display-flex row row-full justify-end gap-y-md padding-x-md padding-y-md border-top">
            <button type="button" class="btn btn-secondary height-md" data-nav-href="/frame.php?page=gestaoexpedicoesregras">Voltar</button>
            <button type="submit" class="btn btn-primary height-md">Incluir tarefa</button>
        </div>
    </form>
    <?php endif; ?>
</section>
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
<section id="ge-alocacao" class="container-full card-page" aria-labelledby="ge-alocacao-titulo">
    <div class="display-flex row row-full align-center padding-x-md padding-y-md border-bottom">
        <h2 id="ge-alocacao-titulo">Alocação e duração</h2>
    </div>
    <div class="display-flex row row-full padding-x-md padding-y-sm">
        <p>O titular vale para as próximas tarefas desta regra. Expedições já criadas mantêm o responsável gravado na tarefa.</p>
    </div>
    <?php if ($regra === null): ?>
    <div class="display-flex row row-full padding-x-md padding-y-md">
        <p>Abra uma regra pela listagem para configurar o titular e a duração.</p>
    </div>
    <?php elseif ($etapas === []): ?>
    <div class="display-flex col col-full register border-bottom">
        <div class="display-flex row row-full padding-x-sm padding-y-sm">
            <span class="padding-y-md major-info">Nenhuma tarefa executável para configurar.</span>
        </div>
    </div>
    <?php else: ?>
        <?php foreach ($etapas as $etapa):
            $etapaId = (string) ($etapa['id'] ?? '');
            $prazo = $etapa['prazo_dias'] ?? null;
            $titularAtual = (string) ($etapa['responsavel_id'] ?? '');
            $areaEtapa = (string) ($etapa['area'] ?? 'cartorio');
            ?>
        <form class="display-flex col col-full register border-bottom" data-ge-form="alocacao" data-ge-alocacao="/api/gestao-expedicoes/admin/etapas-alocacao.php" data-ge-prazo="/api/gestao-expedicoes/admin/etapas-prazo.php">
            <input type="hidden" name="etapa_id" value="<?php echo geAdminH($etapaId); ?>">
            <div class="display-flex row row-full padding-x-sm padding-y-sm flex-wrap gap-y-md align-center">
                <div class="col width-500">
                    <span class="minor-info">Tarefa executável</span>
                    <span class="major-info"><?php echo (int) ($etapa['ordem'] ?? 0); ?>. <?php echo geAdminH(geAdminNome($nomes, $etapa['verbo_id'] ?? '') . ' — ' . geAdminNome($nomes, $etapa['tipo_tarefa_id'] ?? '')); ?></span>
                </div>
                <div class="col">
                    <label for="ge-alocacao-<?php echo geAdminH($etapaId); ?>">Titular da etapa</label>
                    <select class="width-400 height-md" id="ge-alocacao-<?php echo geAdminH($etapaId); ?>" name="responsavel_id">
                        <?php geAdminOpcoesTitular($titulares, $areaEtapa, $titularAtual); ?>
                    </select>
                </div>
                <div class="col">
                    <label for="ge-prazo-<?php echo geAdminH($etapaId); ?>">Duração em dias corridos</label>
                    <input type="number" class="width-300 height-md" id="ge-prazo-<?php echo geAdminH($etapaId); ?>" name="prazo_dias" min="1" step="1" placeholder="Sem prazo" value="<?php echo $prazo === null || $prazo === '' ? '' : (int) $prazo; ?>">
                </div>
                <button type="submit" class="btn btn-primary height-md">Salvar</button>
            </div>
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
        $params = ['page' => 'gestaoexpedicoes'] + $filtros + $extra;

        return geAdminH(http_build_query(array_filter($params, static fn ($v) => $v !== '' && $v !== null)));
    };
    ?>
<main class="ge-page" aria-labelledby="ge-expedicoes-titulo">
    <header class="ge-header">
        <div><h1 id="ge-expedicoes-titulo">Gestão de Expedições</h1><p>Acompanhe e execute as expedições de atos e comunicações do TJBA.</p></div>
        <button type="button" class="ge-primary" id="ge-open-create">Nova expedição</button>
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
                <button type="button" class="ge-secondary" data-nav-href="/frame.php?<?php echo $query(['regra_id' => $regraFilaId, 'page_number' => 1]); ?>">Ver processos da regra</button>
                <?php endif; ?>
            </article>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>
    <section class="ge-filter-panel" aria-label="Filtros de expedições">
    <form class="ge-filters" method="get" action="/frame.php">
        <input type="hidden" name="page" value="gestaoexpedicoes">
        <label for="ge-filtro-situacao">Situação
            <select id="ge-filtro-situacao" name="situacao">
                <option value="em_andamento"<?php echo $filtros['situacao'] === 'em_andamento' ? ' selected' : ''; ?>>Em andamento</option>
                <option value="">Todas</option>
                <?php foreach (['em_andamento' => 'Em andamento', 'concluida' => 'Concluída', 'cancelada' => 'Cancelada'] as $valor => $rotulo): ?>
                <?php if ($valor === 'em_andamento') { continue; } ?>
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
        <button type="submit" class="ge-filter-submit">Filtrar</button>
    </form>
    </section>
    <section class="ge-list" aria-label="Lista de expedições">
    <p class="ge-count" aria-live="polite">Total: <?php echo (int) $config['total']; ?></p>
    <?php if ($config['itens'] === []): ?>
    <div class="ge-empty">
        <h2>Nenhuma expedição encontrada</h2>
        <p><?php echo ($filtros['situacao'] !== '' || $filtros['processo'] !== '' || $filtros['categoria_id'] !== '' || $filtros['regra_id'] !== '' || $filtros['vencimento'] !== '')
                ? 'Nenhuma expedição corresponde aos filtros.'
                : 'Nenhuma expedição cadastrada para os processos da sua lotação.'; ?></p>
        <button type="button" class="ge-primary" id="ge-empty-create">Nova expedição</button>
    </div>
    <?php else: ?>
    <div class="ge-table-scroll" tabindex="0" aria-label="Tabela de expedições. Use a rolagem horizontal para ver todas as colunas.">
        <table class="ge-table">
        <caption class="ge-visually-hidden">Lista de expedições</caption>
        <thead><tr><th scope="col">Prioridade</th><th scope="col">Processo</th><th scope="col">Etapa</th><th scope="col">Tipo</th><th scope="col">Subtarefas</th><th scope="col">Usuário</th><th scope="col">Tempo na fila</th><th scope="col"><span class="ge-visually-hidden">Ações</span></th></tr></thead>
        <tbody>
        <?php foreach ($config['itens'] as $item):
            $id = (string) ($item['id'] ?? '');
            $situacao = (string) ($item['situacao'] ?? '');
            $rotuloSituacao = ['em_andamento' => 'Em andamento', 'concluida' => 'Concluída', 'cancelada' => 'Cancelada'][$situacao] ?? $situacao;
            $statusEtapa = (string) ($item['etapa_status'] ?? $situacao);
            $statusIcon = ['em_andamento' => 'status-em-andamento.png', 'a_fazer' => 'status-pendente.png', 'pendente' => 'status-pendente.png', 'planejada' => 'status-planejado.png', 'bloqueada' => 'status-planejado.png', 'concluida' => 'status-concluido.png', 'cancelada' => 'status-cancelado.png'][$statusEtapa] ?? 'status-planejado.png';
            $priorityIcon = ['baixo' => 'priority-leve.png', 'medio' => 'priority-media.png', 'alto' => 'priority-alta.png', 'urgente' => 'priority-urgente.png', 'critico' => 'priority-critico.png'][(string) ($item['prioridade'] ?? 'medio')] ?? 'priority-media.png';
            $etapasTotal = (int) ($item['etapas_total'] ?? 0);
            $etapasConcluidas = (int) ($item['etapas_concluidas'] ?? 0);
            $percentual = $etapasTotal > 0 ? min(100, (int) round(($etapasConcluidas / $etapasTotal) * 100)) : 0;
            $responsavel = trim((string) ($item['responsavel_nome'] ?? ''));
            $iniciais = $responsavel === '' ? '—' : strtoupper(substr($responsavel, 0, 1) . (str_contains($responsavel, ' ') ? substr($responsavel, (int) strpos($responsavel, ' ') + 1, 1) : ''));
            $dataInicio = trim((string) ($item['iniciada_em'] ?? ''));
            $tempoFila = '—';
            if ($dataInicio !== '') {
                try {
                    $inicio = new DateTimeImmutable($dataInicio, new DateTimeZone('America/Bahia'));
                    $horas = max(0, (int) floor(($inicio->getTimestamp() - (new DateTimeImmutable('now', new DateTimeZone('America/Bahia')))->getTimestamp()) / -3600));
                    $tempoFila = $horas >= 24 ? (int) floor($horas / 24) . ' dias' : ($horas . ' horas');
                } catch (Throwable) {
                    $tempoFila = '—';
                }
            }
            $etapa = trim((string) ($item['etapa_atual'] ?? '')) ?: ($situacao === 'concluida' ? 'Expedição concluída' : ($situacao === 'cancelada' ? 'Expedição cancelada' : 'Sem etapa ativa'));
            $classeRaw = (string) ($item['classe_nome'] ?? '');
            $classeTxt = ClasseProcessualListagemHelper::textoListagem($classeRaw);
            $classeDestaque = ClasseProcessualListagemHelper::temDestaqueListagem($classeRaw);
            ?>
        <tr>
            <td><span class="ge-priority-cell" title="Prioridade: <?php echo geAdminH(geAdminRotuloPrioridade((string) ($item['prioridade'] ?? 'medio'))); ?>"><img src="/assets/icons/gestao-expedicoes/prioridade/<?php echo geAdminH($priorityIcon); ?>" alt=""></span></td>
            <td class="ge-process-cell"><strong><?php echo geAdminH((string) ($item['numero_processo'] ?? '')); ?></strong><small<?php echo $classeDestaque ? ' class="ge-classe-info"' : ''; ?>><?php echo geAdminH($classeTxt); ?></small><small><?php echo geAdminH((string) ($item['regra_nome'] ?? '')); ?></small></td>
            <td><span class="ge-status-cell"><img src="/assets/icons/gestao-expedicoes/status/<?php echo geAdminH($statusIcon); ?>" alt=""><span><?php echo geAdminH($etapa); ?><small><?php echo geAdminH($rotuloSituacao); ?></small></span></span></td>
            <td><?php echo geAdminH((string) ($item['categoria_nome'] ?? '')); ?></td>
            <td><span class="ge-progress" role="img" aria-label="<?php echo $etapasConcluidas; ?> de <?php echo $etapasTotal; ?> etapas concluídas"><span class="ge-progress-count"><?php echo $etapasConcluidas; ?>/<?php echo $etapasTotal; ?></span><span class="ge-progress-track" aria-hidden="true"><span class="ge-progress-fill" style="width:<?php echo $percentual; ?>%"></span></span></span></td>
            <td><span class="ge-responsible"><span class="ge-avatar" aria-hidden="true"><?php echo geAdminH($iniciais); ?></span><?php echo geAdminH($responsavel !== '' ? $responsavel : 'Não atribuído'); ?></span></td>
            <td><?php echo geAdminH($tempoFila); ?></td>
            <td><a class="ge-row-link" href="/frame.php?page=gestaoexpedicoesdetalhe&amp;id=<?php echo rawurlencode($id); ?>">Abrir</a></td>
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
}

/** @param list<array<string,mixed>> $categorias */
function geAdminFormExpedicao(array $categorias, bool $emPainel = false, bool $abrirAoCarregar = false): void
{
    ?>
<dialog class="ge-drawer" id="ge-expedicao-drawer" aria-labelledby="ge-nova-titulo"<?php echo $abrirAoCarregar ? ' data-ge-auto-open="true"' : ''; ?>>
    <form id="ge-form-expedicao" class="ge-drawer-form" data-ge-form="expedicao" data-ge-criar="/api/gestao-expedicoes/expedicoes-criar.php" data-ge-processo="/api/gestao-expedicoes/processos.php" data-ge-regras="/api/gestao-expedicoes/regras.php" data-ge-previsao="/api/gestao-expedicoes/previsao.php">
        <header class="ge-drawer-header"><div><h2 id="ge-nova-titulo">Nova expedição</h2><p>Crie uma nova expedição e defina as regras de execução.</p></div><button type="button" class="ge-icon-button" data-ge-close-drawer aria-label="Fechar painel">Fechar</button></header>
        <div class="ge-drawer-content">
        <input type="hidden" name="processo_id" id="ge-processo-id" value="">
        <label class="ge-field" for="ge-processo-numero">Processo <span aria-hidden="true">*</span>
            <input type="text" id="ge-processo-numero" name="processo" inputmode="numeric" placeholder="0000000-00.0000.0.00.0000" autocomplete="off" aria-describedby="ge-processo-ajuda" required>
            <small id="ge-processo-ajuda" aria-live="polite">Informe o número completo do processo.</small>
        </label>
        <label class="ge-field" for="ge-expedicao-categoria">Categoria <span aria-hidden="true">*</span>
            <select id="ge-expedicao-categoria" name="categoria_id" required><option value="">Selecione o tipo</option><?php foreach ($categorias as $categoria): ?><option value="<?php echo geAdminH((string) ($categoria['id'] ?? '')); ?>"><?php echo geAdminH((string) ($categoria['nome'] ?? '')); ?></option><?php endforeach; ?></select>
        </label>
        <label class="ge-field" for="ge-expedicao-regra">Regra de tarefas <span aria-hidden="true">*</span>
            <select id="ge-expedicao-regra" name="regra_id" required disabled><option value="">Selecione o tipo primeiro</option></select>
        </label>
        <fieldset class="ge-priority"><legend>Prioridade operacional</legend><div class="ge-priority-options">
            <?php foreach (['baixo' => ['Leve', 'priority-leve.png'], 'medio' => ['Média', 'priority-media.png'], 'alto' => ['Alta', 'priority-alta.png'], 'urgente' => ['Urgente', 'priority-urgente.png'], 'critico' => ['Crítica', 'priority-critico.png']] as $valor => [$rotulo, $icone]): ?>
            <label><input type="radio" name="prioridade" value="<?php echo geAdminH($valor); ?>"<?php echo $valor === 'medio' ? ' checked' : ''; ?>><img src="/assets/icons/gestao-expedicoes/prioridade/<?php echo geAdminH($icone); ?>" alt=""><span><?php echo geAdminH($rotulo); ?></span></label>
            <?php endforeach; ?>
        </div></fieldset>
        <section id="ge-previsao" class="ge-preview-wrap" hidden>
            <div class="ge-preview"><header class="ge-preview-head"><h3>Etapas previstas</h3></header><ol id="ge-previsao-lista"></ol></div>
            <div class="ge-preview-due"><header class="ge-preview-head"><div><h3>Vencimentos</h3><p>Prazos estimados para as etapas.</p></div></header><ul id="ge-previsao-vencimentos"></ul></div>
            <p class="ge-preview-note">Os vencimentos são calculados a partir da liberação de cada etapa. Tarefas bloqueadas recebem prazo quando forem liberadas.</p>
        </section>
        <div id="ge-confirmacao" class="ge-confirmation display-none" aria-live="polite"><p>Confirme o cadastro para criar a expedição e as tarefas previstas.</p></div>
        </div>
        <footer class="ge-drawer-footer">
            <button type="button" class="ge-secondary" data-ge-close-drawer><?php echo $emPainel ? 'Cancelar' : 'Voltar'; ?></button>
            <button type="submit" class="ge-primary" id="ge-expedicao-salvar" disabled>Revisar cadastro</button>
        </footer>
    </form>
</dialog>
    <?php
}
