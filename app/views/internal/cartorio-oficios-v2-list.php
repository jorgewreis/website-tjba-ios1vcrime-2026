<?php
declare(strict_types=1);

header('Content-Type: text/html; charset=UTF-8');
require_once __DIR__ . '/../../services/OficiosCartorioService.php';
require_once __DIR__ . '/../../helpers/OficiosCartorioTipos.php';
require_once __DIR__ . '/../../helpers/Conection.php';
require_once __DIR__ . '/../../helpers/ProcessoBlocoListagemHelper.php';

$connection = Conection::getInstance()->getConnection();
$service = new OficiosCartorioService($connection);
$anos = $service->listAnosComOficios();
$ano = trim((string) ($_GET['ano'] ?? ''));
if ($ano === '' || !in_array((int) $ano, $anos, true)) {
    $ano = $anos !== [] ? (string) (in_array((int) date('Y'), $anos, true) ? date('Y') : $anos[0]) : '';
}
$status = trim((string) ($_GET['status'] ?? ''));
$termo = trim((string) ($_GET['oficio'] ?? ''));
$pagina = max(1, (int) ($_GET['page_number'] ?? 1));
$porPagina = 15;
$filtros = ['status' => $status, 'oficio' => $termo, 'ano' => $ano];
$resultado = $service->listOficios($filtros, $porPagina, ($pagina - 1) * $porPagina);
$total = (int) ($resultado['total'] ?? 0);
$paginas = max(1, (int) ceil($total / $porPagina));
if ($pagina > $paginas) {
    $pagina = $paginas;
    $resultado = $service->listOficios($filtros, $porPagina, ($pagina - 1) * $porPagina);
}
$linhas = ProcessoBlocoListagemHelper::appendBlocoData($connection, $resultado['rows'] ?? []);
$tipos = OficiosCartorioTipos::todos();
$excecoes = [];
try {
    $excecoes = (new OficiosCartorioFluxosRepository($connection))->excecoes();
} catch (Throwable $ignored) {
    // A migração é aplicada pelo deploy; CCM permanece o padrão até ela existir.
}

