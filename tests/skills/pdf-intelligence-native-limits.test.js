'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const core = require('../../public/assets/js/modules/skills/pdf-intelligence-core.js');
const pdfjs = require('../../public/assets/js/modules/skills/pdf-intelligence-pdfjs.js');
const pipeline = require('../../public/assets/js/modules/skills/pdf-intelligence-pipeline.js');

globalThis.App = globalThis.App || {};
globalThis.App.PdfIntelligenceCore = core;

function page(items, getViewport) {
    return {
        async getTextContent() { return { items }; },
        getViewport: getViewport || (() => ({ width: 612, height: 792, convertToViewportRectangle: rect => rect }))
    };
}

const isResourceLimit = error => error.code === 'PDF_RESOURCE_LIMIT' && /resultado parcial descartado/.test(error.message);

test('fragmentos nativos excedentes são recusados antes de obter viewport ou executar OCR', async () => {
    let viewportCalled = false;
    let ocrCalled = false;
    const tooMany = Array.from({ length: core.RESOURCE_LIMITS.maxNativeTextItemsPerPage + 1 }, () => ({ str: 'X' }));
    const input = page(tooMany, () => { viewportCalled = true; throw new Error('viewport não deveria ser acessada'); });
    for (const mode of ['fast', 'ocr', 'hybrid']) {
        await assert.rejects(pipeline.extractPage(input, 1, mode, {
            core, pdfjs, ocr: { async recognizePage() { ocrCalled = true; throw new Error('OCR não deveria ser chamado'); } }
        }), isResourceLimit);
    }
    assert.equal(viewportCalled, false);
    assert.equal(ocrCalled, false);
});

test('fronteira de dez mil fragmentos é aceita antes da etapa de viewport', async () => {
    const boundary = Array.from({ length: core.RESOURCE_LIMITS.maxNativeTextItemsPerPage }, () => ({ str: 'X' }));
    await assert.rejects(pdfjs.extractNativePage(page(boundary, () => { throw new Error('atingiu viewport'); }), 1), /atingiu viewport/);
});

test('texto nativo maior que o limite do documento é recusado antes do agrupamento', async () => {
    const max = core.RESOURCE_LIMITS.maxTextCharactersPerDocument;
    let viewportCalled = false;
    const viewport = () => { viewportCalled = true; throw new Error('atingiu viewport'); };
    await assert.rejects(pdfjs.extractNativePage(page([{ str: 'x'.repeat(max) }, { str: 'y' }], viewport), 1), isResourceLimit);
    assert.equal(viewportCalled, false);
    await assert.rejects(pdfjs.extractNativePage(page([{ str: 'x'.repeat(max) }], viewport), 1), /atingiu viewport/);
});

test('lista malformada é recusada e texto nativo normal não é truncado', async () => {
    await assert.rejects(pdfjs.extractNativePage({ async getTextContent() { return {}; } }, 1), /lista válida/);
    const items = [{ str: 'PROCESSO FICTÍCIO 0000000-00.2026.8.05.0001', width: 230, height: 10, transform: [10, 0, 0, 10, 72, 700] }];
    const result = await pdfjs.extractNativePage(page(items), 1);
    assert.equal(result.blocks.length, 1);
    assert.equal(result.blocks[0].text, items[0].str);
});
