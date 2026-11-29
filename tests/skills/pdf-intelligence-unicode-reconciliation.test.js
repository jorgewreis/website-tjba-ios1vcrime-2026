'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const core = require('../../public/assets/js/modules/skills/pdf-intelligence-core.js');
const pipeline = require('../../public/assets/js/modules/skills/pdf-intelligence-pipeline.js');

async function compare(nativeText, ocrText) {
    const coordinates = { x: 0.1, y: 0.1, width: 0.6, height: 0.03 };
    const result = (engine, text) => core.createPageResult({ pageNumber: 1, engine, blocks: [{ text, coordinates }] });
    return pipeline.extractPage({}, 1, 'ocr', {
        core,
        pdfjs: { async extractNativePage() { return result('pdf.js', nativeText); } },
        ocr: { async recognizePage() { return result('tesseract.js', ocrText); } }
    });
}

test('reconciliação preserva e sinaliza ordinal e letra diferentes', async () => {
    const page = await compare('1º OFÍCIO CRIMINAL', '1o OFÍCIO CRIMINAL');
    const markdown = core.normalizeMarkdown({ pages: [page] });
    assert.match(markdown, /1º OFÍCIO CRIMINAL/);
    assert.match(markdown, /1o OFÍCIO CRIMINAL/);
    assert.ok(page.occurrences.some(item => item.code === 'engine-text-divergence' && item.severity === 'warning'));
    assert.ok(page.occurrences.some(item => item.code === 'native-text-preserved-alongside-ocr'));
});

test('reconciliação não duplica acento composto e decomposto canonicamente equivalentes', async () => {
    const page = await compare('OFÍCIO', 'OFI\u0301CIO');
    assert.equal(page.blocks.length, 1);
    assert.ok(!page.occurrences.some(item => item.code === 'engine-text-divergence' || item.code === 'native-text-preserved-alongside-ocr'));
});

test('campo nominal sinaliza diferenças Unicode de compatibilidade', () => {
    const result = (engine, text) => core.createPageResult({ pageNumber: 1, engine, blocks: [{ text }] });
    const page = core.reconcilePageResults([
        result('pdf.js', 'Nome: MARIA ¹'),
        result('tesseract.js', 'Nome: MARIA 1')
    ], 'tesseract.js');
    assert.ok(page.occurrences.some(item => item.code === 'critical-field-divergence:named-field'));
});

test('diferença de maiúsculas em nome não é descartada silenciosamente pelo OCR', async () => {
    const page = await compare('Nome: Ana Silva', 'Nome: ANA Silva');
    assert.deepEqual(page.blocks.map(block => block.text).sort(), ['Nome: ANA Silva', 'Nome: Ana Silva']);
    assert.ok(page.occurrences.some(item => item.code === 'native-text-preserved-alongside-ocr'));
});
