'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const core = require('../../public/assets/js/modules/skills/pdf-intelligence-core.js');
const tesseract = require('../../public/assets/js/modules/skills/pdf-intelligence-tesseract.js');

async function recognize(data, settings) {
    const previous = { App: globalThis.App, document: globalThis.document, Tesseract: globalThis.Tesseract };
    globalThis.App = { PdfIntelligenceCore: core };
    globalThis.document = { createElement() { return { width: 0, height: 0, getContext() { return { fillRect() {} }; } }; } };
    globalThis.Tesseract = { async createWorker() { return { async recognize() { return { data }; }, async terminate() {} }; } };
    const adapter = tesseract.createAdapter();
    try {
        return await adapter.recognizePage({
            getViewport({ scale }) { return { width: 200 * scale, height: 100 * scale }; },
            render() { return { promise: Promise.resolve(), cancel() {} }; }
        }, 1, settings);
    } finally {
        await adapter.terminate();
        Object.assign(globalThis, previous);
    }
}

const box = (x0, y0, x1, y1) => ({ x0, y0, x1, y1 });
const word = (text, confidence, bbox) => ({ text, confidence, bbox });

test('OCR exige conferência mesmo quando informa alta confiança', async () => {
    const page = await recognize({ lines: [{ text: 'REU FICTICIO', confidence: 99 }], words: [word('REU', 99), word('FICTICIO', 99)] });
    assert.ok(page.occurrences.some(item => item.code === 'ocr-human-review-required' && item.severity === 'warning'));
    assert.match(core.normalizeMarkdown({ pages: [page] }), /Texto produzido por OCR; confira caracteres e campos no PDF original/);
});

test('palavra com confiança baixa marca apenas a linha correspondente', async () => {
    const page = await recognize({
        lines: [
            { text: 'NOME FICTÍCIO', confidence: 98, bbox: box(10, 10, 190, 30) },
            { text: 'VALOR R$ 180,00', confidence: 90, bbox: box(10, 50, 190, 70) }
        ],
        words: [word('NOME', 99, box(10, 10, 50, 30)), word('180,00', 9, box(100, 50, 160, 70))]
    });
    const low = page.occurrences.filter(item => item.code === 'ocr-low-confidence-block');
    assert.deepEqual(low.map(item => item.blockId), [page.blocks[1].id]);
    assert.match(core.normalizeMarkdown({ pages: [page] }), /VALOR R\$ 180,00\n\[Trecho com baixa confiança/);
    assert.doesNotMatch(core.normalizeMarkdown({ pages: [page] }), /NOME FICTÍCIO\n\[Trecho com baixa confiança/);
});

test('hierarquia de palavras associa baixa confiança mesmo sem caixas', async () => {
    const uncertain = word('fictício', 12);
    const page = await recognize({ lines: [{ text: 'Nome fictício', confidence: 90, words: [uncertain] }] });
    assert.ok(page.occurrences.some(item => item.code === 'ocr-low-confidence-block' && item.blockId === page.blocks[0].id));
    assert.ok(!page.occurrences.some(item => item.code === 'ocr-low-confidence-unlocated'));
});

test('baixa confiança sem geometria ou vínculo gera aviso na página', async () => {
    const page = await recognize({ lines: [{ text: 'Valor fictício', confidence: 90 }], words: [word('fictício', 10)] });
    assert.ok(page.occurrences.some(item => item.code === 'ocr-low-confidence-unlocated'));
    assert.match(core.normalizeMarkdown({ pages: [page] }), /ocorrências de extração/);
});

test('caixas sobrepostas ambiguamente não atribuem a baixa confiança à linha errada', async () => {
    const page = await recognize({
        lines: [{ text: 'Linha A', confidence: 90, bbox: box(10,10,180,30) }, { text: 'Linha B', confidence: 90, bbox: box(10,10,180,30) }],
        words: [word('A', 9, box(30,10,40,30))]
    });
    assert.ok(page.occurrences.some(item => item.code === 'ocr-low-confidence-unlocated'));
    assert.ok(!page.occurrences.some(item => item.code === 'ocr-low-confidence-block'));
});

test('confiança ausente ou inválida não é convertida em confiança alta ou zero', async () => {
    for (const confidence of [null, undefined, '', -1, 101, 'invalid']) {
        const page = await recognize({ lines: [{ text: 'Texto fictício', confidence: 90 }], words: [word('fictício', confidence)] });
        assert.ok(page.occurrences.some(item => item.code === 'ocr-word-confidence-unavailable'));
        assert.ok(!page.occurrences.some(item => item.code === 'ocr-low-confidence-block'));
    }
    const noWords = await recognize({ text: 'Texto fictício' });
    assert.ok(noWords.occurrences.some(item => item.code === 'ocr-word-confidence-unavailable'));
});

test('tabela OCR não substitui ordinal divergente no texto extraído', async () => {
    const words = [
        word('ITEM', 95, box(20,20,50,40)), word('QTD',95,box(150,20,180,40)), word('VALOR',95,box(260,20,310,40)),
        word('1o',95,box(20,70,35,90)), word('2',95,box(150,70,160,90)), word('R$',95,box(260,70,280,90)), word('100,00',95,box(285,70,320,90)),
        word('SERVICO',95,box(20,120,65,140)), word('3',95,box(150,120,160,140)), word('R$',95,box(260,120,280,140)), word('200,00',95,box(285,120,320,140))
    ];
    const lines = [
        { text: 'ITEM QTD VALOR', confidence: 95, bbox: box(20,20,320,40) },
        { text: '1º 2 R$ 100,00', confidence: 95, bbox: box(20,70,320,90) },
        { text: 'SERVICO 3 R$ 200,00', confidence: 95, bbox: box(20,120,320,140) }
    ];
    const page = await recognize({ lines, words });
    assert.deepEqual(page.blocks.map(block => block.text), lines.map(line => line.text));
    assert.ok(page.occurrences.some(item => item.code === 'ocr-table-structure-unverified'));
    assert.ok(!page.blocks.some(block => block.type === 'table'));
});

test('baixa confiança de uma palavra marca a tabela reconstruída', async () => {
    const words = [
        word('ITEM', 95, box(20,20,50,40)), word('QTD',95,box(150,20,180,40)), word('VALOR',95,box(260,20,310,40)),
        word('SERVICO',95,box(20,70,65,90)), word('2',95,box(150,70,160,90)), word('R$',95,box(260,70,280,90)), word('100,00',70,box(285,70,320,90)),
        word('OUTRO',95,box(20,120,65,140)), word('3',95,box(150,120,160,140)), word('R$',95,box(260,120,280,140)), word('200,00',95,box(285,120,320,140))
    ];
    const lines = [
        { text:'ITEM QTD VALOR',confidence:95,bbox:box(20,20,320,40) },
        { text:'SERVICO 2 R$ 100,00',confidence:95,bbox:box(20,70,320,90) },
        { text:'OUTRO 3 R$ 200,00',confidence:95,bbox:box(20,120,320,140) }
    ];
    const page = await recognize({ lines, words }, { minBlockConfidence: 0.8 });
    assert.equal(page.blocks.length, 1);
    assert.equal(page.blocks[0].type, 'table');
    assert.ok(page.occurrences.some(item => item.code === 'ocr-low-confidence-block' && item.blockId === page.blocks[0].id));
    assert.match(core.normalizeMarkdown({ pages: [page] }), /Trecho com baixa confiança/);
});
