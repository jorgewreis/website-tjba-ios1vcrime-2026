'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const core = require('../../public/assets/js/modules/skills/pdf-intelligence-core.js');
const pipeline = require('../../public/assets/js/modules/skills/pdf-intelligence-pipeline.js');
const pdfjs = require('../../public/assets/js/modules/skills/pdf-intelligence-pdfjs.js');
const library = { OPS: { constructPath: 91, paintImageXObject: 85 } };
const text = 'Documento fictício com texto nativo suficiente para classificação segura da página neste teste de extração.';
function setup(ops) {
    let calls = 0;
    const page = { async getOperatorList() { calls++; return { fnArray: ops }; } };
    const adapter = { inspectVisualContent: pdfjs.inspectVisualContent, async extractNativePage() { return core.createPageResult({ pageNumber: 1, engine: 'pdf.js', blocks: [{ text }] }); } };
    return { page, adapter, count: () => calls };
}
const has = (page, code) => page.occurrences.some(item => item.code === code && item.severity === 'warning');
test('linhas e curvas vetoriais geram aviso genérico sem forçar OCR no híbrido', async () => {
    for (const mode of ['fast', 'hybrid']) {
        const { page, adapter, count } = setup([91]);
        let ocrCalls = 0;
        const result = await pipeline.extractPage(page, 1, mode, { core, pdfjs: adapter, library, ocr: { async recognizePage() { ocrCalls++; throw new Error('inesperado'); } } });
        assert.equal(ocrCalls, 0); assert.equal(count(), 1);
        assert.ok(has(result, 'native-vector-review-required'));
        assert.doesNotMatch(JSON.stringify(result.occurrences), /assinatura|carimbo/i);
    }
});
test('página sem gráficos não gera alerta visual; raster e vetor são inspecionados uma só vez', async () => {
    for (const [ops, expected] of [[[], false], [[85, 91], true]]) {
        const { page, adapter, count } = setup(ops);
        const result = await pipeline.extractPage(page, 1, 'fast', { core, pdfjs: adapter, library });
        assert.equal(count(), 1); assert.equal(has(result, 'native-vector-review-required'), expected);
        assert.equal(has(result, 'native-raster-not-extracted'), expected);
    }
});
test('falha ou inspeção legada avisa sobre verificação vetorial indisponível sem expor erro', async () => {
    for (const inspect of [async () => { throw new Error('SEGREDO_FICTICIO'); }, async () => ({ raster: false })]) {
        const { page, adapter } = setup([]); adapter.inspectVisualContent = inspect;
        const result = await pipeline.extractPage(page, 1, 'hybrid', { core, pdfjs: adapter, library });
        assert.ok(has(result, 'native-vector-detection-unavailable'));
        assert.ok(has(result, 'native-raster-detection-unavailable'));
        assert.doesNotMatch(JSON.stringify(result), /SEGREDO_FICTICIO/);
    }
    const { page, adapter } = setup([]); delete adapter.inspectVisualContent; adapter.hasRasterImages = async () => false;
    const result = await pipeline.extractPage(page, 1, 'fast', { core, pdfjs: adapter, library });
    assert.ok(has(result, 'native-vector-detection-unavailable'));
    assert.ok(!has(result, 'native-raster-detection-unavailable'));
    await assert.rejects(pdfjs.inspectVisualContent({ async getOperatorList() { return { fnArray: [] }; } }, { OPS: { paintImageXObject: 85 } }), /indisponível/);
});
test('cancelamento e limites são propagados pela inspeção', async () => {
    const { page, adapter } = setup([]);
    const controller = new AbortController(); let start;
    const started = new Promise(resolve => { start = resolve; });
    adapter.inspectVisualContent = () => { start(); return new Promise(() => {}); };
    const pending = pipeline.extractPage(page, 1, 'fast', { core, pdfjs: adapter, library, signal: controller.signal });
    await started; controller.abort(); await assert.rejects(pending, { name: 'AbortError' });
    adapter.inspectVisualContent = async () => { const error = new Error('limite'); error.code = 'PDF_RESOURCE_LIMIT'; throw error; };
    await assert.rejects(pipeline.extractPage(page, 1, 'hybrid', { core, pdfjs: adapter, library }), { code: 'PDF_RESOURCE_LIMIT' });
});

test('OCR e híbrido raster preservam alerta vetorial, inspecionando uma única vez', async () => {
    for (const mode of ['ocr', 'hybrid']) {
        const { page, adapter, count } = setup([85, 91]);
        let calls = 0;
        const ocr = { async recognizePage() { calls++; return core.createPageResult({ pageNumber: 1, engine: 'tesseract.js', blocks: [{ text: 'Texto reconhecido fictício' }] }); } };
        const result = await pipeline.extractPage(page, 1, mode, { core, pdfjs: adapter, library, ocr });
        assert.equal(count(), 1); assert.equal(calls, 1);
        assert.ok(has(result, 'native-vector-review-required'));
    }
});
test('OCR prossegue com aviso quando a inspeção visual falha', async () => {
    const { page, adapter } = setup([]);
    adapter.inspectVisualContent = async () => { throw new Error('erro interno'); };
    let calls = 0;
    const ocr = { async recognizePage() { calls++; return core.createPageResult({ pageNumber: 1, engine: 'tesseract.js', blocks: [{ text: 'Texto fictício' }] }); } };
    const result = await pipeline.extractPage(page, 1, 'ocr', { core, pdfjs: adapter, library, ocr });
    assert.equal(calls, 1); assert.ok(has(result, 'native-vector-detection-unavailable'));
});
