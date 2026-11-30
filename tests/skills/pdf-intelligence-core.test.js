'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const core = require('../../public/assets/js/modules/skills/pdf-intelligence-core.js');
const tesseractAdapter = require('../../public/assets/js/modules/skills/pdf-intelligence-tesseract.js');
const pdfJsAdapter = require('../../public/assets/js/modules/skills/pdf-intelligence-pdfjs.js');
const oxrAdapter = require('../../public/assets/js/modules/skills/pdf-intelligence-oxr.js');
const pipeline = require('../../public/assets/js/modules/skills/pdf-intelligence-pipeline.js');
const pdfFixtures = require('./pdf-intelligence-fixtures.js');
const metrics = require('./pdf-intelligence-metrics.js');

test('PDF.js calcula coordenadas com convertToViewportPoint quando a API não expõe convertToViewportRectangle', () => {
    const coordinates = pdfJsAdapter.itemBounds({
        width: 30,
        height: 10,
        transform: [1, 0, 0, 10, 10, 20]
    }, {
        width: 1000,
        height: 1000,
        convertToViewportPoint(x, y) { return [1000 - y, x]; }
    });
    assert.deepEqual(coordinates, { x: 0.97, y: 0.01, width: 0.01, height: 0.03 });
});

test('falhas exibidas ao usuário são classificadas sem propagar mensagem ou conteúdo do erro', () => {
    const invalid = core.describeProcessingFailure(Object.assign(new Error('trecho sigiloso do documento'), { name: 'InvalidPDFException' }));
    const missingEngine = core.describeProcessingFailure(Object.assign(new Error('falha interna'), { code: 'PDF_ENGINE_UNAVAILABLE' }));
    const unknown = core.describeProcessingFailure(new Error('nome de parte, processo e texto extraído'));

    assert.deepEqual(invalid, {
        code: 'PDF_INVALID',
        message: 'O arquivo não pôde ser lido como um PDF válido. Confira se ele não está corrompido.'
    });
    assert.equal(missingEngine.code, 'PDF_ENGINE_UNAVAILABLE');
    assert.match(missingEngine.message, /PDF.js local não carregou/);
    assert.equal(unknown.code, 'PDF_PROCESSING_FAILED');
    for (const result of [invalid, missingEngine, unknown]) {
        assert.doesNotMatch(JSON.stringify(result), /sigiloso|parte|processo|texto extraído/);
    }
});

test('pipeline híbrido mantém página nativa e chama OCR somente para página sem texto', async () => {
    const calls = [];
    const dependencies = {
        core,
        pdfjs: {
            async extractNativePage(_page, pageNumber) {
                return core.createPageResult({
                    pageNumber,
                    engine: 'pdf.js',
                    blocks: pageNumber === 1 ? [{ text: 'Despacho fictício com texto nativo suficiente para classificação.' }] : []
                });
            }
        },
        ocr: {
            async recognizePage(_page, pageNumber) {
                calls.push(pageNumber);
                return core.createPageResult({ pageNumber, engine: 'tesseract.js', blocks: [{ text: 'CERTIDAO FICTICIA 2026' }] });
            }
        }
    };

    const native = await pipeline.extractPage({}, 1, 'hybrid', dependencies);
    const scanned = await pipeline.extractPage({}, 2, 'hybrid', dependencies);
    assert.equal(native.engine, 'pdf.js');
    assert.equal(scanned.engine, 'tesseract.js');
    assert.deepEqual(calls, [2]);
    assert.equal(scanned.alternatives[0].engine, 'pdf.js');
});

test('pipeline híbrido documenta fallback nativo quando OCR falha sem cancelamento', async () => {
    const result = await pipeline.extractPage({}, 1, 'hybrid', {
        core,
        pdfjs: { async extractNativePage() { return core.createPageResult({ pageNumber: 1, engine: 'pdf.js', blocks: [{ text: 'Texto nativo curto' }] }); } },
        ocr: { async recognizePage() { throw new Error('erro interno sem conteúdo'); } }
    });
    assert.equal(result.engine, 'pdf.js');
    assert.ok(result.occurrences.some(item => item.code === 'ocr-failed-native-fallback'));
    assert.doesNotMatch(JSON.stringify(result), /erro interno sem conteúdo/);
});

test('cancelamento durante classificação raster não retorna página concluída nem inicia OCR', async () => {
    for (const rejectClassification of [false, true]) {
        const controller = new AbortController();
        let ocrCalled = false;
        const execution = pipeline.extractPage({}, 1, 'hybrid', {
            core,
            signal: controller.signal,
            pdfjs: {
                async extractNativePage() { return core.createPageResult({ pageNumber: 1, engine: 'pdf.js', blocks: [{ text: 'Texto fictício nativo suficiente para seleção da página.' }] }); },
                async hasRasterImages() {
                    controller.abort();
                    if (rejectClassification) throw new Error('classificação interrompida');
                    return false;
                }
            },
            ocr: { async recognizePage() { ocrCalled = true; } }
        });
        await assert.rejects(execution, { name: 'AbortError' });
        assert.equal(ocrCalled, false);
    }
});

test('pipeline híbrido preserva rodapé nativo fora da área reconhecida e não duplica texto sobreposto', async () => {
    const native = core.createPageResult({ pageNumber: 1, engine: 'pdf.js', blocks: [
        { text: 'RODAPE FICTICIO PAGINA 1', coordinates: { x: 0.1, y: 0.9, width: 0.3, height: 0.03 } }
    ] });
    const result = await pipeline.extractPage({}, 1, 'hybrid', {
        core,
        pdfjs: { async extractNativePage() { return native; }, async hasRasterImages() { return true; } },
        ocr: { async recognizePage() { return core.createPageResult({ pageNumber: 1, engine: 'tesseract.js', blocks: [
            { text: 'CORPO DIGITALIZADO', coordinates: { x: 0.1, y: 0.1, width: 0.4, height: 0.04 } }
        ] }); } }
    });
    assert.deepEqual(result.blocks.map(block => block.text), ['CORPO DIGITALIZADO', 'RODAPE FICTICIO PAGINA 1']);
    assert.ok(result.occurrences.some(item => item.code === 'native-text-preserved-alongside-ocr'));
    assert.equal(result.occurrences.find(item => item.code === 'native-text-preserved-alongside-ocr').relatedBlockId, null);

    const overlappedNative = core.createPageResult({ pageNumber: 1, engine: 'pdf.js', blocks: [
        { text: 'HORARIO 14h00', coordinates: { x: 0.2, y: 0.5, width: 0.3, height: 0.05 } }
    ] });
    const conflict = await pipeline.extractPage({}, 1, 'hybrid', {
        core,
        pdfjs: { async extractNativePage() { return overlappedNative; }, async hasRasterImages() { return true; } },
        ocr: { async recognizePage() { return core.createPageResult({ pageNumber: 1, engine: 'tesseract.js', blocks: [
            { text: 'HORARIO 14h30', coordinates: { x: 0.2, y: 0.5, width: 0.3, height: 0.05 } }
        ] }); } }
    });
    assert.deepEqual(conflict.blocks.map(block => block.text), ['HORARIO 14h30', 'HORARIO 14h00']);
    assert.ok(conflict.occurrences.some(item => item.code === 'critical-field-divergence:time' && item.candidates.length === 2));
});

