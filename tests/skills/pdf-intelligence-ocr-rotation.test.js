'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const core = require('../../public/assets/js/modules/skills/pdf-intelligence-core.js');
const pipeline = require('../../public/assets/js/modules/skills/pdf-intelligence-pipeline.js');
const tesseract = require('../../public/assets/js/modules/skills/pdf-intelligence-tesseract.js');

async function withAdapter(callback) {
    const before = { document: globalThis.document, Tesseract: globalThis.Tesseract, App: globalThis.App };
    globalThis.App = { PdfIntelligenceCore: core };
    globalThis.document = { createElement() { return { width: 0, height: 0, getContext() { return { fillRect() {} }; } }; } };
    globalThis.Tesseract = { async createWorker() { return { async recognize() { return { data: {
        lines: [{ text: 'TEXTO FICTÍCIO', confidence: 95, bbox: { x0: 80, y0: 20, x1: 160, y1: 60 } }],
        words: [{ text: 'TEXTO', confidence: 95, bbox: { x0: 80, y0: 20, x1: 120, y1: 60 } }]
    } }; }, async terminate() {} }; } };
    const adapter = tesseract.createAdapter();
    try { return await callback(adapter); }
    finally { await adapter.terminate(); Object.assign(globalThis, before); }
}

function fakePage(originalRotation = 90) {
    const calls = [];
    return {
        rotate: originalRotation,
        calls,
        getViewport(options) {
            const rotation = options.rotation === undefined ? originalRotation : options.rotation;
            calls.push({ ...options, rotation });
            return { rotation, width: (rotation % 180 ? 100 : 200) * options.scale, height: (rotation % 180 ? 200 : 100) * options.scale };
        },
        render() { return { promise: Promise.resolve(), cancel() {} }; }
    };
}

test('OCR acrescenta 90 graus à rotação preexistente e devolve caixas na viewport original', async () => {
    await withAdapter(async adapter => {
        const page = fakePage(90);
        const result = await adapter.recognizePage(page, 1, { rotationDegrees: 90, scale: 2 });
        assert.deepEqual(page.calls, [{ scale: 1, rotation: 90 }, { scale: 1, rotation: 180 }, { scale: 2, rotation: 180 }]);
        assert.deepEqual([result.raster.width, result.raster.height], [400, 200]);
        const box = result.blocks[0].coordinates;
        for (const [actual, expected] of [[box.x, 0.1], [box.y, 0.6], [box.width, 0.2], [box.height, 0.2]]) assert.ok(Math.abs(actual - expected) < 1e-9);
        assert.ok(result.occurrences.some(item => item.code === 'ocr-manual-rotation' && item.severity === 'info' && item.message.includes('90°')));
        assert.match(core.normalizeMarkdown({ pages: [result] }), /Orientação do OCR:.*90°/);
        assert.equal(page.rotate, 90);
    });
});

test('OCR sem rotação adicional preserva a viewport nativa e não registra giro', async () => {
    await withAdapter(async adapter => {
        const page = fakePage(90);
        const result = await adapter.recognizePage(page, 1, {});
        assert.deepEqual(page.calls, [{ scale: 1, rotation: 90 }, { scale: 2, rotation: 90 }]);
        assert.ok(!result.occurrences.some(item => item.code === 'ocr-manual-rotation'));
    });
});

test('caixas OCR revertem giros adicionais de 180 e 270 graus para a viewport original', async () => {
    await withAdapter(async adapter => {
        for (const [angle, expected] of [[180, [0.6, 0.7, 0.2, 0.2]], [270, [0.85, 0.4, 0.1, 0.4]]]) {
            const result = await adapter.recognizePage(fakePage(0), 1, { rotationDegrees: angle, scale: 2 });
            const box = result.blocks[0].coordinates;
            [box.x, box.y, box.width, box.height].forEach((value, index) => assert.ok(Math.abs(value - expected[index]) < 1e-9));
            assert.ok(result.occurrences.some(item => item.code === 'ocr-manual-rotation' && item.message.includes(angle + '°')));
        }
    });
});

test('rotações inválidas são rejeitadas antes de ler a página ou iniciar OCR', async () => {
    await withAdapter(async adapter => {
        for (const angle of [-90, 45, 360, '90', null, NaN]) {
            const page = fakePage();
            await assert.rejects(adapter.recognizePage(page, 1, { rotationDegrees: angle }), /rotação/i);
            assert.equal(page.calls.length, 0);
        }
    });
});

test('OCR recusa geometria não verificável antes de renderizar', async () => {
    await withAdapter(async adapter => {
        let renderCalled = false;
        const page = { rotate: 0, getViewport() { return { width: 200, height: 100, rotation: 0 }; }, render() { renderCalled = true; } };
        await assert.rejects(adapter.recognizePage(page, 1, { rotationDegrees: 90 }), /geometria/i);
        assert.equal(renderCalled, false);
    });
});

test('pipeline encaminha giro apenas ao OCR e rejeita entrada inválida', async () => {
    const native = core.createPageResult({ pageNumber: 1, engine: 'pdf.js', blocks: [{ text: 'FICTÍCIO' }] });
    let rotation;
    const dependencies = { core, pdfjs: { async extractNativePage() { return native; } }, ocr: { async recognizePage(_page, _number, options) { rotation = options.rotationDegrees; return core.createPageResult({ pageNumber: 1, engine: 'tesseract.js', blocks: [{ text: 'FICTÍCIO' }] }); } } };
    await pipeline.extractPage({}, 1, 'ocr', { ...dependencies, ocrRotationDegrees: 270 });
    assert.equal(rotation, 270);
    await assert.rejects(pipeline.extractPage({}, 1, 'ocr', { ...dependencies, ocrRotationDegrees: 30 }), /rotação/i);
});

test('cancelamento prévio impede iniciar OCR mesmo com rotação manual', async () => {
    await withAdapter(async adapter => {
        const page = fakePage();
        const controller = new AbortController(); controller.abort();
        await assert.rejects(adapter.recognizePage(page, 1, { rotationDegrees: 90, signal: controller.signal }), { name: 'AbortError' });
        assert.equal(page.calls.length, 0);
    });
});
