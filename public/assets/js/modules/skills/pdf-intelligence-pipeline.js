(function (root, factory) {
    'use strict';
    var api = factory();
    if (root) {
        root.App = root.App || {};
        root.App.PdfIntelligencePipeline = api;
    }
    if (typeof module === 'object' && module.exports) module.exports = api;
}(typeof globalThis !== 'undefined' ? globalThis : this, function () {
    'use strict';

    function abortError() {
        var error = new Error('Processamento cancelado.');
        error.name = 'AbortError';
        return error;
    }

    function cancelled(signal) {
        if (signal && signal.aborted) throw abortError();
    }

    function pageRotation(defaultRotation, overrides, pageNumber) {
        if (!Number.isInteger(pageNumber) || pageNumber < 1) throw new TypeError('Número de página inválido.');
        if ([0, 90, 180, 270].indexOf(defaultRotation) < 0) throw new TypeError('A rotação de OCR deve ser 0, 90, 180 ou 270 graus.');
        var explicit = !!overrides && Object.prototype.hasOwnProperty.call(overrides, String(pageNumber));
        var value = explicit ? overrides[String(pageNumber)] : defaultRotation;
        if ([0, 90, 180, 270].indexOf(value) < 0) throw new TypeError('A rotação de OCR deve ser 0, 90, 180 ou 270 graus.');
        return { degrees: value, explicit: explicit };
    }

    function requiredOcrFailure() {
        var error = new Error('Não foi possível executar o OCR da página corrigida. O resultado parcial foi descartado.');
        error.code = 'PDF_PAGE_OCR_FAILED';
        return error;
    }

    function mustPropagate(error) {
        return Boolean(error && (error.name === 'AbortError' || ['PDF_RESOURCE_LIMIT', 'PDF_PAGE_LIMIT', 'PDF_BATCH_PAGE_LIMIT'].indexOf(error.code) >= 0));
    }

    function waitWithAbort(value, signal) {
        var pending = Promise.resolve(value);
        if (!signal) return pending;
        return new Promise(function (resolve, reject) {
            var settled = false;
            function finish(callback, result) {
                if (settled) return;
                settled = true;
                signal.removeEventListener('abort', onAbort);
                callback(result);
            }
            function onAbort() { finish(reject, abortError()); }
            // Os handlers permanecem anexados à promessa original após cancelamento,
            // absorvendo rejeições tardias sem alegar que o motor foi encerrado.
            pending.then(function (result) { finish(resolve, result); }, function (error) { finish(reject, error); });
            signal.addEventListener('abort', onAbort, { once: true });
            if (signal.aborted) onAbort();
        });
    }

    function addOccurrence(core, result, occurrence) {
        return core.createPageResult({
            pageNumber: result.pageNumber,
            engine: result.engine,
            engineVersion: result.engineVersion,
            durationMs: result.durationMs,
            raster: result.raster,
            blocks: result.blocks,
            alternatives: result.alternatives,
            occurrences: result.occurrences.concat([occurrence])
        });
    }

    function normalizedText(value) {
        return String(value || '').normalize('NFC').replace(/\s+/g, ' ').trim();
    }

    function containsWholeText(text, fragment) {
        var start = text.indexOf(fragment);
        while (start >= 0) {
            var before = start > 0 ? text.charAt(start - 1) : '';
            var after = text.charAt(start + fragment.length);
            // A punctuation-adjacent fragment can be part of a name or identifier.
            if ((!before || /\s/.test(before)) && (!after || /\s/.test(after))) return true;
            start = text.indexOf(fragment, start + 1);
        }
        return false;
    }

    function overlapRatio(left, right) {
        if (!left || !right) return 0;
        var width = Math.max(0, Math.min(left.x + left.width, right.x + right.width) - Math.max(left.x, right.x));
        var height = Math.max(0, Math.min(left.y + left.height, right.y + right.height) - Math.max(left.y, right.y));
        var smaller = Math.min(left.width * left.height, right.width * right.height);
        return smaller > 0 ? width * height / smaller : 0;
    }

    function preserveUnmatchedNativeBlocks(core, reconciled, nativeResult, comparisonEngine) {
        var isOxr = comparisonEngine === 'oxr';
        if (!nativeResult.blocks.length) return reconciled;
        var comparisonLimited = nativeResult.blocks.length * reconciled.blocks.length > 500000;
        var supplemental = nativeResult.blocks.filter(function (nativeBlock) {
            var nativeText = normalizedText(nativeBlock.text);
            if (!nativeText) return false;
            if (comparisonLimited) return true;
            return !reconciled.blocks.some(function (ocrBlock) {
                var ocrText = normalizedText(ocrBlock.text);
                return ocrText && containsWholeText(ocrText, nativeText) && overlapRatio(nativeBlock.coordinates, ocrBlock.coordinates) >= 0.35;
            });
        });
        if (!supplemental.length) return reconciled;
        var usedIds = new Set(reconciled.blocks.map(function (block) { return block.id; }));
        var preserved = supplemental.map(function (block, index) {
            var id = 'native-preserved-' + index;
            while (usedIds.has(id)) id += '-';
            usedIds.add(id);
            return Object.assign({}, block, { id: id });
        });
        var combined = reconciled.blocks.map(function (block, index) { return { block: block, fallback: index }; })
            .concat(preserved.map(function (block, index) { return { block: block, fallback: reconciled.blocks.length + index }; }));
        combined.sort(function (left, right) {
            var a = left.block.coordinates;
            var b = right.block.coordinates;
            if (a && b) {
                if (Math.abs(a.y - b.y) > 0.005) return a.y - b.y;
                if (Math.abs(a.x - b.x) > 0.005) return a.x - b.x;
            }
            return left.fallback - right.fallback;
        });
        return core.createPageResult(Object.assign({}, reconciled, {
            blocks: combined.map(function (entry, order) { return Object.assign({}, entry.block, { order: order }); }),
            occurrences: reconciled.occurrences.concat(preserved.map(function (block) {
                var best = null;
                var bestRatio = 0.35;
                if (!comparisonLimited) reconciled.blocks.forEach(function (ocrBlock) {
                    var ratio = overlapRatio(block.coordinates, ocrBlock.coordinates);
                    if (ratio >= 0.35 && (!best || ratio > bestRatio)) { best = ocrBlock; bestRatio = ratio; }
                });
                return {
                code: isOxr ? 'native-text-preserved-alongside-engine' : 'native-text-preserved-alongside-ocr',
                severity: 'warning',
                pageNumber: reconciled.pageNumber,
                blockId: block.id,
                relatedBlockId: best ? best.id : null,
                engines: ['pdf.js', isOxr ? 'oxr' : 'tesseract.js'],
                message: isOxr
                    ? 'Texto selecionável não integralmente identificado no OXR foi preservado junto à leitura do motor; confira as leituras na página original.'
                    : 'Texto selecionável não integralmente identificado no OCR foi preservado junto à leitura rasterizada; confira as leituras na página original.'
            }; })).concat(comparisonLimited ? [{
                code: 'reconciliation-comparison-limit',
                severity: 'warning',
                pageNumber: reconciled.pageNumber,
                engines: ['pdf.js', isOxr ? 'oxr' : 'tesseract.js'],
                message: 'A comparação espacial excedeu o limite local; as leituras foram preservadas sem deduplicação ou associação. Confira o original.'
            }] : [])
        }));
    }

    async function extractPage(pdfPage, pageNumber, mode, dependencies) {
        dependencies = dependencies || {};
        var core = dependencies.core;
        var pdfjs = dependencies.pdfjs;
        var ocr = dependencies.ocr;
        var signal = dependencies.signal;
        var ocrRotationDegrees = dependencies.ocrRotationDegrees === undefined ? 0 : dependencies.ocrRotationDegrees;
        if ([0, 90, 180, 270].indexOf(ocrRotationDegrees) < 0) throw new TypeError('A rotação de OCR deve ser 0, 90, 180 ou 270 graus.');
        if (!core || !pdfjs || typeof pdfjs.extractNativePage !== 'function') {
            throw new Error('Adaptador PDF.js ou contrato comum indisponível.');
        }
        cancelled(signal);
        var nativeResult = await waitWithAbort(pdfjs.extractNativePage(pdfPage, pageNumber, dependencies.library), signal);
        cancelled(signal);
        try {
            if (!pdfPage || typeof pdfPage.getAnnotations !== 'function') throw new Error('Inspeção indisponível.');
            var annotations = await waitWithAbort(pdfPage.getAnnotations({ intent: 'display' }), signal);
            cancelled(signal);
            if (!Array.isArray(annotations)) throw new Error('Inspeção inválida.');
            if (annotations.length) nativeResult = addOccurrence(core, nativeResult, {
                code: 'pdf-annotations-review-required', severity: 'warning', pageNumber: pageNumber, engines: ['pdf.js'],
                message: 'A página contém anotações que podem não estar representadas na extração ou na prévia. Confira o arquivo original em um leitor completo.'
            });
        } catch (error) {
            if (mustPropagate(error)) throw error;
            cancelled(signal);
            nativeResult = addOccurrence(core, nativeResult, {
                code: 'pdf-annotations-detection-unavailable', severity: 'warning', pageNumber: pageNumber, engines: ['pdf.js'],
                message: 'Não foi possível verificar anotações nesta página. Confira o arquivo original em um leitor completo.'
            });
        }
        var visualInspection = null;
        if (mode === 'fast' || mode === 'ocr' || mode === 'hybrid') {
            var rasterUnavailable = false;
            var vectorUnavailable = false;
            try {
                if (typeof pdfjs.inspectVisualContent === 'function') {
                    visualInspection = await waitWithAbort(pdfjs.inspectVisualContent(pdfPage, dependencies.library), signal);
                    if (!visualInspection || typeof visualInspection.raster !== 'boolean' || typeof visualInspection.vector !== 'boolean') throw new Error('Inspeção visual inválida.');
                } else if (typeof pdfjs.hasRasterImages === 'function') {
                    var legacyRaster = await waitWithAbort(pdfjs.hasRasterImages(pdfPage, dependencies.library), signal);
                    if (typeof legacyRaster !== 'boolean') throw new Error('Inspeção visual inválida.');
                    visualInspection = { raster: legacyRaster, vector: false };
                    vectorUnavailable = true;
                } else {
                    rasterUnavailable = true;
                    vectorUnavailable = true;
                    // Compatibilidade: classificar por texto quando o adaptador antigo não inspeciona imagens.
                    visualInspection = { raster: false, vector: false };
                }
                cancelled(signal);
            } catch (error) {
                if (mustPropagate(error)) throw error;
                cancelled(signal);
                visualInspection = null;
                rasterUnavailable = true;
                vectorUnavailable = true;
            }
            if (rasterUnavailable) nativeResult = addOccurrence(core, nativeResult, {
                code: 'native-raster-detection-unavailable', severity: 'warning', pageNumber: pageNumber, engines: ['pdf.js'],
                message: 'Não foi possível verificar imagens na página. Confira o original para localizar conteúdo não extraído.'
            });
            if (vectorUnavailable) nativeResult = addOccurrence(core, nativeResult, {
                code: 'native-vector-detection-unavailable', severity: 'warning', pageNumber: pageNumber, engines: ['pdf.js'],
                message: 'Não foi possível verificar elementos gráficos vetoriais nesta página. Confira o original para localizar conteúdo não extraído.'
            });
            if (visualInspection && visualInspection.vector) nativeResult = addOccurrence(core, nativeResult, {
                code: 'native-vector-review-required', severity: 'warning', pageNumber: pageNumber, engines: ['pdf.js'],
                message: 'A página contém elementos gráficos vetoriais que podem não estar representados na extração. Confira o original.'
            });
            if (mode === 'fast') {
                if (visualInspection && visualInspection.raster) nativeResult = addOccurrence(core, nativeResult, {
                    code: 'native-raster-not-extracted', severity: 'warning', pageNumber: pageNumber, engines: ['pdf.js'],
                    message: 'Esta página contém imagem que não foi lida no modo rápido. Confira o original ou use OCR.'
                });
                return nativeResult;
            }
            // Se a inspeção falhou, o híbrido automático mantém o texto com alerta.
            if (mode === 'hybrid' && dependencies.forceOcr !== true && rasterUnavailable && !visualInspection) return nativeResult;
        }

        if (mode === 'oxr') {
            var oxrResult = (dependencies.oxrPages || []).find(function (result) { return result.pageNumber === pageNumber; });
            if (!oxrResult) return addOccurrence(core, nativeResult, {
                code: 'oxr-page-missing-native-fallback',
                severity: 'warning',
                pageNumber: pageNumber,
                engines: ['oxr', 'pdf.js'],
                message: 'O OXR não retornou esta página; foi mantido o texto nativo disponível. Revise o original.'
            });
            return preserveUnmatchedNativeBlocks(core, core.reconcilePageResults([nativeResult, oxrResult], 'oxr'), nativeResult, 'oxr');
        }

        if (mode === 'hybrid' && dependencies.forceOcr !== true) {
            var nativeText = nativeResult.blocks.map(function (block) { return block.text; }).join(' ');
            var hasRasterContent = visualInspection.raster;
            cancelled(signal);
            var classification = core.classifyPage({ pageNumber: pageNumber, text: nativeText, hasRasterContent: hasRasterContent });
            if (classification.route === 'native-text') return nativeResult;
        }

        if (!ocr || typeof ocr.recognizePage !== 'function') {
            if (dependencies.forceOcr === true) throw requiredOcrFailure();
            return addOccurrence(core, nativeResult, {
                code: 'ocr-unavailable-native-fallback',
                severity: 'warning',
                pageNumber: pageNumber,
                engines: ['pdf.js', 'tesseract.js'],
                message: 'OCR local indisponível; foi mantido o texto nativo. Revise a página original.'
            });
        }
        try {
            var ocrResult = await waitWithAbort(ocr.recognizePage(pdfPage, pageNumber, {
                signal: signal,
                onProgress: dependencies.onProgress,
                rotationDegrees: ocrRotationDegrees
            }), signal);
            cancelled(signal);
            if (dependencies.forceOcr === true && ocrRotationDegrees === 0) {
                ocrResult = addOccurrence(core, ocrResult, {
                    code: 'ocr-manual-rotation', severity: 'info', pageNumber: pageNumber, engines: ['tesseract.js'],
                    message: 'OCR realizado com giro manual horário adicional de 0°; confira o resultado na página original.'
                });
            }
            var reconciled = core.reconcilePageResults([nativeResult, ocrResult], 'tesseract.js');
            return preserveUnmatchedNativeBlocks(core, reconciled, nativeResult);
        } catch (error) {
            if (mustPropagate(error)) throw error;
            cancelled(signal);
            if (dependencies.forceOcr === true) throw requiredOcrFailure();
            return addOccurrence(core, nativeResult, {
                code: 'ocr-failed-native-fallback',
                severity: 'warning',
                pageNumber: pageNumber,
                engines: ['pdf.js', 'tesseract.js'],
                message: 'OCR falhou nesta página; foi mantido apenas o texto nativo disponível. Revise o original.'
            });
        }
    }

    // Rejeita a espera ao cancelar; não encerra a operação subjacente.
    return { extractPage: extractPage, waitWithAbort: waitWithAbort, pageRotation: pageRotation };
}));
