'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const core = require('../../public/assets/js/modules/skills/pdf-intelligence-core.js');
const pipeline = require('../../public/assets/js/modules/skills/pdf-intelligence-pipeline.js');

const box = { x: 0.1, y: 0.1, width: 0.7, height: 0.03 };
const nativePage = blocks => core.createPageResult({ pageNumber: 1, engine: 'pdf.js', blocks });
const oxrPage = blocks => core.createPageResult({ pageNumber: 1, engine: 'oxr', blocks });

async function reconcile(native, oxr) {
    return pipeline.extractPage({ getAnnotations: async () => [] }, 1, 'oxr', {
        core, pdfjs: { extractNativePage: async () => native }, oxrPages: [oxr]
    });
}

test('OXR preserva a negação divergente do PDF.js com proveniência e associação espacial', async () => {
    const page = await reconcile(nativePage([{ text: 'O réu não deve comparecer.', coordinates: box }]), oxrPage([{ text: 'O réu deve comparecer.', coordinates: box }]));
    assert.deepEqual(page.blocks.map(block => block.text).sort(), ['O réu deve comparecer.', 'O réu não deve comparecer.']);
    const note = page.occurrences.find(item => item.code === 'native-text-preserved-alongside-engine');
    assert.ok(note);
    assert.deepEqual(note.engines, ['pdf.js', 'oxr']);
    assert.ok(page.blocks.some(block => block.id === note.blockId && block.engine === 'pdf.js'));
    assert.ok(page.blocks.some(block => block.id === note.relatedBlockId && block.engine === 'oxr'));
    assert.ok(page.occurrences.some(item => item.code === 'engine-text-divergence'));
    assert.ok(page.alternatives.some(item => item.engine === 'pdf.js'));
    const markdown = core.normalizeMarkdown({ pages: [page] });
    assert.match(markdown, /O réu não deve comparecer\./);
    assert.match(markdown, /O réu deve comparecer\./);
    assert.match(markdown, /Leitura PDF\.js na mesma região de uma leitura OXR/);
    assert.match(markdown, /Leitura OXR na mesma região de uma leitura PDF\.js/);
    assert.doesNotMatch(markdown, /Leitura OCR na mesma região/);
});

test('OXR vazio não descarta texto nativo nem transforma ausência em leitura confirmada', async () => {
    const page = await reconcile(nativePage([{ text: 'Decisão fictícia.', coordinates: box }]), oxrPage([]));
    assert.deepEqual(page.blocks.map(block => block.text), ['Decisão fictícia.']);
    const note = page.occurrences.find(item => item.code === 'native-text-preserved-alongside-engine');
    assert.ok(note);
    assert.equal(note.relatedBlockId, null);
    assert.deepEqual(note.engines, ['pdf.js', 'oxr']);
});

test('blocos nativos suplementares não reordenam a leitura OCR em duas colunas', async () => {
    const columnBlock = (text, x, y, engine) => ({
        text,
        type: 'text',
        engine,
        coordinates: { x, y, width: 0.12, height: 0.025 }
    });
    const native = nativePage([columnBlock('RODAPE FICTICIO', 0.1, 0.9, 'pdf.js')]);
    const ocr = oxrPage([
        columnBlock('COLUNA A LINHA 1', 0.1, 0.1, 'oxr'),
        columnBlock('COLUNA A LINHA 2', 0.1, 0.2, 'oxr'),
        columnBlock('COLUNA B LINHA 1', 0.6, 0.1, 'oxr'),
        columnBlock('COLUNA B LINHA 2', 0.6, 0.2, 'oxr')
    ]);
    const page = await reconcile(native, ocr);
    assert.deepEqual(page.blocks.map(block => block.text), [
        'COLUNA A LINHA 1', 'COLUNA A LINHA 2',
        'COLUNA B LINHA 1', 'COLUNA B LINHA 2',
        'RODAPE FICTICIO'
    ]);
    const note = page.occurrences.find(item => item.code === 'native-text-preserved-alongside-engine');
    assert.ok(note);
    assert.match(note.message, /após os blocos do motor para preservar a ordem reportada/);
});

