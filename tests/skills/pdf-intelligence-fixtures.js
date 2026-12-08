(function (root, factory) {
    'use strict';
    var api = factory();
    if (typeof module === 'object' && module.exports) module.exports = api;
    if (root) root.PdfIntelligenceFixtures = api;
}(typeof globalThis !== 'undefined' ? globalThis : this, function () {
    'use strict';

    function pdfLiteral(value) {
        return String(value || '').replace(/[\\()]/g, '\\$&');
    }

    function encodePdfBytes(value) {
        var bytes = new Uint8Array(value.length);
        for (var index = 0; index < value.length; index += 1) {
            var code = value.charCodeAt(index);
            if (code > 255) throw new TypeError('A fixture PDF aceita caracteres Latin-1/WinAnsi.');
            bytes[index] = code;
        }
        return bytes;
    }

    function createTextPdf(pages) {
        if (!Array.isArray(pages) || !pages.length) throw new TypeError('Informe ao menos uma página sintética.');
        var pageIds = pages.map(function (_page, index) { return 4 + index * 2; });
        var objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [' + pageIds.map(function (id) { return id + ' 0 R'; }).join(' ') + '] /Count ' + pages.length + ' >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>'
        ];
        pages.forEach(function (page, index) {
            var pageId = pageIds[index];
            var streamId = pageId + 1;
            var width = Number(page.width) || 612;
            var height = Number(page.height) || 792;
            var rotate = Number(page.rotate) || 0;
            var lines = (page.lines || []).map(function (line) {
                var size = Math.max(4, Math.min(72, Number(line.size) || 12));
                var x = Number(line.x) || 72;
                var y = Number(line.y) || 720;
                return 'BT /F1 ' + size + ' Tf ' + x + ' ' + y + ' Td (' + pdfLiteral(line.text) + ') Tj ET';
            });
            var vector = page.vectorFixture === 'curve' ? 'q 2 w 80 100 m 100 140 130 60 160 100 c S Q' : page.vectorFixture === 'line' ? 'q 2 w 80 100 m 200 100 l S Q' : '';
            var stream = lines.concat(vector ? [vector] : []).join('\n');
            var rotation = rotate ? ' /Rotate ' + rotate : '';
            objects.push(pageId + ' 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' + width + ' ' + height + ']' + rotation + ' /Resources << /Font << /F1 3 0 R >> >> /Contents ' + streamId + ' 0 R >>\nendobj\n');
            objects.push(streamId + ' 0 obj\n<< /Length ' + stream.length + ' >>\nstream\n' + stream + '\nendstream\nendobj\n');
        });
        var source = '%PDF-1.4\n';
        var offsets = [0];
        objects.slice(0, 3).forEach(function (object, index) {
            offsets.push(source.length);
            source += (index + 1) + ' 0 obj\n' + object + '\nendobj\n';
        });
        objects.slice(3).forEach(function (object) {
            offsets.push(source.length);
            source += object;
        });
        var xref = source.length;
        source += 'xref\n0 ' + (objects.length + 1) + '\n0000000000 65535 f \n';
        offsets.slice(1).forEach(function (offset) { source += String(offset).padStart(10, '0') + ' 00000 n \n'; });
        source += 'trailer\n<< /Size ' + (objects.length + 1) + ' /Root 1 0 R >>\nstartxref\n' + xref + '\n%%EOF';
        return encodePdfBytes(source);
    }

    function createAnnotatedPdf() {
        var content = 'BT /F1 12 Tf 72 720 Td (DOCUMENTO FICTICIO TEXTO SUFICIENTE PARA EXTRACAO NATIVA) Tj ET';
        var appearance = 'q 1 0 0 rg 0 0 120 40 re f Q';
        var objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [4 0 R] /Count 1 >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 3 0 R >> >> /Contents 5 0 R /Annots [6 0 R 8 0 R] >>',
            '<< /Length ' + content.length + ' >>\nstream\n' + content + '\nendstream',
            '<< /Type /Annot /Subtype /Stamp /Rect [80 500 200 540] /F 4 /Contents (CARIMBO FICTICIO) /AP << /N 7 0 R >> >>',
            '<< /Type /XObject /Subtype /Form /BBox [0 0 120 40] /Resources << >> /Length ' + appearance.length + ' >>\nstream\n' + appearance + '\nendstream',
            '<< /Type /Annot /Subtype /Text /Rect [220 500 240 520] /F 4 /Contents (NOTA FICTICIA) >>'
        ];
        var source = '%PDF-1.4\n';
        var offsets = [0];
        objects.forEach(function (body, index) {
            offsets.push(source.length);
            source += (index + 1) + ' 0 obj\n' + body + '\nendobj\n';
        });
        var xref = source.length;
        source += 'xref\n0 ' + offsets.length + '\n0000000000 65535 f \n';
        offsets.slice(1).forEach(function (offset) { source += String(offset).padStart(10, '0') + ' 00000 n \n'; });
        source += 'trailer\n<< /Size ' + offsets.length + ' /Root 1 0 R >>\nstartxref\n' + xref + '\n%%EOF';
        return encodePdfBytes(source);
    }

    function createCorruptPdf() {
        return new TextEncoder().encode('FICHA FICTICIA: arquivo PDF deliberadamente corrompido.');
    }

    function createTruncatedPdf() {
        var validPdf = createTextPdf([{ lines: [{ text: 'PDF PARCIALMENTE TRUNCADO', x: 72, y: 720 }] }]);
        return validPdf.slice(0, validPdf.length - 24);
    }

    function concatBytes(parts) {
        var size = parts.reduce(function (total, part) { return total + part.length; }, 0);
        var result = new Uint8Array(size);
        var offset = 0;
        parts.forEach(function (part) { result.set(part, offset); offset += part.length; });
        return result;
    }

    function createJpegImagePdf(jpegBytes, width, height) {
        var image = jpegBytes instanceof Uint8Array ? jpegBytes : new Uint8Array(jpegBytes || []);
        width = Math.floor(Number(width));
        height = Math.floor(Number(height));
        if (image.length < 4 || width < 1 || height < 1) throw new TypeError('JPEG sintético inválido.');
        var encoder = new TextEncoder();
        var pageContent = 'q ' + width + ' 0 0 ' + height + ' 0 0 cm /Im0 Do Q';
        var imageObject = concatBytes([
            encoder.encode('<< /Type /XObject /Subtype /Image /Width ' + width + ' /Height ' + height + ' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ' + image.length + ' >>\nstream\n'),
            image,
            encoder.encode('\nendstream')
        ]);
        var bodies = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' + width + ' ' + height + '] /Resources << /XObject << /Im0 4 0 R >> >> /Contents 5 0 R >>',
            imageObject,
            '<< /Length ' + pageContent.length + ' >>\nstream\n' + pageContent + '\nendstream'
        ];
        var parts = [encoder.encode('%PDF-1.4\n')];
        var offsets = [0];
        var byteLength = parts[0].length;
        bodies.forEach(function (body, index) {
            offsets.push(byteLength);
            var bytes = typeof body === 'string' ? encoder.encode(body) : body;
            var objectParts = [encoder.encode((index + 1) + ' 0 obj\n'), bytes, encoder.encode('\nendobj\n')];
            parts = parts.concat(objectParts);
            byteLength += objectParts.reduce(function (total, part) { return total + part.length; }, 0);
        });
        var xref = byteLength;
        var xrefText = 'xref\n0 ' + (bodies.length + 1) + '\n0000000000 65535 f \n';
        offsets.slice(1).forEach(function (offset) { xrefText += String(offset).padStart(10, '0') + ' 00000 n \n'; });
        xrefText += 'trailer\n<< /Size ' + (bodies.length + 1) + ' /Root 1 0 R >>\nstartxref\n' + xref + '\n%%EOF';
        parts.push(encoder.encode(xrefText));
        return concatBytes(parts);
    }

    function createJpegPagesPdf(jpegPages, width, height) {
        width = Math.floor(Number(width)); height = Math.floor(Number(height));
        if (!Array.isArray(jpegPages) || !jpegPages.length || width < 1 || height < 1) throw new TypeError('Páginas JPEG sintéticas inválidas.');
        var encoder = new TextEncoder();
        var pageIds = jpegPages.map(function (_page, index) { return 3 + index * 3; });
        var bodies = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [' + pageIds.map(function (id) { return id + ' 0 R'; }).join(' ') + '] /Count ' + pageIds.length + ' >>'
        ];
        jpegPages.forEach(function (page, index) {
            var image = page instanceof Uint8Array ? page : new Uint8Array(page || []);
            if (image.length < 4) throw new TypeError('JPEG sintético inválido.');
            var imageId = pageIds[index] + 1, contentId = pageIds[index] + 2;
            var content = 'q ' + width + ' 0 0 ' + height + ' 0 0 cm /Im0 Do Q';
            bodies.push('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' + width + ' ' + height + '] /Resources << /XObject << /Im0 ' + imageId + ' 0 R >> >> /Contents ' + contentId + ' 0 R >>');
            bodies.push(concatBytes([
                encoder.encode('<< /Type /XObject /Subtype /Image /Width ' + width + ' /Height ' + height + ' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ' + image.length + ' >>\nstream\n'),
                image, encoder.encode('\nendstream')
            ]));
            bodies.push('<< /Length ' + content.length + ' >>\nstream\n' + content + '\nendstream');
        });
        var parts = [encoder.encode('%PDF-1.4\n')], offsets = [0], byteLength = parts[0].length;
        bodies.forEach(function (body, index) {
            offsets.push(byteLength);
            var bytes = typeof body === 'string' ? encoder.encode(body) : body;
            var objectParts = [encoder.encode((index + 1) + ' 0 obj\n'), bytes, encoder.encode('\nendobj\n')];
            parts = parts.concat(objectParts);
            byteLength += objectParts.reduce(function (total, part) { return total + part.length; }, 0);
        });
        var xref = byteLength;
        var xrefText = 'xref\n0 ' + (bodies.length + 1) + '\n0000000000 65535 f \n';
        offsets.slice(1).forEach(function (offset) { xrefText += String(offset).padStart(10, '0') + ' 00000 n \n'; });
        xrefText += 'trailer\n<< /Size ' + (bodies.length + 1) + ' /Root 1 0 R >>\nstartxref\n' + xref + '\n%%EOF';
        parts.push(encoder.encode(xrefText));
        return concatBytes(parts);
    }

    function createHybridPdf(nativeLines, jpegBytes, width, height, overlayLines) {
        var encoder = new TextEncoder();
        var image = jpegBytes instanceof Uint8Array ? jpegBytes : new Uint8Array(jpegBytes || []);
        width = Math.floor(Number(width));
        height = Math.floor(Number(height));
        if (!Array.isArray(nativeLines) || !nativeLines.length || image.length < 4 || width < 1 || height < 1) {
            throw new TypeError('Fixture PDF híbrida sintética inválida.');
        }
        var textContent = nativeLines.map(function (line) {
            var size = Math.max(4, Math.min(72, Number(line.size) || 12));
            var x = Number(line.x) || 72;
            var y = Number(line.y) || 720;
            return 'BT /F1 ' + size + ' Tf ' + x + ' ' + y + ' Td (' + pdfLiteral(line.text) + ') Tj ET';
        }).join('\n');
        var imageContent = 'q ' + width + ' 0 0 ' + height + ' 0 0 cm /Im0 Do Q';
        var rasterOverlay = (overlayLines || []).map(function (line) {
            var size = Math.max(4, Math.min(72, Number(line.size) || 12));
            var x = Number(line.x) || 72;
            var y = Number(line.y) || 720;
            var renderingMode = line.invisible ? '3 Tr ' : '0 Tr ';
            return 'BT /F1 ' + size + ' Tf ' + renderingMode + x + ' ' + y + ' Td (' + pdfLiteral(line.text) + ') Tj ET';
        }).join('\n');
        var rasterPageContent = imageContent + (rasterOverlay ? '\n' + rasterOverlay : '');
        var imageObject = concatBytes([
            encoder.encode('<< /Type /XObject /Subtype /Image /Width ' + width + ' /Height ' + height + ' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ' + image.length + ' >>\nstream\n'),
            image,
            encoder.encode('\nendstream')
        ]);
        var bodies = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R 5 0 R] /Count 2 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> >> /Contents 7 0 R >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' + width + ' ' + height + '] /Resources << /Font << /F1 4 0 R >> /XObject << /Im0 6 0 R >> >> /Contents 8 0 R >>',
            imageObject,
            '<< /Length ' + textContent.length + ' >>\nstream\n' + textContent + '\nendstream',
            '<< /Length ' + rasterPageContent.length + ' >>\nstream\n' + rasterPageContent + '\nendstream'
        ];
        var parts = [encoder.encode('%PDF-1.4\n')];
        var offsets = [0];
        var byteLength = parts[0].length;
        bodies.forEach(function (body, index) {
            offsets.push(byteLength);
            var bytes = typeof body === 'string' ? encodePdfBytes(body) : body;
            var objectParts = [encoder.encode((index + 1) + ' 0 obj\n'), bytes, encoder.encode('\nendobj\n')];
            parts = parts.concat(objectParts);
            byteLength += objectParts.reduce(function (total, part) { return total + part.length; }, 0);
        });
        var xref = byteLength;
        var xrefText = 'xref\n0 ' + (bodies.length + 1) + '\n0000000000 65535 f \n';
        offsets.slice(1).forEach(function (offset) { xrefText += String(offset).padStart(10, '0') + ' 00000 n \n'; });
        xrefText += 'trailer\n<< /Size ' + (bodies.length + 1) + ' /Root 1 0 R >>\nstartxref\n' + xref + '\n%%EOF';
        parts.push(encoder.encode(xrefText));
        return concatBytes(parts);
    }

    function createRasterOverlayPdf(jpegBytes, width, height, nativeLines) {
        var encoder = new TextEncoder();
        var image = jpegBytes instanceof Uint8Array ? jpegBytes : new Uint8Array(jpegBytes || []);
        width = Math.floor(Number(width));
        height = Math.floor(Number(height));
        if (image.length < 4 || width < 1 || height < 1) throw new TypeError('PDF sintético com camada raster inválido.');
        var imageContent = 'q ' + width + ' 0 0 ' + height + ' 0 0 cm /Im0 Do Q';
        var textContent = (nativeLines || []).map(function (line) {
            var size = Math.max(4, Math.min(72, Number(line.size) || 12));
            var x = Number(line.x) || 72;
            var y = Number(line.y) || 720;
            return 'BT /F1 ' + size + ' Tf ' + (line.invisible ? '3 Tr ' : '0 Tr ') + x + ' ' + y + ' Td (' + pdfLiteral(line.text) + ') Tj ET';
        }).join('\n');
        var pageContent = imageContent + (textContent ? '\n' + textContent : '');
        var imageObject = concatBytes([
            encoder.encode('<< /Type /XObject /Subtype /Image /Width ' + width + ' /Height ' + height + ' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ' + image.length + ' >>\nstream\n'),
            image,
            encoder.encode('\nendstream')
        ]);
        var bodies = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' + width + ' ' + height + '] /Resources << /Font << /F1 4 0 R >> /XObject << /Im0 5 0 R >> >> /Contents 6 0 R >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            imageObject,
            '<< /Length ' + pageContent.length + ' >>\nstream\n' + pageContent + '\nendstream'
        ];
        var parts = [encoder.encode('%PDF-1.4\n')];
        var offsets = [0];
        var byteLength = parts[0].length;
        bodies.forEach(function (body, index) {
            offsets.push(byteLength);
            var bytes = typeof body === 'string' ? encodePdfBytes(body) : body;
            var objectParts = [encoder.encode((index + 1) + ' 0 obj\n'), bytes, encoder.encode('\nendobj\n')];
            parts = parts.concat(objectParts);
            byteLength += objectParts.reduce(function (total, part) { return total + part.length; }, 0);
        });
        var xref = byteLength;
        var xrefText = 'xref\n0 ' + (bodies.length + 1) + '\n0000000000 65535 f \n';
        offsets.slice(1).forEach(function (offset) { xrefText += String(offset).padStart(10, '0') + ' 00000 n \n'; });
        xrefText += 'trailer\n<< /Size ' + (bodies.length + 1) + ' /Root 1 0 R >>\nstartxref\n' + xref + '\n%%EOF';
        parts.push(encoder.encode(xrefText));
        return concatBytes(parts);
    }

    // JPEG 1x1 sintético válido (estrutura do PDF; o OCR real usa canvas no smoke de navegador).
    function createMinimalJpegBytes() {
        return Uint8Array.from([
            0xff, 0xd8, 0xff, 0xe0, 0x00, 0x10, 0x4a, 0x46, 0x49, 0x46, 0x00, 0x01, 0x01, 0x00, 0x00, 0x01,
            0x00, 0x01, 0x00, 0x00, 0xff, 0xdb, 0x00, 0x43, 0x00, 0x08, 0x06, 0x06, 0x07, 0x06, 0x05, 0x08,
            0x07, 0x07, 0x07, 0x09, 0x09, 0x08, 0x0a, 0x0c, 0x14, 0x0d, 0x0c, 0x0b, 0x0b, 0x0c, 0x19, 0x12,
            0x13, 0x0f, 0x14, 0x1d, 0x1a, 0x1f, 0x1e, 0x1d, 0x1a, 0x1c, 0x1c, 0x20, 0x24, 0x2e, 0x27, 0x20,
            0x22, 0x2c, 0x23, 0x1c, 0x1c, 0x28, 0x37, 0x29, 0x2c, 0x30, 0x31, 0x34, 0x34, 0x34, 0x1f, 0x27,
            0x39, 0x3d, 0x38, 0x32, 0x3c, 0x2e, 0x33, 0x34, 0x32, 0xff, 0xc0, 0x00, 0x0b, 0x08, 0x00, 0x01,
            0x00, 0x01, 0x01, 0x01, 0x11, 0x00, 0xff, 0xc4, 0x00, 0x14, 0x00, 0x01, 0x00, 0x00, 0x00, 0x00,
            0x00, 0x00, 0x00, 0x00, 0x00, 0x00, 0x00, 0x00, 0x00, 0x00, 0x00, 0x03, 0xff, 0xc4, 0x00, 0x14,
            0x10, 0x01, 0x00, 0x00, 0x00, 0x00, 0x00, 0x00, 0x00, 0x00, 0x00, 0x00, 0x00, 0x00, 0x00, 0x00,
            0x00, 0x00, 0xff, 0xda, 0x00, 0x08, 0x01, 0x01, 0x00, 0x00, 0x3f, 0x00, 0x37, 0xff, 0xd9
        ]);
    }

    function createCorpus() {
        var hearingJpeg = createMinimalJpegBytes();
        var rasterFooterHybrid = createRasterOverlayPdf(hearingJpeg, 1100, 260, [
            { text: 'RODAPE FICTICIO - PAGINA 1', x: 50, y: 14, size: 18 }
        ]);
        var staleOcrTimeConflict = createRasterOverlayPdf(hearingJpeg, 1100, 260, [
            { text: 'AUDIENCIA FICTICIA 2026 DATA 18/12/2026 HORARIO 14h00', x: 24, y: 220, size: 18, invisible: true }
        ]);
        return {
            groundTruth: {
                nativeMultipage: [
                    'FICHA FICTICIA 2026 PROCESSO FICTÍCIO 0000000-00.2026.8.05.0001 Ação no órgão público da Bahia',
                    'PAGINA ROTACIONADA TEXTO DE TESTE',
                    'ITEM QTD VALOR SERVICO FICTICIO 2 R$ 100,00 CARIMBO FICTICIO ASSINATURA FICTICIA'
                ],
                scannedJpeg: 'FICHA FICTICIA 2026 Ação pública',
                scannedTable: 'ITEM QTD VALOR SERVICO A 2 R$ 100,00 SERVICO B 3 R$ 200,00',
                scannedTableMatrix: [['ITEM', 'QTD', 'VALOR'], ['SERVICO A', '2', 'R$ 100,00'], ['SERVICO B', '3', 'R$ 200,00']],
                criticalFields: { process: '0000000-00.2026.8.05.0001', amount: 'R$ 100,00' },
                scannedTableFields: { firstItem: 'SERVICO A', firstQuantity: '2', firstAmount: 'R$ 100,00', secondItem: 'SERVICO B', secondQuantity: '3', secondAmount: 'R$ 200,00' },
                multirowTable: 'ITEM QTD VALOR SERVICO A 2 R$ 100,00 SERVICO B 3 R$ 200,00',
                multirowTableFields: { firstQuantity: '2', secondItem: 'SERVICO B', secondAmount: 'R$ 200,00' },
                rasterFooterHybrid: {
                    pageNumber: 1,
                    date: '18/12/2026',
                    time: '14h30',
                    footer: 'RODAPE FICTICIO - PAGINA 1',
                    footerOccurrences: 1,
                    body: ['AUDIENCIA FICTICIA 2026', 'DATA 18/12/2026', 'HORARIO 14h30'],
                    selectedEngine: 'tesseract.js',
                    nativeEngine: 'pdf.js'
                },
                staleOcrTimeConflict: {
                    pageNumber: 1,
                    visibleTime: '14h30',
                    staleNativeTime: '14h00',
                    date: '18/12/2026',
                    confirmedTime: null,
                    engines: ['pdf.js', 'tesseract.js'],
                    occurrenceCode: 'critical-field-divergence:time'
                }
            },
            nativeMultipage: createTextPdf([
                { lines: [
                    { text: 'FICHA FICTICIA 2026', x: 72, y: 730 },
                    { text: 'PROCESSO FICTÍCIO 0000000-00.2026.8.05.0001', x: 72, y: 700 },
                    { text: 'Ação no órgão público da Bahia', x: 72, y: 670 }
                ] },
                { rotate: 90, lines: [
                    { text: 'PAGINA ROTACIONADA', x: 72, y: 730 },
                    { text: 'TEXTO DE TESTE', x: 72, y: 700 }
                ] },
                { lines: [
                    { text: 'ITEM', x: 72, y: 730 }, { text: 'QTD', x: 260, y: 730 }, { text: 'VALOR', x: 440, y: 730 },
                    { text: 'SERVICO FICTICIO', x: 72, y: 700 }, { text: '2', x: 260, y: 700 }, { text: 'R$ 100,00', x: 440, y: 700 },
                    { text: 'CARIMBO FICTICIO', x: 72, y: 640 },
                    { text: 'ASSINATURA FICTICIA', x: 72, y: 600 }
                ] }
            ]),
            twoColumns: createTextPdf([{ lines: [
                { text: 'COLUNA A LINHA 1', x: 50, y: 720 }, { text: 'COLUNA B LINHA 1', x: 360, y: 720 },
                { text: 'COLUNA A LINHA 2', x: 50, y: 680 }, { text: 'COLUNA B LINHA 2', x: 360, y: 680 },
                { text: 'SUBTITULO CENTRAL', x: 80, y: 640, size: 16 }
            ] }]),
            threeColumns: createTextPdf([{ lines: [
                { text: 'A1', x: 40, y: 720 }, { text: 'B1', x: 240, y: 720 }, { text: 'C1', x: 440, y: 720 },
                { text: 'A2', x: 40, y: 680 }, { text: 'B2', x: 240, y: 680 }, { text: 'C2', x: 440, y: 680 }
            ] }]),
            multirowTable: createTextPdf([{ lines: [
                { text: 'ITEM', x: 72, y: 730 }, { text: 'QTD', x: 260, y: 730 }, { text: 'VALOR', x: 440, y: 730 },
                { text: 'SERVICO A', x: 72, y: 700 }, { text: '2', x: 260, y: 700 }, { text: 'R$ 100,00', x: 440, y: 700 },
                { text: 'SERVICO B', x: 72, y: 670 }, { text: '3', x: 260, y: 670 }, { text: 'R$ 200,00', x: 440, y: 670 },
                { text: 'CARIMBO FICTICIO', x: 72, y: 630 }
            ] }]),
            rasterFooterHybrid: rasterFooterHybrid,
            staleOcrTimeConflict: staleOcrTimeConflict,
            corrupt: createCorruptPdf(),
            truncated: createTruncatedPdf(),
            overLimit: createTextPdf(Array.from({ length: 501 }, function () { return { lines: [] }; }))
        };
    }

    return { createTextPdf: createTextPdf, createAnnotatedPdf: createAnnotatedPdf, createCorruptPdf: createCorruptPdf, createTruncatedPdf: createTruncatedPdf, createJpegImagePdf: createJpegImagePdf, createJpegPagesPdf: createJpegPagesPdf, createHybridPdf: createHybridPdf, createRasterOverlayPdf: createRasterOverlayPdf, createMinimalJpegBytes: createMinimalJpegBytes, createCorpus: createCorpus };
}));
