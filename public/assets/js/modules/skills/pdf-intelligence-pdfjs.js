(function (root, factory) {
    'use strict';
    var api = factory();
    if (root) {
        root.App = root.App || {};
        root.App.PdfIntelligencePdfJs = api;
    }
    if (typeof module === 'object' && module.exports) module.exports = api;
}(typeof globalThis !== 'undefined' ? globalThis : this, function () {
    'use strict';

    function itemBounds(item, viewport) {
        if (!item || !Array.isArray(item.transform) || !viewport) return null;
        var x = Number(item.transform[4]);
        var y = Number(item.transform[5]);
        var width = Number(item.width);
        var height = Math.abs(Number(item.height || item.transform[3]));
        if (![x, y, width, height].every(Number.isFinite)) return null;
        var points;
        if (typeof viewport.convertToViewportRectangle === 'function') {
            points = viewport.convertToViewportRectangle([x, y, x + width, y + height]);
        } else if (typeof viewport.convertToViewportPoint === 'function') {
            var first = viewport.convertToViewportPoint(x, y);
            var opposite = viewport.convertToViewportPoint(x + width, y + height);
            points = [first[0], first[1], opposite[0], opposite[1]];
        } else {
            return null;
        }
        if (!Array.isArray(points) || points.length < 4) return null;
        var left = Math.min(points[0], points[2]);
        var right = Math.max(points[0], points[2]);
        var top = Math.min(points[1], points[3]);
        var bottom = Math.max(points[1], points[3]);
        return {
            x: Math.max(0, Math.min(1, left / viewport.width)),
            y: Math.max(0, Math.min(1, top / viewport.height)),
            width: Math.max(0, Math.min(1, (right - left) / viewport.width)),
            height: Math.max(0, Math.min(1, (bottom - top) / viewport.height))
        };
    }

    function groupRows(items, viewport) {
        var rows = [];
        (items || []).forEach(function (item) {
            var text = String(item.str || '');
            if (!text && !item.hasEOL) return;
            var y = item.transform && Number(item.transform[5]);
            var height = Math.abs(Number(item.height || (item.transform && item.transform[3]) || 10));
            var row = rows.find(function (candidate) { return Number.isFinite(y) && Math.abs(candidate.y - y) <= Math.max(2, height * 0.35); });
            if (!row) {
                row = { y: Number.isFinite(y) ? y : (rows.length * -1), items: [] };
                rows.push(row);
            }
            row.items.push(item);
        });
        rows.sort(function (a, b) { return b.y - a.y; });
        return rows.map(function (row) {
            row.items.sort(function (a, b) { return Number(a.transform && a.transform[4] || 0) - Number(b.transform && b.transform[4] || 0); });
            var line = '';
            var boxes = [];
            var previous = null;
            var uncertainSpacing = false;
            var inferredSpacing = false;
            row.items.forEach(function (item) {
                var text = String(item.str || '');
                if (line && text && !/\s$/.test(line) && !/^\s/.test(text)) {
                    inferredSpacing = true;
                    var a = previous && previous.transform;
                    var b = item.transform;
                    var usable = Array.isArray(a) && Array.isArray(b) && previous.dir !== 'rtl' && item.dir !== 'rtl' && Number.isFinite(Number(a[4])) && Number.isFinite(Number(b[4])) && Number.isFinite(Number(a[3])) && Number.isFinite(Number(b[3])) && Number.isFinite(Number(previous.width)) && Number(previous.width) > 0 && Number(a[0]) > 0 && Number(b[0]) > 0 && Math.abs(Number(a[1])) < 0.001 && Math.abs(Number(a[2])) < 0.001 && Math.abs(Number(b[1])) < 0.001 && Math.abs(Number(b[2])) < 0.001;
                    var gap = usable ? Number(b[4]) - (Number(a[4]) + Number(previous.width)) : null;
                    var height = usable ? Math.max(Math.abs(Number(a[3])), Math.abs(Number(b[3])), 1) : 0;
                    if (usable && Math.abs(gap) <= height * 0.02) {
                        // Caixas contíguas são partes da mesma sequência visual.
                    } else {
                        line += ' ';
                        if (!usable || gap < 0 || gap < height * 0.25) uncertainSpacing = true;
                    }
                }
                line += text;
                if (text) previous = item;
                var box = itemBounds(item, viewport);
                if (box) boxes.push(box);
            });
            var coordinates = null;
            if (boxes.length) {
                var left = Math.min.apply(Math, boxes.map(function (box) { return box.x; }));
                var top = Math.min.apply(Math, boxes.map(function (box) { return box.y; }));
                var right = Math.max.apply(Math, boxes.map(function (box) { return box.x + box.width; }));
                var bottom = Math.max.apply(Math, boxes.map(function (box) { return box.y + box.height; }));
                coordinates = { x: left, y: top, width: right - left, height: bottom - top };
            }
            return { text: line.trim(), coordinates: coordinates, uncertainSpacing: uncertainSpacing, inferredSpacing: inferredSpacing };
        }).filter(function (line) { return Boolean(line.text); });
    }

    function detectColumnSplits(items, viewport) {
        if (!viewport || !Number.isFinite(Number(viewport.width)) || Number(viewport.width) <= 0) return [];
        var boxes = (items || []).map(function (item) {
            return { item: item, box: itemBounds(item, viewport) };
        }).filter(function (entry) { return entry.box && String(entry.item.str || '').trim(); });
        var columnCandidates = boxes.filter(function (entry) { return entry.box.width < 0.4; });
        if (columnCandidates.length < 4) return [];
        var candidates = [];
        for (var x = 0.2; x <= 0.8; x += 0.01) {
            var crossing = columnCandidates.some(function (entry) { return entry.box.x < x && entry.box.x + entry.box.width > x; });
            if (crossing) continue;
            var left = columnCandidates.filter(function (entry) { return entry.box.x + entry.box.width <= x; });
            var right = columnCandidates.filter(function (entry) { return entry.box.x >= x; });
            if (left.length < 2 || right.length < 2) continue;
            var leftEdge = Math.max.apply(Math, left.map(function (entry) { return entry.box.x + entry.box.width; }));
            var rightEdge = Math.min.apply(Math, right.map(function (entry) { return entry.box.x; }));
            var gap = rightEdge - leftEdge;
            if (gap < 0.04) continue;
            var distinctRows = function (entries) {
                var rows = entries.map(function (entry) { return Math.round(entry.box.y / 0.012); });
                rows = Array.from(new Set(rows));
                return rows.length;
            };
            if (distinctRows(left) < 2 || distinctRows(right) < 2) continue;
            var leftTop = Math.min.apply(Math, left.map(function (entry) { return entry.box.y; }));
            var leftBottom = Math.max.apply(Math, left.map(function (entry) { return entry.box.y + entry.box.height; }));
            var rightTop = Math.min.apply(Math, right.map(function (entry) { return entry.box.y; }));
            var rightBottom = Math.max.apply(Math, right.map(function (entry) { return entry.box.y + entry.box.height; }));
            if (Math.min(leftBottom, rightBottom) - Math.max(leftTop, rightTop) < 0.02) continue;
            candidates.push({ x: x, gap: gap });
        }
        if (!candidates.length) return [];
        var groups = [];
        candidates.sort(function (a, b) { return a.x - b.x; });
        candidates.forEach(function (candidate) {
            var group = groups[groups.length - 1];
            if (!group || candidate.x - group.lastX > 0.015) {
                groups.push({ firstX: candidate.x, lastX: candidate.x, maxGap: candidate.gap });
                return;
            }
            group.lastX = candidate.x;
            group.maxGap = Math.max(group.maxGap, candidate.gap);
        });
        return groups.map(function (group) { return (group.firstX + group.lastX) / 2; });
    }

    function detectColumnSplit(items, viewport) {
        var splits = detectColumnSplits(items, viewport);
        return splits && splits.length ? splits[0] : null;
    }

    function tableCrossesSplit(box, split, items, viewport) {
        if (!(box.x < split && box.x + box.width > split)) return false;
        // Uma linha de corte estimada pode ficar no espaço entre colunas.
        // Exigir que a tabela alcance texto dos dois lados evita tratá-la
        // automaticamente como separador de todas as colunas.
        var reachesLeft = false;
        var reachesRight = false;
        (items || []).forEach(function (item) {
            if (!String(item.str || '').trim()) return;
            var other = itemBounds(item, viewport);
            if (!other) return;
            if (other.x + other.width <= split && box.x < other.x + other.width) reachesLeft = true;
            if (other.x >= split && box.x + box.width > other.x) reachesRight = true;
        });
        return reachesLeft && reachesRight;
    }

    function groupTextItems(items, viewport, separator) {
        var splits = detectColumnSplits(items || [], viewport);
        if (!splits || !splits.length) {
            var rows = groupRows(items, viewport);
            if (!separator) return rows;
            return rows.concat([separator]).sort(function (left, right) {
                return (left.coordinates ? left.coordinates.y : 1) - (right.coordinates ? right.coordinates.y : 1);
            });
        }
        var columns = Array.from({ length: splits.length + 1 }, function () { return []; });
        var spanning = [];
        (items || []).forEach(function (item) {
            var box = itemBounds(item, viewport);
            if (!box) { columns[0].push(item); return; }
            var crossingSplit = splits.some(function (split) { return box.x < split && box.x + box.width > split; });
            if (crossingSplit) { spanning.push(item); return; }
            var columnIndex = splits.filter(function (split) { return box.x >= split; }).length;
            columns[columnIndex].push(item);
        });
        var columnLines = columns.map(function (column) { return groupRows(column, viewport); });
        var separatorSpans = separator && splits.some(function (split) {
            return tableCrossesSplit(separator.coordinates, split, items, viewport);
        });
        if (separator && !separatorSpans) {
            var separatorColumn = splits.filter(function (split) { return separator.coordinates.x >= split; }).length;
            columnLines[separatorColumn].push(separator);
            columnLines[separatorColumn].sort(function (left, right) {
                return (left.coordinates ? left.coordinates.y : 1) - (right.coordinates ? right.coordinates.y : 1);
            });
        }
        var allColumnLines = columnLines.reduce(function (all, lines) { return all.concat(lines); }, []);
        var spanningLines = groupRows(spanning, viewport);
        if (separatorSpans) spanningLines.push(separator);
        var columnsTop = Math.min.apply(Math, allColumnLines.map(function (line) { return line.coordinates ? line.coordinates.y : 0; }));
        var columnsBottom = Math.max.apply(Math, allColumnLines.map(function (line) { return line.coordinates ? line.coordinates.y + line.coordinates.height : 0; }));
        var before = spanningLines.filter(function (line) { return line.coordinates && line.coordinates.y + line.coordinates.height <= columnsTop; });
        var after = spanningLines.filter(function (line) { return line.coordinates && line.coordinates.y >= columnsBottom; });
        var inside = spanningLines.filter(function (line) { return before.indexOf(line) < 0 && after.indexOf(line) < 0; });
        if (separator) {
            before.sort(function (a, b) { return a.coordinates.y - b.coordinates.y; });
            after.sort(function (a, b) { return a.coordinates.y - b.coordinates.y; });
        }
        inside.sort(function (a, b) { return a.coordinates.y - b.coordinates.y; });
        var remainingColumns = columnLines.map(function (lines) { return lines.slice(); });
        var flow = before.slice();
        inside.forEach(function (separator) {
            var separatorY = separator.coordinates.y;
            remainingColumns.forEach(function (lines, index) {
                var band = lines.filter(function (line) { return line.coordinates && line.coordinates.y < separatorY; });
                flow = flow.concat(band);
                remainingColumns[index] = lines.filter(function (line) { return band.indexOf(line) < 0; });
            });
            flow.push(separator);
        });
        remainingColumns.forEach(function (lines) { flow = flow.concat(lines); });
        return flow.concat(after);
    }

    function joinTextItems(items) {
        return groupTextItems(items, null).map(function (line) { return line.text; }).join('\n');
    }

    function extractAlignedTable(items, viewport) {
        if (!viewport || !Number.isFinite(Number(viewport.width)) || Number(viewport.width) <= 0) return null;
        var rows = [];
        (items || []).forEach(function (item) {
            if (!String(item.str || '').trim()) return;
            var y = item.transform && Number(item.transform[5]);
            if (!Number.isFinite(y)) return;
            var height = Math.abs(Number(item.height || (item.transform && item.transform[3]) || 10));
            var row = rows.find(function (candidate) { return Math.abs(candidate.y - y) <= Math.max(2, height * 0.35); });
            if (!row) { row = { y: y, items: [] }; rows.push(row); }
            row.items.push(item);
        });
        rows.sort(function (left, right) { return right.y - left.y; });

        function columnsFor(row, anchors) {
            var columns = anchors.map(function () { return []; });
            var anchored = anchors.map(function () { return false; });
            var sorted = row.items.slice().sort(function (left, right) { return Number(left.transform[4]) - Number(right.transform[4]); });
            for (var itemIndex = 0; itemIndex < sorted.length; itemIndex += 1) {
                var item = sorted[itemIndex];
                var x = Number(item.transform[4]) / viewport.width;
                var index = -1;
                for (var anchorIndex = 0; anchorIndex < anchors.length; anchorIndex += 1) {
                    var upperBound = anchorIndex + 1 < anchors.length ? anchors[anchorIndex + 1] - 0.035 : 1;
                    if (x >= anchors[anchorIndex] - 0.035 && x < upperBound) { index = anchorIndex; break; }
                }
                if (index < 0) return null;
                if (Math.abs(x - anchors[index]) <= 0.035) anchored[index] = true;
                columns[index].push(item);
            }
            var lines = columns.map(function (items) { return groupRows(items, viewport); });
            return {
                cells: lines.map(function (parts) { return parts.map(function (part) { return part.text; }).join(' ').replace(/\s+/g, ' ').trim(); }),
                anchored: anchored,
                uncertainSpacing: lines.some(function (parts) { return parts.some(function (part) { return part.uncertainSpacing; }); })
            };
        }

        for (var rowIndex = 0; rowIndex < rows.length - 1; rowIndex += 1) {
            var header = rows[rowIndex];
            var headerText = header.items.map(function (item) { return String(item.str || ''); }).join(' ').normalize('NFKC').toLocaleLowerCase('pt-BR');
            if (!/\bitem\b/.test(headerText) || !/\b(?:qtd|quantidade)\b/.test(headerText) || !/\bvalor\b/.test(headerText)) continue;
            var headerItems = header.items.slice().sort(function (left, right) { return Number(left.transform[4]) - Number(right.transform[4]); });
            if (headerItems.length !== 3) continue;
            var anchors = headerItems.map(function (item) { return Number(item.transform[4]) / viewport.width; });
            if (anchors.some(function (anchor, index) { return index > 0 && anchor - anchors[index - 1] < 0.08; })) continue;
            var headerColumns = columnsFor(header, anchors);
            var headings = headerColumns && headerColumns.cells;
            if (!headings || headings.some(function (value) { return !value; }) || headerColumns.anchored.some(function (value) { return !value; })) continue;
            var bodyRows = [];
            var usedItems = new Set(header.items);
            var hasNumeric = false;
            var hasCurrency = false;
            var incomplete = false;
            for (var bodyIndex = rowIndex + 1; bodyIndex < rows.length; bodyIndex += 1) {
                var body = rows[bodyIndex];
                var bodyColumns = columnsFor(body, anchors);
                if (!bodyColumns) {
                    if (bodyRows.length && body.items.some(function (item) { return Number(item.transform[4]) / viewport.width >= anchors[0] - 0.035; })) incomplete = true;
                    break;
                }
                var values = bodyColumns.cells;
                if (bodyColumns.uncertainSpacing) { incomplete = true; break; }
                var populated = values.filter(Boolean).length;
                if (!populated) break;
                if (populated !== anchors.length || bodyColumns.anchored.some(function (value) { return !value; })) {
                    if (populated > 1) incomplete = true;
                    break;
                }
                if (!/^\d+(?:[.,]\d+)*$/.test(values[1]) || !/(?:R\$|[$€£])\s*\d/.test(values[2])) {
                    incomplete = true;
                    break;
                }
                bodyRows.push(values);
                body.items.forEach(function (item) { usedItems.add(item); });
                hasNumeric = hasNumeric || values.some(function (value) { return /^\d+(?:[.,]\d+)*$/.test(value); });
                hasCurrency = hasCurrency || values.some(function (value) { return /(?:R\$|[$€£])\s*\d/.test(value); });
            }
            if (incomplete) return {
                block: null,
                usedItems: new Set(),
                occurrence: { code: 'table-reconstruction-incomplete', severity: 'warning', engines: ['pdf.js'], message: 'A sequência alinhada contém uma linha incompleta; a reconstrução tabular foi cancelada para preservar o conteúdo original.' }
            };
            if (!bodyRows.length || !hasNumeric || !hasCurrency) continue;
            var tableText = '| ' + headings.map(function (value) { return value.replace(/\\/g, '\\\\').replace(/\|/g, '\\|'); }).join(' | ') + ' |\n'
                + '| --- | --- | --- |\n'
                + bodyRows.map(function (values) { return '| ' + values.map(function (value) { return value.replace(/\\/g, '\\\\').replace(/\|/g, '\\|'); }).join(' | ') + ' |'; }).join('\n');
            var bounds = Array.from(usedItems).map(function (item) { return itemBounds(item, viewport); }).filter(Boolean);
            var coordinates = null;
            if (bounds.length) {
                var left = Math.min.apply(Math, bounds.map(function (box) { return box.x; }));
                var top = Math.min.apply(Math, bounds.map(function (box) { return box.y; }));
                var right = Math.max.apply(Math, bounds.map(function (box) { return box.x + box.width; }));
                var bottom = Math.max.apply(Math, bounds.map(function (box) { return box.y + box.height; }));
                coordinates = { x: left, y: top, width: right - left, height: bottom - top };
            }
            return {
                block: { text: tableText, type: 'table', coordinates: coordinates },
                usedItems: usedItems,
                occurrence: {
                    code: 'table-structure-reconstructed-heuristically',
                    severity: 'warning',
                    engines: ['pdf.js'],
                    message: 'A estrutura tabular foi inferida por cabeçalhos explícitos e alinhamento de células; confira todos os valores com a página original.'
                }
            };
        }
        return null;
    }

    function rasterOperations(library) {
        var operations = library && library.OPS || {};
        var names = [
            'paintImageXObject', 'paintImageXObjectRepeat', 'paintInlineImageXObject',
            'paintInlineImageXObjectGroup', 'paintImageMaskXObject', 'paintImageMaskXObjectGroup',
            'paintJpegXObject'
        ];
        return new Set(names.map(function (name) { return operations[name]; }).filter(Number.isInteger));
    }

    async function operatorFunctions(pdfPage) {
        if (!pdfPage || typeof pdfPage.getOperatorList !== 'function') throw new Error('Inspeção visual indisponível.');
        var list = await pdfPage.getOperatorList();
        if (!list || (!Array.isArray(list.fnArray) && !ArrayBuffer.isView(list.fnArray))) throw new Error('Inspeção visual indisponível.');
        return list.fnArray;
    }

    async function hasRasterImages(pdfPage, library) {
        var images = rasterOperations(library);
        if (!images.size) throw new Error('Inspeção de imagens indisponível.');
        var operations = await operatorFunctions(pdfPage);
        return operations.some(function (operation) { return images.has(operation); });
    }

    async function inspectVisualContent(pdfPage, library) {
        var images = rasterOperations(library);
        var vector = library && library.OPS && library.OPS.constructPath;
        if (!images.size || !Number.isInteger(vector)) throw new Error('Inspeção visual indisponível.');
        var operations = await operatorFunctions(pdfPage);
        return {
            raster: operations.some(function (operation) { return images.has(operation); }),
            vector: operations.some(function (operation) { return operation === vector; })
        };
    }

    function usableOrderBounds(box) {
        return Boolean(box && [box.x, box.y, box.width, box.height].every(Number.isFinite) &&
            box.x >= 0 && box.y >= 0 && box.width > 0 && box.height > 0 &&
            box.x + box.width <= 1.0001 && box.y + box.height <= 1.0001);
    }

    function tableOrderUncertain(table, remainingItems, viewport, splits) {
        var box = table && table.coordinates;
        if (!usableOrderBounds(box)) return true;
        var geometricCrossings = splits.filter(function (split) { return box.x < split && box.x + box.width > split; }).length;
        var crossed = splits.filter(function (split) { return tableCrossesSplit(box, split, remainingItems, viewport); }).length;
        if (crossed !== geometricCrossings) return true;
        if (crossed > 0 && crossed < splits.length) return true;
        return remainingItems.some(function (item) {
            if (!String(item.str || '').trim()) return false;
            var other = itemBounds(item, viewport);
            if (!usableOrderBounds(other)) return true;
            return other.y < box.y + box.height && other.y + other.height > box.y;
        });
    }

    async function extractNativePage(pdfPage, pageNumber, library) {
        var core = typeof globalThis !== 'undefined' && globalThis.App && globalThis.App.PdfIntelligenceCore;
        if (!core) throw new Error('Contrato de extração PDF Intelligence indisponível.');
        var content = await pdfPage.getTextContent();
        if (!content || !Array.isArray(content.items)) throw new Error('O PDF não retornou uma lista válida de fragmentos de texto.');
        var sourceItems = content.items;
        var limits = core.RESOURCE_LIMITS;
        if (sourceItems.length > limits.maxNativeTextItemsPerPage) {
            var itemsLimitError = new Error('Limite local de 10.000 fragmentos nativos por página excedido. O processamento foi interrompido e o resultado parcial descartado.');
            itemsLimitError.code = 'PDF_RESOURCE_LIMIT';
            throw itemsLimitError;
        }
        var nativeCharacters = 0;
        for (var itemIndex = 0; itemIndex < sourceItems.length; itemIndex += 1) {
            nativeCharacters += String(sourceItems[itemIndex] && sourceItems[itemIndex].str || '').length;
            if (nativeCharacters > limits.maxTextCharactersPerDocument) {
                var textLimitError = new Error('Limite local de texto extraído atingido. O processamento foi interrompido e o resultado parcial descartado.');
                textLimitError.code = 'PDF_RESOURCE_LIMIT';
                throw textLimitError;
            }
        }
        var viewport = pdfPage.getViewport({ scale: 1 });
        var version = library && library.version ? String(library.version) : null;
        var table = extractAlignedTable(sourceItems, viewport);
        var remainingItems = table && table.block ? sourceItems.filter(function (item) { return !table.usedItems.has(item); }) : sourceItems;
        var columnSplits = detectColumnSplits(remainingItems, viewport);
        var multipleColumns = columnSplits.length > 0;
        var uncertainTableOrder = Boolean(table && table.block && tableOrderUncertain(table.block, remainingItems, viewport, columnSplits));
        var positionedTable = table && table.block && usableOrderBounds(table.block.coordinates) ? table.block : null;
        var lines = table && !table.block ? groupRows(remainingItems, viewport) : groupTextItems(remainingItems, viewport, positionedTable);
        if (table && table.block && !positionedTable) lines.push(table.block);
        var blocks = lines.map(function (line, index) {
            return core.createBlock({
                pageNumber: pageNumber,
                order: index,
                type: line.type || 'text',
                text: line.text,
                coordinates: line.coordinates,
                engine: 'pdf.js',
                engineVersion: version,
                confidence: null
            });
        }).filter(function (block) { return block.text.length > 0; });
        return core.createPageResult({
            pageNumber: pageNumber,
            engine: 'pdf.js',
            engineVersion: version,
            blocks: blocks,
            occurrences: (blocks.length ? [] : [{ code: 'native-text-empty', severity: 'info', message: 'A página não possui texto nativo extraível.' }]).concat(multipleColumns ? [{
                code: 'possible-multiple-columns',
                severity: 'warning',
                pageNumber: pageNumber,
                engines: ['pdf.js'],
                message: 'Foi detectado possível layout em colunas. A ordem foi agrupada por coluna e precisa ser conferida visualmente no PDF original.'
            }] : []).concat(lines.some(function (line) { return line.inferredSpacing; }) ? [{
                code: 'native-spacing-uncertain', severity: 'warning', pageNumber: pageNumber, engines: ['pdf.js'],
                message: 'O espaçamento entre fragmentos de texto foi inferido pela posição e exige conferência no PDF original.'
            }] : []).concat(table ? [Object.assign({}, table.occurrence, { pageNumber: pageNumber })] : []).concat(uncertainTableOrder ? [{
                code: 'table-reading-order-uncertain', severity: 'warning', pageNumber: pageNumber, engines: ['pdf.js'],
                message: 'A posição da tabela em relação ao texto não pôde ser determinada com segurança. Confira a ordem no PDF original.'
            }] : [])
        });
    }

    return { detectColumnSplit: detectColumnSplit, detectColumnSplits: detectColumnSplits, extractAlignedTable: extractAlignedTable, extractNativePage: extractNativePage, hasRasterImages: hasRasterImages, inspectVisualContent: inspectVisualContent, itemBounds: itemBounds, joinTextItems: joinTextItems, groupTextItems: groupTextItems };
}));
