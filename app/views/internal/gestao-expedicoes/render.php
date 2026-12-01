<?php
declare(strict_types=1);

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
    return $estado === 'concluida' ? 'Concluída' : 'Pendente';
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
 * @param array<string, string> $atalhos
 */
function geAdminAbrir(string $titulo, string $pagina, array $atalhos, string $csrf, ?string $erro): void
{
    ?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <title><?php echo geAdminH($titulo); ?></title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php include __DIR__ . '/../_internal_head_styles.php'; ?>
    <link rel="stylesheet" href="https://cdn-uicons.flaticon.com/3.0.0/uicons-regular-rounded/css/uicons-regular-rounded.css">
    <?php include __DIR__ . '/../_toast_script.php'; ?>
</head>
<body class="page-internal">
<div class="spacing-top-page"></div>
<div class="header-page">
    <div class="location">
        <span class="all">Interno - Gestão de Expedições -</span>
        <span class="specific"><?php echo geAdminH($titulo); ?></span>
    </div>
    <h1 class="title-page"><?php echo geAdminH($titulo); ?></h1>
</div>
<div id="ge-admin" data-csrf="<?php echo geAdminH($csrf); ?>" data-page="<?php echo geAdminH($pagina); ?>">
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
 * @param array{verbos:list<array<string,mixed>>,tipos:list<array<string,mixed>>,destinos:list<array<string,mixed>>,meios:list<array<string,mixed>>,alocacoes:list<array<string,mixed>>} $catalogos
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
                ['verbo_id', 'Verbo', $catalogos['verbos'], true],
                ['tipo_tarefa_id', 'Tipo de tarefa', $catalogos['tipos'], true],
                ['destino_id', 'Destino', $catalogos['destinos'], true],
                ['meio_id', 'Meio', $catalogos['meios'], true],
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
                    <option value="pendente" selected>Pendente</option>
                    <option value="concluida">Concluída</option>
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
                <label for="ge-etapa-alocacao">Alocação</label>
                <select class="width-400 height-md" id="ge-etapa-alocacao" name="alocacao_regra_id">
                    <option value="">Sem alocação</option>
                    <?php foreach ($catalogos['alocacoes'] as $alocacao): ?>
                    <option value="<?php echo geAdminH((string) ($alocacao['id'] ?? '')); ?>"><?php echo geAdminH(trim((string) ($alocacao['regra'] ?? '') . ' — ' . (string) ($alocacao['descricao'] ?? ''))); ?></option>
                    <?php endforeach; ?>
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
 * @param list<array<string,mixed>> $alocacoes
 */
function geAdminAlocacao(?array $regra, array $nomes, array $alocacoes): void
{
    $etapas = is_array($regra) && is_array($regra['etapas'] ?? null) ? $regra['etapas'] : [];
    ?>
<section id="ge-alocacao" class="container-full card-page" aria-labelledby="ge-alocacao-titulo">
    <div class="display-flex row row-full align-center padding-x-md padding-y-md border-bottom">
        <h2 id="ge-alocacao-titulo">Alocação e duração</h2>
    </div>
    <?php if ($regra === null): ?>
    <div class="display-flex row row-full padding-x-md padding-y-md">
        <p>Abra uma regra pela listagem para configurar alocação e duração.</p>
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
            $alocacaoAtual = (string) ($etapa['alocacao_regra_id'] ?? '');
            ?>
        <form class="display-flex col col-full register border-bottom" data-ge-form="alocacao" data-ge-alocacao="/api/gestao-expedicoes/admin/etapas-alocacao.php" data-ge-prazo="/api/gestao-expedicoes/admin/etapas-prazo.php">
            <input type="hidden" name="etapa_id" value="<?php echo geAdminH($etapaId); ?>">
            <div class="display-flex row row-full padding-x-sm padding-y-sm flex-wrap gap-y-md align-center">
                <div class="col width-500">
                    <span class="minor-info">Tarefa executável</span>
                    <span class="major-info"><?php echo (int) ($etapa['ordem'] ?? 0); ?>. <?php echo geAdminH(geAdminNome($nomes, $etapa['verbo_id'] ?? '') . ' — ' . geAdminNome($nomes, $etapa['tipo_tarefa_id'] ?? '')); ?></span>
                </div>
                <div class="col">
                    <label for="ge-alocacao-<?php echo geAdminH($etapaId); ?>">Alocação</label>
                    <select class="width-400 height-md" id="ge-alocacao-<?php echo geAdminH($etapaId); ?>" name="alocacao_regra_id">
                        <option value="">Sem alocação</option>
                        <?php foreach ($alocacoes as $alocacao):
                            $alocacaoId = (string) ($alocacao['id'] ?? '');
                            ?>
                        <option value="<?php echo geAdminH($alocacaoId); ?>"<?php echo $alocacaoId === $alocacaoAtual ? ' selected' : ''; ?>><?php echo geAdminH(trim((string) ($alocacao['regra'] ?? '') . ' — ' . (string) ($alocacao['descricao'] ?? ''))); ?></option>
                        <?php endforeach; ?>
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
 *   filtros:array{situacao:string,processo:string,categoria_id:string,vencimento:string},
 *   categorias:list<array<string,mixed>>
 * } $config
 */
function geAdminListaExpedicoes(array $config): void
{
    $filtros = $config['filtros'];
    $query = static function (array $extra) use ($filtros): string {
        $params = ['page' => 'gestaoexpedicoes'] + $filtros + $extra;

        return geAdminH(http_build_query(array_filter($params, static fn ($v) => $v !== '' && $v !== null)));
    };
    ?>
<section class="container-full card-page" aria-labelledby="ge-expedicoes-titulo">
    <div class="card-title">
        <div class="display-flex col col-fit justify-start">
            <h2 id="ge-expedicoes-titulo" class="title-page">Expedições</h2>
        </div>
        <div class="display-flex row row-fit justify-end align-center">
            <button type="button" class="btn btn-primary height-md" data-nav-href="/frame.php?page=gestaoexpedicoescreate">Nova expedição</button>
        </div>
    </div>
    <div class="display-flex row row-full padding-x-lg padding-y-md border-bottom">
        <p>Acompanhamento das expedições visíveis pela lotação do processo.</p>
    </div>
    <form class="display-flex row row-full padding-x-md padding-y-md border-bottom flex-wrap gap-y-md align-end" method="get" action="/frame.php">
        <input type="hidden" name="page" value="gestaoexpedicoes">
        <div class="col">
            <label for="ge-filtro-situacao">Estado</label>
            <select class="width-300 height-md" id="ge-filtro-situacao" name="situacao">
                <option value="">Todos</option>
                <?php foreach (['em_andamento' => 'Em andamento', 'concluida' => 'Concluída', 'cancelada' => 'Cancelada'] as $valor => $rotulo): ?>
                <option value="<?php echo geAdminH($valor); ?>"<?php echo $filtros['situacao'] === $valor ? ' selected' : ''; ?>><?php echo geAdminH($rotulo); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col">
            <label for="ge-filtro-processo">Processo</label>
            <input type="text" class="width-400 height-md" id="ge-filtro-processo" name="processo" value="<?php echo geAdminH($filtros['processo']); ?>" placeholder="0000000-00.0000.0.00.0000">
        </div>
        <div class="col">
            <label for="ge-filtro-tipo">Tipo</label>
            <select class="width-400 height-md" id="ge-filtro-tipo" name="categoria_id">
                <option value="">Todos</option>
                <?php foreach ($config['categorias'] as $categoria): ?>
                <option value="<?php echo geAdminH((string) ($categoria['id'] ?? '')); ?>"<?php echo (string) ($categoria['id'] ?? '') === $filtros['categoria_id'] ? ' selected' : ''; ?>><?php echo geAdminH((string) ($categoria['nome'] ?? '')); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col">
            <label for="ge-filtro-vencimento">Vencimento até</label>
            <input type="date" class="width-300 height-md" id="ge-filtro-vencimento" name="vencimento" value="<?php echo geAdminH($filtros['vencimento']); ?>">
        </div>
        <button type="submit" class="btn btn-secondary height-md">Filtrar</button>
    </form>
    <div class="display-flex col col-full register border-bottom">
        <div class="display-flex row row-full padding-x-sm padding-y-sm">
            <span class="padding-y-md major-info">Total: <?php echo (int) $config['total']; ?></span>
        </div>
    </div>
    <?php if ($config['itens'] === []): ?>
    <div class="display-flex col col-full register border-bottom">
        <div class="display-flex row row-full padding-x-sm padding-y-sm">
            <span class="padding-y-md major-info"><?php echo ($filtros['situacao'] !== '' || $filtros['processo'] !== '' || $filtros['categoria_id'] !== '' || $filtros['vencimento'] !== '')
                ? 'Nenhuma expedição corresponde aos filtros.'
                : 'Nenhuma expedição cadastrada para os processos da sua lotação.'; ?></span>
        </div>
    </div>
    <?php else: ?>
        <?php foreach ($config['itens'] as $item):
            $id = (string) ($item['id'] ?? '');
            $situacao = (string) ($item['situacao'] ?? '');
            $rotuloSituacao = ['em_andamento' => 'Em andamento', 'concluida' => 'Concluída', 'cancelada' => 'Cancelada'][$situacao] ?? $situacao;
            ?>
        <div class="display-flex col col-full register border-bottom">
            <div class="display-flex row row-full justify-between padding-x-sm padding-y-sm align-center flex-wrap gap-y-sm">
                <div class="display-flex row row-fit justify-start gap-y-sm align-center flex-wrap">
                    <div class="col width-400">
                        <span class="minor-info">Processo</span>
                        <span class="major-info"><?php echo geAdminH((string) ($item['numero_processo'] ?? '')); ?></span>
                    </div>
                    <div class="col width-400">
                        <span class="minor-info">Tipo</span>
                        <span class="major-info"><?php echo geAdminH((string) ($item['categoria_nome'] ?? '')); ?></span>
                    </div>
                    <div class="col width-400">
                        <span class="minor-info">Regra</span>
                        <span class="major-info"><?php echo geAdminH((string) ($item['regra_nome'] ?? '')); ?></span>
                    </div>
                    <div class="col width-300">
                        <span class="minor-info">Estado</span>
                        <span class="major-info"><?php echo geAdminH($rotuloSituacao); ?></span>
                    </div>
                    <div class="col width-300">
                        <span class="minor-info">Vencimento</span>
                        <span class="major-info"><?php echo geAdminH((string) ($item['proximo_vencimento'] ?? '—')); ?></span>
                    </div>
                </div>
                <div class="display-flex row row-fit justify-end">
                    <button type="button" class="btn btn-secondary-outline height-md" data-nav-href="/frame.php?page=gestaoexpedicoesdetalhe&amp;id=<?php echo geAdminH($id); ?>">Abrir</button>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    <?php endif; ?>
    <?php if ((int) $config['paginas'] > 1):
        $atual = (int) $config['paginaAtual'];
        $totalPaginas = (int) $config['paginas'];
        $inicio = max(1, min($atual - 2, $totalPaginas - 4));
        $fim = min($totalPaginas, $inicio + 4);
        ?>
    <div class="display-flex row row-full justify-between padding-x-md padding-y-md">
        <span class="pagination-info">Página <?php echo $atual; ?> de <?php echo $totalPaginas; ?></span>
        <div class="pagination-controls">
            <button type="button" class="pagination-symbol<?php echo $atual <= 1 ? ' disabled' : ''; ?>" <?php if ($atual > 1): ?>data-nav-href="/frame.php?<?php echo $query(['page_number' => $atual - 1]); ?>"<?php else: ?>disabled aria-disabled="true"<?php endif; ?>>‹</button>
            <?php for ($n = $inicio; $n <= $fim; $n++): ?>
            <button type="button" class="pagination-number<?php echo $n === $atual ? ' active' : ''; ?>" <?php if ($n !== $atual): ?>data-nav-href="/frame.php?<?php echo $query(['page_number' => $n]); ?>"<?php else: ?>disabled<?php endif; ?>><?php echo $n; ?></button>
            <?php endfor; ?>
            <button type="button" class="pagination-symbol<?php echo $atual >= $totalPaginas ? ' disabled' : ''; ?>" <?php if ($atual < $totalPaginas): ?>data-nav-href="/frame.php?<?php echo $query(['page_number' => $atual + 1]); ?>"<?php else: ?>disabled aria-disabled="true"<?php endif; ?>>›</button>
        </div>
    </div>
    <?php endif; ?>
</section>
    <?php
}

/** @param list<array<string,mixed>> $categorias */
function geAdminFormExpedicao(array $categorias): void
{
    ?>
<section class="container-full card-page" aria-labelledby="ge-nova-titulo" id="ge-card-nova">
    <div class="card-title">
        <div class="display-flex col col-fit justify-start">
            <h2 id="ge-nova-titulo" class="title-page">Nova expedição</h2>
        </div>
    </div>
    <div class="display-flex row row-full padding-x-lg padding-y-md border-bottom">
        <p>O cadastro usa a regra ativa do tipo selecionado e cria as tarefas previstas.</p>
    </div>
    <form id="ge-form-expedicao" data-ge-form="expedicao" data-ge-criar="/api/gestao-expedicoes/expedicoes-criar.php" data-ge-processo="/api/gestao-expedicoes/processos.php" data-ge-regras="/api/gestao-expedicoes/regras.php" data-ge-previsao="/api/gestao-expedicoes/previsao.php">
        <input type="hidden" name="processo_id" id="ge-processo-id" value="">
        <div class="display-flex row row-full padding-x-md padding-y-md border-bottom flex-wrap gap-y-md">
            <div class="col">
                <label for="ge-processo-numero">Número do processo <span class="label-hint-obrigatorio">*obrigatório</span></label>
                <input type="text" class="width-400 height-md" id="ge-processo-numero" name="processo" placeholder="0000000-00.0000.0.00.0000" autocomplete="off">
            </div>
            <div class="col">
                <label for="ge-expedicao-categoria">Tipo de expedição <span class="label-hint-obrigatorio">*obrigatório</span></label>
                <select class="width-400 height-md" id="ge-expedicao-categoria" name="categoria_id" required>
                    <option value="">Selecione o tipo</option>
                    <?php foreach ($categorias as $categoria): ?>
                    <option value="<?php echo geAdminH((string) ($categoria['id'] ?? '')); ?>"><?php echo geAdminH((string) ($categoria['nome'] ?? '')); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col">
                <label for="ge-expedicao-regra">Regra <span class="label-hint-obrigatorio">*obrigatório</span></label>
                <select class="width-400 height-md" id="ge-expedicao-regra" name="regra_id" required disabled>
                    <option value="">Selecione o tipo primeiro</option>
                </select>
            </div>
            <div class="col">
                <label for="ge-expedicao-prioridade">Prioridade <span class="label-hint-obrigatorio">*obrigatório</span></label>
                <select class="width-300 height-md" id="ge-expedicao-prioridade" name="prioridade" required>
                    <option value="baixo">Baixa</option>
                    <option value="medio" selected>Média</option>
                    <option value="alto">Alta</option>
                    <option value="urgente">Urgente</option>
                    <option value="critico">Crítica</option>
                </select>
            </div>
        </div>
        <div id="ge-previsao" class="display-flex col col-full border-bottom" hidden>
            <div class="display-flex row row-full padding-x-md padding-y-md">
                <h3>Prévia da sequência e dos vencimentos</h3>
            </div>
            <div id="ge-previsao-lista"></div>
            <p class="minor-info padding-x-md padding-y-sm">O vencimento estimado de cada etapa seguinte começa na data da anterior. A materialização grava o vencimento ao liberar a tarefa.</p>
        </div>
        <div id="ge-confirmacao" class="display-none">
            <div class="display-flex row row-full padding-x-md padding-y-md border-bottom">
                <p>Confirme o cadastro para criar a expedição e as tarefas previstas.</p>
            </div>
        </div>
        <div class="display-flex row row-full justify-end gap-y-md padding-x-md padding-y-md border-top">
            <button type="button" class="btn btn-secondary height-md" data-nav-href="/frame.php?page=gestaoexpedicoes">Voltar</button>
            <button type="submit" class="btn btn-primary height-md" id="ge-expedicao-salvar" disabled>Revisar cadastro</button>
        </div>
    </form>
</section>
    <?php
}
