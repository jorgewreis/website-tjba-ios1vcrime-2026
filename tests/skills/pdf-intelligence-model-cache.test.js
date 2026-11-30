'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const fs = require('node:fs');
const path = require('node:path');
const core = require('../../public/assets/js/modules/skills/pdf-intelligence-core.js');
const tesseract = require('../../public/assets/js/modules/skills/pdf-intelligence-tesseract.js');

test('o cache OCR é isolado por hash do modelo distribuído e por caminho', async () => {
    const previous = { document: globalThis.document, Tesseract: globalThis.Tesseract, App: globalThis.App };
    const options = [];
    globalThis.App = { PdfIntelligenceCore: core };
    globalThis.document = { createElement() { return { getContext() { return { fillRect() {} }; } }; } };
    globalThis.Tesseract = { async createWorker(_lang, _oem, settings) {
        options.push(settings);
        return { async recognize() { return { data: { lines: [], words: [] } }; }, async terminate() {} };
    } };
    const page = { rotate: 0, getViewport({ scale }) { return { width: 200 * scale, height: 100 * scale, rotation: 0 }; }, render() { return { promise: Promise.resolve(), cancel() {} }; } };
    try {
        for (const basePath of ['/assets/ocr/tesseract/7.0.0/', '/assets/ocr/outra-versao/']) {
            const adapter = tesseract.createAdapter({ basePath });
            try { await adapter.recognizePage(page, 1); } finally { await adapter.terminate(); }
        }
        assert.equal(options.length, 2);
        const model = fs.readFileSync(path.join(__dirname, '../../public/assets/ocr/tesseract/7.0.0/lang/tessdata-best-e12c65a915945e4c28e237a9b52bc4a8f39a0cec/por.traineddata.gz'));
        const sha256 = crypto.createHash('sha256').update(model).digest('hex');
        assert.ok(options.every(value => value.cachePath.includes(sha256)));
        assert.notEqual(options[0].cachePath, options[1].cachePath);
        assert.notEqual(options[0].langPath, options[1].langPath);
    } finally { Object.assign(globalThis, previous); }
});
