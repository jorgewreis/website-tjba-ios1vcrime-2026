(function (root, factory) {
    'use strict';
    var api = factory();
    if (root) root.PdfIntelligenceLegalBenchmark = api;
    if (typeof module === 'object' && module.exports) module.exports = api;
}(typeof globalThis !== 'undefined' ? globalThis : this, function () {
    'use strict';

    // Dados integralmente fictícios. Um mesmo conjunto aparece em mais de uma
    // condição visual; as amostras não são representativas de acervos reais.
    var first = { processo: '0001234-56.2026.8.05.0103', reu: 'JOÃO DA SILVA FICTÍCIO', vitima: 'MARIA DA CONCEIÇÃO FICTÍCIA', data: '18/12/2026', valor: 'R$ 1.250,90' };
    var second = { processo: '0019876-12.2025.8.05.0103', reu: 'JOSÉ LÚCIO FICTÍCIO', vitima: 'ANA LÍVIA FICTÍCIA', data: '03/02/2025', valor: 'R$ 8.430,75' };
    var third = { processo: '0024680-98.2024.8.05.0103', reu: "MARÇAL D'ÁVILA FICTÍCIO", vitima: 'LÍGIA GONÇALVES FICTÍCIA', data: '28/11/2024', valor: 'R$ 14.075,60' };
    var cases = [
        { name: 'limpo', width: 1800, height: 700, size: 43, fg: 25, bg: 255, quality: 0.95, fields: first },
        { name: 'medio', width: 1100, height: 440, size: 26, fg: 30, bg: 255, quality: 0.75, fields: first },
        { name: 'baixa_resolucao', width: 800, height: 320, size: 18, fg: 30, bg: 255, quality: 0.42, fields: first },
        { name: 'baixo_contraste', width: 1100, height: 440, size: 26, fg: 145, bg: 225, quality: 0.50, fields: first },
        { name: 'pequeno_baixo_contraste', width: 800, height: 320, size: 18, fg: 145, bg: 225, quality: 0.35, fields: first },
        { name: 'nomes_2_limpo', width: 1800, height: 700, size: 43, fg: 25, bg: 255, quality: 0.95, fields: second },
        { name: 'nomes_2_degradado', width: 800, height: 320, size: 18, fg: 145, bg: 225, quality: 0.35, fields: second },
        { name: 'nomes_3_limpo', width: 1800, height: 700, size: 43, fg: 25, bg: 255, quality: 0.95, fields: third },
        { name: 'nomes_3_degradado', width: 800, height: 320, size: 18, fg: 145, bg: 225, quality: 0.35, fields: third }
    ];

    // Avaliação estrita apenas do corpus fictício com rótulos conhecidos.
    // Ausência de linha reconhecível ou mais de um candidato não prova erro
    // do valor: a estrutura retornada pelo OCR pode não manter linhas.
    function evaluateLabeledFields(expected, blockTexts) {
        var aliases = { PROCESSO: 'processo', 'RÉU': 'reu', REU: 'reu', 'VÍTIMA': 'vitima', VITIMA: 'vitima', DATA: 'data', VALOR: 'valor' };
        var candidates = {};
        Object.keys(expected || {}).forEach(function (key) { candidates[key] = []; });
        (blockTexts || []).forEach(function (text) {
            String(text == null ? '' : text).split(/\r\n|\r|\n/).forEach(function (line) {
                var labels = Array.from(line.matchAll(/(?:^|\s)(PROCESSO|RÉU|REU|VÍTIMA|VITIMA|DATA|VALOR)\s*:/giu));
                if (!labels.length) return;
                var startsWithLabel = /^\s*(?:PROCESSO|RÉU|REU|VÍTIMA|VITIMA|DATA|VALOR)\s*:/iu.test(line);
                labels.forEach(function (match) {
                    var key = aliases[match[1].toLocaleUpperCase('pt-BR')];
                    if (!Object.prototype.hasOwnProperty.call(candidates, key)) return;
                    var value = line.slice(match.index + match[0].length).trim().normalize('NFC');
                    candidates[key].push({ value: value, ambiguous: labels.length !== 1 || !startsWithLabel });
                });
            });
        });
        var statuses = {};
        Object.keys(candidates).forEach(function (key) {
            var entries = candidates[key];
            if (!entries.length) statuses[key] = 'unverifiable';
            else if (entries.length !== 1 || entries[0].ambiguous || !entries[0].value) statuses[key] = 'ambiguous';
            else statuses[key] = entries[0].value === String(expected[key]).trim().normalize('NFC') ? 'match' : 'not-exact';
        });
        return statuses;
    }

    async function run(dependencies) {
        dependencies = dependencies || {};
        var pdfjs = dependencies.pdfjsLib, ocr = dependencies.ocr, fixtures = dependencies.fixtures, metrics = dependencies.metrics;
        if (!pdfjs || typeof pdfjs.getDocument !== 'function' || !ocr || typeof ocr.recognizePage !== 'function' || !fixtures || typeof fixtures.createJpegImagePdf !== 'function' || !metrics || typeof metrics.cer !== 'function' || typeof metrics.wer !== 'function') {
            throw new TypeError('PDF.js, adaptador OCR, fixtures e métricas são obrigatórios para o benchmark sintético.');
        }
        var output = [];
        for (var i = 0; i < cases.length; i += 1) {
            var sample = cases[i];
            var truth = sample.fields;
            var expectedLines = ['PROCESSO: ' + truth.processo, 'RÉU: ' + truth.reu, 'VÍTIMA: ' + truth.vitima, 'DATA: ' + truth.data, 'VALOR: ' + truth.valor];
            var canvas = document.createElement('canvas');
            canvas.width = sample.width; canvas.height = sample.height;
            var context = canvas.getContext('2d');
            if (!context) throw new Error('Canvas indisponível para benchmark sintético.');
            context.fillStyle = 'rgb(' + sample.bg + ',' + sample.bg + ',' + sample.bg + ')';
            context.fillRect(0, 0, sample.width, sample.height);
            context.fillStyle = 'rgb(' + sample.fg + ',' + sample.fg + ',' + sample.fg + ')';
            context.font = sample.size + 'px Arial'; context.textBaseline = 'top';
            expectedLines.forEach(function (line, index) { context.fillText(line, Math.round(sample.width * 0.04), Math.round(sample.height * 0.08 + index * sample.height * 0.17)); });
            var jpeg = Uint8Array.from(atob(canvas.toDataURL('image/jpeg', sample.quality).split(',')[1]), function (character) { return character.charCodeAt(0); });
            var task = pdfjs.getDocument({ data: fixtures.createJpegImagePdf(jpeg, sample.width, sample.height), isEvalSupported: false });
            try {
                var pdf = await task.promise;
                var page = await pdf.getPage(1);
                var start = performance.now();
                var result = await ocr.recognizePage(page, 1, { scale: 2 });
                var elapsed = performance.now() - start;
                var actual = result.blocks.map(function (block) { return block.text; }).join(' ').normalize('NFC');
                var expected = expectedLines.join(' ').normalize('NFC');
                var exactFields = {};
                Object.keys(truth).forEach(function (key) { exactFields[key] = actual.includes(truth[key].normalize('NFC')); });
                var labeledFields = evaluateLabeledFields(truth, result.blocks.map(function (block) { return block.text; }));
                // exactFields é mantido como alias legado de mera presença de substring.
                output.push({ name: sample.name, cer: metrics.cer(expected, actual), wer: metrics.wer(expected, actual), exactFields: exactFields, legacyContainsFields: exactFields, labeledFields: labeledFields, elapsedMs: Math.round(elapsed), text: actual, warningCodes: result.occurrences.map(function (occurrence) { return occurrence.code; }) });
            } finally {
                await task.destroy();
                canvas.width = 0; canvas.height = 0;
            }
        }
        return output;
    }

    return { run: run, evaluateLabeledFields: evaluateLabeledFields };
}));
