<?php
declare(strict_types=1);

header('Content-Type: text/html; charset=UTF-8');
Security::requireAuthentication();
if (envValue('PDF_INTELLIGENCE_ENABLED', '1') !== '1') {
    http_response_code(404);
    exit;
}
$oxrEnabled = getenv('PDF_INTELLIGENCE_OXR_ENABLED') === '1';
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <title>PDF Intelligence Engine (experimental)</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php include __DIR__ . '/_internal_head_styles.php'; ?>
    <link rel="stylesheet" href="/assets/css/shared/skills-pdf-intelligence.css?v=<?php echo @filemtime(__DIR__ . '/../../../public/assets/css/shared/skills-pdf-intelligence.css') ?: time(); ?>">
</head>
<body class="page-internal skills-tool-page skills-intelligence-page">
<div class="spacing-top-page"></div>
<div class="header-page">
    <div class="location"><span class="all">Interno - Ferramentas - Skills -</span><span class="specific">PDF Intelligence experimental</span></div>
    <h1 class="title-page">PDF Intelligence Engine <span>Experimental</span></h1>
</div>

<main class="container-full card-page intelligence-shell">
    <div class="intelligence-toolbar">
        <button type="button" class="btn btn-secondary-outline" data-nav-href="/frame.php?page=skills">Voltar para Skills</button>
        <div class="intelligence-toolbar-actions">
            <button type="button" class="btn btn-danger-outline" id="pdfi-cancel" hidden>Cancelar</button>
            <button type="button" class="btn btn-secondary-outline" id="pdfi-zip" disabled>Baixar todos (ZIP)</button>
        </div>
    </div>

    <section class="intelligence-intro" aria-labelledby="pdfi-intro-title">
        <h2 id="pdfi-intro-title">Extração documental em avaliação</h2>
        <p>Esta versão experimental não substitui a ferramenta PDF para Markdown.</p>
        <p>PDF.js e OCR local em português brasileiro ficam no dispositivo. OCR pode errar nomes, identificadores, datas e valores; confira sempre o resultado contra a página original.</p>
    </section>

    <fieldset class="pdfi-modes">
        <legend>Modalidade</legend>
        <label><input type="radio" name="pdfi-mode" value="fast" checked> Rápida <small>PDF.js, texto nativo</small></label>
        <label><input type="radio" name="pdfi-mode" value="ocr"> OCR <small>Tesseract.js local, português</small></label>
        <label><input type="radio" name="pdfi-mode" value="hybrid"> Híbrida inteligente <small>seleção por página</small></label>
        <label class="<?php echo $oxrEnabled ? '' : 'pdfi-disabled-mode'; ?>"><input type="radio" name="pdfi-mode" value="oxr" <?php echo $oxrEnabled ? '' : 'disabled'; ?>> OXR avançada <small><?php echo $oxrEnabled ? 'disponibilidade do gateway será verificada' : 'indisponível: integração privada desabilitada'; ?></small></label>
    </fieldset>

    <div class="pdfi-rotation">
        <label for="pdfi-ocr-rotation">Girar imagem para OCR</label>
        <select id="pdfi-ocr-rotation" aria-describedby="pdfi-rotation-help">
            <option value="0">Sem giro adicional</option>
            <option value="90">90° no sentido horário</option>
            <option value="180">180°</option>
            <option value="270">270° no sentido horário</option>
        </select>
        <p id="pdfi-rotation-help">Use quando a digitalização estiver de lado ou invertida. O giro vale para as páginas processadas por OCR neste lote; a prévia mantém o PDF original.</p>
    </div>

    <input id="pdfi-input" type="file" accept="application/pdf,.pdf" multiple hidden>
    <button type="button" class="pdfi-dropzone" id="pdfi-dropzone" aria-describedby="pdfi-privacy">
        <span class="pdfi-dropzone-icon" aria-hidden="true">PDF</span>
        <span class="pdfi-dropzone-title">Selecione ou arraste PDFs</span>
        <span class="pdfi-dropzone-hint">Até 20 MB e 500 páginas por arquivo; lote de até 10 PDFs, 100 MB, 1.000 páginas e 2 milhões de caracteres extraídos. Cada PDF tem limite de 1 milhão de caracteres; arquivos excedentes são interrompidos sem exportar resultado parcial.</span>
    </button>
    <p id="pdfi-privacy" class="pdfi-privacy">Nas modalidades Rápida, OCR e Híbrida, o PDF é lido no navegador; PDF.js, OCR e ZIP são servidos pela aplicação.<?php if ($oxrEnabled): ?> Na modalidade OXR, o arquivo é enviado ao gateway da aplicação. Consulte o administrador sobre destino, acesso e retenção antes de usar.<?php endif; ?></p>

    <div class="pdfi-overall" id="pdfi-overall" hidden>
        <label for="pdfi-progress">Progresso geral</label>
        <progress id="pdfi-progress" max="100" value="0"></progress>
        <span id="pdfi-progress-label">0%</span>
    </div>
    <div id="pdfi-announcement" class="pdfi-announcement" role="status" aria-live="polite"></div>

    <section class="pdfi-files" aria-labelledby="pdfi-files-title">
        <div class="pdfi-section-head"><div><h2 id="pdfi-files-title">Arquivos</h2><p>Progresso por documento e por página.</p></div><span id="pdfi-count">0 arquivos</span></div>
        <div id="pdfi-list" class="pdfi-list"><p class="pdfi-empty">Os PDFs adicionados aparecerão aqui.</p></div>
    </section>

    <section id="pdfi-results" class="pdfi-results" aria-labelledby="pdfi-results-title" hidden>
        <div class="pdfi-section-head"><div><h2 id="pdfi-results-title">Prévia e qualidade</h2><p id="pdfi-result-file"></p></div><div class="pdfi-downloads"><button type="button" class="btn btn-secondary-outline" id="pdfi-download-md">Baixar .md</button><button type="button" class="btn btn-secondary-outline" id="pdfi-download-json">Baixar JSON</button></div></div>
        <dl class="pdfi-report" id="pdfi-report"></dl>
        <details class="pdfi-page-report" id="pdfi-page-report"></details>
        <div id="pdfi-warnings" class="pdfi-warnings" hidden></div>
        <div class="pdfi-page-rotation">
            <label for="pdfi-page-rotation">Giro de OCR para a página selecionada na prévia</label>
            <select id="pdfi-page-rotation" aria-describedby="pdfi-page-rotation-help" disabled>
                <option value="0">Sem giro adicional</option>
                <option value="90">90° no sentido horário</option>
                <option value="180">180°</option>
                <option value="270">270° no sentido horário</option>
            </select>
            <button type="button" class="btn btn-secondary-outline" id="pdfi-page-rotation-apply" disabled>Aplicar e reprocessar PDF</button>
            <p id="pdfi-page-rotation-help">Selecione a página no PDF original. O documento inteiro será reprocessado; as demais páginas mantêm seus giros. Disponível nos modos OCR e híbrido.</p>
        </div>
        <div class="pdfi-compare">
            <section aria-labelledby="pdfi-original-title"><h3 id="pdfi-original-title">PDF original</h3><div id="pdfi-original" class="pdfi-original-preview"><div class="pdfi-original-controls"><button type="button" id="pdfi-preview-prev" aria-label="Página anterior" disabled>Anterior</button><label for="pdfi-preview-page">Página</label><input id="pdfi-preview-page" type="number" min="1" value="1" inputmode="numeric" disabled><span id="pdfi-preview-page-count">de 0</span><button type="button" id="pdfi-preview-next" aria-label="Próxima página" disabled>Próxima</button></div><p id="pdfi-preview-status" role="status" aria-live="polite">A prévia renderiza uma página por vez no navegador.</p><div class="pdfi-original-canvas-wrap"><canvas id="pdfi-original-canvas" aria-label="Página do PDF original"></canvas></div></div></section>
            <section aria-labelledby="pdfi-markdown-title"><h3 id="pdfi-markdown-title">Markdown normalizado</h3><pre id="pdfi-markdown"></pre></section>
        </div>
    </section>
