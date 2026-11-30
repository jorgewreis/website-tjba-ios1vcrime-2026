(function (root, factory) {
    'use strict';

    var api = factory();
    if (typeof module === 'object' && module.exports) module.exports = api;
    if (root) {
        root.App = root.App || {};
        root.App.PdfIntelligenceCore = api;
    }
}(typeof globalThis !== 'undefined' ? globalThis : this, function () {
    'use strict';

    var BLOCK_TYPES = ['text', 'heading', 'paragraph', 'list', 'table', 'image', 'stamp', 'signature', 'unknown'];
    var CRITICAL_PATTERNS = [
        { type: 'process-number', regex: /\b\d{7}-\d{2}\.\d{4}\.\d\.\d{2}\.\d{4}\b/g },
        { type: 'date', regex: /\b\d{1,2}[/.]\d{1,2}[/.]\d{4}\b/g },
        { type: 'time', regex: /\b(?:[01]?\d|2[0-3])(?:h|:)[0-5]\d\b/gi },
        { type: 'currency', regex: /\bR\$\s?\d[\d.]*,\d{2}\b/g },
        { type: 'named-field', regex: /\b(?:nome(?:\s+completo)?|autor(?:a)?|réu|ré|acusad[oa]|v[ií]tima|requerente|requerid[oa])\s*[:\-]\s*[^\r\n]+/gi }
    ];
    var RESOURCE_LIMITS = Object.freeze({
        maxPagesPerBatch: 1000,
        maxNativeTextItemsPerPage: 10000,
        maxTextCharactersPerDocument: 1000000,
        maxTextCharactersPerBatch: 2000000,
        maxBlocksPerDocument: 25000,
        maxBlocksPerBatch: 50000,
        maxRecordsPerDocument: 40000,
        maxRecordsPerBatch: 80000,
        maxJsonBytesPerDocument: 16 * 1024 * 1024,
        maxMarkdownZipBytes: 32 * 1024 * 1024
    });
    var destroyedPdfTasks = new WeakSet();

    function finiteOrNull(value) {
        if (value === null || value === undefined || value === '') return null;
        return Number.isFinite(Number(value)) ? Number(value) : null;
    }

    function normalizeCoordinates(value) {
        if (!value || typeof value !== 'object') return null;
        var x = finiteOrNull(value.x);
        var y = finiteOrNull(value.y);
        var width = finiteOrNull(value.width);
        var height = finiteOrNull(value.height);
        if ([x, y, width, height].some(function (part) { return part === null; })) return null;
        if (x < 0 || y < 0 || width < 0 || height < 0 || x + width > 1.0001 || y + height > 1.0001) return null;
        return { x: x, y: y, width: width, height: height };
    }

    function createBlock(input) {
        input = input || {};
        var pageNumber = Math.floor(Number(input.pageNumber));
        var order = Math.floor(Number(input.order));
        var type = BLOCK_TYPES.indexOf(input.type) >= 0 ? input.type : 'unknown';
        var confidence = finiteOrNull(input.confidence);
        if (!Number.isInteger(pageNumber) || pageNumber < 1) throw new TypeError('pageNumber deve ser inteiro positivo.');
        if (!Number.isInteger(order) || order < 0) throw new TypeError('order deve ser inteiro não negativo.');
        if (confidence !== null && (confidence < 0 || confidence > 1)) confidence = null;
        return {
            id: String(input.id || ('p' + pageNumber + '-b' + order)),
            pageNumber: pageNumber,
            order: order,
            type: type,
            text: String(input.text || ''),
            coordinates: normalizeCoordinates(input.coordinates),
            engine: String(input.engine || 'unknown'),
            engineVersion: input.engineVersion ? String(input.engineVersion) : null,
            confidence: confidence
        };
    }

    function createOccurrence(input) {
        input = input || {};
        return {
            code: String(input.code || 'processing-note'),
            severity: ['info', 'warning', 'error'].indexOf(input.severity) >= 0 ? input.severity : 'warning',
            pageNumber: Number.isInteger(Number(input.pageNumber)) && Number(input.pageNumber) > 0 ? Number(input.pageNumber) : null,
            blockId: input.blockId ? String(input.blockId) : null,
            relatedBlockId: input.relatedBlockId ? String(input.relatedBlockId) : null,
            engines: Array.isArray(input.engines) ? input.engines.map(String) : [],
            candidates: Array.isArray(input.candidates) ? input.candidates.map(function (candidate) {
                return {
                    engine: String(candidate && candidate.engine || 'unknown'),
                    values: Array.isArray(candidate && candidate.values) ? candidate.values.map(String) : []
                };
            }) : [],
            message: String(input.message || 'Ocorrência de processamento sem descrição.')
        };
    }

    function createPageResult(input) {
        input = input || {};
        var pageNumber = Math.floor(Number(input.pageNumber));
        if (!Number.isInteger(pageNumber) || pageNumber < 1) throw new TypeError('pageNumber deve ser inteiro positivo.');
        var engine = String(input.engine || 'unknown');
        var durationMs = finiteOrNull(input.durationMs);
        return {
            pageNumber: pageNumber,
            engine: engine,
            engineVersion: input.engineVersion ? String(input.engineVersion) : null,
            durationMs: durationMs !== null && durationMs >= 0 ? durationMs : null,
            raster: normalizeRasterMetrics(input.raster),
            blocks: (Array.isArray(input.blocks) ? input.blocks : []).map(function (block, index) {
                return createBlock(Object.assign({}, block, {
                    pageNumber: pageNumber,
                    order: block.order === undefined ? index : block.order,
                    engine: block.engine || engine,
                    engineVersion: block.engineVersion || input.engineVersion
                }));
            }),
            alternatives: (Array.isArray(input.alternatives) ? input.alternatives : []).map(function (alternative) {
                return createPageResult(alternative);
            }),
            occurrences: (Array.isArray(input.occurrences) ? input.occurrences : []).map(function (occurrence) {
                return createOccurrence(Object.assign({ pageNumber: pageNumber }, occurrence));
            })
        };
    }

    function awaitPdfDocument(loadingTask, timeoutMs) {
        var duration = Number(timeoutMs);
        if (!loadingTask || !loadingTask.promise || !Number.isFinite(duration) || duration <= 0) {
            return Promise.reject(new TypeError('Tarefa PDF.js ou prazo de carregamento inválido.'));
        }
        return new Promise(function (resolve, reject) {
            var settled = false;
            var timer = setTimeout(function () {
                if (settled) return;
                settled = true;
                var error = new Error('O carregamento do PDF excedeu o prazo local e foi interrompido.');
                error.name = 'TimeoutError';
                error.code = 'PDF_LOAD_TIMEOUT';
                destroyPdfLoadingTask(loadingTask).catch(function () {});
                reject(error);
            }, duration);
            Promise.resolve(loadingTask.promise).then(function (documentProxy) {
                if (settled) return;
                settled = true;
                clearTimeout(timer);
                resolve(documentProxy);
            }, function (error) {
                if (settled) return;
                settled = true;
                clearTimeout(timer);
                reject(error);
            });
        });
    }

    function destroyPdfLoadingTask(loadingTask) {
        if (!loadingTask || typeof loadingTask !== 'object' || typeof loadingTask.destroy !== 'function' || destroyedPdfTasks.has(loadingTask)) return Promise.resolve();
        destroyedPdfTasks.add(loadingTask);
        try { return Promise.resolve(loadingTask.destroy()); }
        catch (error) { return Promise.reject(error); }
    }

    function normalizeRasterMetrics(value) {
        if (!value || typeof value !== 'object') return null;
        var width = finiteOrNull(value.width);
        var height = finiteOrNull(value.height);
        var pixels = finiteOrNull(value.pixels);
        var estimatedBytes = finiteOrNull(value.estimatedBytes);
        if (![width, height, pixels, estimatedBytes].every(function (part) { return part !== null && part >= 0; })) return null;
        if (!Number.isInteger(width) || !Number.isInteger(height) || !Number.isInteger(pixels) || !Number.isInteger(estimatedBytes)) return null;
        if (width < 1 || height < 1 || pixels !== width * height || estimatedBytes !== pixels * 4) return null;
        return { width: width, height: height, pixels: pixels, estimatedBytes: estimatedBytes };
    }

    function calculateRasterSize(width, height, options) {
        options = options || {};
        width = Number(width);
        height = Number(height);
        if (!Number.isFinite(width) || !Number.isFinite(height) || width <= 0 || height <= 0) {
            throw new TypeError('Dimensões da página inválidas para rasterização.');
        }
        var requestedScale = Number.isFinite(options.scale) ? Math.max(1, Math.min(4, options.scale)) : 2;
        var configuredPixelLimit = Number.isFinite(options.maxPixels) ? options.maxPixels : 8000000;
        var maxPixels = Math.max(1000000, Math.min(8000000, Math.floor(configuredPixelLimit)));
        var configuredDimensionLimit = Number.isFinite(options.maxDimension) ? options.maxDimension : 6000;
        var maxDimension = Math.max(1000, Math.min(6000, Math.floor(configuredDimensionLimit)));
        var scale = Math.min(requestedScale, Math.sqrt(maxPixels / (width * height)), maxDimension / width, maxDimension / height);
        if (!Number.isFinite(scale) || scale < 0.5) {
            var rejected = new Error('A página excede o limite seguro de rasterização para OCR.');
            rejected.code = 'PDF_RASTER_LIMIT';
            throw rejected;
        }
        var rasterWidth = Math.max(1, Math.ceil(width * scale));
        var rasterHeight = Math.max(1, Math.ceil(height * scale));
        while ((rasterWidth * rasterHeight > maxPixels || rasterWidth > maxDimension || rasterHeight > maxDimension) && scale > 0.5) {
            scale *= 0.999;
            rasterWidth = Math.max(1, Math.ceil(width * scale));
            rasterHeight = Math.max(1, Math.ceil(height * scale));
        }
        var pixels = rasterWidth * rasterHeight;
        if (pixels > maxPixels || rasterWidth > maxDimension || rasterHeight > maxDimension) {
            var oversized = new Error('A página excede o limite seguro de rasterização para OCR.');
            oversized.code = 'PDF_RASTER_LIMIT';
            throw oversized;
        }
        return {
            width: rasterWidth,
            height: rasterHeight,
            scale: scale,
            pixels: pixels,
            estimatedBytes: pixels * 4
        };
    }

    function classifyPage(input, thresholds) {
        input = input || {};
        thresholds = thresholds || {};
        var text = String(input.text || '');
        var minCharacters = Number.isFinite(thresholds.minCharacters) ? thresholds.minCharacters : 24;
        var minWords = Number.isFinite(thresholds.minWords) ? thresholds.minWords : 4;
        var words = text.trim().split(/\s+/).filter(Boolean).length;
        var characters = text.replace(/\s/g, '').length;
        var hasRasterContent = input.hasRasterContent === true;
        var needsOcr = hasRasterContent || characters < minCharacters || words < minWords;
        return {
            pageNumber: Math.max(1, Math.floor(Number(input.pageNumber) || 1)),
            route: needsOcr ? 'ocr-candidate' : 'native-text',
            reason: hasRasterContent ? 'raster-content-present' : needsOcr ? 'insufficient-native-text' : 'native-text-available',
            nativeCharacters: characters,
            nativeWords: words
        };
    }

    function criticalValues(text, pattern) {
        return (String(text || '').match(pattern.regex) || []).map(function (value) {
            return value.trim();
        }).sort();
    }

    function canonicalCriticalValues(values, pattern) {
        return values.map(function (value) {
            var normalized = value.normalize('NFC').toLocaleLowerCase('pt-BR');
            return pattern.type === 'named-field' ? normalized.replace(/\s+/g, ' ') : normalized.replace(/\s+/g, '');
        }).sort();
    }

    function findCriticalDivergences(results) {
        var byPage = new Map();
        (results || []).forEach(function (result) {
            var current = byPage.get(result.pageNumber) || [];
            current.push(result);
            byPage.set(result.pageNumber, current);
        });
        var occurrences = [];
        byPage.forEach(function (pageResults, pageNumber) {
            if (pageResults.length < 2) return;
            var engines = Array.from(new Set(pageResults.map(function (result) { return result.engine; })));
            CRITICAL_PATTERNS.forEach(function (pattern) {
                var candidates = pageResults.map(function (result) {
                    var pageText = result.blocks.map(function (block) { return block.text; }).join('\n');
                    return {
                        engine: result.engine,
                        values: criticalValues(pageText, pattern),
                        hasText: Boolean(pageText.trim())
                    };
                }).filter(function (candidate) { return candidate.hasText; });
                if (candidates.length < 2 || !candidates.some(function (candidate) { return candidate.values.length > 0; })) return;
                var serialized = new Set(candidates.map(function (candidate) { return JSON.stringify(canonicalCriticalValues(candidate.values, pattern)); }));
                if (serialized.size > 1) {
                    occurrences.push(createOccurrence({
                        code: 'critical-field-divergence:' + pattern.type,
                        severity: 'warning',
                        pageNumber: pageNumber,
                        engines: engines,
                        candidates: candidates,
                        message: 'Leituras divergentes (' + pattern.type + '): ' + candidates.map(function (candidate) {
                            return candidate.engine + ' [' + (candidate.values.join(' / ') || 'não identificado') + ']';
                        }).join('; ') + '. Nenhuma leitura foi confirmada; confira a página original.'
                    }));
                }
            });
        });
        return occurrences;
    }

    function mergePageResults(results) {
        var normalized = (results || []).map(createPageResult).sort(function (a, b) {
            return a.pageNumber - b.pageNumber || a.engine.localeCompare(b.engine);
        });
        return {
            pages: normalized,
            occurrences: normalized.reduce(function (all, result) { return all.concat(result.occurrences); }, [])
                .concat(findCriticalDivergences(normalized))
        };
    }

    function reconcilePageResults(results, preferredEngine) {
        var normalized = (results || []).map(createPageResult);
        if (!normalized.length) throw new TypeError('É necessário informar ao menos um resultado de página.');
        var primary = normalized.find(function (result) { return result.engine === preferredEngine; }) || normalized[normalized.length - 1];
        var merged = mergePageResults(normalized);
        var textVariants = normalized.map(function (result) {
            return result.blocks.map(function (block) { return block.text; }).join('\n').normalize('NFC').replace(/\s+/g, ' ').trim();
        }).filter(Boolean);
        var occurrences = normalized.reduce(function (all, result) { return all.concat(result.occurrences); }, [])
            .concat(merged.occurrences.filter(function (occurrence) { return occurrence.code.indexOf('critical-field-divergence:') === 0; }));
        if (new Set(textVariants).size > 1) {
            occurrences.push(createOccurrence({
                code: 'engine-text-divergence',
                severity: 'warning',
                pageNumber: primary.pageNumber,
                engines: normalized.map(function (result) { return result.engine; }),
                message: 'Os motores produziram textos diferentes nesta página. Revise os resultados e o documento original.'
            }));
        }
        return createPageResult(Object.assign({}, primary, {
            alternatives: normalized.filter(function (result) { return result !== primary; }),
            occurrences: occurrences
        }));
    }

    function escapeExtractedText(value) {
        return String(value || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/([\\`*_{}\[\]#!|~])/g, '\\$1')
            .replace(/^(\s*)([-+])(?=\s)/gm, '$1\\$2')
            .replace(/^(\s*)(\d+)([.)])(?=\s)/gm, '$1$2\\$3')
            .replace(/\b(https?):\/\//gi, '$1&#58;//')
            .replace(/@/g, '&#64;')
            .replace(/\b([a-z0-9-]+)\.([a-z]{2,})(?=\b)/gi, '$1&#46;$2');
    }

    function escapeTableContent(text) {
        return String(text).split(/\r?\n/).map(function (row, index) {
            if (index === 1) return row;
            return '| ' + tableCells(row).map(function (cell) {
                return escapeExtractedText(cell.trim().replace(/\\([\\|])/g, '$1'));
            }).join(' | ') + ' |';
        }).join('\n');
    }

    function normalizeMarkdown(input) {
        input = input || {};
        var title = String(input.title || 'Documento PDF').replace(/[\r\n]+/g, ' ').trim() || 'Documento PDF';
        var pages = (input.pages || []).slice().sort(function (a, b) { return a.pageNumber - b.pageNumber; });
        var lines = ['# ' + escapeExtractedText(title), ''];
        pages.forEach(function (page) {
            lines.push('## Página ' + page.pageNumber, '');
            if ((page.occurrences || []).some(function (occurrence) { return occurrence.code === 'native-raster-not-extracted'; })) {
                lines.push('[Imagem não lida no modo rápido; confira o PDF original ou use OCR.]', '');
            }
            if ((page.occurrences || []).some(function (occurrence) { return occurrence.code === 'native-raster-detection-unavailable'; })) {
                lines.push('[Imagens não verificadas; confira o PDF original para localizar conteúdo não extraído.]', '');
            }
            if ((page.occurrences || []).some(function (occurrence) { return occurrence.code === 'native-vector-review-required'; })) {
                lines.push('[Elementos gráficos vetoriais exigem conferência no PDF original.]', '');
            }
            if ((page.occurrences || []).some(function (occurrence) { return occurrence.code === 'native-vector-detection-unavailable'; })) {
                lines.push('[Elementos gráficos vetoriais não verificados; confira o PDF original.]', '');
            }
            if ((page.occurrences || []).some(function (occurrence) { return occurrence.code === 'pdf-annotations-review-required'; })) {
                lines.push('[Anotações podem não estar representadas; confira o PDF original em um leitor completo.]', '');
            }
            if ((page.occurrences || []).some(function (occurrence) { return occurrence.code === 'pdf-annotations-detection-unavailable'; })) {
                lines.push('[Anotações não verificadas; confira o PDF original em um leitor completo.]', '');
            }
            if ((page.occurrences || []).some(function (occurrence) { return occurrence.code === 'table-reading-order-uncertain'; })) {
                lines.push('[A ordem da tabela em relação ao texto é incerta; confira o PDF original.]', '');
            }
            if ((page.occurrences || []).some(function (occurrence) { return occurrence.code === 'ocr-human-review-required'; })) {
                lines.push('[Texto produzido por OCR; confira caracteres e campos no PDF original.]', '');
            }
            (page.occurrences || []).filter(function (occurrence) { return occurrence.code === 'ocr-manual-rotation'; }).forEach(function (occurrence) {
                lines.push('[Orientação do OCR: ' + escapeExtractedText(occurrence.message) + ']', '');
            });
            var blocks = (page.blocks || []).slice().sort(function (a, b) { return a.order - b.order; });
            var blockIds = new Set(blocks.map(function (block) { return block.id; }));
            var lowConfidenceIds = new Set();
            var supplementalIds = new Set();
            var relatedIds = new Set();
            var relatedEngineLabels = new Map();
            (page.occurrences || []).forEach(function (occurrence) {
                if (occurrence.code === 'ocr-low-confidence-block' && occurrence.blockId) lowConfidenceIds.add(occurrence.blockId);
                if (occurrence.code !== 'native-text-preserved-alongside-ocr' && occurrence.code !== 'native-text-preserved-alongside-engine') return;
                if (occurrence.blockId) supplementalIds.add(occurrence.blockId);
                if (occurrence.relatedBlockId && blockIds.has(occurrence.blockId) && blockIds.has(occurrence.relatedBlockId)) {
                    relatedIds.add(occurrence.blockId);
                    relatedIds.add(occurrence.relatedBlockId);
                    var label = occurrence.code === 'native-text-preserved-alongside-engine' && (occurrence.engines || []).indexOf('oxr') >= 0 ? 'OXR' : 'OCR';
                    relatedEngineLabels.set(occurrence.blockId, label);
                    relatedEngineLabels.set(occurrence.relatedBlockId, label);
                }
            });
            var orderedIndex = 0;
            var pageText = blocks.map(function (block) {
                var text = String(block.text || '').trim();
                if (!text) return { text: '', kind: 'block' };
                var output;
                var blockLines = text.split(/\r?\n/);
                var sourceList = block.type === 'list' || blockLines.every(function (item) {
                    return !item.trim() || /^\s*(?:[-*+]\s+|\d+[.)]\s+)/.test(item);
                });
                if (sourceList) {
                    output = blockLines.map(function (item) {
                        if (!item.trim()) return '';
                        var unordered = item.match(/^(\s*)[-*+]\s+(.*)$/);
                        if (unordered) { orderedIndex = 0; return unordered[1] + '- ' + escapeExtractedText(unordered[2]); }
                        var ordered = item.match(/^(\s*)(\d+)([.)])\s+(.*)$/);
                        if (ordered) {
                            var number = Number(ordered[2]);
                            if (number === orderedIndex + 1 && ordered[3] === '.') {
                                orderedIndex = number;
                                return ordered[1] + ordered[2] + '. ' + escapeExtractedText(ordered[4]);
                            }
                            orderedIndex = 0;
                            return ordered[1] + ordered[2] + '\\' + ordered[3] + ' ' + escapeExtractedText(ordered[4]);
                        }
                        orderedIndex = 0;
                        return '- ' + escapeExtractedText(item.trim());
                    }).join('\n');
                } else {
                    orderedIndex = 0;
                }
                if (!sourceList) {
                    if (block.type === 'heading') output = '### ' + escapeExtractedText(text.replace(/[\r\n]+/g, ' '));
                    else if (block.type === 'stamp') output = 'Carimbo: ' + escapeExtractedText(text);
                    else if (block.type === 'signature') output = 'Assinatura: ' + escapeExtractedText(text);
                    else if (block.type === 'table' && isMarkdownTable(text)) output = escapeTableContent(text);
                    else if (block.type === 'table') output = escapeExtractedText(text) + '\n[Tabela sem estrutura reconstruída; conteúdo textual preservado. Consulte a página original.]';
                    else output = escapeExtractedText(text);
                }
                var hasLowConfidence = lowConfidenceIds.has(block.id);
                var isSupplementalNative = supplementalIds.has(block.id);
                var hasRelatedReading = relatedIds.has(block.id);
                var relatedEngine = relatedEngineLabels.get(block.id) || 'OCR';
                if (isSupplementalNative) output = (hasRelatedReading ? '[Leitura PDF.js na mesma região de uma leitura ' + relatedEngine + '; confira ambas no PDF original.]\n' : '[Texto adicional do PDF.js; confira a página original.]\n') + output;
                else if (hasRelatedReading) output = '[Leitura ' + relatedEngine + ' na mesma região de uma leitura PDF.js; confira ambas no PDF original.]\n' + output;
                if (hasLowConfidence) output += '\n[Trecho com baixa confiança; confira a página original.]';
                return { text: output, kind: sourceList && !hasLowConfidence && !isSupplementalNative && !hasRelatedReading ? 'list' : 'block' };
            }).filter(function (item) { return Boolean(item.text); });
            if (pageText.length) lines.push(pageText.reduce(function (result, item, index) {
                if (!index) return item.text;
                var previous = pageText[index - 1];
                return result + (previous.kind === 'list' && item.kind === 'list' ? '\n' : '\n\n') + item.text;
            }, ''));
            else lines.push('[Trecho ilegível ou não extraído. Consulte a página original.]');
            var needsReview = (page.occurrences || []).some(function (occurrence) { return occurrence.severity === 'warning' || occurrence.severity === 'error'; });
            if (needsReview) lines.push('');
            (page.occurrences || []).filter(function (occurrence) {
                return occurrence.code.indexOf('critical-field-divergence:') === 0 && occurrence.candidates.length;
            }).forEach(function (occurrence) {
                var field = occurrence.code.slice('critical-field-divergence:'.length);
                var readings = occurrence.candidates.map(function (candidate) {
                    return escapeExtractedText(candidate.engine + ': ' + (candidate.values.join(' / ') || 'não identificado'));
                }).join('; ');
                lines.push('[Leituras divergentes (' + field + '): ' + readings + '. Não confirmado; confira a página ' + page.pageNumber + ' no PDF original.]');
            });
            if (needsReview) lines.push('[Esta página contém ocorrências de extração que exigem revisão no original.]');
            lines.push('');
        });
        return lines.join('\n').replace(/\n{3,}/g, '\n\n').trim() + '\n';
    }

    function validateMarkdown(markdown) {
        var source = String(markdown || '').replace(/\r\n?/g, '\n');
        var lines = source.split('\n');
        var violations = [];
        var headings = [];
        var fence = null;
        var inReferences = false;
        var referencesLevel = null;
        var orderedExpected = null;
        function issue(code, line, message) { violations.push({ code: code, line: line, message: message }); }
        function isThematicBreak(line) {
            return /^ {0,3}(?:\*([ \t]*\*){2,}|-([ \t]*-){2,}|_([ \t]*_){2,})[ \t]*$/.test(line);
        }

        lines.forEach(function (line, index) {
            var lineNumber = index + 1;
            var fenceMatch = line.match(/^\s*(`{3,}|~{3,})(.*)$/);
            if (fenceMatch) {
                var marker = fenceMatch[1];
                var markerChar = marker.charAt(0);
                if (!fence) {
                    if (markerChar !== '`') issue('fence-marker', lineNumber, 'Blocos multilinha devem usar três crases.');
                    if (marker.length !== 3) issue('fence-length', lineNumber, 'Blocos multilinha devem usar exatamente três crases.');
                    fence = { character: markerChar, length: marker.length, line: lineNumber };
                } else if (markerChar === fence.character && marker.length >= fence.length && !fenceMatch[2].trim()) {
                    fence = null;
                }
                orderedExpected = null;
                return;
            }
            if (fence) return;
            if (/^\s*[*+]\s+/.test(line) && !isThematicBreak(line)) issue('unordered-list-marker', lineNumber, 'Use exclusivamente o marcador - em listas não ordenadas.');
            var ordered = line.match(/^\s*(\d+)[.)]\s+/);
            if (ordered) {
                var current = Number(ordered[1]);
                if (orderedExpected !== null && current !== orderedExpected) issue('ordered-list-sequence', lineNumber, 'Os marcadores de uma lista ordenada devem ser sequenciais.');
                if (orderedExpected === null && current !== 1) issue('ordered-list-start', lineNumber, 'Uma lista ordenada deve iniciar em 1.');
                orderedExpected = current + 1;
            } else if (line.trim()) orderedExpected = null;
            var heading = line.match(/^(#{1,6})\s+\S/);
            if (heading) {
                var level = heading[1].length;
                headings.push({ level: level, line: lineNumber });
                if (/^#{1,6}\s+refer[eê]ncias(?:\s|$)/i.test(line)) referencesLevel = level;
                else if (referencesLevel !== null && level <= referencesLevel) referencesLevel = null;
                inReferences = referencesLevel !== null;
                if (lineNumber > 1 && lines[index - 1].trim()) issue('heading-spacing-before', lineNumber, 'Títulos devem ser separados do parágrafo anterior por uma linha em branco.');
                if (index + 1 < lines.length && lines[index + 1].trim()) issue('heading-spacing-after', lineNumber, 'Títulos devem ser separados do conteúdo seguinte por uma linha em branco.');
            }
            var previousLine = index > 0 ? lines[index - 1] : '';
            var previousIsThematicBreak = isThematicBreak(previousLine);
            var previousIsBlock = previousIsThematicBreak || /^ {0,3}(?:#{1,6}(?:\s|$)|>|(?:[*+-]|\d+[.)])\s+|`{3,}|~{3,}|<|\|)/.test(previousLine);
            if (index > 0 && /^ {0,3}(?:={3,}|-{3,})\s*$/.test(line) && previousLine.trim() && !previousIsBlock) {
                issue('setext-heading', lineNumber, 'Títulos devem usar somente a sintaxe ATX com #.');
            }
            if (index > 0 && !line.trim() && !lines[index - 1].trim() && index < lines.length - 1 && lines[index + 1].trim()) {
                issue('multiple-blank-lines', lineNumber, 'Evite linhas em branco consecutivas.');
            }

            var syntaxLine = line.replace(/(`+)[^`]*?\1/g, '');
            var images = syntaxLine.matchAll(/!\[([^\]]*)\]\(([^)]+)\)/g);
            for (var imageMatch of images) {
                if (!imageMatch[1].trim()) issue('image-alt-text', lineNumber, 'Imagens devem possuir texto alternativo descritivo.');
            }
            var links = syntaxLine.matchAll(/\[([^\]]+)\]\(([^)]+)\)/g);
            for (var linkMatch of links) {
                if (linkMatch.index > 0 && syntaxLine.charAt(linkMatch.index - 1) === '!') continue;
                if (!/^[a-z][a-z0-9+.-]*:/i.test(linkMatch[2].trim())) {
                    issue('link-protocol', lineNumber, 'Links devem usar um endereço completo com protocolo.');
                }
            }
            if (!inReferences) {
                var destinations = Array.from(syntaxLine.matchAll(/\]\(([^)]+)\)/g)).map(function (match) { return match[1]; });
                (syntaxLine.match(/(?:https?:\/\/|www\.)[^\s)\]>]+/gi) || []).forEach(function (url) {
                    if (!destinations.some(function (destination) { return destination.indexOf(url) !== -1; })) {
                        issue('bare-url', lineNumber, 'URLs no corpo devem usar sintaxe de link Markdown; URLs em referências podem permanecer explícitas.');
                    }
                });
            }
        });
        if (fence) issue('unclosed-code-fence', fence.line, 'O bloco de código deve possuir uma linha de fechamento com três crases.');

        var tableFence = null;
        inReferences = false;
        referencesLevel = null;
        lines.forEach(function (line, index) {
            var lineNumber = index + 1;
            var marker = line.match(/^\s*(`{3,}|~{3,})/);
            if (marker) {
                if (!tableFence) tableFence = { character: marker[1].charAt(0), length: marker[1].length };
                else if (marker[1].charAt(0) === tableFence.character && marker[1].length >= tableFence.length) tableFence = null;
                return;
            }
            if (tableFence) return;
            var heading = line.match(/^#{1,6}\s+(.+?)\s*#*\s*$/);
            if (heading) {
                var headingLevel = heading[0].match(/^#+/)[0].length;
                if (/^refer[eê]ncias(?:\s|$)/i.test(heading[1])) referencesLevel = headingLevel;
                else if (referencesLevel !== null && headingLevel <= referencesLevel) referencesLevel = null;
                inReferences = referencesLevel !== null;
            }
            if (inReferences) return;
            var tableLine = line.match(/^\s*\|?.*\|.*\|?\s*$/) && line.indexOf('|') !== -1;
            if (!tableLine || index + 1 >= lines.length || !isTableSeparator(lines[index + 1])) return;
            var headerCells = tableCells(line);
            var separatorCells = tableCells(lines[index + 1]);
            if (headerCells.length !== separatorCells.length) {
                issue('table-column-count', lineNumber + 1, 'O cabeçalho e o separador da tabela devem ter a mesma quantidade de colunas.');
                return;
            }
            for (var rowIndex = index + 2; rowIndex < lines.length && lines[rowIndex].trim() && lines[rowIndex].indexOf('|') !== -1; rowIndex += 1) {
                if (tableCells(lines[rowIndex]).length !== headerCells.length) {
                    issue('table-row-column-count', rowIndex + 1, 'Cada linha da tabela deve preservar a quantidade de colunas do cabeçalho.');
                }
            }
        });
        var h1Count = headings.filter(function (heading) { return heading.level === 1; }).length;
        if (h1Count !== 1) issue('h1-count', null, 'O documento deve conter exatamente um título de nível 1.');
        for (var index = 1; index < headings.length; index += 1) {
            if (headings[index].level > headings[index - 1].level + 1) {
                issue('heading-level-skip', headings[index].line, 'A hierarquia de títulos não pode pular níveis.');
            }
        }
        return { valid: violations.length === 0, violations: violations };
    }

    function tableCells(line) {
        var row = String(line || '').trim().replace(/^\|/, '').replace(/\|$/, '');
        var cells = [];
        var current = '';
        var escaped = false;
        for (var index = 0; index < row.length; index += 1) {
            var character = row.charAt(index);
            if (escaped) { current += character; escaped = false; }
            else if (character === '\\') { current += character; escaped = true; }
            else if (character === '|') { cells.push(current); current = ''; }
            else current += character;
        }
        cells.push(current);
        return cells;
    }

    function createQualityReport(input) {
        input = input || {};
        var pages = input.pages || [];
        var occurrences = input.occurrences || [];
        var successful = pages.filter(function (page) { return page.blocks && page.blocks.some(function (block) { return Boolean(block.text.trim()); }); }).length;
        var rasterMetrics = pages.map(function (page) { return page.raster; }).filter(Boolean);
        return {
            pageCount: Number(input.pageCount || pages.length),
            pagesWithText: successful,
            pagesWithoutText: Math.max(0, Number(input.pageCount || pages.length) - successful),
            engines: Array.from(new Set(pages.reduce(function (engines, page) {
                engines.push(page.engine);
                (page.alternatives || []).forEach(function (alternative) { engines.push(alternative.engine); });
                return engines;
            }, []))),
            durationMs: finiteOrNull(input.durationMs),
            rasterPixelsTotal: rasterMetrics.reduce(function (total, raster) { return total + raster.pixels; }, 0),
            estimatedCanvasBytesMax: rasterMetrics.reduce(function (maximum, raster) { return Math.max(maximum, raster.estimatedBytes); }, 0),
            occurrenceCount: occurrences.length,
            warningCount: occurrences.filter(function (item) { return item.severity === 'warning'; }).length,
            errorCount: occurrences.filter(function (item) { return item.severity === 'error'; }).length
        };
    }

    function isTableSeparator(row) {
        return /^\s*\|?\s*:?-{3,}:?\s*(?:\|\s*:?-{3,}:?\s*)+\|?\s*$/.test(row);
    }

    function isMarkdownTable(text) {
        var rows = String(text || '').trim().split(/\r?\n/);
        if (rows.length < 2 || rows[0].split('|').length < 3) return false;
        if (!isTableSeparator(rows[1])) return false;
        var columns = tableCells(rows[0]).length;
        return columns >= 2 && rows.every(function (row) { return tableCells(row).length === columns; });
    }

    function assertPageCountLimit(pageCount, maxPages) {
        var count = Number(pageCount);
        var limit = Number(maxPages);
        if (!Number.isInteger(count) || count < 1 || !Number.isInteger(limit) || limit < 1) {
            throw new TypeError('Quantidade de páginas ou limite inválido.');
        }
        if (count > limit) {
            var error = new Error('O PDF excede o limite de ' + limit + ' páginas por arquivo.');
            error.code = 'PDF_PAGE_LIMIT';
            throw error;
        }
        return count;
    }

    function assertBatchPageCount(pageCount, maxPages) {
        var count = Number(pageCount);
        var limit = Number(maxPages);
        if (!Number.isInteger(count) || count < 1 || !Number.isInteger(limit) || limit < 1) {
            throw new TypeError('Quantidade de páginas do lote ou limite inválido.');
        }
        if (count > limit) {
            var error = new Error('O lote excede o limite local de ' + limit.toLocaleString('pt-BR') + ' páginas. Separe os documentos em lotes menores.');
            error.code = 'PDF_BATCH_PAGE_LIMIT';
            throw error;
        }
        return count;
    }

    function measurePageUsage(pageResult) {
        var usage = { textCharacters: 0, blocks: 0, records: 0 };
        var visited = new Set();
        function addText(value) { usage.textCharacters += String(value || '').length; }
        function visit(result) {
            if (!result || typeof result !== 'object' || visited.has(result)) return;
            visited.add(result);
            usage.records += 1;
            (Array.isArray(result.blocks) ? result.blocks : []).forEach(function (block) {
                usage.blocks += 1;
                usage.records += 1;
                addText(block && block.text);
            });
            (Array.isArray(result.occurrences) ? result.occurrences : []).forEach(function (occurrence) {
                usage.records += 1;
                if (occurrence && occurrence.relatedBlockId) usage.records += 1;
                addText(occurrence && occurrence.message);
                (Array.isArray(occurrence && occurrence.candidates) ? occurrence.candidates : []).forEach(function (candidate) {
                    usage.records += 1;
                    (Array.isArray(candidate && candidate.values) ? candidate.values : []).forEach(function (value) {
                        usage.records += 1;
                        addText(value);
                    });
                });
            });
            (Array.isArray(result.alternatives) ? result.alternatives : []).forEach(visit);
        }
        visit(pageResult);
        return usage;
    }

    function assertResourceUsage(current, addition, limits) {
        current = current || {};
        addition = addition || {};
        limits = limits || {};
        var next = {
            textCharacters: Number(current.textCharacters || 0) + Number(addition.textCharacters || 0),
            blocks: Number(current.blocks || 0) + Number(addition.blocks || 0),
            records: Number(current.records || 0) + Number(addition.records || 0)
        };
        var maxTextCharacters = Number(limits.maxTextCharacters);
        var maxBlocks = Number(limits.maxBlocks);
        var maxRecords = Number(limits.maxRecords);
        if (!Number.isInteger(next.textCharacters) || !Number.isInteger(next.blocks) || !Number.isInteger(next.records)
            || next.textCharacters < 0 || next.blocks < 0 || next.records < 0
            || !Number.isInteger(maxTextCharacters) || maxTextCharacters < 1 || !Number.isInteger(maxBlocks) || maxBlocks < 1
            || !Number.isInteger(maxRecords) || maxRecords < 1) {
            throw new TypeError('Uso ou limite de recursos inválido.');
        }
        if (next.textCharacters > maxTextCharacters || next.blocks > maxBlocks || next.records > maxRecords) {
            var exceeded = next.textCharacters > maxTextCharacters ? 'texto extraído' : next.blocks > maxBlocks ? 'blocos extraídos' : 'registros extraídos';
            var error = new Error('Limite local de ' + exceeded + ' atingido. O processamento foi interrompido e o resultado parcial descartado.');
            error.code = 'PDF_RESOURCE_LIMIT';
            throw error;
        }
        return next;
    }

    function assertDocumentAndBatchResourceUsage(batchCurrent, documentCurrent, pageAddition, limits) {
        limits = limits || {};
        var documentUsage = assertResourceUsage(documentCurrent, pageAddition, limits.document);
        var batchUsage = assertResourceUsage(batchCurrent, documentUsage, limits.batch);
        return { document: documentUsage, batch: batchUsage };
    }

    function estimateStructuredJsonBytes(usage, pageCount) {
        usage = usage || {};
        var textCharacters = Number(usage.textCharacters || 0);
        var records = Number(usage.records || 0);
        var pages = Number(pageCount);
        if (!Number.isInteger(textCharacters) || textCharacters < 0 || !Number.isInteger(records) || records < 0 || !Number.isInteger(pages) || pages < 1) {
            throw new TypeError('Uso ou quantidade de páginas inválidos para estimar o JSON.');
        }
        return textCharacters * 6 + records * 512 + pages * 1024 + 1024;
    }

    function evaluateFileAdmission(currentFiles, candidate, limits) {
        limits = limits || {};
        currentFiles = Array.isArray(currentFiles) ? currentFiles : [];
        var maxFileBytes = Number.isFinite(Number(limits.maxFileBytes)) ? Number(limits.maxFileBytes) : 20 * 1024 * 1024;
        var maxFiles = Number.isInteger(Number(limits.maxFiles)) ? Number(limits.maxFiles) : 10;
        var maxBatchBytes = Number.isFinite(Number(limits.maxBatchBytes)) ? Number(limits.maxBatchBytes) : 100 * 1024 * 1024;
        if (!candidate || !Number.isFinite(Number(candidate.size)) || Number(candidate.size) < 0) return { allowed: false, reason: 'invalid-file' };
        if (Number(candidate.size) > maxFileBytes) return { allowed: false, reason: 'file-size-limit' };
        if (currentFiles.length >= maxFiles) return { allowed: false, reason: 'file-count-limit' };
        var totalBytes = currentFiles.reduce(function (total, item) {
            var size = item && item.file ? Number(item.file.size) : 0;
            return total + (Number.isFinite(size) && size > 0 ? size : 0);
        }, 0);
        if (totalBytes + Number(candidate.size) > maxBatchBytes) return { allowed: false, reason: 'batch-size-limit' };
        return { allowed: true, reason: null, totalBytes: totalBytes + Number(candidate.size) };
    }

    function uniqueFilenames(names, extension) {
        var suffix = String(extension || '');
        if (suffix && !/^\.[a-z0-9]{1,12}$/i.test(suffix)) throw new TypeError('Extensão de arquivo inválida.');
        var used = new Set();
        return (names || []).map(function (value) {
            var base = String(value || 'documento').normalize('NFKC')
                .replace(/[\\/:*?"<>|\u0000-\u001f]/g, '_')
                .replace(/[. ]+$/g, '').trim() || 'documento';
            var candidate = base + suffix;
            var key = candidate.toLocaleLowerCase('pt-BR');
            var number = 2;
            while (used.has(key)) {
                candidate = base + ' (' + number + ')' + suffix;
                key = candidate.toLocaleLowerCase('pt-BR');
                number += 1;
            }
            used.add(key);
            return candidate;
        });
    }

    function describeProcessingFailure(error) {
        var code = error && typeof error.code === 'string' ? error.code : '';
        var name = error && typeof error.name === 'string' ? error.name : '';
        var failures = {
            PDF_ENGINE_UNAVAILABLE: {
                code: 'PDF_ENGINE_UNAVAILABLE',
                message: 'O motor PDF.js local não carregou. Recarregue a tela e tente novamente.'
            },
            OCR_ASSETS_UNAVAILABLE: {
                code: 'OCR_ASSETS_UNAVAILABLE',
                message: 'Os recursos locais de OCR não carregaram. Recarregue a tela e tente novamente.'
            },
            OXR_DISABLED: {
                code: 'OXR_DISABLED',
                message: 'O modo OXR avançado está desabilitado neste ambiente.'
            },
            PDF_PAGE_OCR_FAILED: {
                code: 'PDF_PAGE_OCR_FAILED',
                message: 'O OCR local falhou em uma página. Tente o modo Rápido e confira o PDF original.'
            }
        };
        if (Object.prototype.hasOwnProperty.call(failures, code)) return failures[code];
        if (name === 'InvalidPDFException') {
            return { code: 'PDF_INVALID', message: 'O arquivo não pôde ser lido como um PDF válido. Confira se ele não está corrompido.' };
        }
        if (name === 'MissingPDFException') {
            return { code: 'PDF_EMPTY', message: 'O arquivo PDF parece vazio ou incompleto.' };
        }
        if (name === 'PasswordException') {
            return { code: 'PDF_PROTECTED', message: 'O PDF parece protegido por senha. Use uma cópia autorizada sem bloqueio de leitura.' };
        }
        return {
            code: 'PDF_PROCESSING_FAILED',
            message: 'Uma etapa local do processamento falhou. Tente o modo Rápido e informe este código se o problema persistir.'
        };
    }

    return {
        version: '0.1.0',
        createBlock: createBlock,
        createOccurrence: createOccurrence,
        createPageResult: createPageResult,
        awaitPdfDocument: awaitPdfDocument,
        destroyPdfLoadingTask: destroyPdfLoadingTask,
        calculateRasterSize: calculateRasterSize,
        isMarkdownTable: isMarkdownTable,
        classifyPage: classifyPage,
        mergePageResults: mergePageResults,
        reconcilePageResults: reconcilePageResults,
        normalizeMarkdown: normalizeMarkdown,
        validateMarkdown: validateMarkdown,
        createQualityReport: createQualityReport,
        assertPageCountLimit: assertPageCountLimit,
        assertBatchPageCount: assertBatchPageCount,
        measurePageUsage: measurePageUsage,
        assertResourceUsage: assertResourceUsage,
        assertDocumentAndBatchResourceUsage: assertDocumentAndBatchResourceUsage,
        estimateStructuredJsonBytes: estimateStructuredJsonBytes,
        RESOURCE_LIMITS: RESOURCE_LIMITS,
        evaluateFileAdmission: evaluateFileAdmission,
        uniqueFilenames: uniqueFilenames,
        describeProcessingFailure: describeProcessingFailure
    };
}));
