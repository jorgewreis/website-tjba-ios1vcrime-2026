<?php
declare(strict_types=1);

header('Content-Type: text/html; charset=UTF-8');
if (function_exists('mb_internal_encoding')) mb_internal_encoding('UTF-8');

require_once __DIR__ . '/../../helpers/Conection.php';
require_once __DIR__ . '/../../repositories/SalaAudienciasPautaParteRepository.php';
require_once __DIR__ . '/../../repositories/PartesDocumentosRepository.php';
require_once __DIR__ . '/../../repositories/PartesInstituicoesRepository.php';
require_once __DIR__ . '/../../helpers/ParteDocumentoHelper.php';
require_once __DIR__ . '/../../services/ConsultaProcessosService.php';
require_once __DIR__ . '/../../services/ProcessoPrioridadesService.php';
require_once __DIR__ . '/../../access/ProfileNormalizer.php';
require_once __DIR__ . '/../../helpers/ProcessResponsibleSectorDefault.php';
require_once __DIR__ . '/../../helpers/ProcessoSetorAuthorization.php';
require_once __DIR__ . '/../../repositories/ProcessoNivelSigiloRepository.php';
require_once __DIR__ . '/../../services/ProcessoSigiloCadastroService.php';
require_once __DIR__ . '/../../repositories/ProcessoVaraRepository.php';
require_once __DIR__ . '/../../services/TjbaCatalogo.php';
require_once __DIR__ . '/../../helpers/ProcessoFicha.php';
require_once __DIR__ . '/../../access/AccessEvaluator.php';

$id = is_string($_GET['id'] ?? null) ? trim($_GET['id']) : '';
if ($id === '') { header('Location: /frame.php?page=consultaprocessos'); exit; }
$connection = Conection::getInstance()->getConnection();
header('Cache-Control: private, no-store');

$adminFicha = in_array('ADMIN', ProfileNormalizer::normalize($userPerfils ?? []), true);
$acessoSetorial = false;
try {
    $acessoSetorial = ProcessoSetorAuthorization::canAccessProcess(
        $connection, (string) ($_SESSION['id_usuario'] ?? ''), $id, false
    );
} catch (Throwable $erroAcesso) {
    error_log('Não foi possível verificar o acesso setorial à ficha do processo.');
}
$podeEditarFicha = $acessoSetorial || $adminFicha;
$modoEdicao = ($_GET['modo'] ?? '') === 'editar';
if ($modoEdicao && !$podeEditarFicha) {
    http_response_code(403);
    require __DIR__ . '/errors/403.php';
    return;
}
$service = new ConsultaProcessosService($connection);
$processo = $service->get($id);
if ($processo === null) { header('Location: /frame.php?page=consultaprocessos'); exit; }
// Leitura interna segue o acesso da rota; setor é condição de mutação, não de leitura.
$sigilosoFicha = !empty($processo['sigiloso']);
$podeEditarPrioridadesFicha = $acessoSetorial && AccessEvaluator::canAccessPage('salapautaedit', $userPerfils ?? []);
$podeEditarVinculoFicha = $acessoSetorial && AccessEvaluator::canAccessPage('processospartesedit', $userPerfils ?? []);
$podeEditarPessoaFicha = $acessoSetorial && AccessEvaluator::canAccessPage('consultapartesedit', $userPerfils ?? []);

