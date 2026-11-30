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
$gruposOficios = [
    'envio' => ['Aguardando envio', []],
    'juntada' => ['Aguardando juntada do termo', []],
    'encerrada' => ['Concluídos', []],
    'cancelada' => ['Cancelados', []],
    'conferir' => ['Etapa a conferir', []],
];
foreach ($linhas as $linhaOficio) {
    $statusOficio = strtolower(trim((string) ($linhaOficio['Status'] ?? '')));
    if ($statusOficio === 'cancelada') {
        $grupoOficio = 'cancelada';
    } elseif ($statusOficio === 'finalizada') {
        $grupoOficio = 'encerrada';
    } else {
        $grupoOficio = 'conferir';
        foreach (($linhaOficio['Subtarefas'] ?? []) as $etapaAberta) {
            if (($etapaAberta['tipo'] ?? '') === OficiosCartorioSubtarefasRepository::TIPO_ENVIAR) {
                $grupoOficio = 'envio';
                break;
            }
            if (($etapaAberta['tipo'] ?? '') === OficiosCartorioSubtarefasRepository::TIPO_JUNTAR) {
                $grupoOficio = 'juntada';
                break;
            }
        }
    }
    $gruposOficios[$grupoOficio][1][] = $linhaOficio;
}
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
    <link rel="stylesheet" href="/assets/css/modules/cartorio/cartas-expedidas-piloto.css?v=<?php echo (int) (@filemtime(__DIR__ . '/../../../public/assets/css/modules/cartorio/cartas-expedidas-piloto.css') ?: time()); ?>">
    <link rel="stylesheet" href="/assets/css/modules/cartorio/oficios-v2.css?v=<?php echo (int) (@filemtime(__DIR__ . '/../../../public/assets/css/modules/cartorio/oficios-v2.css') ?: time()); ?>">
    <?php require_once __DIR__ . '/_processo_ficha_modal_assets.php'; ?>
