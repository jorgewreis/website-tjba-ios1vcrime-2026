(function (root, factory) {
    'use strict';
    var api = factory();
    if (root) root.PdfIntelligenceModelComparison = api;
    if (typeof module === 'object' && module.exports) module.exports = api;
}(typeof globalThis !== 'undefined' ? globalThis : this, function () {
    'use strict';

    // Nomes e identificadores gerados exclusivamente para este experimento.
    var records = [
        { processo: '1234567-89.2022.8.05.0999', reu: 'ÁLVARO DANTAS FICTÍCIO', vitima: 'MÁRCIA RIBEIRO FICTÍCIA', data: '06/04/2022', valor: 'R$ 1.018,05' },
        { processo: '2345678-90.2023.8.05.0998', reu: 'BÁRBARA D\u0027ÁVILA FICTÍCIA', vitima: 'LÚCIO GONÇALVES FICTÍCIO', data: '19/09/2023', valor: 'R$ 14.200,80' },
        { processo: '3456789-01.2024.8.05.0997', reu: 'RODRIGO MENEZES FICTÍCIO', vitima: 'JOANA CONCEIÇÃO FICTÍCIA', data: '28/11/2024', valor: 'R$ 987,64' },
        { processo: '4567890-12.2025.8.05.0996', reu: 'SÔNIA ALBUQUERQUE FICTÍCIA', vitima: 'CAIO JOSÉ FICTÍCIO', data: '13/08/2025', valor: 'R$ 23.456,78' }
    ];
    var styles = [
        { id: 'limpo', width: 1600, height: 640, size: 38, fg: 20, bg: 255, quality: 0.95, angle: 0 },
        { id: 'baixa_resolucao', width: 800, height: 320, size: 18, fg: 30, bg: 255, quality: 0.4, angle: 0 },
        { id: 'baixo_contraste', width: 1000, height: 400, size: 23, fg: 150, bg: 225, quality: 0.5, angle: 0 },
        { id: 'inclinacao', width: 1250, height: 500, size: 29, fg: 45, bg: 250, quality: 0.6, angle: -0.02618 }
    ];

    function cases() {
        return records.flatMap(function (fields, index) {
            return styles.map(function (style) { return { name: 'registro_' + (index + 1) + '_' + style.id, fields: fields, style: style }; });
        });
    }

    async function run(dependencies) {
        var pdfjs = dependencies.pdfjsLib, ocr = dependencies.ocr, fixtures = dependencies.fixtures;
        var metrics = dependencies.metrics, evaluator = dependencies.evaluator;
        if (!pdfjs || !ocr || !fixtures || !metrics || typeof evaluator !== 'function') throw new TypeError('Dependências do benchmark indisponíveis.');
        var results = [];
        for (var sample of cases()) {
            var style = sample.style, expected = sample.fields;
            var lines = ['PROCESSO: ' + expected.processo, 'RÉU: ' + expected.reu, 'VÍTIMA: ' + expected.vitima, 'DATA: ' + expected.data, 'VALOR: ' + expected.valor];
            var canvas = document.createElement('canvas'); canvas.width = style.width; canvas.height = style.height;
            var context = canvas.getContext('2d');
            context.fillStyle = 'rgb(' + style.bg + ',' + style.bg + ',' + style.bg + ')'; context.fillRect(0, 0, canvas.width, canvas.height);
            context.fillStyle = 'rgb(' + style.fg + ',' + style.fg + ',' + style.fg + ')'; context.font = style.size + 'px Arial'; context.textBaseline = 'top';
            context.translate(style.width * 0.04, style.height * 0.12); context.rotate(style.angle);
            lines.forEach(function (line, i) { context.fillText(line, 0, i * style.height * 0.16); });
            var jpeg = Uint8Array.from(atob(canvas.toDataURL('image/jpeg', style.quality).split(',')[1]), function (c) { return c.charCodeAt(0); });
            var task = pdfjs.getDocument({ data: fixtures.createJpegImagePdf(jpeg, style.width, style.height), isEvalSupported: false });
            try {
                var pdf = await task.promise, page = await pdf.getPage(1), started = performance.now();
                var result = await ocr.recognizePage(page, 1, { scale: 2 });
                var elapsed = performance.now() - started;
                var texts = result.blocks.map(function (block) { return block.text; });
                var actual = texts.join(' ').normalize('NFC');
                results.push({ name: sample.name, condition: style.id, elapsedMs: Math.round(elapsed), cer: metrics.cer(lines.join(' ').normalize('NFC'), actual), wer: metrics.wer(lines.join(' ').normalize('NFC'), actual), fields: evaluator(expected, texts), text: actual, warnings: result.occurrences.map(function (item) { return item.code; }) });
            } finally { await task.destroy(); canvas.width = 0; canvas.height = 0; }
        }
        return results;
    }
    return { cases: cases, run: run };
}));
