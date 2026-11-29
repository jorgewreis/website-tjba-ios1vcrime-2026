'use strict';

// Prova sintética limitada a /OpenAction: não usa dados judiciais nem serviço remoto.
const fs = require('node:fs');
const path = require('node:path');
const fixture = require('./pdf-intelligence-action-fixture.js');
const root = fs.realpathSync(path.resolve(__dirname, '../..'));
const moduleName = process.env.PDFI_PLAYWRIGHT_MODULE || path.join(root, 'tests/ata/node_modules/playwright-core');
const { chromium } = require(path.isAbsolute(moduleName) || moduleName.startsWith('.') ? path.resolve(moduleName) : moduleName);
const pageUrl = 'http://pdfi.test/tests/skills/pdf-intelligence-integration-smoke.html';

(async () => {
    const launch = { headless: true };
    if (process.env.PDFI_BROWSER_EXECUTABLE) launch.executablePath = path.resolve(process.env.PDFI_BROWSER_EXECUTABLE);
    const browser = await chromium.launch(launch);
    const context = await browser.newContext({ serviceWorkers: 'block' });
    const errors = [];
    let dialogs = 0, sandboxRequests = 0;
    try {
        const page = await context.newPage();
        page.on('dialog', dialog => { dialogs++; dialog.dismiss().catch(() => {}); });
        page.on('pageerror', () => errors.push('erro na página'));
        await page.addInitScript(() => {
            window.__pdfiActionCanaries = [];
            window.alert = value => window.__pdfiActionCanaries.push(String(value));
            window.app = { alert: value => window.__pdfiActionCanaries.push(String(value)) };
        });
        await page.route('**/*', async route => {
            const url = new URL(route.request().url());
            if (url.protocol !== 'http:' || url.hostname !== 'pdfi.test' || url.port) { errors.push('requisição externa bloqueada'); return route.abort(); }
            if (/pdf\.sandbox|quickjs/i.test(url.pathname)) sandboxRequests++;
            let base, relative;
            if (url.pathname.startsWith('/assets/')) { base = path.join(root, 'public'); relative = url.pathname.slice(1); }
            else if (url.pathname.startsWith('/tests/skills/')) { base = path.join(root, 'tests/skills'); relative = url.pathname.slice('/tests/skills/'.length); }
            else { errors.push('rota bloqueada'); return route.abort(); }
            try {
                const canonicalBase = fs.realpathSync(base);
                const file = fs.realpathSync(path.resolve(canonicalBase, decodeURIComponent(relative)));
                const rel = path.relative(canonicalBase, file);
                if (!rel || rel === '..' || rel.startsWith('..' + path.sep) || path.isAbsolute(rel) || !fs.statSync(file).isFile()) throw new Error('invalid');
                const types = { '.css': 'text/css', '.html': 'text/html', '.js': 'text/javascript', '.mjs': 'text/javascript', '.wasm': 'application/wasm', '.gz': 'application/gzip' };
                return route.fulfill({ status: 200, contentType: types[path.extname(file)] || 'application/octet-stream', body: fs.readFileSync(file) });
            } catch (_) { errors.push('asset bloqueado ou indisponível'); return route.abort(); }
        });
        await page.goto(pageUrl, { waitUntil: 'load' });
        await page.waitForFunction(() => window.pdfjsLib && window.App && window.App.PdfIntelligencePipeline);
        const bytes = Array.from(fixture.createActionPdf());
        const control = await page.evaluate(async ({ bytes, expected }) => {
            // Controle positivo explícito: somente aqui executamos a ação inofensiva,
            // no escopo da página de teste, para comprovar que o canário funciona.
            Function(expected)();
            if (window.__pdfiActionCanaries.join(',') !== 'PDFI_ACTION_CANARY') throw new Error('Instrumentação do canário inoperante');
            window.__pdfiActionCanaries.length = 0;
            pdfjsLib.GlobalWorkerOptions.workerSrc = '/assets/pdf-intelligence/pdfjs/6.5.438/build/pdf.worker.min.mjs';
            const task = pdfjsLib.getDocument({ data: new Uint8Array(bytes), isEvalSupported: false });
            try {
                const pdf = await task.promise;
                const actions = await pdf.getJSActions();
                const values = actions instanceof Map ? actions.get('OpenAction') : actions && actions.OpenAction;
                return Array.isArray(values) && values.length === 1 && values[0] === expected;
            } finally { await task.destroy(); }
        }, { bytes, expected: fixture.action });
        if (!control) throw new Error('PDF.js não reconheceu o JavaScript OpenAction da fixture.');
        await page.evaluate(bytes => {
            const library = window.pdfjsLib;
            window.__pdfiLoadingOptions = [];
            window.pdfjsLib = { ...library, getDocument(options) {
                window.__pdfiLoadingOptions.push({ isEvalSupported: options && options.isEvalSupported, wasmUrl: options && options.wasmUrl });
                return library.getDocument(options);
            } };
            document.querySelector('input[name="pdfi-mode"][value="fast"]').click();
            const transfer = new DataTransfer();
            transfer.items.add(new File([new Uint8Array(bytes)], 'Acao Ficticia.pdf', { type: 'application/pdf' }));
            const input = document.querySelector('#pdfi-input'); input.files = transfer.files;
            input.dispatchEvent(new Event('change', { bubbles: true }));
        }, bytes);
        await page.waitForFunction(() => !document.querySelector('#pdfi-results').hidden && document.querySelector('#pdfi-markdown').textContent.includes('DOCUMENTO FICTICIO COM ACAO PDF'), null, { timeout: 30000 });
        await page.waitForFunction(() => document.querySelector('#pdfi-original-canvas').dataset.pageNumber === '1', null, { timeout: 30000 });
        const observed = await page.evaluate(() => ({ canaries: window.__pdfiActionCanaries.slice(), options: window.__pdfiLoadingOptions.slice(), pageNumber: document.querySelector('#pdfi-original-canvas').dataset.pageNumber }));
        if (observed.options.length < 2 || observed.options.some(options => options.isEvalSupported !== false || options.wasmUrl !== '/assets/pdf-intelligence/pdfjs/6.5.438/wasm/')) {
            throw new Error('A extração e a prévia devem desabilitar avaliação dinâmica e configurar o diretório local WASM do PDF.js.');
        }
        if (observed.canaries.length || dialogs || sandboxRequests || errors.length) throw new Error('Canário, diálogo, sandbox de scripts ou erro inesperado durante o processamento.');
        process.stdout.write(JSON.stringify({ status: 'PASS', pdfjs: await page.evaluate(() => pdfjsLib.version), openActionRecognized: true, positiveControl: true, nativeExtraction: true, previewPage: observed.pageNumber, loadsWithEvalDisabled: observed.options.filter(options => options.isEvalSupported === false).length, wasmConfiguredLoads: observed.options.filter(options => options.wasmUrl === '/assets/pdf-intelligence/pdfjs/6.5.438/wasm/').length, observedCanaries: observed.canaries.length, dialogs, sandboxRequests, errors }) + '\n');
    } finally { await context.close(); await browser.close(); }
})().catch(error => { process.stderr.write(error.message + '\n'); process.exitCode = 1; });
