'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const MarkdownIt = require('markdown-it');
const core = require('../../public/assets/js/modules/skills/pdf-intelligence-core.js');

const renderer = new MarkdownIt({ html: true, linkify: true });

test('normalização respeita critérios automatizáveis do canônico Markdown', () => {
    const markdown = core.normalizeMarkdown({
        title: 'Documento jurídico fictício',
        pages: [
            { pageNumber: 2, engine: 'tesseract.js', blocks: [], occurrences: [{ code: 'ocr-human-review', severity: 'warning' }] },
            { pageNumber: 1, engine: 'pdfjs', blocks: [
                { id: 'heading-1', order: 0, type: 'heading', text: 'Identificação' },
                { id: 'paragraph-1', order: 1, type: 'paragraph', text: 'Processo 0000000-00.2026.8.05.0001. Réu fictício: João de Souza. Data: 12/03/2026. Valor: R$ 1.200,50.' },
                { id: 'unordered-list', order: 2, type: 'list', text: '* Primeiro item\n+ Segundo item' },
                { id: 'ordered-list', order: 3, type: 'list', text: '1. Primeiro fundamento\n2. Segundo fundamento\n7. Sétimo fundamento' },
                { id: 'heading-2', order: 4, type: 'heading', text: 'Elementos documentais' },
                { id: 'stamp', order: 5, type: 'stamp', text: 'CARIMBO FICTÍCIO — 12/03/2026' },
                { id: 'signature', order: 6, type: 'signature', text: 'ASSINATURA FICTÍCIA' },
                { id: 'table', order: 7, type: 'table', text: '| Item | Quantidade | Valor |\n| --- | --- | --- |\n| Taxa fictícia | 2 | R$ 100,00 |' }
            ] }
        ]
    });

    assert.deepEqual(core.validateMarkdown(markdown), { valid: true, violations: [] });
    assert.equal(markdown.endsWith('\n'), true);
    assert.doesNotMatch(markdown, /\n{3,}/);

    const tokens = renderer.parse(markdown, {});
    const headings = tokens.flatMap((token, index) => token.type === 'heading_open'
        ? [{ level: Number(token.tag.slice(1)), text: tokens[index + 1].content, markup: token.markup }]
        : []);
    assert.equal(headings.filter(heading => heading.level === 1).length, 1);
    assert.deepEqual(headings.filter(heading => heading.text.startsWith('Página ')).map(heading => heading.text), ['Página 1', 'Página 2']);
    assert.ok(headings.every(heading => heading.level >= 1 && heading.level <= 6 && heading.markup === '#'.repeat(heading.level)));
    assert.deepEqual(tokens.filter(token => token.type === 'bullet_list_open').map(token => token.markup), ['-']);
    assert.deepEqual(tokens.filter(token => token.type === 'ordered_list_open').map(token => token.markup), ['.']);
    assert.equal(tokens.filter(token => token.type === 'table_open').length, 1);
    assert.equal(tokens.filter(token => token.type === 'th_open').length, 3);
    assert.equal(tokens.filter(token => token.type === 'td_open').length, 3);
    for (const type of ['html_block', 'html_inline', 'link_open', 'image', 'fence']) {
        assert.equal(tokens.some(token => token.type === type), false, `não deve criar token ${type} a partir do texto extraído`);
    }

    for (const value of [
        '0000000-00.2026.8.05.0001', 'João de Souza', '12/03/2026', 'R$ 1.200,50',
        'CARIMBO FICTÍCIO', 'ASSINATURA FICTÍCIA', 'Trecho ilegível', 'ocorrências de extração que exigem revisão'
    ]) assert.ok(markdown.includes(value), `conteúdo deve permanecer: ${value}`);
    assert.ok(markdown.indexOf('## Página 1') < markdown.indexOf('## Página 2'));
    assert.match(markdown, /7\\\. Sétimo fundamento/);
});

test('validador rejeita títulos Setext e não confunde separador de tabela', () => {
    for (const underline of ['===', '---']) {
        const result = core.validateMarkdown(`# Documento\n\nTítulo fora do padrão\n${underline}\n\nTexto.`);
        assert.equal(result.valid, false);
        assert.ok(result.violations.some(item => item.code === 'setext-heading'));
    }

    const table = core.validateMarkdown('# Documento\n\n| Campo | Valor |\n| --- | --- |\n| Processo | Fictício |');
    assert.equal(table.valid, true);
});
