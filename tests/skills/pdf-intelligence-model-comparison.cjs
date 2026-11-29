'use strict';
// Comparação exploratória de modelos locais; somente PDFs fictícios.
const fs = require('node:fs');
const path = require('node:path');
const { loadModels } = require('./pdf-intelligence-cgroup-models.cjs');
const { readMemory } = require('./pdf-intelligence-cgroup.cjs');
const root = fs.realpathSync(path.resolve(__dirname, '../..'));
const moduleName = process.env.PDFI_PLAYWRIGHT_MODULE || path.join(root, 'tests/ata/node_modules/playwright-core');
const { chromium } = require(path.isAbsolute(moduleName) || moduleName.startsWith('.') ? path.resolve(process.cwd(), moduleName) : moduleName);
const modelUrl = '/assets/ocr/tesseract/7.0.0/lang/tessdata-best-e12c65a915945e4c28e237a9b52bc4a8f39a0cec/por.traineddata.gz';
const currentModelPath = path.join(root, 'public', modelUrl.slice(1));
const order = process.env.PDFI_COMPARE_ORDER || 'atual-primeiro';
const only = process.env.PDFI_COMPARE_ONLY || '';
const models = loadModels({ only, order, currentPath: currentModelPath, alternativePath: process.env.PDFI_ALTERNATIVE_MODEL, alternativeSha256: process.env.PDFI_ALTERNATIVE_MODEL_SHA256 });
const html = `<!doctype html><html lang="pt-BR"><meta charset="utf-8"><title>Comparação OCR sintética</title><script src="/assets/ocr/tesseract/7.0.0/tesseract.min.js"></script><script src="/assets/js/modules/skills/pdf-intelligence-core.js"></script><script src="/assets/js/modules/skills/pdf-intelligence-tesseract.js"></script><script src="/tests/skills/pdf-intelligence-fixtures.js"></script><script src="/tests/skills/pdf-intelligence-metrics.js"></script><script src="/tests/skills/pdf-intelligence-legal-benchmark.js"></script><script src="/tests/skills/pdf-intelligence-model-comparison.js"></script><script type="module" src="/assets/pdf-intelligence/pdfjs/6.5.438/pdfjs-bootstrap.mjs"></script></html>`;

async function measure(browser, model) {
    const context = await browser.newContext({ serviceWorkers: 'block' });
    const page = await context.newPage();
    const errors = []; let modelRequests = 0;
    page.on('pageerror', () => errors.push('erro na página'));
    await page.route('**/*', async route => {
        const url = new URL(route.request().url());
        if (url.protocol !== 'http:' || url.hostname !== 'pdfi.test' || url.port) { errors.push('requisição externa bloqueada'); return route.abort(); }
        if (url.pathname === '/') return route.fulfill({ status: 200, contentType: 'text/html; charset=utf-8', body: html });
        if (url.pathname === modelUrl) { modelRequests++; return route.fulfill({ status: 200, contentType: 'application/gzip', body: model.data }); }
        let base, relative;
        if (url.pathname.startsWith('/assets/')) { base = path.join(root, 'public'); relative = url.pathname.slice(1); }
        else if (url.pathname.startsWith('/tests/skills/')) { base = path.join(root, 'tests/skills'); relative = url.pathname.slice('/tests/skills/'.length); }
        else { errors.push('caminho bloqueado'); return route.abort(); }
        try {
            const resolvedBase = fs.realpathSync(base), file = fs.realpathSync(path.resolve(resolvedBase, decodeURIComponent(relative))), rel = path.relative(resolvedBase, file);
            if (!rel || rel === '..' || rel.startsWith('..' + path.sep) || path.isAbsolute(rel) || !fs.statSync(file).isFile()) throw new Error('invalid');
            const types = { '.js': 'text/javascript', '.mjs': 'text/javascript', '.wasm': 'application/wasm', '.gz': 'application/gzip' };
            return route.fulfill({ status: 200, contentType: types[path.extname(file)] || 'application/octet-stream', body: fs.readFileSync(file) });
        } catch (_) { errors.push('asset local indisponível ou bloqueado'); return route.abort(); }
    });
    try {
        await page.goto('http://pdfi.test/', { waitUntil: 'load' });
        await page.waitForFunction(() => window.pdfjsLib && window.PdfIntelligenceModelComparison && window.PdfIntelligenceLegalBenchmark);
        const samples = await page.evaluate(async () => {
            pdfjsLib.GlobalWorkerOptions.workerSrc = '/assets/pdf-intelligence/pdfjs/6.5.438/build/pdf.worker.min.mjs';
            const ocr = App.PdfIntelligenceTesseract.createAdapter();
            try { return await PdfIntelligenceModelComparison.run({ pdfjsLib, ocr, fixtures: PdfIntelligenceFixtures, metrics: PdfIntelligenceMetrics, evaluator: PdfIntelligenceLegalBenchmark.evaluateLabeledFields }); }
            finally { await ocr.terminate(); }
        });
        if (!modelRequests) errors.push('modelo não solicitado');
        if (samples.length !== 16 || samples.some(sample => !Number.isFinite(sample.cer) || !Number.isFinite(sample.wer) || Object.keys(sample.fields).length !== 5)) errors.push('métricas incompletas');
        return { model: model.name, sha256: model.sha256, bytes: model.data.length, modelRequests, samples, errors };
    } finally { await context.close(); }
}

(async () => {
    const launch = { headless: true };
    if (process.env.PDFI_BROWSER_EXECUTABLE) launch.executablePath = path.resolve(process.env.PDFI_BROWSER_EXECUTABLE);
    const browser = await chromium.launch(launch);
    try {
        const results = [];
        for (const model of models) results.push(await measure(browser, model));
        const errors = results.flatMap(result => result.errors);
        const memory = readMemory();
        process.stdout.write(JSON.stringify({ status: errors.length ? 'FAIL' : 'MEASURED', scope: '16 PDFs fictícios por modelo; uma execução sequencial; não é homologação', order, only: only || null, browser: browser.version(), memory, results, errors }, null, 2) + '\n');
        if (errors.length) process.exitCode = 1;
    } finally { await browser.close(); }
})().catch(error => { process.stderr.write(error.stack + '\n'); process.exitCode = 1; });
