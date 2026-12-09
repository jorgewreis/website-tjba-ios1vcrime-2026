'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const core = require('../../public/assets/js/modules/skills/pdf-intelligence-core.js');
const pipeline = require('../../public/assets/js/modules/skills/pdf-intelligence-pipeline.js');
const pdfFixtures = require('./pdf-intelligence-fixtures.js');

function assertContractBlock(block, expected) {
    assert.equal(block.pageNumber, expected.pageNumber);
    assert.equal(block.order, expected.order);
    assert.equal(block.type, expected.type);
    assert.equal(block.text, expected.text);
    assert.deepEqual(block.coordinates, expected.coordinates);
    assert.equal(block.engine, expected.engine);
    assert.equal(block.engineVersion, expected.engineVersion);
    assert.equal(block.confidence, expected.confidence);
}

test('corpus sintético inclui gabaritos híbridos de audiência e conflito de horário', () => {
    const corpus = pdfFixtures.createCorpus();
    const decode = bytes => Buffer.from(bytes).toString('latin1');

    assert.equal(corpus.groundTruth.rasterFooterHybrid.date, '18/12/2026');
    assert.equal(corpus.groundTruth.rasterFooterHybrid.time, '14h30');
    assert.equal(corpus.groundTruth.rasterFooterHybrid.footerOccurrences, 1);
    assert.equal(corpus.groundTruth.staleOcrTimeConflict.visibleTime, '14h30');
    assert.equal(corpus.groundTruth.staleOcrTimeConflict.staleNativeTime, '14h00');
    assert.equal(corpus.groundTruth.staleOcrTimeConflict.confirmedTime, null);

    assert.match(decode(corpus.rasterFooterHybrid), /^%PDF-1\.4/);
    assert.match(decode(corpus.rasterFooterHybrid), /RODAPE FICTICIO - PAGINA 1/);
    assert.match(decode(corpus.rasterFooterHybrid), /\/Subtype \/Image/);
    assert.equal((decode(corpus.rasterFooterHybrid).match(/\/Type \/Page \/Parent/g) || []).length, 1);

    assert.match(decode(corpus.staleOcrTimeConflict), /14h00/);
    assert.match(decode(corpus.staleOcrTimeConflict), /3 Tr /);
    assert.equal((decode(corpus.staleOcrTimeConflict).match(/\/Type \/Page \/Parent/g) || []).length, 1);
});

test('híbrido com rodapé selecionável e corpo rasterizado preserva data/hora, página 1 e rodapé único', async () => {
    const corpus = pdfFixtures.createCorpus();
    const truth = corpus.groundTruth.rasterFooterHybrid;
    const native = core.createPageResult({
        pageNumber: 1,
        engine: 'pdf.js',
        engineVersion: '6.5.438',
        blocks: [{
            order: 0,
            type: 'text',
            text: truth.footer,
            coordinates: { x: 0.05, y: 0.92, width: 0.4, height: 0.04 },
            confidence: null
        }]
    });
    const ocr = core.createPageResult({
        pageNumber: 1,
        engine: 'tesseract.js',
        engineVersion: '7.0.0',
        blocks: [
            {
                order: 0,
                type: 'text',
                text: 'AUDIENCIA FICTICIA 2026',
                coordinates: { x: 0.05, y: 0.12, width: 0.55, height: 0.08 },
                confidence: 0.93
            },
            {
                order: 1,
                type: 'text',
                text: 'DATA 18/12/2026',
                coordinates: { x: 0.05, y: 0.28, width: 0.35, height: 0.08 },
                confidence: 0.94
            },
            {
                order: 2,
                type: 'text',
                text: 'HORARIO 14h30',
                coordinates: { x: 0.05, y: 0.44, width: 0.3, height: 0.08 },
                confidence: 0.95
            }
        ]
    });

    const result = await pipeline.extractPage({}, 1, 'hybrid', {
        core,
        pdfjs: {
            async extractNativePage() { return native; },
            async hasRasterImages() { return true; }
        },
        ocr: {
            async recognizePage() { return ocr; }
        }
    });

    assert.equal(result.pageNumber, truth.pageNumber);
    assert.equal(result.engine, truth.selectedEngine);
    assert.equal(result.engineVersion, '7.0.0');
    assertContractBlock(result.blocks[0], {
        pageNumber: 1,
        order: 0,
        type: 'text',
        text: 'AUDIENCIA FICTICIA 2026',
        coordinates: { x: 0.05, y: 0.12, width: 0.55, height: 0.08 },
        engine: 'tesseract.js',
        engineVersion: '7.0.0',
        confidence: 0.93
    });
    assertContractBlock(result.blocks[2], {
        pageNumber: 1,
        order: 2,
        type: 'text',
        text: 'HORARIO 14h30',
        coordinates: { x: 0.05, y: 0.44, width: 0.3, height: 0.08 },
        engine: 'tesseract.js',
        engineVersion: '7.0.0',
        confidence: 0.95
    });
    assert.ok(result.blocks.some(block => block.text === truth.footer && block.engine === 'pdf.js'));

    const markdown = core.normalizeMarkdown({ title: 'Audiência Fictícia', pages: [result] });
    assert.match(markdown, /Página 1/);
    assert.match(markdown, /18\/12\/2026/);
    assert.match(markdown, /14h30/);
    assert.equal((markdown.match(/RODAPE FICTICIO/gi) || []).length, 1);
    assert.equal(core.validateMarkdown(markdown).valid, true);
});