test('híbrido com Tesseract preserva a ordem OCR em duas colunas e anexa rodapé nativo', async () => {
    const columnBlock = (text, x, y, engine) => ({
        text,
        type: 'text',
        engine,
        coordinates: { x, y, width: 0.12, height: 0.025 }
    });
    const page = await pipeline.extractPage({}, 1, 'hybrid', {
        core,
        pdfjs: {
            async extractNativePage() {
                return nativePage([columnBlock('RODAPE FICTICIO', 0.1, 0.9, 'pdf.js')]);
            },
            async hasRasterImages() { return true; }
        },
        ocr: {
            async recognizePage() {
                return core.createPageResult({ pageNumber: 1, engine: 'tesseract.js', blocks: [
                    columnBlock('COLUNA A LINHA 1', 0.1, 0.1, 'tesseract.js'),
                    columnBlock('COLUNA A LINHA 2', 0.1, 0.2, 'tesseract.js'),
                    columnBlock('COLUNA B LINHA 1', 0.6, 0.1, 'tesseract.js'),
                    columnBlock('COLUNA B LINHA 2', 0.6, 0.2, 'tesseract.js')
                ] });
            }
        }
    });
    assert.deepEqual(page.blocks.map(block => block.text), [
        'COLUNA A LINHA 1', 'COLUNA A LINHA 2',
        'COLUNA B LINHA 1', 'COLUNA B LINHA 2',
        'RODAPE FICTICIO'
    ]);
    const note = page.occurrences.find(item => item.code === 'native-text-preserved-alongside-ocr');
    assert.ok(note);
    assert.match(note.message, /após os blocos rasterizados para preservar a ordem reportada/);
});

test('OXR deduplica apenas texto integral canônico com sobreposição suficiente', async () => {
    const page = await reconcile(nativePage([{ text: 'OFÍCIO FICTÍCIO', coordinates: box }]), oxrPage([{ text: 'OFI\u0301CIO FICTI\u0301CIO', coordinates: box }]));
    assert.equal(page.blocks.length, 1);
    assert.equal(page.occurrences.some(item => item.code === 'native-text-preserved-alongside-engine'), false);
    const elsewhere = await reconcile(nativePage([{ text: 'Mesmo texto', coordinates: box }]), oxrPage([{ text: 'Mesmo texto', coordinates: { x: 0.1, y: 0.8, width: 0.7, height: 0.03 } }]));
    assert.equal(elsewhere.blocks.length, 2);
    assert.ok(elsewhere.occurrences.some(item => item.code === 'native-text-preserved-alongside-engine'));
});

test('ausência de coordenadas impede deduplicação mesmo para texto igual', async () => {
    const page = await reconcile(nativePage([{ text: 'Identificador fictício' }]), oxrPage([{ text: 'Identificador fictício' }]));
    assert.equal(page.blocks.length, 2);
    const note = page.occurrences.find(item => item.code === 'native-text-preserved-alongside-engine');
    assert.ok(note);
    assert.equal(note.relatedBlockId, null);
});

test('limite de comparações preserva integralmente as leituras sem associação especulativa', async () => {
    const native = Array.from({ length: 708 }, (_, index) => ({ text: 'Nativo fictício ' + index, coordinates: box }));
    const oxr = Array.from({ length: 707 }, (_, index) => ({ text: 'OXR fictício ' + index, coordinates: box }));
    const page = await reconcile(nativePage(native), oxrPage(oxr));
    const limit = page.occurrences.find(item => item.code === 'reconciliation-comparison-limit');
    assert.ok(limit);
    assert.deepEqual(limit.engines, ['pdf.js', 'oxr']);
    assert.equal(page.blocks.length, native.length + oxr.length);
    const preserved = page.occurrences.filter(item => item.code === 'native-text-preserved-alongside-engine');
    assert.equal(preserved.length, native.length);
    assert.ok(preserved.every(item => item.relatedBlockId === null));
});
