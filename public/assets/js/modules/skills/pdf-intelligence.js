(function () {
    'use strict';

    var state = [];
    var nextId = 1;
    var running = false;
    var cancelled = false;
    var activeController = null;
    var activeLoadingTask = null;
    var activeOcr = null;
    var activeOXR = null;
    var activeOXRPages = [];
    var maxBytes = 20 * 1024 * 1024;
    var maxBatchBytes = 100 * 1024 * 1024;
    var maxBatchFiles = 10;
    var maxPages = 500;
    var defaultPdfLoadTimeoutMs = 120000;
    var maxPdfLoadTimeoutMs = 300000;
    var resourceLimits = window.App && window.App.PdfIntelligenceCore && window.App.PdfIntelligenceCore.RESOURCE_LIMITS || {
        maxPagesPerBatch: 1000, maxTextCharactersPerDocument: 1000000, maxTextCharactersPerBatch: 2000000,
        maxBlocksPerDocument: 25000, maxBlocksPerBatch: 50000, maxRecordsPerDocument: 40000,
        maxRecordsPerBatch: 80000, maxJsonBytesPerDocument: 16 * 1024 * 1024,
        maxMarkdownZipBytes: 32 * 1024 * 1024
    };
    var maxBatchPages = resourceLimits.maxPagesPerBatch;
    var previewedItemId = null;
    var previewRequestId = 0;
    var previewLoadingTask = null;
    var previewPdfDocument = null;
    var previewBuffer = null;
    var previewRenderTask = null;
    var previewItemId = null;
    var downloadUrls = new Set();
    var pendingQueueNotice = null;

    function el(id) { return document.getElementById(id); }
    function pdfLoadTimeoutMs() {
        var configured = Number(window.PDF_INTELLIGENCE_LOAD_TIMEOUT_MS);
        if (!Number.isFinite(configured) || configured < 1000) return defaultPdfLoadTimeoutMs;
        return Math.min(Math.floor(configured), maxPdfLoadTimeoutMs);
    }
    function awaitPdfDocument(loadingTask) {
        var core = window.App && window.App.PdfIntelligenceCore;
        if (!core || typeof core.awaitPdfDocument !== 'function') throw new Error('Prazo de carregamento PDF.js indisponível.');
        return core.awaitPdfDocument(loadingTask, pdfLoadTimeoutMs());
    }
    function destroyPdfLoadingTask(loadingTask) {
        var core = window.App && window.App.PdfIntelligenceCore;
        if (core && typeof core.destroyPdfLoadingTask === 'function') return core.destroyPdfLoadingTask(loadingTask);
        if (loadingTask && typeof loadingTask.destroy === 'function') return Promise.resolve().then(function () { return loadingTask.destroy(); });
        return Promise.resolve();
    }
    function esc(value) {
        return String(value === null || value === undefined ? '' : value).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;');
    }
    function formatBytes(value) {
        var bytes = Number(value);
        if (!Number.isFinite(bytes) || bytes <= 0) return 'não medido';
        if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(1) + ' KiB';
        return (bytes / (1024 * 1024)).toFixed(1) + ' MiB';
    }
    function fileStem(name) { return String(name || 'documento').replace(/\.pdf$/i, '').replace(/[^\p{L}\p{N}._ -]+/gu, '').trim() || 'documento'; }
    function mode() { var selected = document.querySelector('input[name="pdfi-mode"]:checked'); return selected ? selected.value : 'fast'; }
    function say(message) { el('pdfi-announcement').textContent = message; }
    function download(filename, blob) {
        var url = URL.createObjectURL(blob);
        downloadUrls.add(url);
        var anchor = document.createElement('a');
        anchor.href = url;
        anchor.download = filename;
        document.body.appendChild(anchor);
        anchor.click();
        anchor.remove();
        window.setTimeout(function () { URL.revokeObjectURL(url); downloadUrls.delete(url); }, 30000);
    }
    function renderList() {
        var list = el('pdfi-list');
        var ready = state.filter(function (item) { return item.markdownBlob; });
        el('pdfi-count').textContent = state.length + (state.length === 1 ? ' arquivo' : ' arquivos');
        el('pdfi-zip').disabled = !ready.length || !window.JSZip;
        if (!state.length) {
            list.innerHTML = '<p class="pdfi-empty">Os PDFs adicionados aparecerão aqui.</p>';
            return;
        }
        var existing = new Map(Array.from(list.querySelectorAll('.pdfi-file')).map(function (row) { return [row.dataset.id, row]; }));
        var empty = list.querySelector('.pdfi-empty');
        if (empty) empty.remove();
        state.forEach(function (item) {
            var accessibleName = esc(item.file.name);
            var progress = item.progress === null ? '' : '<div class="pdfi-row-progress"><progress max="100" value="' + item.progress + '" aria-label="Progresso de ' + accessibleName + '"></progress><span>' + item.progress + '% · página ' + item.page + ' de ' + (item.totalPages || '?') + '</span></div>';
            var row = existing.get(item.id);
            if (!row) {
                row = document.createElement('article');
                row.className = 'pdfi-file';
                row.dataset.id = item.id;
                row.innerHTML = '<div class="pdfi-file-info"></div><div class="pdfi-file-actions"><button type="button" data-action="preview">Prévia</button><button type="button" data-action="md">Baixar .md</button><button type="button" data-action="json">Baixar JSON</button><button type="button" data-action="remove">Remover</button></div>';
                list.appendChild(row);
            }
            existing.delete(item.id);
            row.querySelector('.pdfi-file-info').innerHTML = '<strong>' + accessibleName + '</strong><span>' + esc(item.status) + (item.engineText ? ' · motor: ' + esc(item.engineText) : '') + (item.processingStage ? ' · ' + esc(item.processingStage) : '') + '</span>' + progress;
            [['preview', 'Prévia de ', !item.markdownBlob], ['md', 'Baixar Markdown de ', !item.markdownBlob], ['json', 'Baixar JSON de ', !item.jsonBlob], ['remove', 'Remover ', item.converting]].forEach(function (action) {
                var button = row.querySelector('button[data-action="' + action[0] + '"]');
                button.dataset.id = item.id;
                button.setAttribute('aria-label', action[1] + item.file.name);
                button.disabled = action[2];
            });
        });
        existing.forEach(function (row) { row.remove(); });
    }

    function currentItem(id) { return state.find(function (item) { return item.id === id; }); }

    function syncPageRotationControls(item, pageNumber) {
        var select = el('pdfi-page-rotation');
        var apply = el('pdfi-page-rotation-apply');
        if (!select || !apply) return;
        var canvas = el('pdfi-original-canvas');
        var pageInput = el('pdfi-preview-page');
        var displayed = canvas && Number(canvas.getAttribute('data-page-number'));
        var permitted = !!item && !running && !!item.markdownBlob && (item.processingMode === 'ocr' || item.processingMode === 'hybrid')
            && !!pageInput && !pageInput.disabled && previewItemId === item.id && !!previewPdfDocument
            && Number.isInteger(pageNumber) && pageNumber >= 1 && pageNumber <= item.totalPages && displayed === pageNumber;
        select.disabled = !permitted;
        apply.disabled = !permitted;
        var hint = item && item.processingMode === 'fast' ? 'Correção por página disponível nos modos OCR e híbrido.' : '';
        select.title = hint;
        apply.title = hint;
        if (permitted) select.value = String(window.App.PdfIntelligencePipeline.pageRotation(item.rotationDegrees, item.pageRotations, pageNumber).degrees);
    }

    async function cancelPreviewRenderTask() {
        var renderTask = previewRenderTask;
        if (!renderTask) return;
        if (typeof renderTask.cancel === 'function') {
            try { renderTask.cancel(); } catch (_error) { /* render já finalizado */ }
        }
        if (renderTask.promise) {
            try { await renderTask.promise; } catch (_error) { /* cancelamento esperado ou tarefa concluída */ }
        }
        if (previewRenderTask === renderTask) previewRenderTask = null;
    }

    async function releasePreviewDocument() {
        var loadingTask = previewLoadingTask;
        var buffer = previewBuffer;
        previewLoadingTask = null;
        previewPdfDocument = null;
        previewBuffer = null;
        previewItemId = null;
        await cancelPreviewRenderTask();
        if (buffer && buffer.byteLength) {
            try { buffer.fill(0); } catch (_error) { /* buffer transferido ao worker */ }
        }
        if (loadingTask && typeof loadingTask.destroy === 'function') {
            try { await destroyPdfLoadingTask(loadingTask); } catch (_error) { /* tarefa já encerrada */ }
        }
    }

    function clearOriginalPreview(message) {
        previewRequestId += 1;
        syncPageRotationControls(null, 0);
        var canvas = el('pdfi-original-canvas');
        if (canvas) { canvas.width = 0; canvas.height = 0; canvas.removeAttribute('data-page-number'); }
        var pageInput = el('pdfi-preview-page');
        if (pageInput) { pageInput.value = '1'; pageInput.max = '1'; pageInput.disabled = true; }
        var previous = el('pdfi-preview-prev');
        var next = el('pdfi-preview-next');
        if (previous) previous.disabled = true;
        if (next) next.disabled = true;
        if (el('pdfi-preview-page-count')) el('pdfi-preview-page-count').textContent = 'de 0';
        if (el('pdfi-preview-status')) el('pdfi-preview-status').textContent = message || 'Prévia limpa.';
        return releasePreviewDocument();
    }

    async function renderOriginalPage(item, requestedPage) {
        if (!item || !item.file || !window.pdfjsLib) return;
        var requestId = ++previewRequestId;
        syncPageRotationControls(null, 0);
        el('pdfi-preview-page').disabled = true;
        el('pdfi-preview-prev').disabled = true;
        el('pdfi-preview-next').disabled = true;
        var page = null;
        var renderTask = null;
        try {
            await cancelPreviewRenderTask();
            if (requestId !== previewRequestId) return;
            var canvas = el('pdfi-original-canvas');
            if (canvas) {
                canvas.removeAttribute('data-page-number');
                canvas.width = 0;
                canvas.height = 0;
            }
            if (previewItemId !== item.id || !previewPdfDocument) {
                if (el('pdfi-preview-status')) el('pdfi-preview-status').textContent = 'Carregando prévia local…';
                await releasePreviewDocument();
                if (requestId !== previewRequestId || !item.file) return;
                var data = new Uint8Array(await item.file.arrayBuffer());
                if (requestId !== previewRequestId) { if (data.byteLength) data.fill(0); return; }
                window.pdfjsLib.GlobalWorkerOptions.workerSrc = '/assets/pdf-intelligence/pdfjs/6.5.438/build/pdf.worker.min.js?v=6.5.438.1';
                previewBuffer = data;
                previewLoadingTask = window.pdfjsLib.getDocument({
                    data: data,
                    isEvalSupported: false,
                    cMapUrl: '/assets/pdf-intelligence/pdfjs/6.5.438/cmaps/',
                    cMapPacked: true,
                    standardFontDataUrl: '/assets/pdf-intelligence/pdfjs/6.5.438/standard_fonts/',
                    wasmUrl: '/assets/pdf-intelligence/pdfjs/6.5.438/wasm/'
                });
                previewItemId = item.id;
                previewPdfDocument = await awaitPdfDocument(previewLoadingTask);
                if (requestId !== previewRequestId) return;
            }
            var documentProxy = previewPdfDocument;
            var pageCount = Number(documentProxy.numPages) || 0;
            if (!pageCount) throw new Error('empty-document');
            var pageNumber = Math.max(1, Math.min(pageCount, Math.floor(Number(requestedPage) || 1)));
            page = await documentProxy.getPage(pageNumber);
            if (requestId !== previewRequestId) return;
            var baseViewport = page.getViewport({ scale: 1 });
            var raster = window.App.PdfIntelligenceCore.calculateRasterSize(baseViewport.width, baseViewport.height, {
                scale: 1.25,
                maxPixels: 4000000,
                maxDimension: 4096
            });
            var viewport = page.getViewport({ scale: raster.scale });
            canvas = el('pdfi-original-canvas');
            var context = canvas && canvas.getContext('2d', { alpha: false });
            if (!context) throw new Error('canvas-unavailable');
            canvas.width = raster.width;
            canvas.height = raster.height;
            context.fillStyle = '#ffffff';
            context.fillRect(0, 0, canvas.width, canvas.height);
            var renderOptions = { canvasContext: context, viewport: viewport };
            if (window.pdfjsLib.AnnotationMode && Number.isInteger(window.pdfjsLib.AnnotationMode.ENABLE)) {
                renderOptions.annotationMode = window.pdfjsLib.AnnotationMode.ENABLE;
            }
            renderTask = page.render(renderOptions);
            previewRenderTask = renderTask;
            if (el('pdfi-preview-status')) el('pdfi-preview-status').textContent = 'Renderizando página ' + pageNumber + '…';
            await renderTask.promise;
            if (requestId !== previewRequestId) return;
            canvas.setAttribute('data-page-number', String(pageNumber));
            canvas.setAttribute('aria-label', 'Página ' + pageNumber + ' de ' + pageCount + ' do PDF original');
            var pageInput = el('pdfi-preview-page');
            pageInput.value = String(pageNumber);
            pageInput.max = String(pageCount);
            pageInput.disabled = false;
            el('pdfi-preview-page-count').textContent = 'de ' + pageCount;
            el('pdfi-preview-prev').disabled = pageNumber <= 1;
            el('pdfi-preview-next').disabled = pageNumber >= pageCount;
            el('pdfi-preview-status').textContent = 'Página ' + pageNumber + ' de ' + pageCount + ' · prévia renderizada localmente. Notas e campos podem exigir um leitor de PDF completo.';
            syncPageRotationControls(item, pageNumber);
        } catch (error) {
            if (requestId === previewRequestId && (!error || error.name !== 'RenderingCancelledException')) {
                if (error && error.code === 'PDF_LOAD_TIMEOUT') {
                    await releasePreviewDocument();
                    if (requestId !== previewRequestId) return;
                    if (el('pdfi-preview-status')) el('pdfi-preview-status').textContent = 'O carregamento da prévia excedeu o prazo local; a tarefa foi interrompida. O arquivo original permanece disponível para download.';
                } else if (el('pdfi-preview-status')) el('pdfi-preview-status').textContent = 'Não foi possível renderizar esta página. O arquivo original permanece disponível para download.';
            }
        } finally {
            if (page && typeof page.cleanup === 'function') { try { page.cleanup(); } catch (_error) {} }
            if (previewRenderTask === renderTask) previewRenderTask = null;
        }
    }

    function showResult(item) {
        if (!item || !item.markdown) return;
        previewedItemId = item.id;
        el('pdfi-results').hidden = false;
        el('pdfi-result-file').textContent = item.file.name;
        el('pdfi-markdown').textContent = item.markdown;
        renderOriginalPage(item, item.previewPageAfterProcessing || 1);
        el('pdfi-download-md').onclick = function () { download(fileStem(item.file.name) + '.md', item.markdownBlob); };
        el('pdfi-download-json').onclick = function () { if (item.jsonBlob) download(fileStem(item.file.name) + '.json', item.jsonBlob); };
        var report = item.report;
        el('pdfi-report').innerHTML = [
            ['Páginas', report.pageCount],
            ['Com texto', report.pagesWithText],
            ['Sem texto', report.pagesWithoutText],
            ['Validação Markdown', report.markdownValidation && report.markdownValidation.valid ? 'Canônico estrutural válido' : 'Revisar estrutura'],
            ['Problemas Markdown', report.markdownValidation ? report.markdownValidation.violations.length : 'não medido'],
            ['Motores', report.engines.join(', ') || 'nenhum'],
            ['Tempo', (report.durationMs / 1000).toFixed(2) + ' s'],
            ['Pixels rasterizados (acumulado)', Number(report.rasterPixelsTotal || 0).toLocaleString('pt-BR')],
            ['Maior canvas estimado (não é RAM medida)', formatBytes(report.estimatedCanvasBytesMax)],
            ['Alertas', report.warningCount]
        ].map(function (entry) { return '<div><dt>' + esc(entry[0]) + '</dt><dd>' + esc(entry[1]) + '</dd></div>'; }).join('');
        el('pdfi-page-report').innerHTML = '<summary>Detalhes por página (' + item.pages.length + ')</summary><ol>' + item.pages.map(function (page) {
            var engines = [page.engine].concat((page.alternatives || []).map(function (alternative) { return alternative.engine; }));
            return '<li><strong>Página ' + esc(page.pageNumber) + '</strong><span>Motor: ' + esc(Array.from(new Set(engines)).join(', ')) + '</span><span>Tempo: ' + esc(page.durationMs === null || page.durationMs === undefined ? 'não informado' : (page.durationMs / 1000).toFixed(3) + ' s') + '</span></li>';
        }).join('') + '</ol>';
        var warnings = (item.occurrences || []).slice();
        ((item.markdownValidation && item.markdownValidation.violations) || []).forEach(function (violation) {
            warnings.push({
                pageNumber: null,
                message: 'Validação Markdown na linha ' + (violation.line || '—') + ': ' + violation.message
            });
        });
        el('pdfi-warnings').hidden = !warnings.length;
        el('pdfi-warnings').innerHTML = warnings.length ? '<h3>Ocorrências para revisão</h3><ul>' + warnings.map(function (warning) { return '<li>Página ' + esc(warning.pageNumber || '—') + ': ' + esc(warning.message) + '</li>'; }).join('') + '</ul>' : '';
    }

    function chooseFile(input) {
        var files = Array.prototype.slice.call(input || []);
        var selectedMode = mode();
        var selectedRotation = el('pdfi-ocr-rotation') ? Number(el('pdfi-ocr-rotation').value) : 0;
        var added = 0;
        var oversized = 0;
        var batchLimit = false;
        var countLimit = false;
        files.forEach(function (file) {
            if (!file || (file.type !== 'application/pdf' && !/\.pdf$/i.test(file.name))) return;
            if (state.some(function (item) { return item.file.name === file.name && item.file.size === file.size && item.file.lastModified === file.lastModified; })) return;
            var admission = window.App.PdfIntelligenceCore.evaluateFileAdmission(state, file, {
                maxFileBytes: maxBytes,
                maxFiles: maxBatchFiles,
                maxBatchBytes: maxBatchBytes
            });
            if (!admission.allowed) {
                if (admission.reason === 'file-size-limit') oversized += 1;
                if (admission.reason === 'batch-size-limit') batchLimit = true;
                if (admission.reason === 'file-count-limit') countLimit = true;
                return;
            }
            state.push({ id: String(nextId++), file: file, processingMode: selectedMode, rotationDegrees: selectedRotation, pageRotations: Object.create(null), previewPageAfterProcessing: 1, status: 'Aguardando processamento', converting: false, progress: null, page: 0, totalPages: 0, markdown: null, markdownBlob: null, jsonBlob: null, pages: [], occurrences: [], report: null, engineText: '', processingStage: '', resourceUsage: { textCharacters: 0, blocks: 0, records: 0 } });
            added += 1;
        });
        renderList();
        if (oversized || batchLimit || countLimit) {
            var limits = [];
            if (oversized) limits.push(oversized + ' arquivo(s) excedem 20 MB por arquivo');
            if (batchLimit) limits.push('o lote excederia 100 MB');
            if (countLimit) limits.push('o lote aceita até 10 documentos');
            pendingQueueNotice = (added ? added + ' PDF(s) adicionado(s). ' : '') + 'Alguns arquivos foram ignorados: ' + limits.join('; ') + '.';
            say(pendingQueueNotice);
        }
        else if (!added && files.length) say('Nenhum PDF novo foi adicionado.');
        if (added) processQueue();
    }

    function withOccurrence(result, occurrence) {
        return window.App.PdfIntelligenceCore.createPageResult({
            pageNumber: result.pageNumber,
            engine: result.engine,
            engineVersion: result.engineVersion,
            durationMs: result.durationMs,
            blocks: result.blocks,
            alternatives: result.alternatives,
            occurrences: result.occurrences.concat([occurrence])
        });
    }

    function checkCancelled() { if (cancelled || (activeController && activeController.signal.aborted)) { var error = new Error('cancelado'); error.name = 'AbortError'; throw error; } }

    function clearPartialOutput(item) {
        item.pages = [];
        item.occurrences = [];
        item.resourceUsage = { textCharacters: 0, blocks: 0, records: 0 };
        item.markdown = null;
        item.markdownBlob = null;
        item.jsonBlob = null;
        item.structured = null;
        item.report = null;
        item.markdownValidation = null;
        item.engineText = '';
    }

    async function extractPage(pdfPage, pageNumber, selectedMode, rotation) {
        checkCancelled();
        return window.App.PdfIntelligencePipeline.extractPage(pdfPage, pageNumber, selectedMode, {
            core: window.App.PdfIntelligenceCore,
            pdfjs: window.App.PdfIntelligencePdfJs,
            library: window.pdfjsLib,
            ocr: activeOcr,
            ocrRotationDegrees: rotation.degrees,
            forceOcr: rotation.explicit,
            oxrPages: activeOXRPages,
            signal: activeController && activeController.signal,
            onProgress: function (progress) {
                var item = state.find(function (candidate) { return candidate.converting; });
                if (item) { item.processingStage = String(progress.stage || 'OCR local'); renderList(); }
            }
        });
    }
    async function processItem(item, selectedMode, ocrRotationDegrees, pageRotations) {
        if (!window.pdfjsLib || !window.App || !window.App.PdfIntelligenceCore) {
            var pdfEngineError = new Error('Bibliotecas locais de processamento indisponíveis.');
            pdfEngineError.code = 'PDF_ENGINE_UNAVAILABLE';
            throw pdfEngineError;
        }
        if (selectedMode === 'oxr' && window.PDF_INTELLIGENCE_OXR_ENABLED !== true) {
            var oxrDisabledError = new Error('A integração OXR está desabilitada.');
            oxrDisabledError.code = 'OXR_DISABLED';
            throw oxrDisabledError;
        }
        if (selectedMode !== 'fast' && selectedMode !== 'oxr' && (!window.Tesseract || !window.App.PdfIntelligenceTesseract)) {
            var ocrAssetsError = new Error('Assets locais de OCR indisponíveis.');
            ocrAssetsError.code = 'OCR_ASSETS_UNAVAILABLE';
            throw ocrAssetsError;
        }
        var started = Date.now();
        activeController = new AbortController();
        var buffer = null;
        var loadingTask = null;
        var pdf;
        var processingMode = selectedMode;
        var fallbackNotice = null;
        try {
            buffer = new Uint8Array(await item.file.arrayBuffer());
            checkCancelled();
            window.pdfjsLib.GlobalWorkerOptions.workerSrc = '/assets/pdf-intelligence/pdfjs/6.5.438/build/pdf.worker.min.js?v=6.5.438.1';
            activeLoadingTask = window.pdfjsLib.getDocument({
                data: buffer,
                isEvalSupported: false,
                cMapUrl: '/assets/pdf-intelligence/pdfjs/6.5.438/cmaps/',
                cMapPacked: true,
                standardFontDataUrl: '/assets/pdf-intelligence/pdfjs/6.5.438/standard_fonts/',
                wasmUrl: '/assets/pdf-intelligence/pdfjs/6.5.438/wasm/'
            });
            loadingTask = activeLoadingTask;
            pdf = await awaitPdfDocument(loadingTask);
            window.App.PdfIntelligenceCore.assertPageCountLimit(pdf.numPages, maxPages);
            var knownBatchPages = state.reduce(function (total, entry) { return total + (entry === item ? 0 : Number(entry.totalPages || 0)); }, 0);
            window.App.PdfIntelligenceCore.assertBatchPageCount(knownBatchPages + pdf.numPages, maxBatchPages);
            item.totalPages = pdf.numPages;
            if (selectedMode === 'oxr') {
                activeOXR = window.App.PdfIntelligenceOXR.createAdapter({ enabled: window.PDF_INTELLIGENCE_OXR_ENABLED === true });
                try {
                    var availability = await activeOXR.checkAvailability(activeController.signal);
                    if (!availability.available) throw new Error('gateway-unavailable');
                    item.processingStage = 'Enviando ao gateway privado OXR';
                    renderList();
                    var oxrOutput = await activeOXR.parseDocument(item.file, activeController.signal);
                    activeOXRPages = oxrOutput.pages;
                } catch (error) {
                    if (error && error.name === 'AbortError') throw error;
                    processingMode = 'hybrid';
                    fallbackNotice = 'OXR privado indisponível; o arquivo foi processado localmente no modo híbrido. Nenhum resultado OXR foi usado.';
                    item.processingStage = 'Fallback híbrido local';
                    activeOcr = window.App.PdfIntelligenceTesseract.createAdapter();
                    renderList();
                }
            } else if (selectedMode !== 'fast') activeOcr = window.App.PdfIntelligenceTesseract.createAdapter();
            for (var pageNumber = 1; pageNumber <= pdf.numPages; pageNumber += 1) {
                checkCancelled();
                item.page = pageNumber;
                var page = await window.App.PdfIntelligencePipeline.waitWithAbort(pdf.getPage(pageNumber), activeController.signal);
                var pageResult;
                var pageStarted = Date.now();
                try {
                    var rotation = window.App.PdfIntelligencePipeline.pageRotation(ocrRotationDegrees, pageRotations, pageNumber);
                    pageResult = await extractPage(page, pageNumber, processingMode, rotation);
                    pageResult = window.App.PdfIntelligenceCore.createPageResult(Object.assign({}, pageResult, { durationMs: Date.now() - pageStarted }));
                }
                finally { if (page && typeof page.cleanup === 'function') page.cleanup(); }
                if (pageNumber === 1 && fallbackNotice) pageResult = withOccurrence(pageResult, {
                    code: 'oxr-unavailable-local-fallback',
                    severity: 'warning',
                    pageNumber: pageNumber,
                    engines: ['pdf.js', 'tesseract.js'],
                    message: fallbackNotice
                });
                var core = window.App.PdfIntelligenceCore;
                var pageUsage = core.measurePageUsage(pageResult);
                var existingBatchUsage = state.reduce(function (usage, entry) {
                    if (entry === item) return usage;
                    return {
                        textCharacters: usage.textCharacters + Number(entry.resourceUsage && entry.resourceUsage.textCharacters || 0),
                        blocks: usage.blocks + Number(entry.resourceUsage && entry.resourceUsage.blocks || 0),
                        records: usage.records + Number(entry.resourceUsage && entry.resourceUsage.records || 0)
                    };
                }, { textCharacters: 0, blocks: 0, records: 0 });
                var nextUsage = core.assertDocumentAndBatchResourceUsage(existingBatchUsage, item.resourceUsage, pageUsage, {
                    document: {
                        maxTextCharacters: resourceLimits.maxTextCharactersPerDocument,
                        maxBlocks: resourceLimits.maxBlocksPerDocument,
                        maxRecords: resourceLimits.maxRecordsPerDocument
                    },
                    batch: {
                        maxTextCharacters: resourceLimits.maxTextCharactersPerBatch,
                        maxBlocks: resourceLimits.maxBlocksPerBatch,
                        maxRecords: resourceLimits.maxRecordsPerBatch
                    }
                });
                item.resourceUsage = nextUsage.document;
                item.pages.push(pageResult);
                item.occurrences = item.occurrences.concat(pageResult.occurrences);
                item.engineText = Array.from(new Set(item.pages.reduce(function (engines, entry) {
                    engines.push(entry.engine);
                    (entry.alternatives || []).forEach(function (alternative) { engines.push(alternative.engine); });
                    return engines;
                }, []))).join(', ');
                item.progress = Math.round(pageNumber * 100 / pdf.numPages);
                var total = Math.max(1, state.length);
                el('pdfi-progress').value = Math.round(((item.progress / 100 + state.filter(function (entry) { return entry.markdownBlob; }).length) / total) * 100);
                el('pdfi-progress-label').textContent = el('pdfi-progress').value + '%';
                renderList();
                await new Promise(function (resolve) { window.setTimeout(resolve, 0); });
            }
            checkCancelled();
            item.markdown = window.App.PdfIntelligenceCore.normalizeMarkdown({ title: item.file.name.replace(/\.pdf$/i, ''), pages: item.pages });
            item.report = window.App.PdfIntelligenceCore.createQualityReport({ pageCount: pdf.numPages, pages: item.pages, occurrences: item.occurrences, durationMs: Date.now() - started });
            item.markdownValidation = window.App.PdfIntelligenceCore.validateMarkdown(item.markdown);
            item.report.markdownValidation = item.markdownValidation;
            item.markdownBlob = new Blob([item.markdown], { type: 'text/markdown;charset=utf-8' });
            item.structured = {
                schemaVersion: '1.1',
                source: { name: item.file.name, sizeBytes: item.file.size, pageCount: pdf.numPages },
                processedAt: new Date().toISOString(),
                mode: selectedMode,
                effectiveMode: processingMode,
                pages: item.pages,
                occurrences: item.occurrences,
                quality: item.report,
                validation: item.markdownValidation
            };
            var estimatedJsonBytes = window.App.PdfIntelligenceCore.estimateStructuredJsonBytes(item.resourceUsage, pdf.numPages);
            if (estimatedJsonBytes > resourceLimits.maxJsonBytesPerDocument) {
                var estimatedJsonLimitError = new Error('A estimativa da exportação JSON excede o limite local de 16 MiB. O resultado parcial foi descartado.');
                estimatedJsonLimitError.code = 'PDF_RESOURCE_LIMIT';
                throw estimatedJsonLimitError;
            }
            var jsonBlob = new Blob([JSON.stringify(item.structured, null, 2)], { type: 'application/json;charset=utf-8' });
            if (jsonBlob.size > resourceLimits.maxJsonBytesPerDocument) {
                var jsonLimitError = new Error('A exportação JSON excede o limite local de 16 MiB. O resultado parcial foi descartado.');
                jsonLimitError.code = 'PDF_RESOURCE_LIMIT';
                throw jsonLimitError;
            }
            item.jsonBlob = jsonBlob;
            item.status = 'Concluído · ' + item.report.pagesWithText + '/' + item.report.pageCount + ' páginas com texto · ' + item.report.warningCount + ' alerta(s)';
            item.processingStage = '';
        } finally {
            if (activeOcr) {
                var ocrToTerminate = activeOcr;
                activeOcr = null;
                try { await ocrToTerminate.terminate(); } catch (error) { /* erro de limpeza não expõe conteúdo do documento */ }
            }
            if (loadingTask && activeLoadingTask === loadingTask) {
                try { await destroyPdfLoadingTask(loadingTask); } catch (error) { /* tarefa já encerrada */ }
                activeLoadingTask = null;
            }
            if (buffer && buffer.byteLength) buffer.fill(0);
            activeOXR = null;
            activeOXRPages = [];
        }
    }

    async function processQueue() {
        if (running) return;
        running = true;
        cancelled = false;
        syncPageRotationControls(null, 0);
        el('pdfi-overall').hidden = false;
        el('pdfi-cancel').hidden = false;
        var latestConverted = null;
        while (!cancelled) {
            var item = state.find(function (candidate) { return candidate.status === 'Aguardando processamento'; });
            if (!item) break;
            var selectedMode = item.processingMode;
            var selectedRotation = item.rotationDegrees;
            var rotationsSnapshot = Object.assign(Object.create(null), item.pageRotations);
            item.converting = true;
            item.progress = 0;
            item.page = 0;
            item.status = 'Preparando';
            renderList();
            try {
                item.status = selectedMode === 'fast' ? 'Extraindo texto nativo' : selectedMode === 'ocr' ? 'Executando OCR local' : 'Classificando e processando páginas';
                await processItem(item, selectedMode, selectedRotation, rotationsSnapshot);
                latestConverted = item;
                say('Processamento concluído. Confira alertas e compare o resultado com o original.');
            } catch (error) {
                clearPartialOutput(item);
                var wasCancelled = cancelled || (activeController && activeController.signal.aborted) || (error && error.name === 'AbortError');
                var limitError = error && ['PDF_PAGE_LIMIT', 'PDF_BATCH_PAGE_LIMIT', 'PDF_RESOURCE_LIMIT', 'PDF_PAGE_OCR_FAILED'].includes(error.code);
                var loadTimeout = error && error.code === 'PDF_LOAD_TIMEOUT';
                var fallbackFailures = {
                    PDF_ENGINE_UNAVAILABLE: { code: 'PDF_ENGINE_UNAVAILABLE', message: 'O motor PDF.js local não carregou. Recarregue a tela e tente novamente.' },
                    OCR_ASSETS_UNAVAILABLE: { code: 'OCR_ASSETS_UNAVAILABLE', message: 'Os recursos locais de OCR não carregaram. Recarregue a tela e tente novamente.' },
                    OXR_DISABLED: { code: 'OXR_DISABLED', message: 'O modo OXR avançado está desabilitado neste ambiente.' }
                };
                var safeFailure = window.App && window.App.PdfIntelligenceCore && typeof window.App.PdfIntelligenceCore.describeProcessingFailure === 'function'
                    ? window.App.PdfIntelligenceCore.describeProcessingFailure(error)
                    : error && Object.prototype.hasOwnProperty.call(fallbackFailures, error.code)
                        ? fallbackFailures[error.code]
                        : { code: 'PDF_PROCESSING_FAILED', message: 'Uma etapa local do processamento falhou. Tente o modo Rápido e informe este código se o problema persistir.' };
                item.status = wasCancelled ? 'Processamento cancelado' : limitError ? error.message : loadTimeout ? 'Leitura interrompida após o prazo máximo local' : 'Falha · ' + safeFailure.code;
                if (!wasCancelled) say(limitError || loadTimeout ? error.message : safeFailure.message + ' Código: ' + safeFailure.code + '.');
            }
            item.converting = false;
            item.progress = item.markdownBlob ? 100 : null;
            renderList();
        }
        if (!cancelled && latestConverted && currentItem(latestConverted.id)) showResult(latestConverted);
        if (activeOcr) { await activeOcr.terminate(); activeOcr = null; }
        activeController = null;
        activeLoadingTask = null;
        running = false;
        var previewPage = el('pdfi-preview-page');
        syncPageRotationControls(currentItem(previewedItemId), previewPage ? previewPage.valueAsNumber : 0);
        el('pdfi-cancel').hidden = true;
        el('pdfi-overall').hidden = true;
        if (cancelled) say('Processamento cancelado.');
        else if (pendingQueueNotice) { say(pendingQueueNotice); pendingQueueNotice = null; }
    }

    function applyPageRotation() {
        var item = currentItem(previewedItemId);
        var pageInput = el('pdfi-preview-page');
        var select = el('pdfi-page-rotation');
        var canvas = el('pdfi-original-canvas');
        var pageNumber = pageInput && pageInput.valueAsNumber;
        var angle = select && Number(select.value);
        if (running || !item || !item.markdownBlob || !pageInput || pageInput.disabled || !select || select.disabled || !canvas || previewItemId !== item.id || !previewPdfDocument
            || (item.processingMode !== 'ocr' && item.processingMode !== 'hybrid')
            || !Number.isInteger(pageNumber) || pageNumber < 1 || pageNumber > item.totalPages
            || Number(canvas.getAttribute('data-page-number')) !== pageNumber || [0, 90, 180, 270].indexOf(angle) < 0) {
            say('Não foi possível aplicar o giro. Escolha uma página carregada de um PDF processado em OCR ou modo híbrido.');
            return;
        }
        item.pageRotations = Object.assign(Object.create(null), item.pageRotations);
        item.pageRotations[String(pageNumber)] = angle;
        item.previewPageAfterProcessing = pageNumber;
        clearPartialOutput(item);
        item.status = 'Aguardando processamento';
        item.progress = null;
        item.page = 0;
        el('pdfi-results').hidden = true;
        el('pdfi-result-file').textContent = '';
        el('pdfi-markdown').textContent = '';
        el('pdfi-report').textContent = '';
        el('pdfi-page-report').textContent = '';
        el('pdfi-warnings').textContent = '';
        el('pdfi-warnings').hidden = true;
        el('pdfi-download-md').onclick = null;
        el('pdfi-download-json').onclick = null;
        previewedItemId = null;
        clearOriginalPreview('Prévia limpa para reprocessamento.').catch(function () {});
        renderList();
        say('Reprocessando o PDF completo com o giro escolhido para a página ' + pageNumber + '.');
        processQueue();
    }

    async function downloadZip() {
        if (!window.JSZip) { say('Biblioteca ZIP indisponível.'); return; }
        var converted = state.filter(function (item) { return item.markdownBlob; });
        if (!converted.length) return;
        var versions = converted.map(function (item) { return item.markdownBlob; });
        var zip = new window.JSZip();
        var filenames = window.App.PdfIntelligenceCore.uniqueFilenames(converted.map(function (item) { return fileStem(item.file.name); }), '.md');
        var markdownBytes = converted.reduce(function (total, item) { return total + Number(item.markdownBlob && item.markdownBlob.size || 0); }, 0);
        if (markdownBytes > resourceLimits.maxMarkdownZipBytes - 1024 * 1024) {
            say('O conteúdo do ZIP excede o limite local de 32 MiB. Baixe os arquivos individualmente.');
            return;
        }
        converted.forEach(function (item, index) { zip.file(filenames[index], item.markdown); });
        var result;
        try { result = await zip.generateAsync({ type: 'blob' }); }
        catch (_error) { if (state.length) say('Não foi possível gerar o ZIP. Tente novamente.'); return; }
        var current = state.filter(function (item) { return item.markdownBlob; });
        if (current.length !== converted.length || converted.some(function (item, index) { return current[index] !== item || item.markdownBlob !== versions[index] || item.converting; })) {
            if (state.length) say('Os arquivos mudaram durante a geração do ZIP. Baixe o lote novamente.');
            return;
        }
        download('pdf-intelligence-markdown.zip', result);
    }

    function removeItem(id) {
        var item = currentItem(id);
        if (!item || item.converting) return;
        if (previewedItemId === item.id) {
            clearOriginalPreview('Prévia limpa. O documento foi removido.');
            el('pdfi-results').hidden = true;
            el('pdfi-result-file').textContent = '';
            el('pdfi-markdown').textContent = '';
            el('pdfi-report').textContent = '';
            el('pdfi-page-report').textContent = '';
            el('pdfi-warnings').textContent = '';
            el('pdfi-warnings').hidden = true;
            el('pdfi-download-md').onclick = null;
            el('pdfi-download-json').onclick = null;
            previewedItemId = null;
        }
        state = state.filter(function (entry) { return entry.id !== id; });
        item.file = null;
        item.markdown = null;
        item.markdownBlob = null;
        item.jsonBlob = null;
        item.structured = null;
        item.pages = [];
        item.occurrences = [];
        renderList();
    }

    function cleanupOnPageHide() {
        if (activeController) activeController.abort();
        if (activeLoadingTask) destroyPdfLoadingTask(activeLoadingTask).catch(function () {});
        if (activeOcr) Promise.resolve(activeOcr.terminate()).catch(function () {});
        state.forEach(function (item) {
            item.file = null;
            item.markdownBlob = null;
            item.jsonBlob = null;
            item.markdown = null;
            item.structured = null;
            item.pages = [];
            item.occurrences = [];
        });
        state = [];
        previewedItemId = null;
        downloadUrls.forEach(function (url) { URL.revokeObjectURL(url); });
        downloadUrls.clear();
        clearOriginalPreview('Prévia limpa ao sair da página.');
        var results = el('pdfi-results');
        if (results) results.hidden = true;
        if (el('pdfi-markdown')) el('pdfi-markdown').textContent = '';
        if (el('pdfi-result-file')) el('pdfi-result-file').textContent = '';
        if (el('pdfi-report')) el('pdfi-report').textContent = '';
        if (el('pdfi-page-report')) el('pdfi-page-report').textContent = '';
        if (el('pdfi-warnings')) { el('pdfi-warnings').textContent = ''; el('pdfi-warnings').hidden = true; }
        renderList();
    }

    function bind() {
        el('pdfi-dropzone').addEventListener('click', function () { el('pdfi-input').click(); });
        el('pdfi-input').addEventListener('change', function (event) { chooseFile(event.target.files); event.target.value = ''; });
        el('pdfi-dropzone').addEventListener('dragover', function (event) { event.preventDefault(); el('pdfi-dropzone').classList.add('is-dragover'); });
        el('pdfi-dropzone').addEventListener('dragleave', function () { el('pdfi-dropzone').classList.remove('is-dragover'); });
        el('pdfi-dropzone').addEventListener('drop', function (event) { event.preventDefault(); el('pdfi-dropzone').classList.remove('is-dragover'); chooseFile(event.dataTransfer.files); });
        el('pdfi-zip').addEventListener('click', downloadZip);
        if (el('pdfi-page-rotation-apply')) el('pdfi-page-rotation-apply').addEventListener('click', applyPageRotation);
        el('pdfi-preview-page').addEventListener('change', function () {
            var item = currentItem(previewedItemId);
            if (item) renderOriginalPage(item, el('pdfi-preview-page').valueAsNumber);
        });
        el('pdfi-preview-prev').addEventListener('click', function () {
            var item = currentItem(previewedItemId);
            if (item) renderOriginalPage(item, el('pdfi-preview-page').valueAsNumber - 1);
        });
        el('pdfi-preview-next').addEventListener('click', function () {
            var item = currentItem(previewedItemId);
            if (item) renderOriginalPage(item, el('pdfi-preview-page').valueAsNumber + 1);
        });
        el('pdfi-cancel').addEventListener('click', function () {
            cancelled = true;
            if (activeController) activeController.abort();
            if (activeLoadingTask) Promise.resolve(activeLoadingTask.destroy()).catch(function () {});
            if (activeOcr) Promise.resolve(activeOcr.terminate()).catch(function () {});
        });
        el('pdfi-list').addEventListener('click', function (event) {
            var button = event.target.closest('button[data-action]');
            if (!button) return;
            var item = currentItem(button.dataset.id);
            if (!item) return;
            if (button.dataset.action === 'preview') showResult(item);
            if (button.dataset.action === 'md' && item.markdownBlob) download(fileStem(item.file.name) + '.md', item.markdownBlob);
            if (button.dataset.action === 'json' && item.jsonBlob) download(fileStem(item.file.name) + '.json', item.jsonBlob);
            if (button.dataset.action === 'remove') removeItem(item.id);
        });
    }

    document.addEventListener('DOMContentLoaded', bind);
    window.addEventListener('pagehide', cleanupOnPageHide);
}());
