<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../helpers/CartasRecebidasUiCopy.php';
require_once __DIR__ . '/../../../helpers/CartasRecebidasFilaHelper.php';
require_once __DIR__ . '/../../../helpers/RegistroMetadataHelper.php';

$e = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$idCarta = trim((string) ($row['IdCarta'] ?? ''));
$numero = trim((string) ($row['Processo'] ?? ''));
$status = trim((string) ($row['Status'] ?? ''));
$flow = $row['Fila'] ?? CartasRecebidasFilaHelper::resolver($row, $row['SubtarefasAll'] ?? []);
$groupKey = (string) ($row['GrupoFila'] ?? $flow['grupo'] ?? 'conferir');
$isTerminal = in_array($groupKey, ['encerrada', 'cancelada'], true);
$finalidade = trim((string) ($row['Finalidade'] ?? ''));
$origemNome = trim((string) ($row['Comarca'] ?? ''));
$origemUf = trim((string) ($row['Estado'] ?? ''));
$origem = $origemNome !== '' ? $origemNome . ($origemUf !== '' ? ' - ' . $origemUf : '') : $origemUf;
$prazo = (int) ($row['Prazo'] ?? 0);
$dataRecebimentoRaw = trim((string) ($row['DataRecebimento'] ?? ''));
$dataRecebimento = '';
if ($dataRecebimentoRaw !== '') {
    $dataRecebimentoDate = DateTimeImmutable::createFromFormat('!Y-m-d', substr($dataRecebimentoRaw, 0, 10), new DateTimeZone('America/Bahia'));
    if ($dataRecebimentoDate !== false) $dataRecebimento = $dataRecebimentoDate->format('d/m/Y');
}
$prazoVencidoTexto = '';
if ($prazo > 0 && !$isTerminal && $dataRecebimentoRaw !== '') {
    try {
        $timezoneBahia = new DateTimeZone('America/Bahia');
        $dataBasePrazo = DateTimeImmutable::createFromFormat('!Y-m-d', substr($dataRecebimentoRaw, 0, 10), $timezoneBahia);
        $parseErrors = DateTimeImmutable::getLastErrors();
        if ($dataBasePrazo !== false && ($parseErrors === false || ($parseErrors['warning_count'] === 0 && $parseErrors['error_count'] === 0))) {
            $dataLimitePrazo = $dataBasePrazo->modify('+' . $prazo . ' days');
            $dataHojeBahia = new DateTimeImmutable('today', $timezoneBahia);
            if ($dataHojeBahia > $dataLimitePrazo) {
                $diasVencidos = (int) $dataLimitePrazo->diff($dataHojeBahia)->days;
                $unidadeVencido = $diasVencidos === 1 ? 'dia' : 'dias';
                $prazoVencidoTexto = 'Vencido há ' . $diasVencidos . ' ' . $unidadeVencido;
            }
        }
    } catch (Throwable $exception) {
        $prazoVencidoTexto = '';
    }
}
$inicioEtapa = is_int($flow['inicio'] ?? null) ? $flow['inicio'] : null;
if ($inicioEtapa !== null && $inicioEtapa > $agora) $inicioEtapa = null;
$tempoEtapa = $inicioEtapa !== null ? CartasRecebidasFilaHelper::formatarTempo($inicioEtapa, $agora) : '';
$classe = trim((string) ($row['bloco_processo_classe_texto'] ?? ''));
$classeSemDados = !empty($row['bloco_processo_classe_not']);
$classeLinha = $classeSemDados ? 'Classe não informada' : trim((string) (preg_replace('/^\s*\d+\s*-\s*/u', '', $classe) ?: ''));
if ($classeLinha === '') $classeLinha = 'Classe não informada';
$classeInformada = mb_strtolower($classeLinha, 'UTF-8') !== mb_strtolower('Classe não informada', 'UTF-8');
$assunto = trim((string) ($row['bloco_processo_assunto_texto'] ?? ''));
$assuntoSemDados = !empty($row['bloco_processo_assunto_not']);
$prioridades = is_array($row['bloco_processo_prioridades'] ?? null) ? $row['bloco_processo_prioridades'] : [];
$prioridadesTexto = array_values(array_filter(array_map(static fn (array $item): string => trim((string) ($item['label'] ?? '')), $prioridades)));
$sigiloso = !empty($row['processo_sigiloso']);
$abrirHref = trim((string) ($row['bloco_processo_abrir_href'] ?? ''));
$abrirDisabled = !empty($row['bloco_processo_abrir_disabled']);
$metadata = RegistroMetadataHelper::fromListRow($row, 'cartas_recebidas', $registroListViewerContext, $connection);
$showEdit = !empty($metadata['show_edit']) && !$isTerminal;
$showCancel = !empty($metadata['show_cancel']) && !$isTerminal;
$showReset = $status !== CartasRecebidasUiCopy::STATUS_AGUARDANDO_CUMPRIMENTO;
$showAdvance = !$isTerminal && !empty($flow['consistente']) && in_array($groupKey, ['cumprimento', 'devolucao', 'juntada_termo_devolucao', 'baixa'], true);
$iconName = in_array($groupKey, ['devolucao', 'juntada_termo_devolucao', 'baixa'], true) ? 'Button-Next--Streamline-Ultimate.png' : 'Button-Play-1--Streamline-Ultimate.png';
$timelineData = $row['TimelineFila'] ?? [];
$detailId = 'cr-detail-' . preg_replace('/[^A-Za-z0-9_-]/', '-', $idCarta);
?>
<div class="ce-grid ce-entry cr-grid cr-entry" data-carta-id="<?= $e($idCarta) ?>">
    <div class="ce-process cr-process">
        <div class="ce-process-line">
            <?php if ($numero !== ''): ?><button class="ce-cnj" type="button" data-cr-copy="<?= $e($numero) ?>" title="Copiar número do processo" aria-label="Copiar número <?= $e($numero) ?>"><?= $e($numero) ?></button><?php else: ?>—<?php endif; ?>
            <?php if ($sigiloso || $prioridadesTexto !== []): ?>
                <details class="ce-process-indicators"><summary aria-label="<?= $e($sigiloso && $prioridadesTexto !== [] ? 'Sigilo e prioridades do processo' : ($sigiloso ? 'Sigilo do processo' : 'Prioridades do processo')) ?>">
                    <?php if ($sigiloso): ?><span class="ce-indicator" aria-hidden="true" title="Processo sigiloso"><svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.35" stroke-linecap="round"><rect x="2.5" y="6.75" width="11" height="7.5" rx="1.6"/><path d="M4.5 6.75V5a3.5 3.5 0 0 1 7 0v1.75M8 10v1.3"/></svg></span><?php endif; ?>
                    <?php if ($prioridadesTexto !== []): ?><span class="ce-indicator" aria-hidden="true" title="Prioridade processual"><svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.35" stroke-linecap="round" stroke-linejoin="round"><path d="M3 14.25V2.75h10l-2.1 3 2.1 3H3"/></svg></span><?php endif; ?>
                </summary><dl class="ce-process-indicators-content">
                    <?php if ($sigiloso): ?><dt>Sigilo</dt><dd>Processo sigiloso</dd><?php endif; ?>
                    <?php if ($prioridadesTexto !== []): ?><dt>Prioridade do processo</dt><dd><?= $e(implode(', ', $prioridadesTexto)) ?></dd><?php endif; ?>
                </dl></details>
            <?php endif; ?>
            <?php if ($groupKey === 'conferir'): ?><span class="ce-tag">Etapa a conferir</span><?php endif; ?>
        </div>
        <div class="cr-process-meta">
            <span class="ce-visually-hidden">Classe processual: </span><span class="ce-process-class<?= $classeInformada ? ' is-informed' : '' ?>"><?= $e($classeLinha) ?></span>
        </div>
    </div>
    <div class="cr-origin"><span class="ce-visually-hidden">Origem: </span><?= $e($origem !== '' ? $origem : '—') ?></div>
    <div class="cr-purpose" title="<?= $e($finalidade) ?>"><span class="ce-visually-hidden">Finalidade: </span><?= $e($finalidade !== '' ? $finalidade : '—') ?></div>
    <div class="cr-deadline"><span class="ce-visually-hidden">Prazo: </span><?= $prazo > 0 ? $prazo . ' dias' : '—' ?><?php if ($prazoVencidoTexto !== ''): ?><small class="danger"><?= $e($prazoVencidoTexto) ?></small><?php endif; ?></div>
    <div class="cr-received"><span class="ce-visually-hidden">Recebida em: </span><?= $e($dataRecebimento !== '' ? $dataRecebimento : '—') ?></div>
    <div class="ce-stage-time cr-stage-time">
        <?php if ($tempoEtapa !== ''): ?><span class="ce-stage-badge" title="Etapa iniciada em <?= $e(date('d/m/Y H:i', $inicioEtapa)) ?>"><svg aria-hidden="true" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"><circle cx="10" cy="10" r="7.5"/><path d="M10 5.5V10l2.9 1.7"/></svg><span class="ce-visually-hidden">Tempo na etapa: </span><span data-cr-stage-seconds="<?= $e((string) max(0, $agora - $inicioEtapa)) ?>"><?= $e($tempoEtapa) ?></span></span>
        <?php else: ?><span class="ce-stage-missing" title="Tempo na etapa indisponível">—</span><?php endif; ?>
    </div>
    <div class="ce-row-actions cr-actions">
        <?php if ($showAdvance): ?><button type="button" class="ce-button small" data-cr-action="continuar" data-id="<?= $e($idCarta) ?>"><?= $e(CartasRecebidasUiCopy::tituloBotaoPorTipo($groupKey)) ?></button><?php endif; ?>
        <details class="ce-dropdown"><summary aria-label="Ações da carta <?= $e($numero) ?>">⋯</summary><div>
            <button type="button" data-cr-details="<?= $e($detailId) ?>">Ver detalhes</button>
            <?php if (!$abrirDisabled && $abrirHref !== ''): ?><a href="<?= $e($abrirHref) ?>">Abrir processo</a><?php endif; ?>
        </div></details>
    </div>
