(function (root, factory) {
    'use strict';

    var api = factory(root);
    if (root) {
        root.App = root.App || {};
        root.App.PdfIntelligenceTesseract = api;
    }
    if (typeof module === 'object' && module.exports) module.exports = api;
}(typeof globalThis !== 'undefined' ? globalThis : this, function (root) {
    'use strict';

    var ENGINE = 'tesseract.js';
    var VERSION = '7.0.0';
    var MIN_TABLE_WORD_CONFIDENCE = 65;

    function abortError() {
        var error = new Error('Processamento cancelado.');
        error.name = 'AbortError';
        return error;
    }

    function isAborted(signal) {
        return Boolean(signal && signal.aborted);
    }

    function hasUnverifiedTableHeader(blocks) {
        var text = (blocks || []).map(function (block) { return String(block && block.text || ''); }).join(' ')
            .normalize('NFKC')
            .toLocaleLowerCase('pt-BR');
        return /\bitem\b/.test(text) && /\b(?:qtd|quantidade)\b/.test(text) && /\bvalor\b/.test(text);
    }

    function normalizeTableComparison(value) {
        return String(value || '').normalize('NFC')
            .replace(/^\s*\|?\s*:?-{3,}:?\s*(?:\|\s*:?-{3,}:?\s*)+\|?\s*$/gm, ' ')
            .replace(/\|/g, ' ').replace(/\s+/g, ' ').trim();
    }

    function extractLines(data) {
        if (Array.isArray(data && data.lines) && data.lines.length) return data.lines;
        var lines = [];
        function visit(container) {
            (container || []).forEach(function (item) {
                if (Array.isArray(item.lines) && item.lines.length) {
                    item.lines.forEach(function (line) {
                        lines.push({ text: line.text, bbox: line.bbox || item.bbox, confidence: line.confidence, words: line.words });
                    });
                } else if (Array.isArray(item.paragraphs) && item.paragraphs.length) {
                    visit(item.paragraphs);
                } else if (Array.isArray(item.blocks) && item.blocks.length) {
                    visit(item.blocks);
                }
            });
        }
        visit(data && data.blocks);
        if (lines.length) return lines;
        return String(data && data.text || '').split(/\r?\n/).map(function (text) { return { text: text }; }).filter(function (line) { return line.text.trim(); });
    }

    function extractWords(data) {
        if (Array.isArray(data && data.words) && data.words.length) return data.words;
        var words = [];
        function visit(container) {
            (container || []).forEach(function (item) {
                if (Array.isArray(item.words) && item.words.length) words.push.apply(words, item.words);
                else if (Array.isArray(item.lines) && item.lines.length) visit(item.lines);
                else if (Array.isArray(item.paragraphs) && item.paragraphs.length) visit(item.paragraphs);
                else if (Array.isArray(item.blocks) && item.blocks.length) visit(item.blocks);
            });
        }
        if (Array.isArray(data && data.lines) && data.lines.length) visit(data.lines);
        if (!words.length) visit(data && data.blocks);
        return words;
    }

    function normalizeBbox(bbox, width, height) {
        if (!bbox || !Number.isFinite(Number(width)) || !Number.isFinite(Number(height)) || width <= 0 || height <= 0) return null;
        var left = Number(bbox.x0 !== undefined ? bbox.x0 : bbox.left);
        var top = Number(bbox.y0 !== undefined ? bbox.y0 : bbox.top);
        var right = Number(bbox.x1 !== undefined ? bbox.x1 : bbox.right);
        var bottom = Number(bbox.y1 !== undefined ? bbox.y1 : bbox.bottom);
        if (![left, top, right, bottom].every(Number.isFinite) || right < left || bottom < top) return null;
        return {
            x: Math.max(0, Math.min(1, left / width)),
            y: Math.max(0, Math.min(1, top / height)),
            width: Math.max(0, Math.min(1, (right - left) / width)),
            height: Math.max(0, Math.min(1, (bottom - top) / height))
        };
    }

    // Reverte apenas o giro adicional do OCR para preservar a referência da viewport original.
    function originalViewportCoordinates(box, rotationDegrees) {
        if (!box || !rotationDegrees) return box;
        var x = box.x, y = box.y, width = box.width, height = box.height;
        if (rotationDegrees === 90) return { x: y, y: 1 - x - width, width: height, height: width };
        if (rotationDegrees === 180) return { x: 1 - x - width, y: 1 - y - height, width: width, height: height };
        return { x: 1 - y - height, y: x, width: height, height: width };
    }

    function reconstructAlignedTable(words, width, height) {
        if (!Array.isArray(words) || !words.length || !Number.isFinite(width) || !Number.isFinite(height) || width <= 0 || height <= 0) return null;
        var positioned = words.map(function (word) {
            var bbox = word && word.bbox;
            var x0 = Number(bbox && (bbox.x0 !== undefined ? bbox.x0 : bbox.left));
            var y0 = Number(bbox && (bbox.y0 !== undefined ? bbox.y0 : bbox.top));
            var x1 = Number(bbox && (bbox.x1 !== undefined ? bbox.x1 : bbox.right));
            var y1 = Number(bbox && (bbox.y1 !== undefined ? bbox.y1 : bbox.bottom));
            return { text: String(word && word.text || '').trim(), x0: x0, y0: y0, x1: x1, y1: y1, confidence: Number(word && word.confidence) };
        }).filter(function (word) {
            return word.text && [word.x0, word.y0, word.x1, word.y1].every(Number.isFinite)
                && word.x0 >= 0 && word.y0 >= 0 && word.x1 <= width && word.y1 <= height && word.x1 > word.x0 && word.y1 > word.y0;
        });
        if (positioned.length < 6) return null;
        var rows = [];
        positioned.forEach(function (word) {
            var centerY = (word.y0 + word.y1) / 2;
            var row = rows.find(function (candidate) { return Math.abs(candidate.centerY - centerY) <= Math.max(8, Math.min(word.y1 - word.y0, candidate.maxHeight) * 0.55); });
            if (!row) { row = { centerY: centerY, maxHeight: word.y1 - word.y0, words: [] }; rows.push(row); }
            row.words.push(word);
            row.centerY = row.words.reduce(function (sum, item) { return sum + (item.y0 + item.y1) / 2; }, 0) / row.words.length;
            row.maxHeight = Math.max(row.maxHeight, word.y1 - word.y0);
        });
        rows.sort(function (left, right) { return left.centerY - right.centerY; });

        function headerToken(word) {
            var token = word.text.normalize('NFKC').toLocaleUpperCase('pt-BR').replace(/[^\p{L}\p{N}]/gu, '');
            if (token === 'ITEM') return 'item';
            if (token === 'QTD' || token === 'QUANTIDADE') return 'quantity';
            if (token === 'VALOR') return 'amount';
            return '';
        }

        function exactHeaderWords(row) {
            if (row.words.length !== 3) return null;
            var orderedWords = row.words.slice().sort(function (left, right) { return left.x0 - right.x0; });
            return orderedWords.map(headerToken).join(',') === 'item,quantity,amount' ? orderedWords : null;
        }

        if (rows.filter(function (row) { return Boolean(exactHeaderWords(row)); }).length > 1) return null;

        for (var headerIndex = 0; headerIndex < rows.length; headerIndex += 1) {
            var header = rows[headerIndex];
            var headerWords = exactHeaderWords(header);
            if (!headerWords) continue;
            var anchors = headerWords.map(function (word) { return word.x0; });
            if (anchors[1] - anchors[0] < width * 0.08 || anchors[2] - anchors[1] < width * 0.08) continue;
            function columnForWord(word) {
                var centerX = (word.x0 + word.x1) / 2;
                var column = centerX >= (anchors[1] + anchors[2]) / 2 ? 2 : centerX >= (anchors[0] + anchors[1]) / 2 ? 1 : 0;
                var leftBound = column === 0 ? 0 : (anchors[column - 1] + anchors[column]) / 2;
                var rightBound = column === 2 ? width : (anchors[column] + anchors[column + 1]) / 2;
                return word.x0 >= leftBound && word.x1 <= rightBound ? column : -1;
            }
            if (headerWords.some(function (word, index) { return columnForWord(word) !== index; })) continue;
            var tableRows = [];
            var tableRowCenters = [];
            var tableWords = header.words.slice();
            var rejected = false;
            for (var bodyIndex = headerIndex + 1; bodyIndex < rows.length; bodyIndex += 1) {
                var body = rows[bodyIndex];
                var cells = [[], [], []];
                var validGeometry = true;
                body.words.forEach(function (word) {
                    var column = columnForWord(word);
                    if (column < 0) { validGeometry = false; return; }
                    cells[column].push(word);
                });
                var values = cells.map(function (cell) { return cell.sort(function (left, right) { return left.x0 - right.x0; }).map(function (word) { return word.text; }).join(' ').replace(/\s+/g, ' ').trim(); });
                if (!values.some(Boolean)) continue;
                var cellAnchors = cells.map(function (cell) { return cell.length ? cell[0].x0 : NaN; });
                var aligned = cellAnchors.every(function (anchor, index) { return Number.isFinite(anchor) && Math.abs(anchor - anchors[index]) <= width * 0.035; });
                if (!validGeometry || !aligned || values.some(function (value) { return !value; }) || !/^\d+(?:[.,]\d+)*$/.test(values[1]) || !/(?:R\$|[$€£])\s*\d/.test(values[2])) {
                    rejected = true;
                    break;
                }
                tableRows.push(values);
                tableRowCenters.push(body.centerY);
                tableWords = tableWords.concat(body.words);
            }
            if (rejected || tableRows.length < 2) continue;
            var rowGaps = [tableRowCenters[0] - header.centerY].concat(tableRowCenters.slice(1).map(function (center, index) { return center - tableRowCenters[index]; }));
            var smallestGap = Math.min.apply(Math, rowGaps);
            var largestGap = Math.max.apply(Math, rowGaps);
            if (rowGaps.some(function (gap) { return gap <= 0; }) || largestGap > smallestGap * 1.8) continue;
            var confidenceValues = tableWords.map(function (word) { return word.confidence; });
            if (confidenceValues.some(function (value) { return !Number.isFinite(value) || value < MIN_TABLE_WORD_CONFIDENCE; })) continue;
            var headings = headerWords.map(function (word) { return word.text.replace(/\\/g, '\\\\').replace(/\|/g, '\\|'); });
            var lines = [
                '| ' + headings.join(' | ') + ' |',
                '| ' + headings.map(function () { return '---'; }).join(' | ') + ' |'
            ].concat(tableRows.map(function (row) { return '| ' + row.map(function (value) { return value.replace(/\\/g, '\\\\').replace(/\|/g, '\\|'); }).join(' | ') + ' |'; }));
            var bounds = tableWords.reduce(function (box, word) {
                box.x0 = Math.min(box.x0, word.x0); box.y0 = Math.min(box.y0, word.y0);
                box.x1 = Math.max(box.x1, word.x1); box.y1 = Math.max(box.y1, word.y1);
                return box;
            }, { x0: Infinity, y0: Infinity, x1: -Infinity, y1: -Infinity });
            return {
                text: lines.join('\n'),
                cells: [headings].concat(tableRows),
                words: tableWords,
                rowCount: tableRows.length,
                coordinates: normalizeBbox({ x0: bounds.x0, y0: bounds.y0, x1: bounds.x1, y1: bounds.y1 }, width, height),
                meanConfidence: tableWords.map(function (word) { return Number(word.confidence); }).filter(Number.isFinite).reduce(function (sum, value, _index, values) { return sum + value / values.length; }, 0) / 100
            };
        }
        return null;
    }

    function createAdapter(options) {
        options = options || {};
        var basePath = String(options.basePath || '/assets/ocr/tesseract/7.0.0/').replace(/\/?$/, '/');
        var languagePath = basePath + 'lang/tessdata-best-e12c65a915945e4c28e237a9b52bc4a8f39a0cec';
        // Atualizar este SHA-256 sempre que o gzip distribuído mudar; a suíte verifica a correspondência.
        var languageModelSha256 = 'bb9ba2f2113cdf06cbf65768a0965da88c3f74f0c4d068cc9070cdc4bcc131fc';
        var coreApi = function () { return root.App && root.App.PdfIntelligenceCore; };
        var workerPromise = null;
        var worker = null;
        var activeRender = null;
        var workerGeneration = 0;

        function disposeWorker(instance) {
            if (!instance || typeof instance.terminate !== 'function') return;
            try { Promise.resolve(instance.terminate()).catch(function () {}); } catch (_error) { /* limpeza de melhor esforço */ }
        }

        function resetWorker() {
            workerGeneration += 1;
            var current = worker;
            worker = null;
            workerPromise = null;
            disposeWorker(current);
        }

        function awaitWithAbort(promise, signal) {
            if (!signal) return Promise.resolve(promise);
            return new Promise(function (resolve, reject) {
                if (isAborted(signal)) { Promise.resolve(promise).catch(function () {}); reject(abortError()); return; }
                var abort = function () { signal.removeEventListener('abort', abort); reject(abortError()); };
                signal.addEventListener('abort', abort, { once: true });
                Promise.resolve(promise).then(function (value) {
                    signal.removeEventListener('abort', abort);
                    resolve(value);
                }, function (error) {
                    signal.removeEventListener('abort', abort);
                    reject(error);
                });
            });
        }

        async function getWorker(onProgress) {
            if (worker) return worker;
            if (workerPromise) return workerPromise;
            if (!root.Tesseract || typeof root.Tesseract.createWorker !== 'function') {
                throw new Error('OCR indisponível: a biblioteca local Tesseract.js não carregou.');
            }
            var generation = workerGeneration;
            var initialization = root.Tesseract.createWorker('por', 1, {
                workerPath: basePath + 'worker.min.js',
                corePath: basePath + 'core/tesseract-core-lstm.wasm.js',
                langPath: languagePath,
                // Separa o cache IndexedDB por versão dos pesos e por caminho de origem.
                cachePath: 'pdf-intelligence/por/' + languageModelSha256 + '/' + encodeURIComponent(basePath),
                workerBlobURL: false,
                gzip: true,
                logger: function (status) {
                    if (generation === workerGeneration && typeof onProgress === 'function' && status && Number.isFinite(status.progress)) {
                        onProgress({ stage: String(status.status || 'ocr'), progress: Math.max(0, Math.min(1, status.progress)) });
                    }
                }
            }).then(function (instance) {
                if (generation !== workerGeneration) { disposeWorker(instance); throw abortError(); }
                worker = instance;
                if (workerPromise === initialization) workerPromise = null;
                return instance;
            }).catch(function (error) {
                if (workerPromise === initialization) workerPromise = null;
                throw error;
            });
            workerPromise = initialization;
            return workerPromise;
        }

        async function recognizePage(pdfPage, pageNumber, settings) {
            settings = settings || {};
            var signal = settings.signal;
            if (isAborted(signal)) throw abortError();
            var rotationDegrees = settings.rotationDegrees === undefined ? 0 : settings.rotationDegrees;
            if ([0, 90, 180, 270].indexOf(rotationDegrees) < 0) throw new TypeError('A rotação de OCR deve ser 0, 90, 180 ou 270 graus.');
            var core = coreApi();
            if (!core || typeof core.createPageResult !== 'function') throw new Error('Contrato de extração PDF Intelligence indisponível.');
            if (!root.document || typeof root.document.createElement !== 'function') throw new Error('OCR indisponível neste ambiente de navegador.');
            var startedAt = Date.now();
            var requestedScale = Number.isFinite(settings.scale) ? Math.max(1, Math.min(4, settings.scale)) : 2;
            var originalViewport = pdfPage.getViewport({ scale: 1 });
            var originalRotation = originalViewport.rotation;
            var pageRotation = pdfPage.rotate;
            if (rotationDegrees && ([0, 90, 180, 270].indexOf(originalRotation) < 0 && [0, 90, 180, 270].indexOf(pageRotation) < 0)) throw new Error('Rotação original do PDF indisponível para OCR.');
            if (rotationDegrees && [0, 90, 180, 270].indexOf(originalRotation) >= 0 && [0, 90, 180, 270].indexOf(pageRotation) >= 0 && originalRotation !== pageRotation) throw new Error('Rotação original do PDF inconsistente para OCR.');
            var baseRotation = [0, 90, 180, 270].indexOf(originalRotation) >= 0 ? originalRotation : pageRotation;
            var effectiveRotation = rotationDegrees ? (baseRotation + rotationDegrees) % 360 : null;
            var baseViewport = rotationDegrees ? pdfPage.getViewport({ scale: 1, rotation: effectiveRotation }) : originalViewport;
            if (rotationDegrees) {
                var expectedWidth = rotationDegrees % 180 ? originalViewport.height : originalViewport.width;
                var expectedHeight = rotationDegrees % 180 ? originalViewport.width : originalViewport.height;
                if (baseViewport.rotation !== effectiveRotation || !Number.isFinite(expectedWidth) || !Number.isFinite(expectedHeight) || Math.abs(baseViewport.width - expectedWidth) > 0.01 || Math.abs(baseViewport.height - expectedHeight) > 0.01) throw new Error('A geometria do giro de OCR não pôde ser confirmada.');
            }
            var raster = core.calculateRasterSize(baseViewport.width, baseViewport.height, {
                scale: requestedScale,
                maxPixels: settings.maxCanvasPixels,
                maxDimension: settings.maxCanvasDimension
            });
            var viewport = rotationDegrees ? pdfPage.getViewport({ scale: raster.scale, rotation: effectiveRotation }) : pdfPage.getViewport({ scale: raster.scale });
            if (rotationDegrees && viewport.rotation !== effectiveRotation) throw new Error('A rotação do raster de OCR não pôde ser confirmada.');
            var canvas = null;
            var abortListener = function () {
                if (activeRender && typeof activeRender.cancel === 'function') activeRender.cancel();
                resetWorker();
            };
            try {
                canvas = root.document.createElement('canvas');
                canvas.width = raster.width;
                canvas.height = raster.height;
                var context = canvas.getContext('2d', { alpha: false });
                if (!context) throw new Error('Não foi possível preparar a página para OCR.');
                context.fillStyle = '#ffffff';
                context.fillRect(0, 0, canvas.width, canvas.height);
                activeRender = pdfPage.render({ canvasContext: context, viewport: viewport });
                if (signal) signal.addEventListener('abort', abortListener, { once: true });
                await awaitWithAbort(activeRender.promise, signal);
                if (isAborted(signal)) throw abortError();
                var currentWorker = await awaitWithAbort(getWorker(settings.onProgress), signal);
                if (isAborted(signal)) throw abortError();
                var recognition = await awaitWithAbort(currentWorker.recognize(canvas, {}, { blocks: true }), signal);
                if (isAborted(signal)) throw abortError();
                var data = recognition && recognition.data || {};
                var lines = extractLines(data);
                var words = extractWords(data);
                var table = reconstructAlignedTable(words, canvas.width, canvas.height);
                var tableCandidate = table;
                var blocks = lines.map(function (line, index) {
                    var confidenceValue = line.confidence;
                    var confidence = confidenceValue !== null && confidenceValue !== undefined && confidenceValue !== '' && Number.isFinite(Number(confidenceValue))
                        ? Number(confidenceValue) / 100
                        : null;
                    return core.createBlock({
                        pageNumber: pageNumber,
                        order: index,
                        type: 'text',
                        text: String(line.text || ''),
                        coordinates: normalizeBbox(line.bbox, canvas.width, canvas.height),
                        engine: ENGINE,
                        engineVersion: VERSION,
                        confidence: confidence
                    });
                }).filter(function (block) { return block.text.trim(); });
                if (table) {
                    var tableCoordinates = table.coordinates;
                    var firstTableBlockIndex = blocks.findIndex(function (block) {
                        if (!block.coordinates || !tableCoordinates) return false;
                        var centerY = block.coordinates.y + block.coordinates.height / 2;
                        var centerX = block.coordinates.x + block.coordinates.width / 2;
                        return centerY >= tableCoordinates.y - 0.02 && centerY <= tableCoordinates.y + tableCoordinates.height + 0.02
                            && centerX >= tableCoordinates.x - 0.02 && centerX <= tableCoordinates.x + tableCoordinates.width + 0.02;
                    });
                    var tableSourceBlocks = blocks.filter(function (block) {
                        if (!block.coordinates || !tableCoordinates) return false;
                        var centerY = block.coordinates.y + block.coordinates.height / 2;
                        var centerX = block.coordinates.x + block.coordinates.width / 2;
                        return centerY >= tableCoordinates.y - 0.02 && centerY <= tableCoordinates.y + tableCoordinates.height + 0.02
                            && centerX >= tableCoordinates.x - 0.02 && centerX <= tableCoordinates.x + tableCoordinates.width + 0.02;
                    });
                    var remainingBlocks = blocks.filter(function (block) {
                        if (!block.coordinates || !tableCoordinates) return true;
                        var centerY = block.coordinates.y + block.coordinates.height / 2;
                        var centerX = block.coordinates.x + block.coordinates.width / 2;
                        return !(centerY >= tableCoordinates.y - 0.02 && centerY <= tableCoordinates.y + tableCoordinates.height + 0.02
                            && centerX >= tableCoordinates.x - 0.02 && centerX <= tableCoordinates.x + tableCoordinates.width + 0.02);
                    });
                    var reconstructedBlock = core.createBlock({
                        pageNumber: pageNumber,
                        order: firstTableBlockIndex < 0 ? blocks.length : firstTableBlockIndex,
                        type: 'table',
                        text: table.text,
                        coordinates: table.coordinates,
                        engine: ENGINE,
                        engineVersion: VERSION,
                        confidence: Number.isFinite(table.meanConfidence) ? table.meanConfidence : null
                    });
                    var candidateBlocks = remainingBlocks.slice();
                    candidateBlocks.splice(firstTableBlockIndex < 0 ? candidateBlocks.length : firstTableBlockIndex, 0, reconstructedBlock);
                    var originalText = normalizeTableComparison(blocks.map(function (block) { return block.text; }).join(' '));
                    var candidateText = normalizeTableComparison(candidateBlocks.map(function (block) { return block.text; }).join(' '));
                    if (tableSourceBlocks.length && originalText && originalText === candidateText) blocks = candidateBlocks;
                    else table = null;
                }
                var minBlockConfidence = Number.isFinite(settings.minBlockConfidence)
                    ? Math.max(0, Math.min(1, settings.minBlockConfidence))
                    : 0.5;
                var occurrences = blocks.filter(function (block) {
                    return block.confidence !== null && block.confidence < minBlockConfidence;
                }).map(function (block) {
                    return {
                        code: 'ocr-low-confidence-block',
                        severity: 'warning',
                        pageNumber: pageNumber,
                        blockId: block.id,
                        engines: [ENGINE],
                        message: 'Este trecho teve baixa confiança no OCR. Confira o conteúdo diretamente na página original.'
                    };
                });
                var lowConfidenceIds = new Set(occurrences.map(function (occurrence) { return occurrence.blockId; }));
                var unknownWordConfidence = false;
                var unmatchedLowConfidence = false;
                var comparisonCount = 0;
                var comparisonLimit = 500000;
                var blocksByOrder = new Map(blocks.map(function (block) { return [block.order, block]; }));
                var lineWordOwners = new Map();
                if (!table) lines.forEach(function (line, index) {
                    (Array.isArray(line.words) ? line.words : []).forEach(function (word) {
                        if (lineWordOwners.has(word) && lineWordOwners.get(word) !== index) lineWordOwners.set(word, -1);
                        else if (!lineWordOwners.has(word)) lineWordOwners.set(word, index);
                    });
                });
                var wordsWithText = words.filter(function (word) { return Boolean(String(word && word.text || '').trim()); });
                if (blocks.length && !wordsWithText.length) unknownWordConfidence = true;
                wordsWithText.forEach(function (word) {
                    var raw = word.confidence;
                    var confidence = raw === null || raw === undefined || raw === '' || typeof raw === 'boolean' ? NaN : Number(raw);
                    if (!Number.isFinite(confidence) || confidence < 0 || confidence > 100) { unknownWordConfidence = true; return; }
                    if (confidence / 100 >= minBlockConfidence) return;
                    var match = null;
                    if (!table) {
                        var lineIndex = lineWordOwners.get(word);
                        if (Number.isInteger(lineIndex) && lineIndex >= 0) match = blocksByOrder.get(lineIndex) || null;
                    }
                    if (!match) {
                        var rawBox = word.bbox;
                        var x0 = Number(rawBox && (rawBox.x0 !== undefined ? rawBox.x0 : rawBox.left));
                        var y0 = Number(rawBox && (rawBox.y0 !== undefined ? rawBox.y0 : rawBox.top));
                        var x1 = Number(rawBox && (rawBox.x1 !== undefined ? rawBox.x1 : rawBox.right));
                        var y1 = Number(rawBox && (rawBox.y1 !== undefined ? rawBox.y1 : rawBox.bottom));
                        var validBox = rawBox && [x0, y0, x1, y1].every(Number.isFinite) && x0 >= 0 && y0 >= 0 && x1 <= canvas.width && y1 <= canvas.height && x1 > x0 && y1 > y0;
                        var bbox = validBox ? normalizeBbox(rawBox, canvas.width, canvas.height) : null;
                        if (bbox && bbox.width > 0 && bbox.height > 0 && comparisonCount + blocks.length <= comparisonLimit) {
                            comparisonCount += blocks.length;
                            var candidates = blocks.filter(function (block) {
                                var box = block.coordinates;
                                if (!box) return false;
                                var width = Math.max(0, Math.min(bbox.x + bbox.width, box.x + box.width) - Math.max(bbox.x, box.x));
                                var height = Math.max(0, Math.min(bbox.y + bbox.height, box.y + box.height) - Math.max(bbox.y, box.y));
                                return width * height / (bbox.width * bbox.height) >= 0.5;
                            });
                            if (candidates.length === 1) match = candidates[0];
                        }
                    }
                    if (!match) { unmatchedLowConfidence = true; return; }
                    if (lowConfidenceIds.has(match.id)) return;
                    lowConfidenceIds.add(match.id);
                    occurrences.push({
                        code: 'ocr-low-confidence-block', severity: 'warning', pageNumber: pageNumber, blockId: match.id, engines: [ENGINE],
                        message: 'Este trecho contém palavra de baixa confiança no OCR. Confira o conteúdo diretamente na página original.'
                    });
                });
                if (unmatchedLowConfidence) occurrences.push({
                    code: 'ocr-low-confidence-unlocated', severity: 'warning', pageNumber: pageNumber, engines: [ENGINE],
                    message: 'O OCR identificou palavra de baixa confiança sem associação segura a um trecho. Confira toda a página original.'
                });
                if (unknownWordConfidence) occurrences.push({
                    code: 'ocr-word-confidence-unavailable', severity: 'warning', pageNumber: pageNumber, engines: [ENGINE],
                    message: 'O OCR não forneceu confiança válida para todas as palavras. Confira o texto na página original.'
                });
                occurrences.push({
                    code: 'ocr-human-review-required', severity: 'warning', pageNumber: pageNumber, engines: [ENGINE],
                    message: 'O OCR pode alterar ou omitir caracteres mesmo com confiança alta. Confira o texto e os campos no PDF original.'
                });
                if (!blocks.length) {
                    occurrences.push({ code: 'ocr-no-text', severity: 'warning', message: 'O OCR não identificou texto nesta página; confira o PDF original.' });
                }
                if (table) {
                    occurrences.push({
                        code: 'ocr-table-reconstructed-review',
                        severity: 'warning',
                        pageNumber: pageNumber,
                        engines: [ENGINE],
                        message: 'A tabela foi reconstruída por cabeçalho e alinhamento de palavras reconhecidas. Confira todas as células no PDF original antes de usar os valores.'
                    });
                } else if (tableCandidate || hasUnverifiedTableHeader(blocks)) {
                    occurrences.push({
                        code: 'ocr-table-structure-unverified',
                        severity: 'warning',
                        pageNumber: pageNumber,
                        engines: [ENGINE],
                        message: 'O OCR reconheceu possíveis cabeçalhos de tabela, mas não confirmou o alinhamento das células. Confira a tabela no PDF original; a estrutura não foi reconstruída automaticamente.'
                    });
                }
                var confidences = blocks.map(function (block) { return block.confidence; }).filter(function (value) { return value !== null; });
                if (confidences.length && confidences.reduce(function (sum, value) { return sum + value; }, 0) / confidences.length < 0.6) {
                    occurrences.push({ code: 'ocr-low-confidence', severity: 'warning', message: 'O OCR reportou confiança baixa; revise o texto contra a página original.' });
                }
                if (rotationDegrees) {
                    blocks = blocks.map(function (block) { return Object.assign({}, block, { coordinates: originalViewportCoordinates(block.coordinates, rotationDegrees) }); });
                    occurrences.push({ code: 'ocr-manual-rotation', severity: 'info', pageNumber: pageNumber, engines: [ENGINE], message: 'OCR realizado com giro manual horário adicional de ' + rotationDegrees + '°; confira o resultado na página original.' });
                }
                return core.createPageResult({
                    pageNumber: pageNumber,
                    engine: ENGINE,
                    engineVersion: VERSION,
                    durationMs: Date.now() - startedAt,
                    raster: {
                        width: raster.width,
                        height: raster.height,
                        pixels: raster.pixels,
                        estimatedBytes: raster.estimatedBytes
                    },
                    blocks: blocks,
                    occurrences: occurrences
                });
            } catch (error) {
                if (isAborted(signal) || error && error.name === 'AbortError') { resetWorker(); throw abortError(); }
                throw new Error('Falha ao processar OCR local na página ' + pageNumber + '.');
            } finally {
                if (signal) signal.removeEventListener('abort', abortListener);
                if (activeRender) activeRender = null;
                if (canvas) {
                    canvas.width = 0;
                    canvas.height = 0;
                }
            }
        }

        async function terminate() {
            if (activeRender && typeof activeRender.cancel === 'function') activeRender.cancel();
            resetWorker();
        }

        return {
            name: ENGINE,
            version: VERSION,
            language: 'por',
            recognizePage: recognizePage,
            terminate: terminate
        };
    }

    return { createAdapter: createAdapter, extractLines: extractLines, extractWords: extractWords, normalizeBbox: normalizeBbox, hasUnverifiedTableHeader: hasUnverifiedTableHeader, reconstructAlignedTable: reconstructAlignedTable };
}));
