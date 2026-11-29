'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const core = require('../../public/assets/js/modules/skills/pdf-intelligence-core.js');
const pipeline = require('../../public/assets/js/modules/skills/pdf-intelligence-pipeline.js');

test('giro por página permite zero explícito e preserva padrão nas demais', () => {
    const overrides = Object.assign(Object.create(null), { 2: 0, 3: 180 });
    assert.deepEqual(pipeline.pageRotation(270, overrides, 1), { degrees: 270, explicit: false });
    assert.deepEqual(pipeline.pageRotation(270, overrides, 2), { degrees: 0, explicit: true });
    assert.deepEqual(pipeline.pageRotation(270, overrides, 3), { degrees: 180, explicit: true });
    assert.throws(() => pipeline.pageRotation(270, { 2: 45 }, 2), /rotação/i);
    assert.throws(() => pipeline.pageRotation(270, overrides, 0), /página/i);
});

test('override explícito força OCR no híbrido mesmo com texto nativo e preserva leituras', async () => {
    const box = { x: 0.1, y: 0.1, width: 0.7, height: 0.1 };
    const native = core.createPageResult({ pageNumber: 1, engine: 'pdf.js', blocks: [{ text: 'Nome: ANA FICTICIA DOCUMENTO JUDICIAL FICTICIO', coordinates: box }] });
    const scanned = core.createPageResult({ pageNumber: 1, engine: 'tesseract.js', blocks: [{ text: 'Nome: EVA FICTICIA DOCUMENTO JUDICIAL FICTICIO', coordinates: box }] });
    let calls = 0;
    let selectedAngle;
    const deps = {
        core,
        pdfjs: { async extractNativePage() { return native; }, async hasRasterImages() { return false; } },
        ocr: { async recognizePage(_page, _number, options) { calls += 1; selectedAngle = options.rotationDegrees; return scanned; } }
    };
    const defaultResult = await pipeline.extractPage({}, 1, 'hybrid', { ...deps, ocrRotationDegrees: 0 });
    assert.equal(defaultResult.engine, 'pdf.js');
    assert.equal(calls, 0);
    const forcedResult = await pipeline.extractPage({}, 1, 'hybrid', { ...deps, ocrRotationDegrees: 0, forceOcr: true });
    assert.equal(calls, 1);
    assert.equal(selectedAngle, 0);
    assert.match(core.normalizeMarkdown({ pages: [forcedResult] }), /ANA FICTICIA/);
    assert.match(core.normalizeMarkdown({ pages: [forcedResult] }), /EVA FICTICIA/);
    assert.ok(forcedResult.occurrences.some(item => item.code === 'engine-text-divergence'));
    assert.ok(forcedResult.occurrences.some(item => item.code === 'ocr-manual-rotation' && item.message.includes('0°')));
    assert.match(core.normalizeMarkdown({ pages: [forcedResult] }), /Orientação do OCR:.*0°/);
});

test('página corrigida falha fechada se OCR está ausente ou falha', async () => {
    const native = core.createPageResult({ pageNumber: 1, engine: 'pdf.js', blocks: [{ text: 'FICTÍCIO' }] });
    const deps = { core, forceOcr: true, pdfjs: { async extractNativePage() { return native; } } };
    await assert.rejects(pipeline.extractPage({}, 1, 'hybrid', deps), { code: 'PDF_PAGE_OCR_FAILED' });
    await assert.rejects(pipeline.extractPage({}, 1, 'ocr', { ...deps, ocr: { async recognizePage() { throw new Error('texto privado não deve escapar'); } } }), error => error.code === 'PDF_PAGE_OCR_FAILED' && !error.message.includes('texto privado'));
});

test('modo rápido não inicia OCR mesmo se o chamador tentar forçar', async () => {
    const native = core.createPageResult({ pageNumber: 1, engine: 'pdf.js', blocks: [{ text: 'TEXTO FICTÍCIO' }] });
    let calls = 0;
    const result = await pipeline.extractPage({}, 1, 'fast', {
        core, forceOcr: true, ocrRotationDegrees: 90,
        pdfjs: { async extractNativePage() { return native; } },
        ocr: { async recognizePage() { calls += 1; } }
    });
    assert.equal(result.engine, 'pdf.js');
    assert.equal(calls, 0);
});

test('cancelamento permanece efetivo ao forçar OCR no híbrido', async () => {
    const native = core.createPageResult({ pageNumber: 1, engine: 'pdf.js', blocks: [{ text: 'FICTÍCIO' }] });
    const controller = new AbortController();
    let entered;
    const ready = new Promise(resolve => { entered = resolve; });
    const pending = pipeline.extractPage({}, 1, 'hybrid', {
        core, forceOcr: true, signal: controller.signal,
        pdfjs: { async extractNativePage() { return native; } },
        ocr: { recognizePage() { entered(); return new Promise(() => {}); } }
    });
    await ready;
    controller.abort();
    await assert.rejects(pending, { name: 'AbortError' });
});
