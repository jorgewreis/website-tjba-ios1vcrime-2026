'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const core = require('../../public/assets/js/modules/skills/pdf-intelligence-core.js');
const pdfjs = require('../../public/assets/js/modules/skills/pdf-intelligence-pdfjs.js');

const viewport = {
    width: 612, height: 792,
    convertToViewportPoint(x, y) { return [x, 792 - y]; }
};
function item(text, x, y) {
    return { str: text, width: text.length * 6, height: 12, transform: [12, 0, 0, 12, x, y] };
}
function table(top) {
    return [item('ITEM', 72, top), item('QTD', 260, top), item('VALOR', 440, top),
        item('SERVICO', 72, top - 30), item('2', 260, top - 30), item('R$ 100,00', 440, top - 30)];
}
function columns(firstY, first, second) {
    return [item(first + '1', 72, firstY), item(second + '1', 350, firstY),
        item(first + '2', 72, firstY - 25), item(second + '2', 350, firstY - 25)];
}
async function extract(items) {
    return pdfjs.extractNativePage({
        async getTextContent() { return { items }; },
        getViewport() { return viewport; }
    }, 1, { version: 'sintetico' });
}
function simplified(page) {
    return page.blocks.map(block => block.type === 'table' ? 'TABELA' : block.text);
}

test('tabela acima das colunas precede o texto e preserva leitura coluna a coluna', async () => {
    const page = await extract([...table(730), item('SEPARADOR', 72, 650), ...columns(590, 'A', 'B')]);
    assert.deepEqual(simplified(page), ['TABELA', 'SEPARADOR', 'A1', 'A2', 'B1', 'B2']);
    assert.ok(page.occurrences.some(note => note.code === 'possible-multiple-columns'));
    assert.ok(!page.occurrences.some(note => note.code === 'table-reading-order-uncertain'));
    const markdown = core.normalizeMarkdown({ pages: [page] });
    assert.ok(markdown.indexOf('| ITEM |') < markdown.indexOf('SEPARADOR'));
    assert.ok(markdown.indexOf('A2') < markdown.indexOf('B1'));
});

test('tabela entre faixas de colunas mantém ambas em sua ordem', async () => {
    const page = await extract([...columns(730, 'A', 'B'), ...table(640), item('SEPARADOR', 72, 565), ...columns(520, 'C', 'D')]);
    assert.deepEqual(simplified(page), ['A1', 'A2', 'B1', 'B2', 'TABELA', 'SEPARADOR', 'C1', 'C2', 'D1', 'D2']);
    assert.ok(!page.occurrences.some(note => note.code === 'table-reading-order-uncertain'));
});

test('tabela abaixo das colunas permanece após as duas colunas', async () => {
    const page = await extract([...columns(730, 'A', 'B'), item('SEPARADOR', 72, 650), ...table(610)]);
    assert.deepEqual(simplified(page), ['A1', 'A2', 'SEPARADOR', 'B1', 'B2', 'TABELA']);
    assert.ok(!page.occurrences.some(note => note.code === 'table-reading-order-uncertain'));
});

test('tabela contida em uma coluna é inserida nela sem intercalar a outra', async () => {
    const narrowTable = [item('ITEM', 72, 640), item('QTD', 140, 640), item('VALOR', 210, 640),
        item('SERVICO', 72, 610), item('2', 140, 610), item('R$ 100,00', 210, 610)];
    const page = await extract([...columns(730, 'A', 'B'), ...narrowTable, item('SEPARADOR', 72, 565), ...columns(520, 'C', 'D')]);
    assert.deepEqual(simplified(page), ['A1', 'A2', 'TABELA', 'SEPARADOR', 'C1', 'C2', 'B1', 'B2', 'D1', 'D2']);
    assert.ok(page.occurrences.some(note => note.code === 'table-reading-order-uncertain'));
    assert.match(core.normalizeMarkdown({ pages: [page] }), /A ordem da tabela em relação ao texto é incerta/);
});

test('tabela e texto sem colunas mantêm a posição vertical', async () => {
    const page = await extract([...table(730), item('TEXTO POSTERIOR', 72, 640)]);
    assert.deepEqual(simplified(page), ['TABELA', 'TEXTO POSTERIOR']);
    assert.ok(!page.occurrences.some(note => note.code === 'table-reading-order-uncertain'));
});

test('texto sem geometria gera aviso de ordem e não é descartado', async () => {
    const page = await extract([...table(730), item('SEPARADOR', 72, 650), ...columns(590, 'A', 'B'), { str: 'SEM COORDENADAS' }]);
    assert.ok(page.blocks.some(block => block.text.includes('SEM COORDENADAS')));
    assert.ok(page.blocks.some(block => block.type === 'table'));
    assert.ok(page.occurrences.some(note => note.code === 'table-reading-order-uncertain' && note.severity === 'warning'));
});

test('sem tabela o fluxo existente de colunas é preservado', async () => {
    const page = await extract(columns(730, 'A', 'B'));
    assert.deepEqual(simplified(page), ['A1', 'A2', 'B1', 'B2']);
    assert.ok(!page.occurrences.some(note => note.code === 'table-reading-order-uncertain'));
});
