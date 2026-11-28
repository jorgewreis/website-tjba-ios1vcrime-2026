'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const MarkdownIt = require('markdown-it');
const core = require('../../public/assets/js/modules/skills/pdf-intelligence-core.js');
const tesseract = require('../../public/assets/js/modules/skills/pdf-intelligence-tesseract.js');
const pdfjs = require('../../public/assets/js/modules/skills/pdf-intelligence-pdfjs.js');

test('renderiza dados fictícios como texto sem ativar HTML, imagens ou links', () => {
    const parser = new MarkdownIt({ html: true, linkify: true });
    const source = '<img src=x onerror=alert(1)> [link](javascript:alert(1)) #texto `código` A | B & C https://example.test www.example.test foo@example.test';
    const output = core.normalizeMarkdown({ title: '<script>x</script>', pages: [{ pageNumber: 1, blocks: [
        { order: 0, type: 'heading', text: '<img src=x>' },
        { order: 1, type: 'paragraph', text: source },
        { order: 2, type: 'list', text: '- [ação](javascript:alert(1))' },
        { order: 3, type: 'table', text: '| Campo | Valor |\n| --- | --- |\n| <img src=x> | [x](javascript:alert(1)) |' }
    ] }] });
    const tokens = parser.parse(output, {}).flatMap(token => [token].concat(token.children || []));
    for (const type of ['html_block', 'html_inline', 'link_open', 'image', 'fence']) assert.ok(!tokens.some(token => token.type === type), type);
    assert.equal(tokens.filter(token => token.type === 'heading_open').length, 3);
    assert.ok(tokens.filter(token => token.type === 'text').map(token => token.content).join(' ').includes(source));
    assert.ok(parser.render(output).includes('&lt;img src=x onerror=alert(1)&gt;'));
});

test('tabela com linhas irregulares permanece texto literal com aviso', () => {
    const parser = new MarkdownIt({ html: true });
    const output = core.normalizeMarkdown({ pages: [{ pageNumber: 1, blocks: [{ order: 0, type: 'table', text: '| A | B |\n| --- | --- |\n| um | dois | extra |' }] }] });
    assert.ok(output.includes('Tabela sem estrutura reconstruída'));
    assert.ok(!parser.parse(output, {}).some(token => token.type === 'table_open'));
    assert.ok(parser.render(output).includes('| um | dois | extra |'));
});

test('células com barras e pipe preservam o texto visual sem criar colunas', () => {
    const parser = new MarkdownIt();
    for (let count = 0; count <= 4; count += 1) {
        const value = 'A' + '\\'.repeat(count) + '|B';
        const encoded = value.replace(/\\/g, '\\\\').replace(/\|/g, '\\|');
        const table = '| Campo | Valor |\n| --- | --- |\n| ' + encoded + ' | FIM |';
        const output = core.normalizeMarkdown({ pages: [{ pageNumber: 1, blocks: [{ order: 0, type: 'table', text: table }] }] });
        const tokens = parser.parse(output, {});
        const cells = tokens.filter(token => token.type === 'inline').map(token => (token.children || []).map(child => child.content).join(''));
        assert.deepEqual(cells.slice(-2), [value, 'FIM'], 'barras=' + count + ': ' + output);
        assert.equal(tokens.filter(token => token.type === 'td_open').length, 2);
    }
});

test('reconstrução OCR preserva barra seguida de pipe até a tabela renderizada', () => {
    const word = (text, x, y, width) => ({ text, confidence: 95, bbox: { x0: x, y0: y, x1: x + width, y1: y + 50 } });
    const words = [word('ITEM', 60, 20, 120), word('QTD', 700, 20, 120), word('VALOR', 1050, 20, 200),
        word('A\\|B', 60, 120, 240), word('2', 700, 120, 30), word('R$', 1050, 120, 70), word('100,00', 1140, 120, 170),
        word('C', 60, 220, 240), word('3', 700, 220, 30), word('R$', 1050, 220, 70), word('200,00', 1140, 220, 170)];
    const table = tesseract.reconstructAlignedTable(words, 1500, 500);
    assert.ok(table);
    const output = core.normalizeMarkdown({ pages: [{ pageNumber: 1, blocks: [{ order: 0, type: 'table', text: table.text }] }] });
    const tokens = new MarkdownIt().parse(output, {});
    const values = tokens.filter(token => token.type === 'inline').map(token => (token.children || []).map(child => child.content).join(''));
    assert.ok(values.includes('A\\|B'));
    assert.equal(tokens.filter(token => token.type === 'td_open').length, 6);
});

test('extração nativa preserva barras e pipe na célula de tabela renderizada', async () => {
    const parser = new MarkdownIt();
    const make = (str, x, y, width = 60) => ({ str, width, height: 10, transform: [1, 0, 0, 10, x, y] });
    for (let count = 0; count <= 4; count += 1) {
        const value = 'A' + '\\'.repeat(count) + '|B';
        const items = [make('ITEM', 72, 730), make('QTD', 260, 730), make('VALOR', 440, 730),
            make(value, 72, 700), make('2', 260, 700, 8), make('R$ 100,00', 440, 700)];
        const result = await pdfjs.extractNativePage({
            async getTextContent() { return { items }; },
            getViewport() { return { width: 612, height: 792, convertToViewportRectangle(rect) { return [rect[0], 792 - rect[1], rect[2], 792 - rect[3]]; } }; }
        }, 1, { version: '6.5.438' });
        assert.ok(result.blocks.some(block => block.type === 'table'));
        const markdown = core.normalizeMarkdown({ pages: [result] });
        const tokens = parser.parse(markdown, {});
        const cells = tokens.filter(token => token.type === 'inline').map(token => (token.children || []).map(child => child.content).join(''));
        assert.ok(cells.includes(value), 'barras=' + count + ': ' + markdown);
        assert.equal(tokens.filter(token => token.type === 'td_open').length, 3, markdown);
    }
});
