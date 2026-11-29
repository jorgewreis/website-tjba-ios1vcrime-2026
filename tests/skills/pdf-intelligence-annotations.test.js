'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const core = require('../../public/assets/js/modules/skills/pdf-intelligence-core.js');
const pipeline = require('../../public/assets/js/modules/skills/pdf-intelligence-pipeline.js');
const text = 'Documento fictício com texto nativo suficiente para classificação da página.';
const pdfjs = {
    async extractNativePage() { return core.createPageResult({ pageNumber: 1, engine: 'pdf.js', blocks: [{ text }] }); },
    async inspectVisualContent() { return { raster: false, vector: false }; }
};
const has = (result, code) => result.occurrences.some(item => item.code === code);
test('anotações geram aviso sem expor conteúdo em todos os modos', async () => {
    for (const mode of ['fast', 'hybrid', 'ocr', 'oxr']) {
        let intent;
        const page = { async getAnnotations(options) { intent = options.intent; return [{ contents: 'SEGREDO_FICTICIO' }]; } };
        const ocr = { async recognizePage() { return core.createPageResult({ pageNumber: 1, engine: 'tesseract.js', blocks: [{ text }] }); } };
        const result = await pipeline.extractPage(page, 1, mode, { core, pdfjs, ocr });
        assert.equal(intent, 'display');
        assert.ok(has(result, 'pdf-annotations-review-required'));
        assert.doesNotMatch(JSON.stringify(result), /SEGREDO_FICTICIO/);
        assert.match(core.normalizeMarkdown({ title: 'Fictício', pages: [result] }), /Anotações podem não estar representadas/);
    }
});
test('sem anotações não produz aviso e falhas não expõem detalhes', async () => {
    const empty = await pipeline.extractPage({ async getAnnotations() { return []; } }, 1, 'fast', { core, pdfjs });
    assert.ok(!has(empty, 'pdf-annotations-review-required'));
    for (const page of [{}, { async getAnnotations() { throw new Error('SEGREDO_FICTICIO'); } }, { async getAnnotations() { return null; } }]) {
        const result = await pipeline.extractPage(page, 1, 'fast', { core, pdfjs });
        assert.ok(has(result, 'pdf-annotations-detection-unavailable'));
        assert.doesNotMatch(JSON.stringify(result), /SEGREDO_FICTICIO/);
        assert.match(core.normalizeMarkdown({ title: 'Fictício', pages: [result] }), /Anotações não verificadas/);
    }
});
test('cancelamento e limite durante inspeção de anotações interrompem processamento', async () => {
    const controller = new AbortController(); let start;
    const started = new Promise(resolve => { start = resolve; });
    const page = { getAnnotations() { start(); return new Promise(() => {}); } };
    const pending = pipeline.extractPage(page, 1, 'fast', { core, pdfjs, signal: controller.signal });
    await started; controller.abort(); await assert.rejects(pending, { name: 'AbortError' });
    page.getAnnotations = async () => { const error = new Error('limite'); error.code = 'PDF_RESOURCE_LIMIT'; throw error; };
    await assert.rejects(pipeline.extractPage(page, 1, 'fast', { core, pdfjs }), { code: 'PDF_RESOURCE_LIMIT' });
});
