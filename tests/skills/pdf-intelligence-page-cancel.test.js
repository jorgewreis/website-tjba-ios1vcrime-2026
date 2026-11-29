'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const core = require('../../public/assets/js/modules/skills/pdf-intelligence-core.js');
const pipeline = require('../../public/assets/js/modules/skills/pdf-intelligence-pipeline.js');

function deferred() {
    let resolve, reject;
    const promise = new Promise((ok, fail) => { resolve = ok; reject = fail; });
    return { promise, resolve, reject };
}

function signalTracker() {
    const controller = new AbortController();
    const signal = controller.signal;
    const add = signal.addEventListener.bind(signal);
    const remove = signal.removeEventListener.bind(signal);
    let listeners = 0;
    signal.addEventListener = function (type, callback, options) { if (type === 'abort') listeners++; return add(type, callback, options); };
    signal.removeEventListener = function (type, callback, options) { if (type === 'abort') listeners--; return remove(type, callback, options); };
    return { controller, signal, listeners: () => listeners };
}

async function within(promise) {
    let timer;
    try { return await Promise.race([promise, new Promise((_, reject) => { timer = setTimeout(() => reject(new Error('cancelamento bloqueado')), 500); })]); }
    finally { clearTimeout(timer); }
}

function page(engine, text) {
    return core.createPageResult({ pageNumber: 1, engine, blocks: [{ text }] });
}

test('aborto prévio não inicia extração PDF.js', async () => {
    const controller = new AbortController(); controller.abort();
    let calls = 0;
    const result = pipeline.extractPage({}, 1, 'fast', { core, signal: controller.signal, pdfjs: { extractNativePage() { calls++; } } });
    await assert.rejects(result, { name: 'AbortError' });
    assert.equal(calls, 0);
});

test('abortável cancela espera PDF.js pendente, remove listener e absorve resolução tardia', async () => {
    const pending = deferred();
    const tracker = signalTracker();
    const result = pipeline.extractPage({}, 1, 'fast', { core, signal: tracker.signal, pdfjs: { extractNativePage() { return pending.promise; } } });
    assert.equal(tracker.listeners(), 1);
    tracker.controller.abort();
    await assert.rejects(within(result), { name: 'AbortError' });
    assert.equal(tracker.listeners(), 0);
    pending.resolve(page('pdf.js', 'PDF fictício'));
    await new Promise(resolve => setImmediate(resolve));
});

test('helper abortável absorve rejeição tardia e trata signal já abortado', async () => {
    const pending = deferred();
    const tracker = signalTracker();
    const result = pipeline.waitWithAbort(pending.promise, tracker.signal);
    tracker.controller.abort();
    await assert.rejects(within(result), { name: 'AbortError' });
    assert.equal(tracker.listeners(), 0);
    pending.reject(new Error('falha tardia sintética'));
    await new Promise(resolve => setImmediate(resolve));
    const late = deferred();
    await assert.rejects(pipeline.waitWithAbort(late.promise, tracker.signal), { name: 'AbortError' });
    late.reject(new Error('segunda falha tardia sintética'));
    await new Promise(resolve => setImmediate(resolve));
});

test('cancelamento na classificação raster não vira fallback nem inicia OCR', async () => {
    const pending = deferred();
    const tracker = signalTracker();
    let rasterStarted = false; let ocrCalls = 0;
    const result = pipeline.extractPage({}, 1, 'hybrid', {
        core, signal: tracker.signal,
        pdfjs: { async extractNativePage() { return page('pdf.js', 'Texto'); }, hasRasterImages() { rasterStarted = true; return pending.promise; } },
        ocr: { async recognizePage() { ocrCalls++; } }
    });
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(rasterStarted, true);
    tracker.controller.abort();
    await assert.rejects(within(result), { name: 'AbortError' });
    assert.equal(tracker.listeners(), 0);
    assert.equal(ocrCalls, 0);
    pending.reject(new Error('falha raster tardia'));
    await new Promise(resolve => setImmediate(resolve));
});

test('OCR pendente é cancelado mesmo quando adaptador não observa signal', async () => {
    const pending = deferred(); const tracker = signalTracker(); let ocrStarted = false;
    const result = pipeline.extractPage({}, 1, 'ocr', {
        core, signal: tracker.signal,
        pdfjs: { async extractNativePage() { return page('pdf.js', ''); } },
        ocr: { recognizePage() { ocrStarted = true; return pending.promise; } }
    });
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(ocrStarted, true);
    tracker.controller.abort();
    await assert.rejects(within(result), { name: 'AbortError' });
    assert.equal(tracker.listeners(), 0);
    pending.reject(new Error('falha OCR tardia'));
    await new Promise(resolve => setImmediate(resolve));
});

test('helper devolve sucesso e erro original, removendo listener', async () => {
    const tracker = signalTracker();
    assert.equal(await pipeline.waitWithAbort(Promise.resolve('ok'), tracker.signal), 'ok');
    assert.equal(tracker.listeners(), 0);
    const failure = new Error('falha sintética');
    await assert.rejects(pipeline.waitWithAbort(Promise.reject(failure), tracker.signal), error => error === failure);
    assert.equal(tracker.listeners(), 0);
});

test('erro de limite de recursos ou AbortError do adaptador não vira fallback', async () => {
    for (const stage of ['raster', 'ocr']) {
        for (const type of ['PDF_RESOURCE_LIMIT', 'PDF_PAGE_LIMIT', 'PDF_BATCH_PAGE_LIMIT', 'abort']) {
            const failure = new Error('falha sintética');
            if (type === 'abort') failure.name = 'AbortError'; else failure.code = type;
            const result = pipeline.extractPage({}, 1, stage === 'raster' ? 'hybrid' : 'ocr', {
                core,
                pdfjs: { async extractNativePage() { return page('pdf.js', 'Texto'); }, async hasRasterImages() { throw failure; } },
                ocr: { async recognizePage() { throw failure; } }
            });
            await assert.rejects(result, error => error === failure);
        }
    }
});
