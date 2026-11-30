'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const core = require('../../public/assets/js/modules/skills/pdf-intelligence-core.js');
const pipeline = require('../../public/assets/js/modules/skills/pdf-intelligence-pipeline.js');
const pdfjs = require('../../public/assets/js/modules/skills/pdf-intelligence-pdfjs.js');

function adapter(detect) {
    return { async extractNativePage() { return core.createPageResult({ pageNumber: 1, engine: 'pdf.js', blocks: [{ text: 'Texto fictício selecionável' }] }); }, hasRasterImages: detect };
}

test('modo rápido avisa no Markdown quando a página contém imagem não lida', async () => {
    let ocrCalled = false;
    const page = await pipeline.extractPage({}, 1, 'fast', { core, pdfjs: adapter(async () => true), ocr: { async recognizePage() { ocrCalled = true; } } });
    assert.equal(ocrCalled, false);
    assert.ok(page.occurrences.some(item => item.code === 'native-raster-not-extracted' && item.severity === 'warning'));
    assert.match(core.normalizeMarkdown({ pages: [page] }), /Imagem não lida no modo rápido/);
    assert.match(core.normalizeMarkdown({ pages: [page] }), /Texto fictício selecionável/);
});

test('modo rápido mantém texto nativo sem aviso de imagem quando nenhuma é detectada', async () => {
    const page = await pipeline.extractPage({}, 1, 'fast', { core, pdfjs: adapter(async () => false) });
    assert.ok(!page.occurrences.some(item => item.code === 'native-raster-not-extracted' || item.code === 'native-raster-detection-unavailable'));
});

test('falha ou ausência da detecção gera aviso sem expor erro interno', async () => {
    for (const detect of [undefined, async () => { throw new Error('SENTINELA_INTERNA'); }]) {
        const page = await pipeline.extractPage({}, 1, 'fast', { core, pdfjs: adapter(detect) });
        assert.ok(page.occurrences.some(item => item.code === 'native-raster-detection-unavailable'));
        assert.match(core.normalizeMarkdown({ pages: [page] }), /Imagens não verificadas/);
        assert.doesNotMatch(JSON.stringify(page), /SENTINELA_INTERNA/);
    }
});

test('adaptador PDF.js não interpreta inspeção indisponível como ausência de imagem', async () => {
    await assert.rejects(pdfjs.hasRasterImages({}, { OPS: { paintImageXObject: 7 } }), /indisponível/);
    await assert.rejects(pdfjs.hasRasterImages({ async getOperatorList() { return { fnArray: [] }; } }, {}), /indisponível/);
    await assert.rejects(pdfjs.hasRasterImages({ async getOperatorList() { return {}; } }, { OPS: { paintImageXObject: 7 } }), /indisponível/);
});

test('cancelar a inspeção de imagem no modo rápido interrompe sem resultado parcial', async () => {
    const controller = new AbortController();
    let started;
    const ready = new Promise(resolve => { started = resolve; });
    const pending = pipeline.extractPage({}, 1, 'fast', { core, signal: controller.signal, pdfjs: adapter(() => { started(); return new Promise(() => {}); }) });
    await ready;
    controller.abort();
    await assert.rejects(pending, { name: 'AbortError' });
});
