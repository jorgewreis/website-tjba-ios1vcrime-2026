(function (root, factory) {
    'use strict';
    var api = factory();
    if (typeof module === 'object' && module.exports) module.exports = api;
    if (root) root.PdfIntelligenceActionFixture = api;
}(typeof globalThis !== 'undefined' ? globalThis : this, function () {
    'use strict';
    var action = 'app.alert("PDFI_ACTION_CANARY")';
    function literal(value) { return value.replace(/[\\()]/g, '\\$&'); }
    function createActionPdf() {
        var content = 'BT /F1 12 Tf 72 720 Td (DOCUMENTO FICTICIO COM ACAO PDF) Tj ET';
        var bodies = [
            '<< /Type /Catalog /Pages 2 0 R /OpenAction 6 0 R >>',
            '<< /Type /Pages /Kids [4 0 R] /Count 1 >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 3 0 R >> >> /Contents 5 0 R >>',
            '<< /Length ' + content.length + ' >>\nstream\n' + content + '\nendstream',
            '<< /S /JavaScript /JS (' + literal(action) + ') >>'
        ];
        var source = '%PDF-1.4\n', offsets = [0];
        bodies.forEach(function (body, index) { offsets.push(source.length); source += (index + 1) + ' 0 obj\n' + body + '\nendobj\n'; });
        var xref = source.length;
        source += 'xref\n0 ' + offsets.length + '\n0000000000 65535 f \n';
        offsets.slice(1).forEach(function (offset) { source += String(offset).padStart(10, '0') + ' 00000 n \n'; });
        source += 'trailer\n<< /Size ' + offsets.length + ' /Root 1 0 R >>\nstartxref\n' + xref + '\n%%EOF';
        return Uint8Array.from(source, function (character) { return character.charCodeAt(0); });
    }
    return { action: action, createActionPdf: createActionPdf };
}));