function oficiosV2H(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function oficiosV2StatusLabel(string $status): string
{
    return match ($status) {
        'pendente' => 'Pendente', 'finalizada' => 'Concluído', 'cancelada' => 'Cancelado', default => $status,
    };
}

function oficiosV2FlowLabel(array $row): string
{
    if (($row['FormaCumprimento'] ?? '') === 'ccm') return 'CCM';
    $meios = ['email' => 'E-mail', 'malote_digital' => 'Malote digital', 'pessoalmente' => 'Pessoalmente'];
    return 'Envio e juntada · ' . ($meios[(string) ($row['MeioEnvio'] ?? '')] ?? 'Cartório');
}
?>
<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Ofícios do Cartório</title>
    <?php include __DIR__ . '/_internal_head_styles.php'; ?>
    <link rel="stylesheet" href="/assets/css/modules/cartorio/oficios-v2.css?v=<?php echo (int) (@filemtime(__DIR__ . '/../../../public/assets/css/modules/cartorio/oficios-v2.css') ?: time()); ?>">
    <?php include __DIR__ . '/_toast_script.php'; ?>
</head>
<body class="page-internal ofc2-page">
    <div class="spacing-top-page"></div>
    <header class="header-page"><div class="location"><span class="all">Interno - Cartório - Ofícios -</span><span class="specific">Nova interface</span></div></header>
    <main class="container-full card-page ofc2-shell">
        <div class="ofc2-heading">
            <div><span class="ofc2-eyebrow">Cartório · Controle de expedição</span><h1 class="title-page">Ofícios</h1><p>CCM é o padrão nesta interface; os tipos excepcionais configurados seguem envio e juntada. A página atual mantém seu cadastro legado.</p></div>
            <div class="ofc2-toolbar">
                <a class="btn btn-secondary-outline" href="/frame.php?page=oficioscartorio">Página atual</a>
                <a class="btn btn-secondary-outline" href="/frame.php?page=oficiosrules">Regra de alocação</a>
                <a class="btn btn-secondary-outline" href="/frame.php?page=oficiosfluxos">Configurar exceções</a>
                <button class="btn btn-primary" type="button" id="ofc2-new">Novo ofício</button>
            </div>
        </div>

        <form class="ofc2-filters" method="get" action="/frame.php">
            <input type="hidden" name="page" value="oficioscartorio2">
            <label>Pesquisar ofício ou processo<input name="oficio" value="<?php echo oficiosV2H($termo); ?>" placeholder="Número do ofício ou CNJ"></label>
            <label>Status<select name="status"><option value="">Todos</option><?php foreach (['pendente'=>'Pendente','finalizada'=>'Concluído','cancelada'=>'Cancelado'] as $value=>$label): ?><option value="<?php echo $value; ?>"<?php echo $status === $value ? ' selected' : ''; ?>><?php echo $label; ?></option><?php endforeach; ?></select></label>
            <label>Ano<select name="ano"><option value="">Todos</option><?php foreach ($anos as $itemAno): ?><option value="<?php echo (int) $itemAno; ?>"<?php echo $ano === (string) $itemAno ? ' selected' : ''; ?>><?php echo (int) $itemAno; ?></option><?php endforeach; ?></select></label>
            <button class="btn btn-secondary" type="submit">Filtrar</button>
        </form>

        <section class="ofc2-list" aria-label="Lista de ofícios">
            <?php if ($linhas === []): ?>
                <div class="ofc2-empty"><strong>Nenhum ofício encontrado</strong><span>Ajuste os filtros ou cadastre um novo ofício.</span></div>
            <?php endif; ?>
            <?php foreach ($linhas as $row):
                $id = (string) ($row['IdOficio'] ?? '');
                $subtarefas = $row['SubtarefasAll'] ?? [];
                $editavel = ($row['Status'] ?? '') === 'pendente'
                    || (($row['Status'] ?? '') === 'finalizada' && ($row['FormaCumprimento'] ?? '') === 'ccm' && $subtarefas === []);
                foreach ($subtarefas as $etapa) if (($etapa['status'] ?? '') === 'concluida') $editavel = false;
                $processoHref = trim((string) ($row['bloco_processo_abrir_href'] ?? ''));
                $abertas = $row['Subtarefas'] ?? [];
                $meios = ['email'=>'E-mail','malote_digital'=>'Malote digital','pessoalmente'=>'Pessoalmente'];
                $numeroOficio = (string) (($row['NumeroSeq'] ?? '') . '/' . ($row['Ano'] ?? ''));
            ?>
            <article class="ofc2-card">
                <div class="ofc2-card-main">
                    <div class="ofc2-card-top"><span class="ofc2-number">Ofício <?php echo oficiosV2H($numeroOficio); ?></span><span class="ofc2-status status-<?php echo oficiosV2H((string) ($row['Status'] ?? '')); ?>"><?php echo oficiosV2H(oficiosV2StatusLabel((string) ($row['Status'] ?? ''))); ?></span></div>
                    <h2><?php echo oficiosV2H((string) ($row['TipoOficio'] ?? '')); ?></h2>
                    <div class="ofc2-details"><span><b>Processo</b><?php echo oficiosV2H((string) ($row['Processo'] ?? '—')); ?></span><span><b>Fluxo</b><?php echo oficiosV2H(oficiosV2FlowLabel($row)); ?></span><span><b>Cadastrado</b><?php echo oficiosV2H((string) ($row['Data'] ?? '')); ?></span></div>
                    <?php if (($row['Status'] ?? '') === 'pendente' && $abertas !== []): ?>
                    <div class="ofc2-stage" aria-label="Etapas pendentes">
                        <?php foreach ($abertas as $stage):
                            $stageType = (string) ($stage['tipo'] ?? '');
                            $stageName = $stageType === OficiosCartorioSubtarefasRepository::TIPO_ENVIAR ? 'Enviar ofício' : 'Juntar termo de envio';
                        ?>
                        <div><span class="ofc2-stage-dot"></span><span><?php echo oficiosV2H($stageName); ?></span><button type="button" class="btn btn-primary-outline ofc2-complete" data-task-id="<?php echo oficiosV2H((string) ($stage['id'] ?? '')); ?>">Concluir etapa</button></div>
                        <?php endforeach; ?>
                    </div><?php endif; ?>
                    <?php if (!empty($row['Alocados'])): ?><div class="ofc2-assignees"><b>Responsáveis</b><?php foreach ($row['Alocados'] as $assigned): ?><span title="<?php echo oficiosV2H((string) ($assigned['nome_completo'] ?? '')); ?>"><?php echo oficiosV2H((string) ($assigned['iniciais'] ?? '')); ?></span><?php endforeach; ?></div><?php endif; ?>
                </div>
                <div class="ofc2-actions">
                    <?php if ($processoHref !== ''): ?><a class="btn btn-secondary-outline" href="<?php echo oficiosV2H($processoHref); ?>">Ver processo</a><?php else: ?><button class="btn btn-secondary-outline" type="button" disabled>Sem processo vinculado</button><?php endif; ?>
                    <button class="btn btn-secondary-outline ofc2-detail" type="button" data-number="<?php echo oficiosV2H($numeroOficio); ?>" data-type="<?php echo oficiosV2H((string) ($row['TipoOficio'] ?? '')); ?>" data-process="<?php echo oficiosV2H((string) ($row['Processo'] ?? '—')); ?>" data-flow="<?php echo oficiosV2H(oficiosV2FlowLabel($row)); ?>" data-status="<?php echo oficiosV2H(oficiosV2StatusLabel((string) ($row['Status'] ?? ''))); ?>" data-created="<?php echo oficiosV2H((string) ($row['Data'] ?? '')); ?>" data-process-href="<?php echo oficiosV2H($processoHref); ?>">Detalhes</button>
                    <?php if ($editavel): ?><button class="btn btn-primary-outline ofc2-edit" type="button" data-id="<?php echo oficiosV2H($id); ?>" data-process="<?php echo oficiosV2H((string) ($row['Processo'] ?? '')); ?>" data-type="<?php echo oficiosV2H((string) ($row['TipoOficio'] ?? '')); ?>" data-flow="<?php echo oficiosV2H((string) ($row['FormaCumprimento'] ?? 'ccm')); ?>" data-mean="<?php echo oficiosV2H((string) ($row['MeioEnvio'] ?? '')); ?>">Editar</button><?php endif; ?>
                </div>
            </article>
            <?php endforeach; ?>
        </section>
        <footer class="ofc2-pagination"><span><?php echo $total; ?> ofício(s) · página <?php echo $pagina; ?> de <?php echo $paginas; ?></span><div><?php if ($pagina > 1): ?><a class="btn btn-secondary-outline" href="<?php echo oficiosV2H('/frame.php?' . http_build_query(['page'=>'oficioscartorio2','ano'=>$ano,'status'=>$status,'oficio'=>$termo,'page_number'=>$pagina-1])); ?>">Anterior</a><?php endif; ?><?php if ($pagina < $paginas): ?><a class="btn btn-secondary-outline" href="<?php echo oficiosV2H('/frame.php?' . http_build_query(['page'=>'oficioscartorio2','ano'=>$ano,'status'=>$status,'oficio'=>$termo,'page_number'=>$pagina+1])); ?>">Próxima</a><?php endif; ?></div></footer>
    </main>

    <dialog class="ofc2-layer" id="ofc2-dialog" aria-labelledby="ofc2-panel-title">
        <section class="ofc2-panel" id="ofc2-panel"><header><h2 id="ofc2-panel-title">Novo ofício</h2><button class="ofc2-close" type="button" id="ofc2-close" aria-label="Fechar painel">×</button></header>
            <div class="ofc2-panel-body">
                <form id="ofc2-form" novalidate>
                    <input type="hidden" name="id" id="ofc2-id">
                    <label>Número do processo <span class="ofc2-optional" id="ofc2-process-optional" hidden>opcional para tipo administrativo</span><input name="numero_processo" id="ofc2-process" inputmode="numeric" placeholder="0000000-00.0000.0.00.0000" autocomplete="off"></label>
                    <label>Tipo de ofício<select name="tipo_oficio" id="ofc2-type" required><option value="">Selecione</option><?php foreach ($tipos as $grupo=>$lista): ?><optgroup label="<?php echo oficiosV2H($grupo); ?>"><?php foreach ($lista as $tipo): ?><option value="<?php echo oficiosV2H($tipo); ?>"><?php echo oficiosV2H($tipo); ?></option><?php endforeach; ?></optgroup><?php endforeach; ?></select></label>
                    <p class="ofc2-flow-note" id="ofc2-flow-note">Selecione o tipo para ver o fluxo aplicado.</p>
                    <label id="ofc2-mean-wrap" hidden>Meio de envio<select name="meio_envio" id="ofc2-mean"><option value="">Selecione</option><option value="email">E-mail</option><option value="malote_digital">Malote digital</option><option value="pessoalmente">Pessoalmente</option></select></label>
                    <div class="ofc2-form-actions"><button class="btn btn-secondary" type="button" id="ofc2-cancel">Cancelar</button><button class="btn btn-primary" type="submit" id="ofc2-save">Cadastrar</button></div>
                </form>
                <section id="ofc2-detail-view" hidden></section>
            </div>
        </section>
    </dialog>
    <script>window.OFICIOS_V2 = {exceptions: <?php echo json_encode(array_keys($excecoes), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>, administrative: <?php echo json_encode(OficiosCartorioTipos::administrativos(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>};</script>
    <script src="/assets/js/shared/painel-deslizante.js"></script>
    <script src="/assets/js/modules/cartorio/oficios-v2.js?v=<?php echo (int) (@filemtime(__DIR__ . '/../../../public/assets/js/modules/cartorio/oficios-v2.js') ?: time()); ?>" defer></script>
</body>
</html>