$eFicha = static fn(mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$origemFicha = ProcessoFicha::origem((string) ($processo['numero_processo'] ?? ''));
$retornoFicha = is_string($_GET['voltar'] ?? null) ? ProcessoFicha::retorno($_GET['voltar']) : null;
if ($retornoFicha === null) {
    $referer = parse_url((string) ($_SERVER['HTTP_REFERER'] ?? ''));
    $host = parse_url((appIsHttpsRequest() ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? ''));
    if (is_array($referer) && is_array($host) && isset($referer['host'], $host['host'])
        && strcasecmp($referer['host'], $host['host']) === 0 && ($referer['scheme'] ?? '') === ($host['scheme'] ?? '')
        && ($referer['port'] ?? null) === ($host['port'] ?? null) && !isset($referer['user']) && !isset($referer['pass'])) {
        $retornoFicha = ProcessoFicha::retorno(($referer['path'] ?? '') . '?' . ($referer['query'] ?? ''));
    }
}
$paramsFicha = ['page'=>'consultaprocessosedit', 'id'=>$id];
if (($_GET['ficha_modal'] ?? '') === '1') $paramsFicha['ficha_modal'] = '1';
if ($retornoFicha !== null) $paramsFicha['voltar'] = $retornoFicha;
$linkLeituraFicha = '/frame.php?' . http_build_query($paramsFicha, '', '&', PHP_QUERY_RFC3986);
$linkEdicaoFicha = $linkLeituraFicha . '&modo=editar';
$linkListaFicha = $retornoFicha ?? '/frame.php?page=consultaprocessos';

$podeAtribuirSetorResponsavel = $modoEdicao && $adminFicha;
$podeEncaminharSetorResponsavel = $modoEdicao && ($adminFicha || $acessoSetorial)
    && AccessEvaluator::canAccessPage('consultaprocessosedit', $userPerfils ?? []);
$setoresResponsaveis = [];
$setorResponsavelAtual = '';
$setorCartorioPadrao = null;
$erroSetorResponsavel = '';
$setorNomeExibido = 'Não informado';
try {
    $stmtSetorAtual = $connection->prepare(
        'SELECT p.`id_setor_responsavel`, s.`nome` AS `setor_nome`, s.`ativo` AS `setor_ativo` '
        . 'FROM `processos` p LEFT JOIN `setores` s ON s.`id_setor` = p.`id_setor_responsavel` WHERE p.`id` = :id LIMIT 1'
    );
    $stmtSetorAtual->execute([':id' => (string) ($processo['id'] ?? '')]);
    $rowSetorAtual = $stmtSetorAtual->fetch(PDO::FETCH_ASSOC) ?: [];
    $setorResponsavelAtual = trim((string) ($rowSetorAtual['id_setor_responsavel'] ?? ''));
    if ($setorResponsavelAtual === '' || $podeEncaminharSetorResponsavel) {
        $setorCartorioPadrao = ProcessResponsibleSectorDefault::resolve($connection);
    }
    if ($setorResponsavelAtual === '') {
        $setorNomeExibido = $setorCartorioPadrao !== null ? 'Cartório (padrão)' : 'Não informado';
    } elseif (!empty($rowSetorAtual['setor_nome'])) {
        $setorNomeExibido = (string) $rowSetorAtual['setor_nome'];
        if ((int) ($rowSetorAtual['setor_ativo'] ?? 0) !== 1) $setorNomeExibido .= ' (inativo)';
    }
    if ($podeEncaminharSetorResponsavel) {
        $stmtSetores = $connection->query('SELECT `id_setor`, `nome` FROM `setores` WHERE `ativo` = 1 ORDER BY `nome` ASC');
        $setoresResponsaveis = $stmtSetores ? $stmtSetores->fetchAll(PDO::FETCH_ASSOC) : [];
    }
} catch (Throwable $error) {
    error_log('Não foi possível carregar o setor na ficha (' . get_class($error) . ').');
    $erroSetorResponsavel = 'Não foi possível carregar os setores agora.';
}

$partes = $processo['partes'] ?? [];
$partesAgrupadasFicha = ProcessoFicha::partesPorPolo($partes);
$assuntosFicha = is_array($processo['assuntos'] ?? null) ? $processo['assuntos'] : [];
$processoIdFicha = trim((string) ($processo['id'] ?? ''));
$nMenoresPauta = $processoIdFicha !== ''
    ? (new SalaAudienciasPautaParteRepository($connection))->countPartesMenoresAtivasPorProcesso($processoIdFicha)
    : 0;
$prioridadesFichaEstado = $processoIdFicha !== ''
    ? (new ProcessoPrioridadesService($connection))->getEstadoEdicaoPorProcessoId($processoIdFicha, $nMenoresPauta)
    : null;

$instituicoesPorParteFicha = [];
$documentosPorParteFicha = [];
$classeNomeAtual = trim((string) ($processo['classe_nome'] ?? ''));
$origemClasseFicha = $processo['classe_origem'] ?? null;
$classeProtegidaFicha = $origemClasseFicha === 'datajud'
    || (array_key_exists('classe_origem', $processo) && $classeNomeAtual !== '' && !in_array($origemClasseFicha, ['manual', 'djen'], true));
$podeRegistrarNivel = false;
$bloqueioNivel = 'Somente usuários internos vinculados ao setor responsável podem alterar a classificação.';
$protecaoNivel = false;
$nivelConfirmado = null;
$varaDisponivel = false;
$varaLocal = null;
$orgaoDataJud = ['nome'=>null, 'municipio_ibge'=>null];
try {
    $repoVara = new ProcessoVaraRepository($connection);
    $varaDisponivel = $repoVara->disponivel();
    if ($varaDisponivel) $varaLocal = $repoVara->porProcesso($processoIdFicha);
    if (!$sigilosoFicha) $orgaoDataJud = $repoVara->dadosDataJudPorProcesso($processoIdFicha);
} catch (Throwable $erroVara) {
    $varaDisponivel = false;
    error_log('Não foi possível consultar o registro local da Vara.');
}
if ($acessoSetorial && ProcessoSigiloCadastroService::perfilPermitido($userPerfils ?? [])) {
    try {
        $repoNivel = new ProcessoNivelSigiloRepository($connection);
        if ($sigilosoFicha && $repoNivel->disponivel()) {
            $nivelConfirmado = $repoNivel->porIds([$processoIdFicha])[$processoIdFicha] ?? null;
        }
        if ($modoEdicao) {
            $preflightNivel = (new ProcessoSigiloCadastroService($connection))->preflight($processoIdFicha);
            $podeRegistrarNivel = true;
            $protecaoNivel = $preflightNivel['protecao'];
        }
    } catch (ProcessoSigiloCadastroErro $erroNivel) {
        $bloqueioNivel = $erroNivel->getMessage();
    } catch (Throwable $erroNivel) {
        $bloqueioNivel = 'Não foi possível verificar a disponibilidade da classificação. Nenhuma alteração foi feita.';
        error_log('Não foi possível carregar a classificação local de sigilo.');
    }
}
// Sinal adicional só afeta a apresentação e não reclassifica o cadastro nem o acesso.
$alertaProtecaoFicha = !empty($prioridadesFichaEstado['sigiloso_obrigatorio_menor_ou_vd'])
    || in_array('sigiloso', array_column($prioridadesFichaEstado['prioridades'] ?? [], 'codigo'), true);
$rotuloSigiloFicha = $sigilosoFicha
    ? (ProcessoNivelSigilo::ROTULOS[$nivelConfirmado] ?? 'Sigiloso · nível não informado')
    : 'Público';
if (!$modoEdicao) {
    require __DIR__ . '/partials/processo-ficha-leitura.php';
    return;
}
$partesInstituicoesRepoFicha = new PartesInstituicoesRepository($connection);
$partesDocumentosRepoFicha = new PartesDocumentosRepository($connection);
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
        <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Processo <?php echo htmlspecialchars($processo['numero_processo'] ?? ''); ?></title>
            <?php include __DIR__ . '/_internal_head_styles.php'; ?>

    <link rel="stylesheet" href="https://cdn-uicons.flaticon.com/3.0.0/uicons-regular-rounded/css/uicons-regular-rounded.css">
    <?php include __DIR__ . '/_toast_script.php'; ?>
    <?php require __DIR__ . '/partials/processo-ficha-assets.php'; ?>
</head>
<body class="page-internal page-operational-form ficha-processo">
    <main class="ficha-shell">
        <header class="ficha-header">
            <div><p class="ficha-contexto">Consultas / Processos</p><h1>Editar dados do processo</h1>
            <p class="ficha-numero"><?= $eFicha($processo['numero_processo'] ?? '') ?></p></div>
            <a class="ficha-button" href="<?= $eFicha($linkLeituraFicha) ?>">Voltar aos detalhes</a>
        </header>
        <div class="ficha-grid">
        <div class="ficha-editor card-page">
        <input type="hidden" id="processo-id" value="<?php echo htmlspecialchars($processo['id'] ?? ''); ?>">
        <input type="hidden" id="proc-id" value="<?php echo htmlspecialchars((string) ($processo['id'] ?? ''), ENT_QUOTES); ?>">
        <section class="ficha-secao ficha-editor-summary" aria-labelledby="ficha-editar-dados">
            <h2 id="ficha-editar-dados">Dados do processo</h2>
            <dl class="ficha-campos">
                <dt>Segmento</dt><dd><?= $eFicha($origemFicha['segmento'] ?? 'Não informado') ?></dd>
                <dt>Tribunal</dt><dd><?= $eFicha($origemFicha['tribunal'] ?? 'Não informado') ?></dd>
                <dt>Grau</dt><dd data-ficha-grau>Não consultado nesta visualização</dd>
                <dt>Comarca de origem (CNJ)</dt><dd><?= $eFicha($origemFicha['comarca'] !== null
                    ? $origemFicha['unidade'] . ' - ' . $origemFicha['comarca'] : ($origemFicha['unidade'] ?? 'Não identificada')) ?><?php if (($origemFicha['origem_referencia']['carater'] ?? '') === 'historico' && $origemFicha['comarca'] !== null): ?>
                    <br><small class="ficha-secundario">Referência histórica: <?= $eFicha($origemFicha['origem_referencia']['fonte']) ?>, versão de <?= $eFicha($origemFicha['origem_referencia']['data_referencia']) ?>. Não indica a vara atual.</small><?php endif; ?></dd>
                <dt>Vara</dt><dd data-ficha-vara><?= $eFicha($orgaoDataJud['nome'] ?? $varaLocal ?? 'Não informada') ?></dd>
                <?php if ($orgaoDataJud['municipio_ibge'] !== null): ?>
                    <dt>Último município informado (código IBGE)</dt><dd><?= $eFicha($orgaoDataJud['municipio_ibge']) ?></dd>
                <?php endif; ?>
                <dt>Classe</dt><dd data-ficha-classe><?= $eFicha($classeNomeAtual !== '' ? $classeNomeAtual : 'Não informada') ?></dd>
                <dt>Assuntos</dt><dd id="proc-assuntos-resumo" data-ficha-assuntos><?= $eFicha(implode('; ', array_unique(array_filter(array_column($assuntosFicha, 'assunto_descricao')))) ?: 'Não informados') ?></dd>
                <dt>Sigilo no cadastro</dt><dd data-ficha-sigilo><?= $eFicha($rotuloSigiloFicha) ?></dd>
                <?php require __DIR__ . '/partials/processo-ficha-alertas-sigilo.php'; ?>
                <dt>Setor ativo</dt><dd><?= $eFicha($setorNomeExibido) ?></dd>
                <dt>Prioridades</dt><dd><?= $eFicha(implode('; ', array_filter(array_column($prioridadesFichaEstado['prioridades'] ?? [], 'label'))) ?: 'Nenhuma registrada') ?></dd>
            </dl>
            <?php if ($acessoSetorial && $varaDisponivel && $orgaoDataJud['nome'] === null): ?>
            <?php $catalogoVara = TjbaCatalogo::ler(TjbaCatalogo::caminho()); ?>
            <form id="processo-vara-form" class="ficha-edicao-campo" data-process-id="<?= $eFicha($processoIdFicha) ?>">
                <?php if ($catalogoVara !== null): ?>
                    <?php
                    $nomesComarcas = $catalogoVara['dados']['comarcas'];
                    natcasesort($nomesComarcas);
                    $varasAtivas = [];
                    foreach ($catalogoVara['dados']['unidades'] as $unidadeCatalogo) {
                        $comarcaCatalogo = $unidadeCatalogo['comarca'];
                        if ($unidadeCatalogo['ativa'] && isset($nomesComarcas[$comarcaCatalogo])) {
                            $varasAtivas[$comarcaCatalogo][] = $unidadeCatalogo['nome'];
                        }
                    }
                    $comarcaSugerida = $origemFicha['comarca'] === 'Ilhéus' && $origemFicha['unidade'] === '0103' ? 2146 : 0;
                    ?>
                    <div id="processo-catalogo-filtro" hidden>
                        <label for="processo-catalogo-comarca">Comarca para filtrar varas do TJBA</label>
                        <select id="processo-catalogo-comarca" class="height-md">
                            <option value="">Escolha uma comarca</option>
                            <?php foreach ($nomesComarcas as $idCatalogo => $nomeCatalogo): ?>
                            <?php if (isset($varasAtivas[$idCatalogo])): ?>
                            <option value="<?= (int) $idCatalogo ?>" <?= $idCatalogo === $comarcaSugerida ? 'selected' : '' ?>><?= $eFicha($nomeCatalogo) ?></option>
                            <?php endif; ?>
                            <?php endforeach; ?>
                        </select>
                        <label for="processo-catalogo-vara">Vara no catálogo</label>
                        <select id="processo-catalogo-vara" class="height-md" disabled>
                            <option value="">Escolha uma vara</option>
                        </select>
                        <p class="ficha-secundario">A comarca filtra a lista; não altera a comarca de origem nem comprova onde o processo tramita.</p>
                    </div>
                    <script type="application/json" id="processo-catalogo-dados"><?= json_encode($varasAtivas, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
                <?php endif; ?>
                <label for="processo-vara-local">Vara local (quando não informada pelo DataJud)</label>
                <div class="display-flex row row-full flex-wrap align-end">
                    <input type="text" id="processo-vara-local" class="height-md" maxlength="<?= ProcessoVaraRepository::TAMANHO_MAXIMO ?>" value="<?= $eFicha($varaLocal ?? '') ?>">
                    <button type="submit" class="btn btn-primary height-md">Salvar Vara local</button>
                </div>
                <p class="ficha-secundario">Deixe em branco para remover a anotação local. A informação do DataJud tem precedência.</p>
                <p id="processo-vara-status" role="status"></p>
            </form>
            <?php elseif ($acessoSetorial): ?>
                <p class="ficha-secundario ficha-edicao-campo">Registro local da Vara indisponível até a atualização do banco.</p>
            <?php endif; ?>
        </section>
        <?php if ($sigilosoFicha || $podeRegistrarNivel): ?>
        <section class="ficha-secao ficha-editor-summary" aria-labelledby="processo-sigilo-titulo">
            <h2 id="processo-sigilo-titulo">Classificação de sigilo</h2>
            <?php if ($podeRegistrarNivel): ?>
                <?php if ($protecaoNivel): ?>
                    <p class="ficha-secundario" role="status">Há uma proteção independente. A ficha não permite retirar ou reduzir o sigilo.</p>
                <?php endif; ?>
                <?php $nivelInicialFicha = $sigilosoFicha ? (string) ($nivelConfirmado ?? '') : 'publico'; ?>
                <form id="processo-nivel-sigilo-form" class="display-flex col col-full gap-y-md"
                      data-process-id="<?= $eFicha($processoIdFicha) ?>" data-inicial="<?= $eFicha($nivelInicialFicha) ?>"
                      data-sigiloso="<?= $sigilosoFicha ? '1' : '0' ?>">
                    <div class="col">
                        <label for="processo-nivel-sigilo">Classificação</label>
                        <select required id="processo-nivel-sigilo" class="height-md">
                            <option value="" disabled <?= $nivelInicialFicha === '' ? 'selected' : '' ?>>Selecione a classificação</option>
                            <option value="publico" <?= $nivelInicialFicha === 'publico' ? 'selected' : '' ?> <?= $protecaoNivel ? 'disabled' : '' ?>>Público</option>
                            <?php foreach (ProcessoNivelSigilo::ROTULOS as $nivel => $rotulo): ?>
                                <option value="<?= $nivel ?>" <?= $nivelConfirmado === $nivel ? 'selected' : '' ?>
                                  <?= $protecaoNivel && $nivelConfirmado !== null && $nivel < $nivelConfirmado ? 'disabled' : '' ?>><?= $eFicha($rotulo) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <label id="processo-sigilo-confirmacao" hidden>
                        <input type="checkbox" id="processo-sigilo-confirmei-pje">
                        Conferi no PJe que este processo é público e confirmo a retirada do sigilo neste sistema.
                    </label>
                    <button type="submit" class="btn btn-primary height-md" disabled>Salvar classificação</button>
                </form>
                <p id="processo-nivel-sigilo-status" role="status" aria-live="polite"></p>
            <?php else: ?>
                <p class="ficha-secundario" role="status"><?= $eFicha($bloqueioNivel) ?></p>
            <?php endif; ?>
        </section>
        <?php endif; ?>
        <?php if ($podeEncaminharSetorResponsavel): ?>
        <section class="display-flex col col-full padding-x-md padding-y-md border-bottom gap-y-md" aria-labelledby="responsible-sector-title">
            <div>
                <h2 id="responsible-sector-title">Setor ativo</h2>
                <p id="process-responsible-sector-current" aria-live="polite">
                    <?php if ($erroSetorResponsavel !== ''): ?>Não foi possível verificar a unidade responsável.
                    <?php elseif ($setorResponsavelAtual === '' && $setorCartorioPadrao !== null): ?>Unidade padrão: Cartório
                    <?php elseif ($setorResponsavelAtual === ''): ?>Cartório ativo não está configurado.
                    <?php else: ?>Atribuição atual: <?php echo htmlspecialchars((string) ($rowSetorAtual['setor_nome'] ?? 'Setor não encontrado'), ENT_QUOTES); ?><?php if ((int) ($rowSetorAtual['setor_ativo'] ?? 0) !== 1): ?> (inativo)<?php endif; ?><?php endif; ?>
                </p>
            </div>
            <?php if ($erroSetorResponsavel !== ''): ?>
                <p class="no-data" role="status"><?php echo htmlspecialchars($erroSetorResponsavel, ENT_QUOTES); ?></p>
            <?php else: ?>
            <?php $selecaoSetorPendente = !$adminFicha && $setorResponsavelAtual === ''; ?>
            <form id="process-responsible-sector-form" data-explicit-destination="<?= $adminFicha ? 'false' : 'true' ?>" class="display-flex col col-full gap-y-md" data-process-id="<?php echo htmlspecialchars((string) ($processo['id'] ?? ''), ENT_QUOTES); ?>">
                <div class="display-flex row row-full flex-wrap align-end gap-y-md" style="gap:12px;">
                    <div class="col">
                        <label for="process-responsible-sector-select">Setor ativo</label>
                        <select class="width-500 height-md" id="process-responsible-sector-select" name="setor_id"<?= $adminFicha ? '' : ' required' ?>>
                            <?php if ($selecaoSetorPendente || ($setorCartorioPadrao === null && $setorResponsavelAtual === '')): ?>
                            <option value="" selected disabled>Selecione um setor ativo</option>
                            <?php endif; ?>
                            <?php if ($setorResponsavelAtual !== '' && (int) ($rowSetorAtual['setor_ativo'] ?? 0) !== 1): ?>
                            <option value="<?php echo htmlspecialchars($setorResponsavelAtual, ENT_QUOTES); ?>" selected disabled>Setor atual inativo — selecione um setor ativo</option>
                            <?php endif; ?>
                            <?php foreach ($setoresResponsaveis as $setor):
                                $idOpcao = (string) ($setor['id_setor'] ?? '');
                                $opcaoPadrao = $setorCartorioPadrao !== null && $idOpcao === (string) $setorCartorioPadrao['id_setor'];
                                $opcaoSelecionada = $setorResponsavelAtual === '' ? (!$selecaoSetorPendente && $opcaoPadrao) : $setorResponsavelAtual === $idOpcao;
                            ?>
                            <option value="<?php echo htmlspecialchars($idOpcao, ENT_QUOTES); ?>" <?php echo $opcaoSelecionada ? 'selected' : ''; ?>><?php echo htmlspecialchars((string) ($setor['nome'] ?? ''), ENT_QUOTES); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <button type="submit" class="btn btn-primary height-md" id="process-responsible-sector-submit"<?= $selecaoSetorPendente ? ' disabled' : '' ?>>Salvar setor</button>
                </div>
                <p id="process-responsible-sector-status" role="status" aria-live="polite"></p>
            </form>
            <?php endif; ?>
        </section>
        <?php endif; ?>
        <?php if (!$acessoSetorial): ?>
            <p class="ficha-secao" role="status">A edição de classe, assuntos, prioridades e partes exige acesso ao setor responsável.</p>
        <?php else: ?>
        <div class="display-flex row row-full align-center justify-between padding-x-md padding-y-md border-bottom">
            <h2>Classe e assuntos</h2>
            <?php if (empty($processo['sigiloso'])): ?>
                <button type="button" class="btn btn-secondary height-md" id="btn-proc-datajud-sync"
                        data-process-id="<?php echo htmlspecialchars($processoIdFicha, ENT_QUOTES); ?>"
                        data-numero="<?php echo htmlspecialchars((string) ($processo['numero_processo'] ?? ''), ENT_QUOTES); ?>"
                        aria-describedby="proc-datajud-sync-status">Sincronizar com o DataJud</button>
            <?php endif; ?>
        </div>
        <p class="padding-x-md" id="proc-datajud-sync-status" role="status" aria-live="polite"><?php if (!empty($processo['sigiloso'])): ?>Sincronização indisponível para processos sigilosos.<?php endif; ?></p>
        <div class="display-flex col col-full padding-x-md padding-y-md border-bottom gap-y-md" id="processo-classe-wrap">
            <div class="display-flex row row-full flex-wrap align-end gap-y-md" style="gap:12px;">
                <div class="col">
                    <span class="ficha-secundario">Classe atual</span>
                    <p id="proc-classe-atual" class="ficha-catalogo-texto"><?= $eFicha($classeNomeAtual !== '' ? $classeNomeAtual : 'Classe não cadastrada') ?></p>
                </div>
                <?php if (!$classeProtegidaFicha): ?>
                <div class="col">
                    <label for="proc-classe-codigo"><?php echo $classeNomeAtual !== '' ? 'Alterar classe processual' : 'Incluir classe processual'; ?></label>
                    <input type="text" class="width-300 height-md" id="proc-classe-codigo" inputmode="numeric" pattern="[0-9]{1,20}" placeholder="Ex.: 283" maxlength="20" autocomplete="off" title="Consulta automática após 1 s sem digitar; Enter consulta na hora.">
                </div>
                <?php endif; ?>
            </div>
            <?php if ($classeProtegidaFicha): ?>
                <p class="ficha-secundario"><?= $origemClasseFicha === 'datajud'
                    ? 'Classe vinculada está protegida. Só outra sincronização pode alterá-la.'
                    : 'Origem da classe não confirmada. O valor existente fica protegido até confirmação por sincronização.' ?></p>
            <?php else: ?>
            <div class="display-flex row row-full flex-wrap align-end gap-y-md">
                <div class="col">
                    <span class="ficha-secundario">Nome da classe no catálogo</span>
                    <p id="proc-classe-nome-existente" class="ficha-catalogo-texto" aria-live="polite">Informe o código para consultar.</p>
                </div>
                <button type="button" class="btn btn-primary height-md" id="btn-proc-classe-vincular" disabled>Salvar classe</button>
            </div>
            <p id="proc-classe-status" class="ficha-secundario" role="status"></p>
            <?php endif; ?>
        </div>
        <div class="display-flex row row-full align-center justify-between padding-x-md padding-y-md border-bottom">
            <h2>Assuntos</h2>
        </div>
        <div class="display-flex col col-full padding-x-md padding-y-md border-bottom gap-y-md" id="processo-assuntos-wrap">
            <div id="processo-assuntos-list" class="display-flex col col-full gap-y-sm" aria-live="polite"></div>
            <div class="display-flex row row-full flex-wrap align-end gap-y-md" style="gap:12px;">
                <div class="col">
                    <label for="processo-assunto-codigo">Código do assunto</label>
                    <input type="text" id="processo-assunto-codigo" inputmode="numeric" pattern="[0-9]{1,20}" class="height-md" placeholder="Ex.: 10247" maxlength="20" autocomplete="off" title="Consulta automática após 1 s sem digitar; Enter consulta na hora.">
                </div>
                <div class="col">
                    <span class="ficha-secundario">Descrição do assunto no catálogo</span>
                    <p id="processo-assunto-descricao" class="ficha-catalogo-texto" aria-live="polite">Informe o código para consultar.</p>
                </div>
                <button type="button" class="btn btn-primary height-md" id="btn-processo-assunto-vincular" disabled>Incluir</button>
            </div>
        </div>
        <?php if ($prioridadesFichaEstado !== null && $podeEditarPrioridadesFicha): ?>
        <div class="display-flex row row-full align-center justify-between padding-x-md padding-y-md border-bottom">
            <h2>Prioridades</h2>
        </div>
        <div class="display-flex col col-full padding-x-md padding-y-md border-bottom gap-y-md" id="prioridades-processuais-wrap">
            <div id="prioridades-processuais-list" class="display-flex col col-full gap-y-sm" aria-live="polite"></div>
            <div class="display-flex row row-full flex-wrap align-end gap-y-md" style="gap:12px;">
                <div class="col">
                    <label for="prioridade-catalog-select">Incluir prioridade</label>
                    <select class="width-500 height-md" id="prioridade-catalog-select">
                        <option value="" selected disabled>Selecione...</option>
                    </select>
                </div>
                <button type="button" class="btn btn-primary height-md" id="btn-prioridade-adicionar">Adicionar</button>
            </div>
        </div>
        <?php endif; ?>
        <div class="display-flex row row-full align-center justify-between padding-x-md padding-y-md border-bottom">
            <h2>Adicionar parte</h2>
        </div>
        <div class="display-flex col col-full padding-x-md padding-y-md border-bottom gap-y-md">
            <div class="display-flex row row-full flex-wrap align-end gap-y-md" style="gap:12px;">
                <div class="col">
                    <label for="processo-parte-nome-selecao">Nome da parte <span class="label-hint-obrigatorio">*obrigatório</span> <span id="processo-parte-nome-status" class="label-hint-automatizado" aria-live="polite"></span></label>
                    <select class="width-700 height-md white" id="processo-parte-nome-selecao" style="display:none;"></select>
                    <input type="text" class="width-700 height-md" id="processo-parte-nome" placeholder="Digite o nome completo" autocomplete="off">
                    <input type="hidden" id="processo-parte-id" value="">
                </div>
                <div class="col">
                    <label for="processo-parte-tipo">Tipo de parte <span class="label-hint-obrigatorio">*obrigatório</span></label>
                    <select class="width-400 height-md" id="processo-parte-tipo">
                        <option value="" selected disabled>Selecione o tipo</option>
                        <option value="reu">Réu</option>
                        <option value="indiciado">Indiciado</option>
                        <option value="sentenciado">Sentenciado</option>
                        <option value="requerido">Requerido</option>
                        <option value="vitima">Vítima</option>
                        <option value="requerente">Requerente</option>
                        <option value="testemunha_denuncia">Testemunha da Denúncia</option>
                        <option value="testemunha_defesa">Testemunha da Defesa</option>
                        <option value="advogado">Advogado</option>
                        <option value="defensor_publico">Defensor público</option>
                    </select>
                </div>
                <div class="col">
                    <label for="processo-parte-polo">Polo <span class="label-hint-obrigatorio">*obrigatório</span></label>
                    <select class="width-300 height-md" id="processo-parte-polo">
                        <option value="" selected disabled>Selecione...</option>
                        <option value="passivo">Passivo</option>
                        <option value="ativo">Ativo</option>
                        <option value="terceiros">Terceiros</option>
                    </select>
                </div>
                <button type="button" class="btn btn-primary" id="btn-processo-parte-adicionar" disabled>Adicionar parte</button>
            </div>
        </div>
        <div class="display-flex row row-full align-center padding-x-md padding-y-md border-bottom"><h2>Partes cadastradas</h2></div>
        <?php if ($partesAgrupadasFicha !== []): ?>
            <?php foreach ($partesAgrupadasFicha as $grupoFicha): ?>
            <div class="display-flex row row-full justify-between padding-x-md padding-y-sm border-bottom" style="background-color: var(--color-primary-bg-light);">
                <div class="display-flex row row-fit justify-start align-center padding-x-sm">
                    <span class="text text-ellipsis" style="font-weight: 500; color: var(--color-primary-active); font-size: 12px;">
                        <?= $eFicha($grupoFicha['rotulo']) ?>
                    </span>
                </div>
            </div>
            <?php foreach ($grupoFicha['partes'] as $itemParteFicha): ?>
            <?php
                $p = $itemParteFicha['registro'];
                $tipoParteRaw = trim((string) ($p['tipo_parte'] ?? ''));
                $cpfParte = trim((string) ($p['cpf'] ?? ''));
                $nomeParte = trim((string) ($p['nome_completo'] ?? ''));
                $nomeParte = $nomeParte !== '' ? $nomeParte : 'Nome não informado';
                $dataNascimentoParte = trim((string) ($p['data_nascimento'] ?? ''));
                $parteIdDetalhes = trim((string) ($p['parte_id'] ?? ''));
                $detalhesParte = [];
                if ($cpfParte !== '') {
                    $detalhesParte[] = 'CPF: ' . $cpfParte;
                }
                if ($dataNascimentoParte !== '' && $dataNascimentoParte !== '0000-00-00') {
                    $timestampNascimento = strtotime($dataNascimentoParte);
                    $detalhesParte[] = 'Nascimento: ' . ($timestampNascimento !== false ? date('d/m/Y', $timestampNascimento) : $dataNascimentoParte);
                }
                if ($tipoParteRaw === 'testemunha_denuncia' && $parteIdDetalhes !== '') {
                    if (!array_key_exists($parteIdDetalhes, $instituicoesPorParteFicha)) {
                        $instituicoesPorParteFicha[$parteIdDetalhes] = $partesInstituicoesRepoFicha->findByParteId($parteIdDetalhes, true);
                    }
                    $vinculoInstituicao = $instituicoesPorParteFicha[$parteIdDetalhes][0] ?? null;
                    if (is_array($vinculoInstituicao)) {
                        $cargoPatente = trim((string) ($vinculoInstituicao['cargo_funcao'] ?? ''));
                        $instituicaoNome = trim((string) ($vinculoInstituicao['instituicao_sigla'] ?? ''));
                        if ($instituicaoNome === '') {
                            $instituicaoNome = trim((string) ($vinculoInstituicao['instituicao_nome'] ?? ''));
                        }
                        if ($instituicaoNome !== '') {
                            $detalhesParte[] = 'Instituição: ' . $instituicaoNome;
                        }
                        if ($cargoPatente !== '') {
                            $detalhesParte[] = 'Cargo/patente: ' . $cargoPatente;
                        }
                    }
                }
                if ($tipoParteRaw === 'advogado' && $parteIdDetalhes !== '') {
                    if (!array_key_exists($parteIdDetalhes, $documentosPorParteFicha)) {
                        $documentosPorParteFicha[$parteIdDetalhes] = $partesDocumentosRepoFicha->findByParteId($parteIdDetalhes);
                    }
                    foreach ($documentosPorParteFicha[$parteIdDetalhes] as $documentoParte) {
                        $docTipo = ParteDocumentoHelper::normalizarTipo((string) ($documentoParte['tipo'] ?? ''));
                        if ($docTipo !== 'OAB') {
                            continue;
                        }
                        $docNumero = ParteDocumentoHelper::formatarExibicao('OAB', (string) ($documentoParte['numero'] ?? ''));
                        if ($docNumero !== '') {
                            $detalhesParte[] = 'OAB: ' . $docNumero;
                        }
                        break;
                    }
                }
                $detalhesParteTexto = implode(' | ', $detalhesParte);
            ?>
            <div class="display-flex col col-full register border-bottom" data-parte-id="<?php echo htmlspecialchars((string) ($p['id'] ?? ''), ENT_QUOTES); ?>">
                <div class="display-flex row row-full justify-between padding-x-sm padding-y-sm align-center">
                    <div class="display-flex row row-fit justify-start gap-y-sm align-center">
                        <div class="col width-700">
                            <div class="minor-info"><?= $eFicha($itemParteFicha['papel']) ?></div>
                            <span class="major-info text-ellipsis ficha-parte-nome"><?php if ($itemParteFicha['destaque']): ?><strong><?= $eFicha($nomeParte) ?></strong><?php else: ?><?= $eFicha($nomeParte) ?><?php endif; ?></span>
                            <?php if ($detalhesParteTexto !== ''): ?>
                                <span class="minor-info-defesa"><?php echo htmlspecialchars($detalhesParteTexto, ENT_QUOTES); ?></span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="display-flex row row-fit justify-end gap-y-sm align-center">
                        <?php if ($podeEditarVinculoFicha): ?><button type="button" class="btn btn-editar" data-nav-href="/frame.php?page=processospartesedit&id=<?php echo urlencode((string) ($p['id'] ?? '')); ?>" title="Editar vínculo"><i class="fi fi-rr-pen-square"></i></button><?php endif; ?>
                        <?php if ($podeEditarPessoaFicha): ?><button type="button" class="btn btn-editar" data-nav-href="/frame.php?page=consultapartesedit&id=<?php echo urlencode((string) ($p['parte_id'] ?? '')); ?>" title="Ir para o cadastro da parte"><i class="fi fi-rr-user-link"></i></button><?php endif; ?>
                        <button type="button" class="btn-editar stop btn-desvincular" data-id="<?php echo htmlspecialchars((string) ($p['id'] ?? ''), ENT_QUOTES); ?>" data-processo-id="<?php echo htmlspecialchars((string) ($processo['id'] ?? ''), ENT_QUOTES); ?>" title="Remover parte"><i class="fi fi-rr-cross-circle"></i></button>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
            <?php endforeach; ?>
        <?php else: ?>
            <div class="col subtask subtask-collapsed padding-lr-md full-line">
                <div class="display-flex row row-full justify-between padding-y-md border-top">
                    <div class="col no-data"><span class="major-info">Nenhuma parte vinculada.</span></div>
                </div>
            </div>
        <?php endif; ?>
        <?php endif; // acesso de edição ao setor ?>
            <?php if (!$sigilosoFicha): ?>
            <section class="ficha-secao ficha-registros" data-ficha-registros hidden aria-labelledby="ficha-registros-titulo">
                <h2 id="ficha-registros-titulo">Registros encontrados</h2>
                <p class="ficha-secundario">Compare o grau e o órgão antes de visualizar os movimentos.</p>
                <p class="ficha-registros-aviso">Foram encontrados registros para o mesmo número. A seleção serve apenas para visualização; nenhuma atualização será feita automaticamente.</p>
                <fieldset class="ficha-registros-lista" data-ficha-registros-lista><legend>Selecione um registro</legend></fieldset>
                <button type="button" class="ficha-button" data-ficha-visualizar disabled>Visualizar movimentações</button>
            </section>
            <?php endif; ?>
        </div>
        <?php require __DIR__ . '/partials/processo-ficha-contexto.php'; ?>
        </div>
    </main>
    <?php if ($prioridadesFichaEstado !== null && $podeEditarPrioridadesFicha): ?>
    <script>
        window.PROCESSO_PRIORIDADES_PROCESSO_ID = <?php echo json_encode($processoIdFicha, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE); ?>;
        window.PROCESSO_PRIORIDADES_INITIAL = <?php echo json_encode($prioridadesFichaEstado, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE); ?>;
    </script>
    <script src="/assets/js/modules/audiencias/pauta-edit-prioridades.js?v=<?php echo @filemtime(__DIR__ . '/../../../public/assets/js/modules/audiencias/pauta-edit-prioridades.js') ?: time(); ?>"></script>
    <?php endif; ?>
    <?php if ($podeRegistrarNivel): ?>
    <script src="/assets/js/shared/processo-nivel-sigilo.js?v=<?= filemtime(__DIR__ . '/../../../public/assets/js/shared/processo-nivel-sigilo.js') ?>"></script>
    <?php endif; ?>
    <script src="/assets/js/shared/processos-edit.js?v=<?php echo @filemtime(__DIR__ . '/../../../public/assets/js/shared/processos-edit.js') ?: time(); ?>"></script>
    <?php if ($podeEncaminharSetorResponsavel && $erroSetorResponsavel === ''): ?>
    <script src="/assets/js/shared/processo-setor-responsavel.js?v=<?php echo @filemtime(__DIR__ . '/../../../public/assets/js/shared/processo-setor-responsavel.js') ?: time(); ?>"></script>
    <?php endif; ?>
    <script>
        window.PROCESSO_ASSUNTOS_PROCESSO_ID = <?php echo json_encode($processoIdFicha, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE); ?>;
        window.PROCESSO_ASSUNTOS_INITIAL = <?php echo json_encode($assuntosFicha, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE); ?>;
        window.PROCESSO_ASSUNTO_FIND_ENDPOINT = '/api/assuntos/find-by-codigo.php';
        window.PROCESSO_ASSUNTO_LINK_ENDPOINT = '/api/processos/assunto-link.php';
        window.PROCESSO_ASSUNTO_UNLINK_ENDPOINT = '/api/processos/assunto-unlink.php';
    </script>
    <script>
        (function () {
            if (window.App && App.ProcessosEdit && typeof App.ProcessosEdit.initialize === 'function') {
                App.ProcessosEdit.initialize();
            }
            if (!window.App || !App.ConsultaProcessosEdit || typeof App.ConsultaProcessosEdit.initialize !== 'function') {
                return;
            }

            App.ConsultaProcessosEdit.initialize();
        })();
    </script>
<?php $dashboardConsultaTipo = 'processo'; require __DIR__ . '/_dashboard-consulta-evento.php'; ?>
</body>
</html>