</main>

<script src="/assets/pdf-intelligence/jszip/3.10.1/jszip.min.js" defer></script>
<script src="/assets/ocr/tesseract/7.0.0/tesseract.min.js" defer></script>
<script>window.PDF_INTELLIGENCE_OXR_ENABLED = <?php echo $oxrEnabled ? 'true' : 'false'; ?>;</script>
<script src="/assets/js/modules/skills/pdf-intelligence-core.js?v=<?php echo @filemtime(__DIR__ . '/../../../public/assets/js/modules/skills/pdf-intelligence-core.js') ?: time(); ?>" defer></script>
<script src="/assets/js/modules/skills/pdf-intelligence-pdfjs.js?v=<?php echo @filemtime(__DIR__ . '/../../../public/assets/js/modules/skills/pdf-intelligence-pdfjs.js') ?: time(); ?>" defer></script>
<script src="/assets/js/modules/skills/pdf-intelligence-tesseract.js?v=<?php echo @filemtime(__DIR__ . '/../../../public/assets/js/modules/skills/pdf-intelligence-tesseract.js') ?: time(); ?>" defer></script>
<script src="/assets/js/modules/skills/pdf-intelligence-oxr.js?v=<?php echo @filemtime(__DIR__ . '/../../../public/assets/js/modules/skills/pdf-intelligence-oxr.js') ?: time(); ?>" defer></script>
<script src="/assets/js/modules/skills/pdf-intelligence-pipeline.js?v=<?php echo @filemtime(__DIR__ . '/../../../public/assets/js/modules/skills/pdf-intelligence-pipeline.js') ?: time(); ?>" defer></script>
<script src="/assets/js/modules/skills/pdf-intelligence.js?v=<?php echo @filemtime(__DIR__ . '/../../../public/assets/js/modules/skills/pdf-intelligence.js') ?: time(); ?>" defer></script>
<script type="module" src="/assets/pdf-intelligence/pdfjs/6.5.438/pdfjs-bootstrap.js?v=6.5.438.1"></script>
</body>
</html>
