'use strict';

/**
 * Smoke focado nos dois casos híbridos sintéticos da REI-352.
 * Usa Playwright + Chrome local, serve apenas assets do repositório e bloqueia hosts externos.
 * Não envia PDF a serviço público e não habilita OXR.
 */

const fs = require('node:fs');
const path = require('node:path');
const os = require('node:os');
const http = require('node:http');

const ROOT = path.resolve(__dirname, '../..');
const SMOKE_URL = 'http://127.0.0.1:0/tests/skills/pdf-intelligence-pdfjs-smoke.html?hybridOnly=1';

function loadPlaywright() {
    const moduleName = process.env.PDFI_PLAYWRIGHT_MODULE || path.join(ROOT, 'tests/ata/node_modules/playwright-core');
    const playwright = require(moduleName);
    if (!playwright.chromium || typeof playwright.chromium.launch !== 'function') {
        throw new Error('Playwright configurado sem chromium.launch().');
    }
    return playwright;
}

function mimeFor(filePath) {
    if (filePath.endsWith('.html')) return 'text/html; charset=utf-8';
    if (filePath.endsWith('.js') || filePath.endsWith('.mjs') || filePath.endsWith('.cjs')) return 'text/javascript; charset=utf-8';
    if (filePath.endsWith('.css')) return 'text/css; charset=utf-8';
    if (filePath.endsWith('.wasm')) return 'application/wasm';
    if (filePath.endsWith('.gz')) return 'application/gzip';
    if (filePath.endsWith('.json')) return 'application/json; charset=utf-8';
    return 'application/octet-stream';
}

function resolveLocal(urlPath) {
    if (urlPath.startsWith('/assets/')) return path.join(ROOT, 'public', urlPath.slice(1));
    if (urlPath.startsWith('/tests/skills/')) return path.join(ROOT, 'tests', 'skills', urlPath.slice('/tests/skills/'.length));
    throw new Error('Rota fora da allowlist local: ' + urlPath);
}

async function main() {
    const playwright = loadPlaywright();
    const browserExecutable = process.env.PDFI_BROWSER_EXECUTABLE || process.env.CHROME_PATH || 'google-chrome';
    const blockedExternal = [];
    const server = http.createServer((req, res) => {
        try {
            const url = new URL(req.url, 'http://127.0.0.1');
            const filePath = fs.realpathSync.native(resolveLocal(url.pathname));
            const rootAssets = fs.realpathSync.native(path.join(ROOT, 'public'));
            const rootTests = fs.realpathSync.native(path.join(ROOT, 'tests', 'skills'));
            if (!(filePath.startsWith(rootAssets + path.sep) || filePath.startsWith(rootTests + path.sep) || filePath === rootAssets || filePath === rootTests)) {
                res.writeHead(403).end('forbidden');
                return;
            }
            res.writeHead(200, { 'Content-Type': mimeFor(filePath), 'Cache-Control': 'no-store' });
            if (req.method !== 'HEAD') fs.createReadStream(filePath).pipe(res);
            else res.end();
        } catch (error) {
            res.writeHead(404, { 'Content-Type': 'text/plain; charset=utf-8' }).end(String(error && error.message || error));
        }
    });

    await new Promise((resolve, reject) => server.listen(0, '127.0.0.1', error => error ? reject(error) : resolve()));
    const { port } = server.address();
    const profileRoot = fs.mkdtempSync(path.join(os.tmpdir(), 'pdfi-hybrid-smoke-'));
    let browser;
    try {
        browser = await playwright.chromium.launchPersistentContext(profileRoot, {
            executablePath: browserExecutable,
            headless: true,
            args: ['--disable-dev-shm-usage']
        });
        const page = await browser.newPage();
        page.setDefaultTimeout(180_000);
        const consoleMessages = [];
        page.on('console', message => consoleMessages.push(message.type() + ': ' + message.text()));
        page.on('pageerror', error => consoleMessages.push('pageerror: ' + (error && error.message || error)));
        await page.route('**/*', async route => {
            const requestUrl = route.request().url();
            const parsed = new URL(requestUrl);
            if (parsed.hostname === '127.0.0.1' && parsed.port === String(port)) {
                await route.continue();
                return;
            }
            blockedExternal.push(requestUrl);
            await route.abort('blockedbyclient');
        });

        const target = `http://127.0.0.1:${port}/tests/skills/pdf-intelligence-pdfjs-smoke.html`;
        await page.goto(target, { waitUntil: 'domcontentloaded', timeout: 60_000 });
        try {
            await page.waitForFunction(() => {
                const result = document.querySelector('#result');
                return result && result.dataset.status !== 'pending';
            }, undefined, { timeout: 180_000 });
        } catch (error) {
            const body = await page.evaluate(() => ({
                text: document.querySelector('#result') ? document.querySelector('#result').textContent : '',
                status: document.querySelector('#result') ? document.querySelector('#result').dataset.status : null,
                readyState: document.readyState,
                hasPdfjs: typeof window.pdfjsLib !== 'undefined',
                hasTesseract: typeof window.Tesseract !== 'undefined'
            }));
            throw new Error('Smoke híbrido não concluiu: ' + JSON.stringify({ body, consoleMessages, cause: String(error && error.message || error) }));
        }

        const report = await page.evaluate(() => {
            const result = document.querySelector('#result');
            const metrics = result && result.dataset.metrics ? JSON.parse(result.dataset.metrics) : null;
            return {
                status: result ? result.dataset.status : null,
                text: result ? result.textContent : '',
                metrics
            };
        });

        if (report.status !== 'pass') {
            throw new Error('Smoke híbrido falhou: ' + report.text);
        }
        if (!report.metrics || !report.metrics.mixedContent) {
            throw new Error('Smoke híbrido não reportou métricas mixedContent.');
        }
        const mixed = report.metrics.mixedContent;
        if (mixed.footerOccurrences !== 1 || !mixed.pageReferencesPreserved) {
            throw new Error('Rodapé/página 1 não preservados: ' + JSON.stringify(mixed));
        }
        const candidates = JSON.stringify(mixed.conflictCandidates || []);
        if (!candidates.includes('14h00') || !candidates.includes('14h30') || !mixed.markdownValid) {
            throw new Error('Conflito de horário não ficou rastreável: ' + candidates);
        }
        if (blockedExternal.length) {
            throw new Error('Requisições externas bloqueadas: ' + blockedExternal.join(', '));
        }

        console.log(JSON.stringify({
            status: 'PASS',
            blockedExternal: blockedExternal.length,
            mixedContent: mixed,
            oxrEnabled: false,
            note: 'Fluxo experimental local sem host externo; OXR permanece desabilitado.'
        }, null, 2));
    } finally {
        if (browser) await browser.close().catch(() => {});
        await new Promise(resolve => server.close(resolve));
        fs.rmSync(profileRoot, { recursive: true, force: true });
    }
}

main().catch(error => {
    console.error(error && error.stack || error);
    process.exitCode = 1;
});