</div>
<template id="<?= $e($detailId) ?>">
    <div class="ce-detail cr-detail">
        <p class="ce-status"><span class="ce-tag"><?= $e(CartasRecebidasUiCopy::rotuloBadgeStatusTarefa($status)) ?></span></p>
        <p class="ce-detail-number"><?= $e($numero) ?><?php if ($sigiloso): ?> <span class="ce-double-tag"><span>Sigilo</span><span>Processo sigiloso</span></span><?php endif; ?></p>
        <div class="ce-tabs" role="tablist" aria-label="Informações da carta recebida">
            <button type="button" id="cr-tab-resumo-<?= $e($idCarta) ?>" role="tab" aria-controls="cr-resumo-<?= $e($idCarta) ?>" aria-selected="true" data-cr-tab>Resumo</button>
            <button type="button" id="cr-tab-historico-<?= $e($idCarta) ?>" role="tab" aria-controls="cr-historico-<?= $e($idCarta) ?>" aria-selected="false" tabindex="-1" data-cr-tab>Histórico (<?= count($timelineData['rows'] ?? []) ?>)</button>
        </div>
        <section class="ce-tab-body" id="cr-resumo-<?= $e($idCarta) ?>" role="tabpanel" aria-labelledby="cr-tab-resumo-<?= $e($idCarta) ?>">
            <dl>
                <dt>Origem</dt><dd><?= $e($origem ?: '—') ?></dd>
                <dt>Recebida em</dt><dd><?= $e($dataRecebimento ?: '—') ?></dd>
                <dt>Finalidade</dt><dd><?= $e($finalidade ?: '—') ?></dd>
                <dt>Prazo</dt><dd><?= $prazo > 0 ? $prazo . ' dias' : '—' ?></dd>
                <?php if ($classe !== ''): ?><dt>Classe processual</dt><dd><?= $e($classe) ?></dd><?php endif; ?>
                <?php if ($assunto !== ''): ?><dt>Assuntos</dt><dd><?= $e($assunto) ?></dd><?php endif; ?>
                <?php if ($prioridadesTexto !== []): ?><dt>Prioridade do processo</dt><dd><?= $e(implode(', ', $prioridadesTexto)) ?></dd><?php endif; ?>
            </dl>
            <?php if ($inicioEtapa !== null): ?><div class="ce-metrics"><div><small>Etapa atual</small><strong><?= $e($flow['status']) ?></strong></div><div><small>Tempo nesta etapa</small><strong data-cr-stage-seconds="<?= $e((string) max(0, $agora - $inicioEtapa)) ?>"><?= $e($tempoEtapa) ?></strong></div></div><?php endif; ?>
        </section>
        <section class="ce-tab-body" id="cr-historico-<?= $e($idCarta) ?>" role="tabpanel" aria-labelledby="cr-tab-historico-<?= $e($idCarta) ?>" hidden>
            <?php if (empty($timelineData['rows']) && empty($timelineData['cadastro'])): ?><p>Nenhuma movimentação registrada.</p><?php else: ?><ol class="ce-history">
                <?php foreach (array_reverse($timelineData['rows'] ?? []) as $event): ?><li><strong><?= $e($event['majorText'] ?: $event['label']) ?></strong><br><?= $e($event['dateLabel']) ?><?php if (!empty($event['minorText'])): ?><br><?= $e($event['minorText']) ?><?php endif; ?></li><?php endforeach; ?>
                <?php if (!empty($timelineData['cadastro'])): ?><li><strong><?= $e($timelineData['cadastro']['minorText'] ?? 'Carta recebida e cadastrada') ?></strong><br><?= $e($timelineData['cadastro']['dateLabel'] ?? '') ?></li><?php endif; ?>
            </ol><?php endif; ?>
        </section>
        <footer class="ce-detail-actions">
            <?php if ($showEdit && !empty($metadata['edit_href'])): ?><a class="ce-button" href="<?= $e($metadata['edit_href']) ?>&amp;piloto=1" data-cr-frame data-title="Editar carta recebida">Editar</a><?php endif; ?>
            <?php if ($showReset): ?><button class="ce-button" type="button" data-cr-action="reiniciar" data-id="<?= $e($idCarta) ?>">Reiniciar etapas</button><?php endif; ?>
            <?php if ($showCancel): ?><button class="ce-button danger" type="button" data-cr-action="cancelar" data-id="<?= $e($idCarta) ?>">Cancelar carta</button><?php endif; ?>
            <?php if ($canDelete): ?><button class="ce-button danger" type="button" data-cr-action="excluir" data-id="<?= $e($idCarta) ?>">Excluir carta</button><?php endif; ?>
        </footer>
    </div>
</template>