test('pipeline preserva número processual nativo omitido pelo OCR na mesma região', async () => {
    const coordinates = { x: 0.1, y: 0.1, width: 0.6, height: 0.05 };
    const nativeText = 'PROCESSO 0001234-56.2026.8.05.0001';
    const result = await pipeline.extractPage({}, 1, 'hybrid', {
        core,
        pdfjs: { async extractNativePage() { return core.createPageResult({ pageNumber: 1, engine: 'pdf.js', blocks: [{ text: nativeText, coordinates }] }); }, async hasRasterImages() { return true; } },
        ocr: { async recognizePage() { return core.createPageResult({ pageNumber: 1, engine: 'tesseract.js', blocks: [{ text: 'PROCESSO', coordinates }] }); } }
    });
    assert.ok(result.blocks.some(block => block.text === nativeText));
    assert.ok(result.blocks.some(block => block.text === 'PROCESSO'));
    assert.ok(result.occurrences.some(item => item.code === 'native-text-preserved-alongside-ocr'));
    const markdown = core.normalizeMarkdown({ title: 'Documento fictício', pages: [result] });
    assert.ok(markdown.includes(nativeText));
    assert.ok(markdown.includes('PROCESSO'));
    assert.match(markdown, /\[Leitura PDF\.js na mesma região de uma leitura OCR;/);
    assert.match(markdown, /\[Leitura OCR na mesma região de uma leitura PDF\.js;/);
    const occurrence = result.occurrences.find(item => item.code === 'native-text-preserved-alongside-ocr');
    assert.equal(occurrence.relatedBlockId, result.blocks.find(block => block.engine === 'tesseract.js').id);
    assert.equal(JSON.parse(JSON.stringify(result)).occurrences.find(item => item.code === 'native-text-preserved-alongside-ocr').relatedBlockId, occurrence.relatedBlockId);
    const withoutLink = JSON.parse(JSON.stringify(result));
    withoutLink.occurrences.find(item => item.code === 'native-text-preserved-alongside-ocr').relatedBlockId = null;
    assert.equal(core.measurePageUsage(result).records, core.measurePageUsage(withoutLink).records + 1);
    withoutLink.occurrences.find(item => item.code === 'native-text-preserved-alongside-ocr').relatedBlockId = 'inexistente';
    assert.doesNotMatch(core.normalizeMarkdown({ title: 'Documento', pages: [withoutLink] }), /Leitura OCR na mesma região/);
    assert.equal(new Set(result.blocks.map(block => block.id)).size, result.blocks.length);
});

test('híbrido preserva nome nativo que é prefixo de palavra OCR, sem duplicar correspondência inteira', async () => {
    const coordinates = { x: 0.1, y: 0.1, width: 0.6, height: 0.05 };
    async function run(nativeText, ocrText) {
        return pipeline.extractPage({}, 1, 'hybrid', {
            core,
            pdfjs: { async extractNativePage() { return core.createPageResult({ pageNumber: 1, engine: 'pdf.js', blocks: [{ text: nativeText, coordinates }] }); }, async hasRasterImages() { return true; } },
            ocr: { async recognizePage() { return core.createPageResult({ pageNumber: 1, engine: 'tesseract.js', blocks: [{ text: ocrText, coordinates }] }); } }
        });
    }
    const conflict = await run('JOAO DA SILVA', 'JOAO DA SILVANO');
    assert.deepEqual(conflict.blocks.map(block => block.text), ['JOAO DA SILVANO', 'JOAO DA SILVA']);
    assert.ok(conflict.occurrences.some(item => item.code === 'native-text-preserved-alongside-ocr'));
    const markdown = core.normalizeMarkdown({ pages: [conflict] });
    assert.match(markdown, /JOAO DA SILVA/);
    assert.match(markdown, /JOAO DA SILVANO/);
    const included = await run('RODAPÉ', 'ASSINADO RODAPÉ FICTÍCIO');
    assert.deepEqual(included.blocks.map(block => block.text), ['ASSINADO RODAPÉ FICTÍCIO']);
    const accented = await run('ANA', 'ÂNANA');
    assert.equal(accented.blocks.length, 2);
    const surname = await run('JOAO DA SILVA', 'JOAO DA SILVA-JUNIOR');
    assert.equal(surname.blocks.length, 2);
    const identifier = await run('VALOR 100,00', 'VALOR 100,00.1');
    assert.equal(identifier.blocks.length, 2);
});

test('pipeline não deduplica textos iguais em regiões distintas ou sem coordenadas', async () => {
    for (const coordinates of [{ x: 0.1, y: 0.8, width: 0.5, height: 0.05 }, null]) {
        const result = await pipeline.extractPage({}, 1, 'hybrid', {
            core,
            pdfjs: { async extractNativePage() { return core.createPageResult({ pageNumber: 1, engine: 'pdf.js', blocks: [{ text: 'PROCESSO FICTICIO', coordinates }] }); }, async hasRasterImages() { return true; } },
            ocr: { async recognizePage() { return core.createPageResult({ pageNumber: 1, engine: 'tesseract.js', blocks: [{ text: 'PROCESSO FICTICIO', coordinates: { x: 0.1, y: 0.1, width: 0.5, height: 0.05 } }] }); } }
        });
        assert.equal(result.blocks.length, 2);
        assert.ok(result.occurrences.some(item => item.code === 'native-text-preserved-alongside-ocr'));
    }
});

test('reconciliação grande preserva as leituras e avisa quando limita comparações', async () => {
    const count = 708;
    const blocks = Array.from({ length: count }, (_, i) => ({ text: 'LINHA FICTICIA ' + i, coordinates: { x: 0.1, y: 0.1, width: 0.5, height: 0.05 } }));
    const result = await pipeline.extractPage({}, 1, 'hybrid', {
        core,
        pdfjs: { async extractNativePage() { return core.createPageResult({ pageNumber: 1, engine: 'pdf.js', blocks }); }, async hasRasterImages() { return true; } },
        ocr: { async recognizePage() { return core.createPageResult({ pageNumber: 1, engine: 'tesseract.js', blocks }); } }
    });
    assert.equal(result.blocks.length, count * 2);
    assert.ok(result.occurrences.some(item => item.code === 'reconciliation-comparison-limit'));
    assert.ok(result.occurrences.filter(item => item.code === 'native-text-preserved-alongside-ocr').every(item => item.relatedBlockId === null));
    assert.equal(core.validateMarkdown(core.normalizeMarkdown({ title: 'Documento', pages: [result] })).valid, true);
});

test('classifica texto nativo e página que deve ser candidata a OCR', () => {
    assert.equal(core.classifyPage({ pageNumber: 1, text: 'Decisão judicial com conteúdo nativo suficiente para leitura.' }).route, 'native-text');
    const result = core.classifyPage({ pageNumber: 2, text: ' ' });
    assert.equal(result.route, 'ocr-candidate');
    assert.equal(result.reason, 'insufficient-native-text');
    const mixed = core.classifyPage({ pageNumber: 3, text: 'Texto selecionável extenso que poderia esconder camada OCR incorreta.', hasRasterContent: true });
    assert.equal(mixed.route, 'ocr-candidate');
    assert.equal(mixed.reason, 'raster-content-present');
});

test('normaliza contrato e descarta coordenadas e confiança inválidas', () => {
    const result = core.createPageResult({
        pageNumber: 1,
        engine: 'pdfjs',
        blocks: [{ type: 'text', text: 'Conteúdo', coordinates: { x: 0.9, y: 0.1, width: 0.2, height: 0.2 }, confidence: 1.5 }]
    });
    assert.equal(result.blocks[0].pageNumber, 1);
    assert.equal(result.blocks[0].engine, 'pdfjs');
    assert.equal(result.blocks[0].coordinates, null);
    assert.equal(result.blocks[0].confidence, null);
});

test('mantém as saídas dos motores e registra divergência em identificador processual', () => {
    const merged = core.mergePageResults([
        { pageNumber: 1, engine: 'pdfjs', blocks: [{ order: 0, text: 'Processo 0001234-56.2026.8.05.0001' }] },
        { pageNumber: 1, engine: 'tesseract', blocks: [{ order: 0, text: 'Processo 0001234-56.2026.8.05.0002' }] }
    ]);
    assert.equal(merged.pages.length, 2);
    assert.ok(merged.occurrences.some(item => item.code === 'critical-field-divergence:process-number'));
    assert.match(merged.occurrences[0].message, /confira a página original/);
});

test('sinaliza leituras diferentes de horas com dois-pontos e datas sem zeros iniciais', () => {
    for (const [type, first, second] of [
        ['time', 'Audiência 14:30', 'Audiência 14:00'],
        ['time', 'Audiência 9:05', 'Audiência 9:15'],
        ['date', 'Data 1/2/2026', 'Data 1/3/2026']
    ]) {
        const page = core.reconcilePageResults([
            { pageNumber: 1, engine: 'pdf.js', blocks: [{ text: first }] },
            { pageNumber: 1, engine: 'tesseract.js', blocks: [{ text: second }] }
        ], 'tesseract.js');
        const warning = page.occurrences.find(item => item.code === 'critical-field-divergence:' + type);
        assert.ok(warning, type);
        assert.deepEqual(warning.candidates.map(item => item.values.length), [1, 1]);
        assert.ok(warning.candidates[0].values[0] !== warning.candidates[1].values[0]);
        const markdown = core.normalizeMarkdown({ pages: [page] });
        assert.ok(markdown.includes(warning.candidates[0].values[0]));
        assert.ok(markdown.includes(warning.candidates[1].values[0]));
    }
});

test('campos críticos idênticos não geram divergência por novo formato', () => {
    for (const text of ['Audiência às 14:30', 'Data 1/2/2026']) {
        const merged = core.mergePageResults(['pdf.js', 'tesseract.js'].map(engine => ({ pageNumber: 1, engine, blocks: [{ text }] })));
        assert.equal(merged.occurrences.some(item => item.code.startsWith('critical-field-divergence:')), false);
    }
});

test('gera Markdown paginado e sinaliza páginas sem conteúdo sem completar texto', () => {
    const markdown = core.normalizeMarkdown({
        title: 'Autos fictícios',
        pages: [
            { pageNumber: 2, blocks: [] },
            { pageNumber: 1, blocks: [{ order: 0, text: 'Texto preservado.' }] }
        ]
    });
    assert.ok(markdown.indexOf('## Página 1') < markdown.indexOf('## Página 2'));
    assert.match(markdown, /\[Trecho ilegível ou não extraído\./);
    assert.match(markdown, /Texto preservado\./);
    assert.equal((markdown.match(/^# /gm) || []).length, 1);
    assert.deepEqual(core.validateMarkdown(markdown), { valid: true, violations: [] });
});

test('normaliza e valida estrutura Markdown conforme hierarquia e listas canônicas', () => {
    const markdown = core.normalizeMarkdown({ title: 'Peça fictícia', pages: [{ pageNumber: 1, blocks: [
        { order: 0, type: 'heading', text: 'Identificação' },
        { order: 1, type: 'paragraph', text: 'Texto preservado sem interpretação.' },
        { order: 2, type: 'list', text: '* Primeiro item\n+ Segundo item\n7. Terceiro item\n9. Quarto item' },
        { order: 3, type: 'text', text: '5. Quinto item' }
    ] }] });
    assert.match(markdown, /\n\n### Identificação\n\nTexto preservado/);
    assert.match(markdown, /- Primeiro item\n- Segundo item\n7\\\. Terceiro item\n9\\\. Quarto item\n5\\\. Quinto item/);
    assert.deepEqual(core.validateMarkdown(markdown), { valid: true, violations: [] });

    const invalid = core.validateMarkdown('# Título\n\n### Nível pulado\n\n+ Marcador incorreto\n\n3. Lista fora de sequência\n\n\nTexto');
    assert.equal(invalid.valid, false);
    for (const code of ['heading-level-skip', 'unordered-list-marker', 'ordered-list-start', 'multiple-blank-lines']) {
        assert.ok(invalid.violations.some(item => item.code === code), `violação esperada: ${code}`);
    }
});

test('detecta títulos Setext sem classificar linhas horizontais como títulos', () => {
    for (const underline of ['===', '---']) {
        const setext = core.validateMarkdown(`# Documento\n\nTítulo fora do padrão\n${underline}`);
        assert.equal(setext.valid, false, `marcador Setext deve ser rejeitado: ${underline}`);
        assert.ok(setext.violations.some(item => item.code === 'setext-heading'));
    }

    for (const markdown of [
        '# Documento\n\n> Observação\n---',
        '# Documento\n\n## Seção\n\n---',
        '# Documento\n\n* * *\n---',
        '# Documento\n\nCampo | Valor\n--- | ---\n1 | 2'
    ]) {
        const result = core.validateMarkdown(markdown);
        assert.equal(result.valid, true, `estrutura Markdown válida foi rejeitada: ${markdown}; ${JSON.stringify(result.violations)}`);
        assert.equal(result.violations.some(item => item.code === 'setext-heading'), false);
    }
});

test('preserva numeração original em listas sequenciais, lacunas e parênteses', () => {
    const markdown = core.normalizeMarkdown({ title: 'Documento fictício', pages: [{ pageNumber: 1, blocks: [
        { order: 0, type: 'list', text: '1. Primeiro\n2. Segundo\n7. Sétimo\n9) Nono' }
    ] }] });
    assert.match(markdown, /1\. Primeiro\n2\. Segundo\n7\\\. Sétimo\n9\\\) Nono/);
    assert.equal(core.validateMarkdown(markdown).valid, true);
});

test('escapa texto extraído em títulos, parágrafos, listas e células estruturadas', () => {
    const markdown = core.normalizeMarkdown({ title: '<img src=x>', pages: [{ pageNumber: 1, blocks: [
        { order: 0, type: 'heading', text: '<script>título</script>' },
        { order: 1, type: 'paragraph', text: '# falso\n<img src=x onerror=alert(1)>\n[link](javascript:alert(1))\n```' },
        { order: 2, type: 'list', text: '- [ação](javascript:alert(1))' },
        { order: 3, type: 'table', text: '| Coluna | Valor |\n| --- | --- |\n| <img src=x> | [x](javascript:alert(1)) |' }
    ] }] });
    assert.doesNotMatch(markdown, /<img|<script/);
    assert.match(markdown, /&lt;img src=x/);
    assert.match(markdown, /\\\[link\\\]\(javascript:/);
    assert.match(markdown, /\\# falso/);
    assert.match(markdown, /\\`\\`\\`/);
});

test('validador Markdown detecta cercas abertas e marcador de bloco não canônico', () => {
    const unclosed = core.validateMarkdown('# Documento\n\n```js\nconst value = true;\n');
    assert.ok(unclosed.violations.some(item => item.code === 'unclosed-code-fence'));

    const tildeFence = core.validateMarkdown('# Documento\n\n~~~js\nconst value = true;\n~~~');
    assert.ok(tildeFence.violations.some(item => item.code === 'fence-marker'));
});

test('validador Markdown exige protocolo em links e texto alternativo em imagens', () => {
    const invalid = core.validateMarkdown('# Documento\n\n[Referência](rota/local)\n\n![](imagem-ficticia.png)');
    assert.ok(invalid.violations.some(item => item.code === 'link-protocol'));
    assert.ok(invalid.violations.some(item => item.code === 'image-alt-text'));

    const valid = core.validateMarkdown('# Documento\n\n[Referência](https://exemplo.test/documento)\n\n![Página fictícia](pagina.png)');
    assert.equal(valid.valid, true);
});

test('validador Markdown identifica URLs soltas fora de referências e ignora código', () => {
    const invalid = core.validateMarkdown('# Documento\n\nConsulte https://exemplo.test/ato\n\n```text\nhttps://exemplo.test/codigo\n```');
    assert.ok(invalid.violations.some(item => item.code === 'bare-url' && item.line === 3));
    assert.equal(invalid.violations.some(item => item.code === 'bare-url' && item.line === 6), false);

    const reference = core.validateMarkdown('# Documento\n\n## Referências\n\nhttps://exemplo.test/ato');
    assert.equal(reference.valid, true);

    const nestedReference = core.validateMarkdown('# Documento\n\n## Referências\n\n### Atos\n\nhttps://exemplo.test/ato\n\n## Texto\n\n`https://exemplo.test/codigo`');
    assert.equal(nestedReference.violations.some(item => item.code === 'bare-url'), false);
    assert.equal(nestedReference.valid, true);
});

test('validador Markdown detecta linhas com número inconsistente de colunas em tabela GFM', () => {
    const invalid = core.validateMarkdown('# Documento\n\n| Campo | Valor |\n| --- | --- |\n| Processo | 0001 | extra |');
    assert.ok(invalid.violations.some(item => item.code === 'table-row-column-count'));

    const valid = core.validateMarkdown('# Documento\n\n| Campo | Valor |\n| --- | --- |\n| Processo | 0001 |');
    assert.equal(valid.valid, true);

    const tableInCode = core.validateMarkdown('# Documento\n\n```text\n| sem | parser |\n| raw | row |\n```');
    assert.equal(tableInCode.valid, true);
});

test('cria relatório agregado sem calcular qualidade inexistente', () => {
    const report = core.createQualityReport({
        pageCount: 2,
        pages: [{ engine: 'pdfjs', blocks: [{ text: 'Amostra' }] }, { engine: 'pdfjs', blocks: [] }],
        occurrences: [{ severity: 'warning' }],
        durationMs: 120
    });
    assert.equal(report.pagesWithText, 1);
    assert.equal(report.pagesWithoutText, 1);
    assert.equal(report.warningCount, 1);
    assert.equal(Object.hasOwn(report, 'wer'), false);
});

test('limita rasterização por área e lado e estima bytes de canvas sem atribuir RAM real', () => {
    const raster = core.calculateRasterSize(612, 792, { scale: 4 });
    assert.ok(raster.pixels <= 8_000_000);
    assert.ok(raster.width <= 6_000 && raster.height <= 6_000);
    assert.equal(raster.estimatedBytes, raster.pixels * 4);
    assert.throws(() => core.calculateRasterSize(100_000, 100_000, { scale: 2 }), error => error.code === 'PDF_RASTER_LIMIT');
    assert.throws(() => core.calculateRasterSize(0, 500), /Dimensões da página inválidas/);
});

test('aplica limites por arquivo, quantidade e bytes acumulados na fila local', () => {
    const limits = { maxFileBytes: 20, maxFiles: 2, maxBatchBytes: 30 };
    const current = [{ file: { size: 15 } }];
    assert.deepEqual(core.evaluateFileAdmission(current, { size: 15 }, limits), { allowed: true, reason: null, totalBytes: 30 });
    assert.equal(core.evaluateFileAdmission(current, { size: 21 }, limits).reason, 'file-size-limit');
    assert.equal(core.evaluateFileAdmission(current, { size: 16 }, limits).reason, 'batch-size-limit');
    assert.equal(core.evaluateFileAdmission([...current, { file: { size: 1 } }], { size: 1 }, limits).reason, 'file-count-limit');
    assert.equal(core.evaluateFileAdmission(current, { size: -1 }, limits).reason, 'invalid-file');
    assert.equal(core.evaluateFileAdmission(current, { size: 0 }, limits).allowed, true);
});

test('mede uso de texto/blocos recursivamente e interrompe ao atingir quotas locais', () => {
    const page = core.createPageResult({
        pageNumber: 1,
        engine: 'pdf.js',
        blocks: [{ text: 'nativo' }],
        occurrences: [{ message: 'divergência', candidates: [{ engine: 'tesseract.js', values: ['OCR'] }] }],
        alternatives: [{ pageNumber: 1, engine: 'tesseract.js', blocks: [{ text: 'alternativo' }] }]
    });
    const measured = core.measurePageUsage(page);
    assert.equal(measured.textCharacters, 'nativo'.length + 'divergência'.length + 'OCR'.length + 'alternativo'.length);
    assert.equal(measured.blocks, 2);
    assert.equal(measured.records, 7);
    const limits = { maxTextCharacters: 5, maxBlocks: 2, maxRecords: 7 };
    assert.deepEqual(core.assertResourceUsage({ textCharacters: 2, blocks: 1, records: 2 }, { textCharacters: 3, blocks: 1, records: 4 }, limits), { textCharacters: 5, blocks: 2, records: 6 });
    assert.throws(() => core.assertResourceUsage({ textCharacters: 5, blocks: 2, records: 7 }, { textCharacters: 1, blocks: 0, records: 1 }, limits), error => error.code === 'PDF_RESOURCE_LIMIT' && /resultado parcial descartado/.test(error.message));
    assert.throws(() => core.assertResourceUsage({}, { textCharacters: 0, blocks: 2, records: 2 }, { maxTextCharacters: 10, maxBlocks: 1, maxRecords: 10 }), error => error.code === 'PDF_RESOURCE_LIMIT');
    assert.equal(core.estimateStructuredJsonBytes({ textCharacters: 100, records: 4 }, 2), 5720);
    assert.throws(() => core.estimateStructuredJsonBytes({ textCharacters: -1, records: 0 }, 2), /Uso ou quantidade de páginas inválidos/);
});

test('valida quota do lote com todas as páginas já acumuladas no documento atual', () => {
    const limits = {
        document: { maxTextCharacters: 1000, maxBlocks: 100, maxRecords: 200 },
        batch: { maxTextCharacters: 2000, maxBlocks: 200, maxRecords: 400 }
    };
    const batch = { textCharacters: 1800, blocks: 180, records: 360 };
    const document = { textCharacters: 150, blocks: 15, records: 30 };
    const nextPage = { textCharacters: 100, blocks: 10, records: 20 };
    assert.throws(
        () => core.assertDocumentAndBatchResourceUsage(batch, document, nextPage, limits),
        error => error.code === 'PDF_RESOURCE_LIMIT' && /resultado parcial descartado/.test(error.message)
    );
    const exactBatchLimit = core.assertDocumentAndBatchResourceUsage(
        { textCharacters: 1800, blocks: 180, records: 360 },
        { textCharacters: 50, blocks: 5, records: 10 },
        { textCharacters: 150, blocks: 15, records: 30 },
        limits
    );
    assert.deepEqual(exactBatchLimit.document, { textCharacters: 200, blocks: 20, records: 40 });
    assert.deepEqual(exactBatchLimit.batch, { textCharacters: 2000, blocks: 200, records: 400 });
});

test('limita páginas acumuladas do lote sem alterar o limite por documento', () => {
    assert.equal(core.assertBatchPageCount(1000, 1000), 1000);
    assert.throws(() => core.assertBatchPageCount(1001, 1000), error => error.code === 'PDF_BATCH_PAGE_LIMIT');
    assert.throws(() => core.assertBatchPageCount(0, 1000), /Quantidade de páginas do lote ou limite inválido/);
    assert.equal(core.RESOURCE_LIMITS.maxTextCharactersPerDocument, 1_000_000);
    assert.equal(core.RESOURCE_LIMITS.maxTextCharactersPerBatch, 2_000_000);
});

test('agrega apenas estimativa de canvas para páginas OCR no relatório de qualidade', () => {
    const report = core.createQualityReport({ pages: [
        { engine: 'pdf.js', blocks: [{ text: 'Nativo' }], raster: null },
        { engine: 'tesseract.js', blocks: [{ text: 'OCR' }], raster: { width: 100, height: 80, pixels: 8000, estimatedBytes: 32000 } }
    ] });
    assert.equal(report.rasterPixelsTotal, 8000);
    assert.equal(report.estimatedCanvasBytesMax, 32000);
});

test('marca divergência de nome apenas em campo explicitamente rotulado', () => {
    const merged = core.mergePageResults([
        { pageNumber: 1, engine: 'pdf.js', blocks: [{ text: 'Nome: Maria Exemplo' }] },
        { pageNumber: 1, engine: 'tesseract.js', blocks: [{ text: 'Nome: Marina Exemplo' }] }
    ]);
    assert.ok(merged.occurrences.some(item => item.code === 'critical-field-divergence:named-field'));
    const unlabeled = core.mergePageResults([
        { pageNumber: 1, engine: 'pdf.js', blocks: [{ text: 'Maria Exemplo' }] },
        { pageNumber: 1, engine: 'tesseract.js', blocks: [{ text: 'Marina Exemplo' }] }
    ]);
    assert.equal(unlabeled.occurrences.some(item => item.code === 'critical-field-divergence:named-field'), false);
});

test('reconhece nomes diferentes que só coincidem quando se removem espaços e preserva as leituras originais', () => {
    const native = 'Nome: José da Silva';
    const ocr = 'Nome: José das Ilva';
    const merged = core.mergePageResults([
        { pageNumber: 1, engine: 'pdf.js', blocks: [{ text: native }] },
        { pageNumber: 1, engine: 'tesseract.js', blocks: [{ text: ocr }] }
    ]);
    const divergence = merged.occurrences.find(item => item.code === 'critical-field-divergence:named-field');
    assert.ok(divergence);
    assert.deepEqual(divergence.candidates.map(candidate => candidate.values), [[native], [ocr]]);
    assert.match(divergence.message, /José da Silva/);
    assert.match(divergence.message, /José das Ilva/);
    const reconciled = core.reconcilePageResults([
        { pageNumber: 1, engine: 'pdf.js', blocks: [{ text: native }] },
        { pageNumber: 1, engine: 'tesseract.js', blocks: [{ text: ocr }] }
    ], 'tesseract.js');
    const markdown = core.normalizeMarkdown({ pages: [reconciled] });
    assert.match(markdown, /José da Silva/);
    assert.match(markdown, /José das Ilva/);
    const equivalent = core.mergePageResults([
        { pageNumber: 1, engine: 'pdf.js', blocks: [{ text: 'Nome: Maria  Exemplo' }] },
        { pageNumber: 1, engine: 'tesseract.js', blocks: [{ text: 'Nome: Maria Exemplo' }] }
    ]);
    assert.equal(equivalent.occurrences.some(item => item.code === 'critical-field-divergence:named-field'), false);
});

test('alerta quando outro motor com texto não identifica campo crítico, sem completar leitura ilegível', () => {
    const cases = [
        ['date', 'Data: 10/11/2026', 'Data: 10/1I/2026', '10/11/2026'],
        ['process-number', 'Processo: 0000000-00.2026.8.05.0001', 'Processo: 0000000-00.2026.8.05.000I', '0000000-00.2026.8.05.0001'],
        ['currency', 'Valor: R$ 100,00', 'Valor: R$ 1O0,00', 'R$ 100,00']
    ];
    for (const [type, native, ocr, expected] of cases) {
        const reconciled = core.reconcilePageResults([
            { pageNumber: 1, engine: 'pdf.js', blocks: [{ text: native }] },
            { pageNumber: 1, engine: 'tesseract.js', blocks: [{ text: ocr }] }
        ], 'tesseract.js');
        const note = reconciled.occurrences.find(item => item.code === 'critical-field-divergence:' + type);
        assert.ok(note, type);
        assert.deepEqual(note.candidates.map(candidate => candidate.values), [[expected], []]);
        assert.match(note.message, /não identificado/);
        const markdown = core.normalizeMarkdown({ pages: [reconciled] });
        assert.ok(markdown.includes(ocr));
        assert.ok(markdown.includes(expected));
        assert.match(markdown, /não identificado/);
    }
});

test('preserva tabela textual sem inventar grade e mantém tabela Markdown já estruturada', () => {
    const markdown = core.normalizeMarkdown({ pages: [{ pageNumber: 1, blocks: [
        { id: 'raw-table', order: 0, type: 'table', text: 'Item Qtd Valor\nServiço 2 R$ 100,00' },
        { id: 'gfm-table', order: 1, type: 'table', text: '| Item | Qtd |\n| --- | ---: |\n| Serviço | 2 |' }
    ] }] });
    assert.match(markdown, /Item Qtd Valor\nServiço 2 R\$ 100,00/);
    assert.match(markdown, /Tabela sem estrutura reconstruída; conteúdo textual preservado/);
    assert.match(markdown, /\| Item \| Qtd \|\n\| --- \| ---: \|\n\| Serviço \| 2 \|/);
    assert.equal((markdown.match(/Tabela sem estrutura reconstruída/g) || []).length, 1);
});

test('insere marcador de revisão junto ao bloco OCR de baixa confiança', () => {
    const page = core.createPageResult({
        pageNumber: 1,
        engine: 'tesseract.js',
        blocks: [{ id: 'p1-b0', order: 0, type: 'text', text: 'Nome: M aria' }],
        occurrences: [{ code: 'ocr-low-confidence-block', blockId: 'p1-b0', severity: 'warning' }]
    });
    const markdown = core.normalizeMarkdown({ pages: [page] });
    assert.match(markdown, /Nome: M aria\n\[Trecho com baixa confiança; confira a página original\.\]/);
});

test('gera corpus PDF fictício com páginas nativas, rotação, tabela textual, assinatura e corrupção', () => {
    const corpus = pdfFixtures.createCorpus();
    assert.equal(corpus.groundTruth.nativeMultipage.length, 3);
    assert.equal(corpus.groundTruth.criticalFields.process, '0000000-00.2026.8.05.0001');
    const decode = bytes => new TextDecoder().decode(bytes);
    const native = decode(corpus.nativeMultipage);
    assert.equal((native.match(/\/Type \/Page \/Parent/g) || []).length, 3);
    assert.match(native, /\/Rotate 90/);
    assert.match(native, /CARIMBO FICTICIO/);
    assert.match(native, /ASSINATURA FICTICIA/);
    assert.match(native, /R\$ 100,00/);
    const scanned = decode(pdfFixtures.createJpegImagePdf(new Uint8Array([0xff, 0xd8, 0xff, 0xd9]), 440, 90));
    assert.match(scanned, /\/Subtype \/Image/);
    assert.match(scanned, /\/Filter \/DCTDecode \/Length 4/);
    assert.match(decode(corpus.corrupt), /^FICHA FICTICIA/);
    assert.doesNotMatch(decode(corpus.corrupt), /^%PDF/);
    assert.match(Buffer.from(corpus.truncated).toString('latin1'), /^%PDF-1\.4/);
    assert.doesNotMatch(Buffer.from(corpus.truncated).toString('latin1'), /%%EOF/);
    assert.match(Buffer.from(corpus.nativeMultipage).toString('latin1'), /Ação no órgão público da Bahia/);
    assert.equal((decode(corpus.overLimit).match(/\/Type \/Page \/Parent/g) || []).length, 501);
});

test('aplica o limite de páginas inclusive no limite exato', () => {
    assert.equal(core.assertPageCountLimit(500, 500), 500);
    assert.throws(() => core.assertPageCountLimit(501, 500), error => error.code === 'PDF_PAGE_LIMIT');
    assert.throws(() => core.assertPageCountLimit(0, 500), /Quantidade de páginas ou limite inválido/);
});

test('encerra parsing PDF.js que excede o prazo e não repete o destroy na limpeza', async () => {
    let destroyCalls = 0;
    const loadingTask = {
        promise: new Promise(() => {}),
        destroy() { destroyCalls += 1; return Promise.resolve(); }
    };
    await assert.rejects(core.awaitPdfDocument(loadingTask, 5), error => error.code === 'PDF_LOAD_TIMEOUT' && error.name === 'TimeoutError');
    await core.destroyPdfLoadingTask(loadingTask);
    assert.equal(destroyCalls, 1);

    const parseError = new Error('falha sintética sem conteúdo documental');
    await assert.rejects(core.awaitPdfDocument({ promise: Promise.reject(parseError) }, 100), error => error === parseError);
    const documentProxy = { numPages: 1 };
    assert.equal(await core.awaitPdfDocument({ promise: Promise.resolve(documentProxy) }, 100), documentProxy);
});


test('reconcilia motores sem descartar alternativas nem alertar quando apenas um resultado tem texto', () => {
    const reconciled = core.reconcilePageResults([
        { pageNumber: 1, engine: 'pdf.js', blocks: [] },
        { pageNumber: 1, engine: 'tesseract.js', blocks: [{ text: 'Conteúdo encontrado.' }] }
    ], 'tesseract.js');
    assert.equal(reconciled.engine, 'tesseract.js');
    assert.equal(reconciled.alternatives[0].engine, 'pdf.js');
    assert.equal(reconciled.occurrences.some(item => item.code === 'engine-text-divergence'), false);
});

test('marca divergência dos motores no Markdown sem descartar o resultado alternativo', () => {
    const reconciled = core.reconcilePageResults([
        { pageNumber: 1, engine: 'pdf.js', blocks: [{ text: 'Nome: Maria Silva' }] },
        { pageNumber: 1, engine: 'tesseract.js', blocks: [{ text: 'Nome: Mariana Silva' }] }
    ], 'tesseract.js');
    assert.ok(reconciled.occurrences.some(item => item.code === 'engine-text-divergence'));
    assert.equal(reconciled.alternatives[0].blocks[0].text, 'Nome: Maria Silva');
    assert.match(core.normalizeMarkdown({ pages: [reconciled] }), /ocorrências de extração que exigem revisão/);
});

test('registra leituras de horário conflitantes com origem, página e aviso de não confirmação', () => {
    const result = core.reconcilePageResults([
        { pageNumber: 1, engine: 'pdf.js', blocks: [{ text: 'AUDIENCIA FICTICIA HORARIO 14h00' }] },
        { pageNumber: 1, engine: 'tesseract.js', blocks: [{ text: 'AUDIENCIA FICTICIA HORARIO 14h30' }] }
    ], 'tesseract.js');
    const conflict = result.occurrences.find(item => item.code === 'critical-field-divergence:time');
    assert.ok(conflict);
    assert.equal(conflict.pageNumber, 1);
    assert.deepEqual(conflict.candidates, [
        { engine: 'pdf.js', values: ['14h00'] },
        { engine: 'tesseract.js', values: ['14h30'] }
    ]);
    assert.match(conflict.message, /pdf\.js \[14h00\].*tesseract\.js \[14h30\].*Nenhuma leitura foi confirmada/);
    const markdown = core.normalizeMarkdown({ pages: [result] });
    assert.match(markdown, /Leituras divergentes \(time\): pdf&#46;js: 14h00; tesseract&#46;js: 14h30/);
    assert.match(markdown, /Não confirmado; confira a página 1/);
});

test('normaliza tipos de bloco conhecidos sem apagar lista, título, carimbo ou assinatura', () => {
    const markdown = core.normalizeMarkdown({ pages: [{ pageNumber: 1, blocks: [
        { order: 0, type: 'heading', text: 'Decisão' },
        { order: 1, type: 'list', text: 'Primeiro item\nSegundo item' },
        { order: 2, type: 'table', text: '| Campo | Valor |' },
        { order: 3, type: 'stamp', text: 'PROTOCOLO FICTÍCIO' },
        { order: 4, type: 'signature', text: 'ASSINATURA FICTÍCIA' }
    ] }] });
    assert.match(markdown, /### Decisão/);
    assert.match(markdown, /- Primeiro item\n- Segundo item/);
    assert.match(markdown, /\\\| Campo \\\| Valor \\\|/);
    assert.match(markdown, /Carimbo: PROTOCOLO FICTÍCIO/);
    assert.match(markdown, /Assinatura: ASSINATURA FICTÍCIA/);
});

test('normaliza nomes e evita colisões de arquivos no ZIP sem distinção de caixa', () => {
    assert.deepEqual(core.uniqueFilenames(['Peça', 'peça', '../Peça', 'peça (2)'], '.md'), [
        'Peça.md', 'peça (2).md', '.._Peça.md', 'peça (2) (2).md'
    ]);
    assert.throws(() => core.uniqueFilenames(['documento'], '.tar.gz'), /Extensão de arquivo inválida/);
});

test('OXR permanece fechado sem fazer chamadas quando a feature flag está desabilitada', async () => {
    let fetchCalled = false;
    const adapter = oxrAdapter.createAdapter({
        enabled: false,
        root: { location: { origin: 'https://app.example.test' } },
        fetch: async () => { fetchCalled = true; }
    });
    assert.deepEqual(await adapter.checkAvailability(), { available: false, reason: 'disabled' });
    await assert.rejects(adapter.parseDocument({ name: 'ficticio.pdf', type: 'application/pdf' }), /desabilitada/);
    assert.equal(fetchCalled, false);
});

test('OXR indisponível no health check não envia o PDF ao endpoint parse', async () => {
    const calls = [];
    const adapter = oxrAdapter.createAdapter({
        enabled: true,
        root: { location: { origin: 'https://fokus.test' }, FormData },
        fetch: async (url, options) => {
            calls.push({ url, method: options.method, credentials: options.credentials });
            return { ok: false, status: 404, async json() { return {}; } };
        },
        core
    });
    const availability = await adapter.checkAvailability(new AbortController().signal);
    assert.equal(availability.available, false);
    assert.deepEqual(calls, [{ url: 'https://fokus.test/api/internal/pdf-intelligence/oxr/health.php', method: 'GET', credentials: 'same-origin' }]);
});

test('adaptador OXR envia o token CSRF da sessão no POST do gateway', async () => {
    let request;
    let requestUrl;
    class FormDataStub { append() {} }
    const adapter = oxrAdapter.createAdapter({
        enabled: true,
        root: {
            location: { origin: 'https://fokus.test' },
            FormData: FormDataStub,
            document: { querySelector: () => ({ content: 'csrf-ficticio' }) }
        },
        fetch: async (url, options) => {
            requestUrl = url;
            request = options;
            return { ok: true, async json() { return { code: 0, data: { result: { outputs: { json: { pages: [] } } } } }; } };
        },
        core
    });
    await adapter.parseDocument({ name: 'ficticio.pdf', type: 'application/pdf' });
    assert.equal(request.method, 'POST');
    assert.equal(requestUrl, 'https://fokus.test/api/internal/pdf-intelligence/oxr/parse.php');
    assert.equal(request.headers['X-CSRF-Token'], 'csrf-ficticio');
    assert.equal(request.credentials, 'same-origin');
});

test('adaptador OXR converte resposta oficial em páginas e blocos do contrato comum', () => {
    const normalized = oxrAdapter.normalizeResponse({
        code: 0,
        data: { result: { outputs: { json: { pages: [{
            page_num: 0,
            page_size: { w: 1000, h: 2000 },
            blocks: [{ idx: 3, type: 'title', content: 'Título fictício', bbox: [100, 200, 800, 320] }]
        }] } } } }
    }, core);
    assert.equal(normalized.pages[0].pageNumber, 1);
    assert.equal(normalized.pages[0].engine, 'oxr');
    assert.equal(normalized.pages[0].blocks[0].type, 'heading');
    assert.deepEqual(normalized.pages[0].blocks[0].coordinates, { x: 0.1, y: 0.1, width: 0.7, height: 0.06 });
});

test('adaptador OXR sinaliza tabela sem células estruturadas e preserva o bloco textual', () => {
    const normalized = oxrAdapter.normalizeResponse({
        code: 0,
        data: { result: { outputs: { json: { pages: [{
            page_num: 0,
            page_size: { w: 1000, h: 1000 },
            blocks: [{ idx: 4, type: 'table', content: 'ITEM QTD VALOR\nSERVIÇO 2 R$ 100,00' }]
        }] } } } }
    }, core);
    assert.equal(normalized.pages[0].blocks[0].text, 'ITEM QTD VALOR\nSERVIÇO 2 R$ 100,00');
    assert.ok(normalized.pages[0].occurrences.some(item => item.code === 'table-structure-unavailable' && item.blockId === 'p1-b4'));
    assert.match(core.normalizeMarkdown({ pages: normalized.pages }), /Tabela sem estrutura reconstruída/);
});

test('adaptador OCR mapeia linhas e coordenadas do motor para o contrato comum', async () => {
    const originalDocument = globalThis.document;
    const originalTesseract = globalThis.Tesseract;
    globalThis.App = globalThis.App || {};
    globalThis.App.PdfIntelligenceCore = core;
    globalThis.document = {
        createElement() {
            return {
                width: 0,
                height: 0,
                getContext() { return { fillRect() {} }; }
            };
        }
    };
    let recognitionData = {
        lines: [
            { text: 'Conteúdo fictício.', confidence: 42, bbox: { x0: 20, y0: 10, x1: 100, y1: 30 } },
            { text: 'Confiança indisponível.', confidence: null },
            { text: 'ITEM DESCRIÇÃO QTD VALOR', confidence: 91, bbox: { x0: 10, y0: 40, x1: 190, y1: 55 } }
        ],
        words: [
            { text: 'ITEM', confidence: 95, bbox: { x0: 10, y0: 40, x1: 35, y1: 50 } },
            { text: 'DESCRIÇÃO', confidence: 95, bbox: { x0: 50, y0: 40, x1: 90, y1: 50 } },
            { text: 'QTD', confidence: 95, bbox: { x0: 100, y0: 40, x1: 125, y1: 50 } },
            { text: 'VALOR', confidence: 95, bbox: { x0: 145, y0: 40, x1: 185, y1: 50 } },
            { text: 'SERVICO', confidence: 95, bbox: { x0: 10, y0: 60, x1: 60, y1: 70 } },
            { text: '2', confidence: 95, bbox: { x0: 100, y0: 60, x1: 110, y1: 70 } },
            { text: 'R$ 100,00', confidence: 95, bbox: { x0: 145, y0: 60, x1: 185, y1: 70 } }
        ]
    };
    globalThis.Tesseract = {
        OEM: { LSTM_ONLY: 1 },
        async createWorker(language, oem, options) {
            assert.equal(language, 'por');
            assert.equal(oem, 1);
            assert.equal(options.workerBlobURL, false);
            assert.match(options.workerPath, /^\/assets\//);
            return {
                async recognize() {
                    return { data: recognitionData };
                },
                async terminate() {}
            };
        }
    };
    try {
        const adapter = tesseractAdapter.createAdapter();
        const result = await adapter.recognizePage({
            getViewport({ scale }) { return { width: 200 * scale, height: 100 * scale }; },
            render() { return { promise: Promise.resolve(), cancel() {} }; }
        }, 3);
        assert.equal(result.engine, 'tesseract.js');
        assert.equal(result.engineVersion, '7.0.0');
        assert.equal(result.blocks[0].text, 'Conteúdo fictício.');
        assert.deepEqual(result.blocks[0].coordinates, { x: 0.05, y: 0.05, width: 0.2, height: 0.1 });
        assert.equal(result.blocks[0].confidence, 0.42);
        assert.equal(result.blocks[1].confidence, null);
        assert.ok(result.blocks.some(block => block.text === 'ITEM DESCRIÇÃO QTD VALOR'));
        assert.ok(result.blocks.every(block => block.type === 'text'));
        assert.ok(result.occurrences.some(item => item.code === 'ocr-table-structure-unverified' && item.pageNumber === 3));
        assert.ok(result.occurrences.some(item => item.code === 'ocr-low-confidence-block' && item.blockId === result.blocks[0].id));
        assert.match(core.normalizeMarkdown({ pages: [result] }), /Trecho com baixa confiança/);

        const word = (text, x0, y0, x1, y1) => ({ text, confidence: 95, bbox: { x0, y0, x1, y1 } });
        recognitionData = {
            lines: [
                { text: 'ITEM QTD VALOR', confidence: 95, bbox: { x0: 20, y0: 20, x1: 320, y1: 40 } },
                { text: 'SERVICO B 2 R$ 100,00', confidence: 95, bbox: { x0: 20, y0: 70, x1: 320, y1: 90 } },
                { text: 'SERVICO B 3 R$ 200,00', confidence: 95, bbox: { x0: 20, y0: 120, x1: 320, y1: 140 } }
            ],
            words: [
                word('ITEM', 20, 20, 50, 40), word('QTD', 150, 20, 180, 40), word('VALOR', 260, 20, 310, 40),
                word('SERVICO', 20, 70, 65, 90), word('A', 70, 70, 80, 90), word('2', 150, 70, 160, 90), word('R$', 260, 70, 280, 90), word('100,00', 285, 70, 320, 90),
                word('SERVICO', 20, 120, 65, 140), word('B', 70, 120, 80, 140), word('3', 150, 120, 160, 140), word('R$', 260, 120, 280, 140), word('200,00', 285, 120, 320, 140)
            ]
        };
        const mismatch = await adapter.recognizePage({
            getViewport({ scale }) { return { width: 200 * scale, height: 100 * scale }; },
            render() { return { promise: Promise.resolve(), cancel() {} }; }
        }, 4);
        assert.deepEqual(mismatch.blocks.map(block => block.text), recognitionData.lines.map(line => line.text));
        assert.ok(mismatch.blocks.every(block => block.type === 'text'));
        assert.ok(mismatch.occurrences.some(item => item.code === 'ocr-table-structure-unverified' && item.pageNumber === 4));

        const tableWord = (text, x0, y0, x1, y1) => ({ text, confidence: 95, bbox: { x0, y0, x1, y1 } });
        const firstTableWords = [
            tableWord('ITEM', 20, 20, 50, 40), tableWord('QTD', 150, 20, 180, 40), tableWord('VALOR', 260, 20, 310, 40),
            tableWord('SERVICO', 20, 70, 65, 90), tableWord('A', 70, 70, 80, 90), tableWord('2', 150, 70, 160, 90), tableWord('R$', 260, 70, 280, 90), tableWord('100,00', 285, 70, 320, 90),
            tableWord('SERVICO', 20, 120, 65, 140), tableWord('B', 70, 120, 80, 140), tableWord('3', 150, 120, 160, 140), tableWord('R$', 260, 120, 280, 140), tableWord('200,00', 285, 120, 320, 140)
        ];
        const secondTableWords = firstTableWords.map(word => ({ ...word, bbox: { ...word.bbox, y0: word.bbox.y0 + 200, y1: word.bbox.y1 + 200 } }));
        const sourceLines = [
            'ITEM QTD VALOR', 'SERVICO A 2 R$ 100,00', 'SERVICO B 3 R$ 200,00',
            'ITEM QTD VALOR', 'SERVICO A 2 R$ 100,00', 'SERVICO B 3 R$ 200,00'
        ];
        recognitionData = {
            lines: sourceLines.map((text, index) => ({ text, confidence: 95, bbox: { x0: 20, y0: 20 + index * 50 + (index >= 3 ? 50 : 0), x1: 320, y1: 40 + index * 50 + (index >= 3 ? 50 : 0) } })),
            words: firstTableWords.concat(secondTableWords)
        };
        const multipleTables = await adapter.recognizePage({
            getViewport({ scale }) { return { width: 200 * scale, height: 500 * scale }; },
            render() { return { promise: Promise.resolve(), cancel() {} }; }
        }, 5);
        assert.deepEqual(multipleTables.blocks.map(block => block.text), sourceLines);
        assert.ok(multipleTables.blocks.every(block => block.type === 'text'));
        assert.ok(multipleTables.occurrences.some(item => item.code === 'ocr-table-structure-unverified' && item.pageNumber === 5));
        await adapter.terminate();
    } finally {
        if (originalDocument === undefined) delete globalThis.document;
        else globalThis.document = originalDocument;
        if (originalTesseract === undefined) delete globalThis.Tesseract;
        else globalThis.Tesseract = originalTesseract;
    }
});

test('adaptador OCR só alerta tabela quando encontra cabeçalho explícito completo', () => {
    assert.equal(tesseractAdapter.hasUnverifiedTableHeader([{ text: 'Item' }, { text: 'Qtd' }, { text: 'Valor' }]), true);
    assert.equal(tesseractAdapter.hasUnverifiedTableHeader([{ text: 'ITEM QTD' }, { text: 'VALOR' }]), true);
    assert.equal(tesseractAdapter.hasUnverifiedTableHeader([{ text: 'ITEM QUANTIDADE VALOR' }]), true);
    assert.equal(tesseractAdapter.hasUnverifiedTableHeader([{ text: 'ITEM QTD PRAZO' }]), false);
    assert.equal(tesseractAdapter.hasUnverifiedTableHeader([{ text: 'VALOR R$ 200,00' }]), false);
});

test('adaptador OCR reconstrói grade somente com cabeçalho alinhado e linhas completas', () => {
    const word = (text, x0, y0, x1, y1) => ({ text, confidence: 95, bbox: { x0, y0, x1, y1 } });
    const words = [
        word('ITEM', 60, 20, 180, 70), word('QTD', 700, 20, 820, 70), word('VALOR', 1050, 20, 1250, 70),
        word('SERVICO', 60, 120, 300, 170), word('A', 320, 120, 350, 170), word('2', 700, 120, 730, 170), word('R$', 1050, 120, 1120, 170), word('100,00', 1140, 120, 1310, 170),
        word('SERVICO', 60, 220, 300, 270), word('B', 320, 220, 350, 270), word('3', 700, 220, 730, 270), word('R$', 1050, 220, 1120, 270), word('200,00', 1140, 220, 1310, 270)
    ];
    const table = tesseractAdapter.reconstructAlignedTable(words, 1500, 500);
    assert.ok(table);
    assert.equal(table.rowCount, 2);
    assert.deepEqual(table.cells, [
        ['ITEM', 'QTD', 'VALOR'],
        ['SERVICO A', '2', 'R$ 100,00'],
        ['SERVICO B', '3', 'R$ 200,00']
    ]);
    assert.match(table.text, /\| SERVICO A \| 2 \| R\$ 100,00 \|/);
    assert.match(table.text, /\| SERVICO B \| 3 \| R\$ 200,00 \|/);
    assert.equal(table.meanConfidence, 0.95);
    assert.equal(tesseractAdapter.reconstructAlignedTable(words.filter(word => word.bbox.y0 < 220), 1500, 500), null);
    assert.equal(tesseractAdapter.reconstructAlignedTable(words.filter(word => word.text !== '3'), 1500, 500), null);
    assert.equal(tesseractAdapter.reconstructAlignedTable(words.filter(word => word.text !== 'VALOR'), 1500, 500), null);
    assert.equal(tesseractAdapter.reconstructAlignedTable(words.map(word => ({ ...word, confidence: word.text === '200,00' ? 40 : word.confidence })), 1500, 500), null);
    const reorderedHeader = words.map(word => word.text === 'ITEM' ? { ...word, bbox: { ...word.bbox, x0: 1050, x1: 1170 } } : word.text === 'VALOR' ? { ...word, bbox: { ...word.bbox, x0: 60, x1: 260 } } : word);
    assert.equal(tesseractAdapter.reconstructAlignedTable(reorderedHeader, 1500, 500), null);
    const extraHeaderColumn = words.slice();
    extraHeaderColumn.splice(1, 0, word('DESCRIÇÃO', 260, 20, 480, 70));
    assert.equal(tesseractAdapter.reconstructAlignedTable(extraHeaderColumn, 1500, 500), null);
    const shiftedQuantity = words.map(word => word.text === '2' ? { ...word, bbox: { ...word.bbox, x0: 900, x1: 930 } } : word);
    assert.equal(tesseractAdapter.reconstructAlignedTable(shiftedQuantity, 1500, 500), null);
    const ambiguousBoundary = words.map(word => word.text === '2' ? { ...word, bbox: { ...word.bbox, x0: 370, x1: 390 } } : word);
    assert.equal(tesseractAdapter.reconstructAlignedTable(ambiguousBoundary, 1500, 500), null);
    const adjacentNumericLine = words.concat([
        word('SERVICO', 60, 820, 300, 870), word('C', 320, 820, 350, 870), word('4', 700, 820, 730, 870), word('R$', 1050, 820, 1120, 870), word('400,00', 1140, 820, 1310, 870)
    ]);
    assert.equal(tesseractAdapter.reconstructAlignedTable(adjacentNumericLine, 1500, 1000), null);
    const secondTable = words.map(word => ({ ...word, bbox: { ...word.bbox, y0: word.bbox.y0 + 380, y1: word.bbox.y1 + 380 } }));
    assert.equal(tesseractAdapter.reconstructAlignedTable(words.concat(secondTable), 1500, 1000), null);
});

test('adaptador OCR respeita cancelamento antes de rasterizar a página', async () => {
    const controller = new AbortController();
    controller.abort();
    const adapter = tesseractAdapter.createAdapter();
    await assert.rejects(
        adapter.recognizePage({}, 1, { signal: controller.signal }),
        error => error.name === 'AbortError'
    );
});

test('OCR cancela inicialização pendente e descarta worker criado depois', async () => {
    const oldDocument = globalThis.document, oldTesseract = globalThis.Tesseract;
    let finishInitialization, initialized, reportProgress;
    const started = new Promise(resolve => { initialized = resolve; });
    let terminated = 0;
    globalThis.document = { createElement() { return { getContext() { return { fillRect() {} }; } }; } };
    globalThis.Tesseract = { createWorker(_language, _oem, options) { reportProgress = options.logger; initialized(); return new Promise(resolve => { finishInitialization = resolve; }); } };
    const adapter = tesseractAdapter.createAdapter();
    const page = { getViewport({ scale }) { return { width: 100 * scale, height: 100 * scale }; }, render() { return { promise: Promise.resolve(), cancel() {} }; } };
    try {
        const controller = new AbortController();
        let progressCalls = 0;
        const result = adapter.recognizePage(page, 1, { signal: controller.signal, onProgress() { progressCalls++; } });
        await started;
        reportProgress({ status: 'recognizing', progress: 0.1 });
        controller.abort();
        reportProgress({ status: 'recognizing', progress: 0.9 });
        assert.equal(progressCalls, 1);
        await assert.rejects(Promise.race([result, new Promise((_, reject) => setTimeout(() => reject(new Error('cancelamento bloqueado')), 500))]), { name: 'AbortError' });
        await adapter.terminate();
        let newWorkerTerminated = 0;
        globalThis.Tesseract = { async createWorker() { return { async recognize() { return { data: { lines: [{ text: 'NOVO OCR', confidence: 95 }] } }; }, terminate() { newWorkerTerminated++; } }; } };
        const next = await adapter.recognizePage(page, 2);
        assert.equal(next.blocks[0].text, 'NOVO OCR');
        finishInitialization({ terminate() { terminated++; } });
        await new Promise(resolve => setImmediate(resolve));
        assert.equal(terminated, 1);
        assert.equal(newWorkerTerminated, 0);
        await adapter.terminate();
        assert.equal(newWorkerTerminated, 1);
    } finally {
        if (oldDocument === undefined) delete globalThis.document; else globalThis.document = oldDocument;
        if (oldTesseract === undefined) delete globalThis.Tesseract; else globalThis.Tesseract = oldTesseract;
    }
});

test('OCR cancela reconhecimento pendente mesmo se o worker não responder', async () => {
    const oldDocument = globalThis.document, oldTesseract = globalThis.Tesseract;
    let recognitionStarted, terminated = 0;
    const started = new Promise(resolve => { recognitionStarted = resolve; });
    globalThis.document = { createElement() { return { getContext() { return { fillRect() {} }; } }; } };
    globalThis.Tesseract = { async createWorker() { return { recognize() { recognitionStarted(); return new Promise(() => {}); }, terminate() { terminated++; return new Promise(() => {}); } }; } };
    const adapter = tesseractAdapter.createAdapter();
    const page = { getViewport({ scale }) { return { width: 100 * scale, height: 100 * scale }; }, render() { return { promise: Promise.resolve(), cancel() {} }; } };
    try {
        const controller = new AbortController();
        const result = adapter.recognizePage(page, 1, { signal: controller.signal });
        await started;
        controller.abort();
        await assert.rejects(Promise.race([result, new Promise((_, reject) => setTimeout(() => reject(new Error('cancelamento bloqueado')), 500))]), { name: 'AbortError' });
        await adapter.terminate();
        assert.equal(terminated, 1);
    } finally {
        if (oldDocument === undefined) delete globalThis.document; else globalThis.document = oldDocument;
        if (oldTesseract === undefined) delete globalThis.Tesseract; else globalThis.Tesseract = oldTesseract;
    }
});

test('adaptador OCR recusa página gigante antes de alocar canvas', async () => {
    const originalDocument = globalThis.document;
    let canvasCreated = false;
    globalThis.App = globalThis.App || {};
    globalThis.App.PdfIntelligenceCore = core;
    globalThis.document = { createElement() { canvasCreated = true; return {}; } };
    try {
        const adapter = tesseractAdapter.createAdapter();
        await assert.rejects(adapter.recognizePage({ getViewport() { return { width: 100000, height: 100000 }; } }, 1), /limite seguro de rasterização/);
        assert.equal(canvasCreated, false);
    } finally {
        if (originalDocument === undefined) delete globalThis.document;
        else globalThis.document = originalDocument;
    }
});

test('adaptador PDF.js registra blocos nativos e coordenadas sem estimar confiança', async () => {
    globalThis.App = globalThis.App || {};
    globalThis.App.PdfIntelligenceCore = core;
    const result = await pdfJsAdapter.extractNativePage({
        async getTextContent() { return { items: [{ str: 'Amostra', width: 35, height: 10, transform: [1, 0, 0, 10, 20, 80] }] }; },
        getViewport() { return { width: 200, height: 100, convertToViewportRectangle(rect) { return [rect[0], 100 - rect[1], rect[2], 100 - rect[3]]; } }; }
    }, 2, { version: '3.11.174' });
    assert.equal(result.engine, 'pdf.js');
    assert.equal(result.engineVersion, '3.11.174');
    assert.equal(result.blocks[0].text, 'Amostra');
    assert.ok(Math.abs(result.blocks[0].coordinates.x - 0.1) < 0.000001);
    assert.ok(Math.abs(result.blocks[0].coordinates.y - 0.1) < 0.000001);
    assert.ok(Math.abs(result.blocks[0].coordinates.width - 0.175) < 0.000001);
    assert.ok(Math.abs(result.blocks[0].coordinates.height - 0.1) < 0.000001);
    assert.equal(result.blocks[0].confidence, null);
});

test('adaptador PDF.js reconhece operações que desenham imagem raster na página', async () => {
    assert.equal(await pdfJsAdapter.hasRasterImages({ async getOperatorList() { return { fnArray: [1, 7] }; } }, { OPS: { paintImageXObject: 7 } }), true);
    assert.equal(await pdfJsAdapter.hasRasterImages({ async getOperatorList() { return { fnArray: [1, 2] }; } }, { OPS: { paintImageXObject: 7 } }), false);
});

test('adaptador PDF.js organiza fragmentos nativos em linhas por posição vertical', () => {
    const lines = pdfJsAdapter.joinTextItems([
        { str: 'segunda', transform: [1, 0, 0, 10, 10, 80], height: 10 },
        { str: 'linha', transform: [1, 0, 0, 10, 10, 100], height: 10 },
        { str: 'primeira', transform: [1, 0, 0, 10, 40, 100], height: 10 }
    ]);
    assert.equal(lines, 'linha primeira\nsegunda');
});

test('adaptador PDF.js agrupa fragmentos nativos da mesma linha', async () => {
    const result = await pdfJsAdapter.extractNativePage({
        async getTextContent() { return { items: [
            { str: 'linha', width: 25, height: 10, transform: [1, 0, 0, 10, 10, 80] },
            { str: 'única', width: 30, height: 10, transform: [1, 0, 0, 10, 40, 80] }
        ] }; },
        getViewport() { return { width: 200, height: 100, convertToViewportRectangle(rect) { return [rect[0], 100 - rect[1], rect[2], 100 - rect[3]]; } }; }
    }, 1, { version: '3.11.174' });
    assert.equal(result.blocks.length, 1);
    assert.equal(result.blocks[0].text, 'linha única');
    assert.ok(result.blocks[0].coordinates.width > 0.25);
});

test('PDF.js preserva fragmentos contíguos e avisa quando o espaçamento é incerto', async () => {
    const item = (str, x, width) => ({ str, width, height: 12, transform: [12, 0, 0, 12, x, 700] });
    const viewport = { width: 612, height: 792, convertToViewportRectangle: rect => rect };
    const items = [item('0000000', 72, 46.704), item('-00.2026.8.05.0001', 118.704, 105)];
    assert.equal(pdfJsAdapter.groupTextItems(items, viewport)[0].text, '0000000-00.2026.8.05.0001');
    assert.equal(pdfJsAdapter.groupTextItems([item('Maria', 72, 30), item('Silva', 106, 25)], viewport)[0].text, 'Maria Silva');
    assert.equal(pdfJsAdapter.groupTextItems([item('Maria', 72, 30), item(' ', 102, 3), item('Silva', 105, 25)], viewport)[0].text, 'Maria Silva');
    const result = await pdfJsAdapter.extractNativePage({
        async getTextContent() { return { items: [item('Maria', 72, 30), item('Silva', 103, 25)] }; },
        getViewport() { return viewport; }
    }, 1, { version: '6.5.438' });
    assert.ok(result.occurrences.some(occurrence => occurrence.code === 'native-spacing-uncertain'));
});

test('adaptador PDF.js identifica duas colunas, ordena por coluna e exige conferência visual', async () => {
    const make = (str, x, y) => ({ str, width: 200, height: 10, transform: [1, 0, 0, 10, x, y] });
    const result = await pdfJsAdapter.extractNativePage({
        async getTextContent() { return { items: [
            make('Coluna esquerda 1', 100, 900),
            make('Coluna direita 1', 700, 900),
            make('Coluna esquerda 2', 100, 800),
            make('Coluna direita 2', 700, 800)
        ] }; },
        getViewport() { return { width: 1000, height: 1000, convertToViewportRectangle(rect) { return [rect[0], 1000 - rect[1], rect[2], 1000 - rect[3]]; } }; }
    }, 1, { version: '3.11.174' });
    assert.deepEqual(result.blocks.map(block => block.text), [
        'Coluna esquerda 1', 'Coluna esquerda 2', 'Coluna direita 1', 'Coluna direita 2'
    ]);
    assert.ok(result.occurrences.some(item => item.code === 'possible-multiple-columns'));
});

test('adaptador PDF.js mantém subtítulo que atravessa colunas na posição vertical', async () => {
    const make = (str, x, y, width) => ({ str, width, height: 10, transform: [1, 0, 0, 10, x, y] });
    const result = await pdfJsAdapter.extractNativePage({
        async getTextContent() { return { items: [
            make('L1', 100, 900, 200), make('R1', 700, 900, 200),
            make('L2', 100, 800, 200), make('R2', 700, 800, 200),
            make('SUBTITULO CENTRAL', 100, 850, 800)
        ] }; },
        getViewport() { return { width: 1000, height: 1000, convertToViewportRectangle(rect) { return [rect[0], 1000 - rect[1], rect[2], 1000 - rect[3]]; } }; }
    }, 1, { version: '3.11.174' });
    assert.deepEqual(result.blocks.map(block => block.text), ['L1', 'R1', 'SUBTITULO CENTRAL', 'L2', 'R2']);
    assert.ok(result.occurrences.some(item => item.code === 'possible-multiple-columns'));
});

test('adaptador PDF.js segmenta três colunas sem intercalar a coluna central', async () => {
    const make = (str, x, y) => ({ str, width: 140, height: 10, transform: [1, 0, 0, 10, x, y] });
    const result = await pdfJsAdapter.extractNativePage({
        async getTextContent() { return { items: [
            make('A1', 40, 900), make('B1', 370, 900), make('C1', 700, 900),
            make('A2', 40, 800), make('B2', 370, 800), make('C2', 700, 800)
        ] }; },
        getViewport() { return { width: 1000, height: 1000, convertToViewportRectangle(rect) { return [rect[0], 1000 - rect[1], rect[2], 1000 - rect[3]]; } }; }
    }, 1, { version: '3.11.174' });
    assert.deepEqual(result.blocks.map(block => block.text), ['A1', 'A2', 'B1', 'B2', 'C1', 'C2']);
    assert.ok(result.occurrences.some(item => item.code === 'possible-multiple-columns'));
});

test('métricas CER e WER normalizam Unicode e contam erros por unidade', () => {
    assert.equal(metrics.cer('Ação pública', 'AÇÃO pública'), 0);
    assert.equal(metrics.cer('abc', 'axc'), 1 / 3);
    assert.equal(metrics.wer('nome da parte', 'nome outra parte'), 1 / 3);
    assert.equal(metrics.wer('', ''), 0);
    assert.equal(metrics.wer('', 'texto extra'), 1);
    assert.equal(metrics.cer('ITEM QTD VALOR SERVICO FICTICIO 2 R$ 100,00', '| ITEM | QTD | VALOR |\n| --- | --- | --- |\n| SERVICO FICTICIO | 2 | R$ 100,00 |'), 0);
});

test('fidelidade de campos críticos é publicada por campo e não diluída em CER/WER', () => {
    assert.deepEqual(metrics.criticalFieldRecall({ processo: '0001-22', data: '03/04/2026', valor: 'R$ 100,00' }, 'Processo 0001-22 em 03/04/2026, valor R$ 10,00'), {
        total: 3,
        preserved: 2,
        missing: ['valor'],
        recall: 2 / 3
    });
    assert.equal(metrics.criticalFieldRecall({ nome: 'Ana' }, 'Mariana consta no documento.').recall, 0);
    assert.equal(metrics.criticalFieldRecall({}, 'qualquer texto').recall, null);
});

test('PDF.js reconstrói tabela apenas com cabeçalho explícito, alinhamento e células numérica/monetária', async () => {
    const items = [
        { str: 'ITEM', width: 35, height: 10, transform: [1, 0, 0, 10, 72, 730] },
        { str: 'QTD', width: 25, height: 10, transform: [1, 0, 0, 10, 260, 730] },
        { str: 'VALOR', width: 40, height: 10, transform: [1, 0, 0, 10, 440, 730] },
        { str: 'SERVICO FICTICIO', width: 100, height: 10, transform: [1, 0, 0, 10, 72, 700] },
        { str: '2', width: 8, height: 10, transform: [1, 0, 0, 10, 260, 700] },
        { str: 'R$ 100,00', width: 50, height: 10, transform: [1, 0, 0, 10, 440, 700] },
        { str: 'CARIMBO FICTICIO', width: 100, height: 10, transform: [1, 0, 0, 10, 72, 640] }
    ];
    const result = await pdfJsAdapter.extractNativePage({
        async getTextContent() { return { items }; },
        getViewport() { return { width: 612, height: 792, convertToViewportRectangle(rect) { return [rect[0], 792 - rect[1], rect[2], 792 - rect[3]]; } }; }
    }, 1, { version: '3.11.174' });
    const table = result.blocks.find(block => block.type === 'table');
    assert.match(table.text, /\| ITEM \| QTD \| VALOR \|/);
    assert.match(table.text, /\| SERVICO FICTICIO \| 2 \| R\$ 100,00 \|/);
    assert.ok(result.occurrences.some(item => item.code === 'table-structure-reconstructed-heuristically'));
    assert.equal(result.blocks.some(block => block.text === 'CARIMBO FICTICIO'), true);
});

test('PDF.js preserva fragmentos de célula e reconstrói todas as linhas completas da tabela', async () => {
    const make = (str, x, y, width = 60) => ({ str, width, height: 10, transform: [1, 0, 0, 10, x, y] });
    const items = [
        make('ITEM', 72, 730), make('QTD', 260, 730), make('VALOR', 440, 730),
        make('SERVICO', 72, 700), make('– COMPLEMENTO', 180, 700, 65), make('2', 260, 700, 8), make('R$ 100,00', 440, 700),
        make('SERVICO B', 72, 670), make('3', 260, 670, 8), make('R$ 200,00', 440, 670),
        make('CARIMBO FICTICIO', 72, 640, 140)
    ];
    const result = await pdfJsAdapter.extractNativePage({
        async getTextContent() { return { items }; },
        getViewport() { return { width: 612, height: 792, convertToViewportRectangle(rect) { return [rect[0], 792 - rect[1], rect[2], 792 - rect[3]]; } }; }
    }, 1, { version: '3.11.174' });
    const table = result.blocks.find(block => block.type === 'table');
    assert.ok(table);
    assert.match(table.text, /SERVICO – COMPLEMENTO \| 2 \| R\$ 100,00/);
    assert.match(table.text, /SERVICO B \| 3 \| R\$ 200,00/);
    assert.equal(result.blocks.some(block => block.text === 'CARIMBO FICTICIO'), true);
});

test('PDF.js preserva identificador e valor em fragmentos contíguos de células', async () => {
    const make = (str, x, y, width) => ({ str, width, height: 10, transform: [1, 0, 0, 10, x, y] });
    const items = [
        make('ITEM', 72, 730, 30), make('QTD', 260, 730, 25), make('VALOR', 440, 730, 40),
        make('0000000', 72, 700, 46.704), make('-00.2026.8.05.0001', 118.704, 700, 100),
        make('2', 260, 700, 8), make('R$100,', 440, 700, 30), make('00', 470, 700, 12)
    ];
    const result = await pdfJsAdapter.extractNativePage({
        async getTextContent() { return { items }; },
        getViewport() { return { width: 612, height: 792, convertToViewportRectangle: rect => rect }; }
    }, 1, { version: '6.5.438' });
    const table = result.blocks.find(block => block.type === 'table');
    assert.ok(table);
    assert.match(table.text, /\| 0000000-00\.2026\.8\.05\.0001 \| 2 \| R\$100,00 \|/);
    assert.ok(result.occurrences.some(item => item.code === 'table-structure-reconstructed-heuristically'));
});

test('PDF.js cancela a reconstrução da tabela se uma linha alinhada estiver incompleta', async () => {
    const make = (str, x, y, width = 70) => ({ str, width, height: 10, transform: [1, 0, 0, 10, x, y] });
    const items = [
        make('ITEM', 72, 730), make('QTD', 260, 730), make('VALOR', 440, 730),
        make('SERVICO A', 72, 700), make('2', 260, 700, 8), make('R$ 100,00', 440, 700),
        make('SERVICO B', 72, 670), make('3', 260, 670, 8)
    ];
    const result = await pdfJsAdapter.extractNativePage({
        async getTextContent() { return { items }; },
        getViewport() { return { width: 612, height: 792, convertToViewportRectangle(rect) { return [rect[0], 792 - rect[1], rect[2], 792 - rect[3]]; } }; }
    }, 1, { version: '3.11.174' });
    assert.equal(result.blocks.some(block => block.type === 'table'), false);
    assert.ok(result.occurrences.some(item => item.code === 'table-reconstruction-incomplete'));
    const text = result.blocks.map(block => block.text).join(' ');
    for (const value of ['SERVICO A', 'R$ 100,00', 'SERVICO B', '3']) assert.ok(text.includes(value), `conteúdo preservado: ${value}`);
});

test('PDF.js sinaliza fallback quando a primeira linha de dados da tabela já está incompleta', async () => {
    const make = (str, x, y, width = 70) => ({ str, width, height: 10, transform: [1, 0, 0, 10, x, y] });
    const items = [
        make('ITEM', 72, 730), make('QTD', 260, 730), make('VALOR', 440, 730),
        make('SERVICO INCOMPLETO', 72, 700), make('2', 260, 700, 8)
    ];
    const result = await pdfJsAdapter.extractNativePage({
        async getTextContent() { return { items }; },
        getViewport() { return { width: 612, height: 792, convertToViewportRectangle(rect) { return [rect[0], 792 - rect[1], rect[2], 792 - rect[3]]; } }; }
    }, 1, { version: '3.11.174' });
    assert.equal(result.blocks.some(block => block.type === 'table'), false);
    assert.ok(result.occurrences.some(item => item.code === 'table-reconstruction-incomplete'));
    const text = result.blocks.map(block => block.text).join(' ');
    assert.ok(text.includes('SERVICO INCOMPLETO'));
    assert.ok(text.includes('2'));
});

test('PDF.js cancela a tabela quando um fragmento próximo à âncora pode contaminar a coluna de quantidade', async () => {
    const make = (str, x, y, width = 70) => ({ str, width, height: 10, transform: [1, 0, 0, 10, x, y] });
    const items = [
        make('ITEM', 72, 730), make('QTD', 260, 730), make('VALOR', 440, 730),
        make('SERVICO', 72, 700), make('– COMPLEMENTO', 240, 700, 95), make('2', 260, 700, 8), make('R$ 100,00', 440, 700),
        make('SERVICO B', 72, 670), make('3', 260, 670, 8), make('R$ 200,00', 440, 670)
    ];
    const result = await pdfJsAdapter.extractNativePage({
        async getTextContent() { return { items }; },
        getViewport() { return { width: 612, height: 792, convertToViewportRectangle(rect) { return [rect[0], 792 - rect[1], rect[2], 792 - rect[3]]; } }; }
    }, 1, { version: '3.11.174' });
    assert.equal(result.blocks.some(block => block.type === 'table'), false);
    assert.ok(result.occurrences.some(item => item.code === 'table-reconstruction-incomplete'));
    const text = result.blocks.map(block => block.text).join(' ');
    for (const value of ['SERVICO', '– COMPLEMENTO', '2', 'R$ 100,00', 'SERVICO B', '3', 'R$ 200,00']) assert.ok(text.includes(value), `conteúdo preservado: ${value}`);
    assert.match(result.blocks[0].text, /^ITEM QTD VALOR$/);
    assert.match(result.blocks[1].text, /SERVICO.*COMPLEMENTO.*2.*R\$ 100,00/);
    assert.match(result.blocks[2].text, /SERVICO B.*3.*R\$ 200,00/);
});