</head>
<body class="ce-piloto ofc2-page">
    <main class="ce-workspace ofc2-workspace">
      <section class="ce-queue ofc2-queue" aria-label="Fila de ofícios">
        <header class="ce-header">
            <div class="ce-header-copy"><p class="ce-eyebrow">Cartório / Expedição</p><h1>Ofícios</h1><p class="ce-support">Acompanhe os ofícios, consulte o processo e conclua as etapas de expedição.</p></div>
            <div class="ce-tools">
                <a class="ce-button" href="/frame.php?page=oficiosfluxos">Configurar fluxos</a>
                <button class="ce-button primary" type="button" id="ofc2-new">+ Novo cadastro</button>
            </div>
        </header>

        <form class="ce-toolbar ofc2-toolbar" method="get" action="/frame.php" role="search">
            <input type="hidden" name="page" value="oficioscartorio2">
            <input type="search" name="oficio" aria-label="Pesquisar ofício ou processo" value="<?php echo oficiosV2H($termo); ?>" placeholder="Número do ofício ou processo">
            <select name="status" aria-label="Filtrar por status"><option value="">Todos os status</option><?php foreach (['pendente'=>'Pendentes','finalizada'=>'Concluídos','cancelada'=>'Cancelados'] as $value=>$label): ?><option value="<?php echo $value; ?>"<?php echo $status === $value ? ' selected' : ''; ?>><?php echo $label; ?></option><?php endforeach; ?></select>
            <select name="ano" aria-label="Filtrar por ano"><option value="">Todos os anos</option><?php foreach ($anos as $itemAno): ?><option value="<?php echo (int) $itemAno; ?>"<?php echo $ano === (string) $itemAno ? ' selected' : ''; ?>><?php echo (int) $itemAno; ?></option><?php endforeach; ?></select>
            <button class="ce-button" type="submit">Filtrar</button>
        </form>

        <div class="ce-columns ce-grid ofc2-columns" aria-hidden="true"><span>Ofício</span><span>Processo</span><span>Fluxo / etapa</span><span>Cadastrado</span><span>Responsável</span><span>Ações</span></div>
            <?php if ($linhas === []): ?><p class="ce-empty">Nenhum ofício encontrado com esses filtros.</p><?php endif; ?>
            <?php foreach ($gruposOficios as $groupKey => [$groupLabel, $items]): ?>
            <?php if ($items === []) continue; ?>
            <details class="ce-group <?php echo oficiosV2H($groupKey); ?>" <?php echo in_array($groupKey, ['encerrada', 'cancelada'], true) && $status === '' ? '' : 'open'; ?>>
                <summary><span class="ce-dot"></span><?php echo oficiosV2H($groupLabel); ?> <span class="ce-tag" title="Ofícios nesta página" aria-label="<?php echo count($items); ?> nesta página"><?php echo count($items); ?></span></summary>
                <?php foreach ($items as $row):
                    $id = (string) ($row['IdOficio'] ?? '');
                    $subtarefas = $row['SubtarefasAll'] ?? [];
                    $editavel = ($row['Status'] ?? '') === 'pendente';
                    foreach ($subtarefas as $etapa) {
                        if (($etapa['status'] ?? '') === 'concluida') {
                            $editavel = false;
                            break;
                        }
                    }
                    $processoHref = trim((string) ($row['bloco_processo_abrir_href'] ?? ''));
                    $abertas = $row['Subtarefas'] ?? [];
                    $meios = ['email'=>'E-mail','malote_digital'=>'Malote digital','pessoalmente'=>'Pessoalmente'];
                    $numeroOficio = (string) (($row['NumeroSeq'] ?? '') . '/' . ($row['Ano'] ?? ''));
                    $etapaAtual = $abertas[0] ?? null;
                    $tipoEtapaAtual = is_array($etapaAtual) ? (string) ($etapaAtual['tipo'] ?? '') : '';
                    $acaoEtapa = in_array($tipoEtapaAtual, [OficiosCartorioSubtarefasRepository::TIPO_ENVIAR, OficiosCartorioSubtarefasRepository::TIPO_JUNTAR], true);
                    $etapaLabel = $tipoEtapaAtual === OficiosCartorioSubtarefasRepository::TIPO_ENVIAR ? 'Aguardando envio' : ($tipoEtapaAtual === OficiosCartorioSubtarefasRepository::TIPO_JUNTAR ? 'Aguardando juntada do termo' : oficiosV2StatusLabel((string) ($row['Status'] ?? '')));
                    $responsaveis = array_values(array_filter(array_map(static fn (array $pessoa): string => trim((string) ($pessoa['nome_completo'] ?? '')), is_array($row['Alocados'] ?? null) ? $row['Alocados'] : [])));
                ?>
                <article class="ce-entry ce-grid ofc2-entry">
                    <div class="ofc2-office"><strong>Ofício <?php echo oficiosV2H($numeroOficio); ?></strong><span class="ce-process-meta"><?php echo oficiosV2H((string) ($row['TipoOficio'] ?? '')); ?></span></div>
                    <div class="ce-process ofc2-process"><?php if ($processoHref !== ''): ?><span class="ofc2-process-number"><?php echo oficiosV2H((string) ($row['Processo'] ?? '')); ?></span><?php else: ?><span class="ce-process-meta">Sem processo vinculado</span><?php endif; ?></div>
                    <div class="ofc2-flow"><span class="ce-stage-badge"><?php echo oficiosV2H($etapaLabel); ?></span><span class="ce-process-meta"><?php echo oficiosV2H(($row['FormaCumprimento'] ?? '') === 'ccm' ? 'CCM' : 'Envio e juntada · ' . ($meios[(string) ($row['MeioEnvio'] ?? '')] ?? 'Cartório')); ?></span></div>
                    <div class="ofc2-created"><?php echo oficiosV2H((string) ($row['Data'] ?? '—')); ?></div>
                    <div class="ofc2-owner"><?php echo oficiosV2H($responsaveis !== [] ? implode(', ', $responsaveis) : '—'); ?></div>
                    <div class="ce-row-actions">
                        <?php if ($acaoEtapa): $etapaConcluir = $tipoEtapaAtual === OficiosCartorioSubtarefasRepository::TIPO_ENVIAR ? 'Concluir envio' : 'Concluir juntada'; ?><button class="ce-button small ofc2-complete" type="button" data-task-id="<?php echo oficiosV2H((string) ($etapaAtual['id'] ?? '')); ?>"><?php echo $etapaConcluir; ?></button><?php endif; ?>
                        <details class="ce-dropdown"><summary aria-label="Opções do ofício <?php echo oficiosV2H($numeroOficio); ?>">⋯</summary><div>
                            <button class="ofc2-detail" type="button" data-number="<?php echo oficiosV2H($numeroOficio); ?>" data-type="<?php echo oficiosV2H((string) ($row['TipoOficio'] ?? '')); ?>" data-process="<?php echo oficiosV2H((string) ($row['Processo'] ?? '—')); ?>" data-flow="<?php echo oficiosV2H(oficiosV2FlowLabel($row)); ?>" data-status="<?php echo oficiosV2H(oficiosV2StatusLabel((string) ($row['Status'] ?? ''))); ?>" data-created="<?php echo oficiosV2H((string) ($row['Data'] ?? '')); ?>" data-process-href="<?php echo oficiosV2H($processoHref); ?>">Ver detalhes</button>
                            <?php if ($processoHref !== ''): ?><a href="<?php echo oficiosV2H($processoHref); ?>">Ver processo</a><?php endif; ?>
                            <?php if ($editavel): ?><button class="ofc2-edit" type="button" data-id="<?php echo oficiosV2H($id); ?>" data-process="<?php echo oficiosV2H((string) ($row['Processo'] ?? '')); ?>" data-type="<?php echo oficiosV2H((string) ($row['TipoOficio'] ?? '')); ?>" data-flow="<?php echo oficiosV2H((string) ($row['FormaCumprimento'] ?? 'ccm')); ?>" data-mean="<?php echo oficiosV2H((string) ($row['MeioEnvio'] ?? '')); ?>">Editar</button><?php endif; ?>
                        </div></details>
                    </div>
                </article>
                <?php endforeach; ?>
            </details>
            <?php endforeach; ?>
            <footer class="ce-pagination"><span><?php echo $total; ?> ofício(s) · página <?php echo $pagina; ?> de <?php echo $paginas; ?></span><nav aria-label="Paginação"><?php if ($pagina > 1): ?><a class="ce-button" href="<?php echo oficiosV2H('/frame.php?' . http_build_query(['page'=>'oficioscartorio2','ano'=>$ano,'status'=>$status,'oficio'=>$termo,'page_number'=>$pagina-1])); ?>">Anterior</a><?php endif; ?><span>Página <?php echo $pagina; ?> de <?php echo $paginas; ?></span><?php if ($pagina < $paginas): ?><a class="ce-button" href="<?php echo oficiosV2H('/frame.php?' . http_build_query(['page'=>'oficioscartorio2','ano'=>$ano,'status'=>$status,'oficio'=>$termo,'page_number'=>$pagina+1])); ?>">Próxima</a><?php endif; ?></nav></footer>
      </section>

    <dialog class="ce-layer" id="ofc2-dialog" aria-labelledby="ofc2-panel-title">
        <aside class="ce-panel" id="ofc2-panel" data-painel-deslizante aria-label="Painel do ofício" hidden><header><h2 id="ofc2-panel-title">Novo ofício</h2><button class="ce-close" type="button" id="ofc2-close" aria-label="Fechar painel">×</button></header>
            <div class="ce-detail ofc2-panel-body">
                <form id="ofc2-form">
                    <input type="hidden" name="id" id="ofc2-id">
                    <label>Número do processo <span class="ofc2-optional" id="ofc2-process-optional" hidden>opcional para tipo administrativo</span><input name="numero_processo" id="ofc2-process" inputmode="numeric" placeholder="0000000-00.0000.0.00.0000" autocomplete="off"></label>
                    <label>Tipo de ofício<select name="tipo_oficio" id="ofc2-type" required><option value="">Selecione</option><?php foreach ($tipos as $grupo=>$lista): ?><optgroup label="<?php echo oficiosV2H($grupo); ?>"><?php foreach ($lista as $tipo): ?><option value="<?php echo oficiosV2H($tipo); ?>"><?php echo oficiosV2H($tipo); ?></option><?php endforeach; ?></optgroup><?php endforeach; ?></select></label>
                    <p class="ofc2-flow-note" id="ofc2-flow-note">Selecione o tipo para ver o fluxo aplicado.</p>
                    <label id="ofc2-mean-wrap" hidden>Meio de envio<select name="meio_envio" id="ofc2-mean"><option value="">Selecione</option><option value="email">E-mail</option><option value="malote_digital">Malote digital</option><option value="pessoalmente">Pessoalmente</option></select></label>
                    <div class="ofc2-form-actions"><button class="ce-button" type="button" id="ofc2-cancel">Cancelar</button><button class="ce-button primary" type="submit" id="ofc2-save">Cadastrar</button></div>
                </form>
                <section id="ofc2-detail-view" hidden></section>
            </div>
        </aside>
    </dialog>
    <div class="ce-toast" id="ofc2-feedback" aria-live="polite" role="status" hidden></div>
    </main>
    <script src="/assets/js/shared/user-context.js"></script>
    <script src="/assets/js/shared/page-helpers.js"></script>
    <script src="/assets/js/shared/toast-catalog.js"></script>
    <script>window.OFICIOS_V2 = {exceptions: <?php echo json_encode(array_keys($excecoes), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>, administrative: <?php echo json_encode(OficiosCartorioTipos::administrativos(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>};</script>
    <script src="/assets/js/modules/cartorio/oficios-v2.js?v=<?php echo (int) (@filemtime(__DIR__ . '/../../../public/assets/js/modules/cartorio/oficios-v2.js') ?: time()); ?>" defer></script>
</body>
</html>