test('camada OCR antiga 14h00 e horário visível 14h30 ficam rastreáveis sem confirmação automática', async () => {
    const corpus = pdfFixtures.createCorpus();
    const truth = corpus.groundTruth.staleOcrTimeConflict;
    const native = core.createPageResult({
        pageNumber: 1,
        engine: 'pdf.js',
        engineVersion: '6.5.438',
        blocks: [{
            order: 0,
            type: 'text',
            text: 'AUDIENCIA FICTICIA 2026 DATA 18/12/2026 HORARIO 14h00',
            coordinates: { x: 0.05, y: 0.4, width: 0.7, height: 0.08 },
            confidence: null
        }]
    });
    const ocr = core.createPageResult({
        pageNumber: 1,
        engine: 'tesseract.js',
        engineVersion: '7.0.0',
        blocks: [{
            order: 0,
            type: 'text',
            text: 'AUDIENCIA FICTICIA 2026 DATA 18/12/2026 HORARIO 14h30',
            coordinates: { x: 0.05, y: 0.4, width: 0.7, height: 0.08 },
            confidence: 0.91
        }]
    });

    const result = await pipeline.extractPage({}, 1, 'hybrid', {
        core,
        pdfjs: {
            async extractNativePage() { return native; },
            async hasRasterImages() { return true; }
        },
        ocr: {
            async recognizePage() { return ocr; }
        }
    });

    const conflict = result.occurrences.find(item => item.code === truth.occurrenceCode);
    assert.ok(conflict);
    assert.equal(conflict.pageNumber, truth.pageNumber);
    assert.deepEqual(conflict.candidates, [
        { engine: 'pdf.js', values: [truth.staleNativeTime] },
        { engine: 'tesseract.js', values: [truth.visibleTime] }
    ]);
    assert.match(conflict.message, /pdf\.js \[14h00\].*tesseract\.js \[14h30\].*Nenhuma leitura foi confirmada/);

    const markdown = core.normalizeMarkdown({ title: 'Conflito Fictício', pages: [result] });
    assert.match(markdown, /14h00/);
    assert.match(markdown, /14h30/);
    assert.match(markdown, /Não confirmado; confira a página 1/);
    assert.doesNotMatch(markdown, /Horário confirmado/);

    const exportPayload = {
        schemaVersion: '1.1',
        mode: 'hybrid',
        pages: [result],
        occurrences: result.occurrences
    };
    assert.ok(exportPayload.occurrences.some(occurrence => (
        occurrence.code === truth.occurrenceCode
        && occurrence.pageNumber === 1
        && occurrence.candidates.some(candidate => candidate.engine === 'pdf.js' && candidate.values.includes('14h00'))
        && occurrence.candidates.some(candidate => candidate.engine === 'tesseract.js' && candidate.values.includes('14h30'))
    )));
    assert.equal(truth.confirmedTime, null);
});

test('trechos ilegíveis ficam marcados sem inferência automática de horário', () => {
    const page = core.createPageResult({
        pageNumber: 1,
        engine: 'tesseract.js',
        engineVersion: '7.0.0',
        blocks: [{
            order: 0,
            type: 'text',
            text: 'HORARIO ####',
            coordinates: { x: 0.1, y: 0.2, width: 0.3, height: 0.05 },
            confidence: 0.21
        }],
        occurrences: [{
            code: 'ocr-low-confidence-block',
            severity: 'warning',
            blockId: 'p1-b0',
            message: 'Trecho com baixa confiança; confira a página original.'
        }]
    });
    const markdown = core.normalizeMarkdown({ pages: [page] });
    assert.match(markdown, /HORARIO \\#\\#\\#\\#/);
    assert.match(markdown, /Trecho com baixa confiança; confira a página original/);
    assert.doesNotMatch(markdown, /14h30/);
    assert.equal(page.blocks[0].confidence, 0.21);
});
