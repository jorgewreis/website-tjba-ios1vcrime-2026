'use strict';
// Verificação sintética: não acessa o site nem documentos reais.
const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');
const zlib = require('node:zlib');
const root = fs.realpathSync(path.resolve(__dirname, '../..'));
const playwrightPath = process.env.PDFI_PLAYWRIGHT_MODULE || path.join(root, 'tests/ata/node_modules/playwright-core');
const { chromium } = require(path.isAbsolute(playwrightPath) || playwrightPath.startsWith('.') ? path.resolve(playwrightPath) : playwrightPath);
const assetRoot = fs.realpathSync(path.join(root, 'public/assets'));
const modelUrl = '/assets/ocr/tesseract/7.0.0/lang/tessdata-best-e12c65a915945e4c28e237a9b52bc4a8f39a0cec/por.traineddata.gz';
const previousUrl = '/assets/ocr/tesseract/7.0.0/lang/modelo-anterior/por.traineddata.gz';
const current = fs.readFileSync(path.join(root, 'public', modelUrl.slice(1)));
const oldPath = process.env.PDFI_CACHE_OLD_MODEL;
const oldHash = process.env.PDFI_CACHE_OLD_MODEL_SHA256;
if (!!oldPath !== !!oldHash || (oldHash && !/^[a-f0-9]{64}$/.test(oldHash))) throw new Error('Modelo anterior opcional exige caminho e SHA-256.');
const previous = oldPath ? fs.readFileSync(fs.realpathSync(oldPath)) : current;
const sha = data => crypto.createHash('sha256').update(data).digest('hex');
if (oldHash && sha(previous) !== oldHash) throw new Error('O SHA-256 do modelo anterior não corresponde.');
const currentHash = sha(current);
const currentDataHash = sha(zlib.gunzipSync(current));
const previousDataHash = sha(zlib.gunzipSync(previous));
const html = '<!doctype html><meta charset="utf-8"><script src="/assets/ocr/tesseract/7.0.0/tesseract.min.js"></script><script src="/assets/js/modules/skills/pdf-intelligence-core.js"></script><script src="/assets/js/modules/skills/pdf-intelligence-tesseract.js"></script>';

(async () => {
    const launch = { headless: true };
    if (process.env.PDFI_BROWSER_EXECUTABLE) launch.executablePath = path.resolve(process.env.PDFI_BROWSER_EXECUTABLE);
    const browser = await chromium.launch(launch);
    const context = await browser.newContext({ serviceWorkers: 'block' });
    let oldRequests = 0, currentRequests = 0;
    const errors = [];
    try {
        const page = await context.newPage();
        page.on('pageerror', () => errors.push('erro na página'));
        await page.route('**/*', async route => {
            const url = new URL(route.request().url());
            if (url.protocol !== 'http:' || url.hostname !== 'localhost' || url.port) { errors.push('requisição externa bloqueada'); return route.abort(); }
            if (url.pathname === '/') return route.fulfill({ status: 200, contentType: 'text/html; charset=utf-8', body: html });
            if (url.pathname === previousUrl) { oldRequests++; return route.fulfill({ status: 200, body: previous, contentType: 'application/gzip' }); }
            if (url.pathname === modelUrl) { currentRequests++; return route.fulfill({ status: 200, body: current, contentType: 'application/gzip' }); }
            if (!url.pathname.startsWith('/assets/')) { errors.push('caminho bloqueado'); return route.abort(); }
            try {
                const file = fs.realpathSync(path.resolve(assetRoot, decodeURIComponent(url.pathname.slice('/assets/'.length))));
                const rel = path.relative(assetRoot, file);
                if (!rel || rel === '..' || rel.startsWith('..' + path.sep) || path.isAbsolute(rel) || !fs.statSync(file).isFile()) throw new Error('invalid');
                const type = file.endsWith('.wasm') ? 'application/wasm' : 'text/javascript';
                return route.fulfill({ status: 200, contentType: type, body: fs.readFileSync(file) });
            } catch (_) { errors.push('asset bloqueado ou indisponível'); return route.abort(); }
        });
        await page.goto('http://localhost/', { waitUntil: 'load' });
        const cache = await page.evaluate(async ({ currentHash }) => {
            const old = await Tesseract.createWorker('por', 1, {
                workerPath: '/assets/ocr/tesseract/7.0.0/worker.min.js',
                corePath: '/assets/ocr/tesseract/7.0.0/core/tesseract-core-lstm.wasm.js',
                langPath: '/assets/ocr/tesseract/7.0.0/lang/modelo-anterior', workerBlobURL: false, gzip: true
            });
            await old.terminate();
            const db = await new Promise((resolve, reject) => { const req = indexedDB.open('keyval-store'); req.onsuccess = () => resolve(req.result); req.onerror = () => reject(req.error); });
            async function get(key) { return new Promise((resolve, reject) => { const req = db.transaction('keyval').objectStore('keyval').get(key); req.onsuccess = () => resolve(req.result); req.onerror = () => reject(req.error); }); }
            async function put(key, value) { return new Promise((resolve, reject) => { const tx = db.transaction('keyval', 'readwrite'); tx.objectStore('keyval').put(value, key); tx.oncomplete = resolve; tx.onerror = () => reject(tx.error); }); }
            async function digest(value) {
                if (!value) return null;
                const bytes = value instanceof Uint8Array ? value : new Uint8Array(value);
                return Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256', bytes))).map(x => x.toString(16).padStart(2, '0')).join('');
            }
            const originalKey = './por.traineddata';
            const originalBefore = await digest(await get(originalKey));
            await put('pdfi-unrelated-sentinel', 'preservado');
            const fakePage = {
                rotate: 0,
                getViewport({ scale }) { return { width: 1000 * scale, height: 180 * scale, rotation: 0 }; },
                render({ canvasContext, viewport }) {
                    const s = viewport.width / 1000;
                    canvasContext.fillStyle = '#000'; canvasContext.font = 'bold ' + (42 * s) + 'px Arial';
                    canvasContext.fillText('DOCUMENTO FICTICIO 2026', 20 * s, 80 * s);
                    return { promise: Promise.resolve(), cancel() {} };
                }
            };
            const readings = [];
            for (let i = 0; i < 2; i++) {
                const adapter = App.PdfIntelligenceTesseract.createAdapter();
                try { const result = await adapter.recognizePage(fakePage, 1); readings.push(result.blocks.map(block => block.text).join(' ')); }
                finally { await adapter.terminate(); }
            }
            const versionedKey = 'pdf-intelligence/por/' + currentHash + '/' + encodeURIComponent('/assets/ocr/tesseract/7.0.0/') + '/por.traineddata';
            const result = { originalBefore, originalAfter: await digest(await get(originalKey)), versioned: await digest(await get(versionedKey)), sentinel: await get('pdfi-unrelated-sentinel'), readings };
            db.close();
            return result;
        }, { currentHash });
        if (cache.originalBefore !== previousDataHash || cache.originalAfter !== previousDataHash || cache.versioned !== currentDataHash || cache.sentinel !== 'preservado') errors.push('cache anterior alterado ou pesos incorretos no cache versionado');
        if (cache.readings.length !== 2 || cache.readings.some(text => !text.includes('DOCUMENTO FICTICIO 2026'))) errors.push('OCR fictício não concluiu nas duas inicializações');
        if (oldRequests !== 1 || currentRequests !== 1) errors.push('quantidade de solicitações do modelo incompatível com isolamento e reutilização');
        if (errors.length) throw new Error(errors.join('; '));
        process.stdout.write(JSON.stringify({ status: 'PASS', oldModelDifferent: previousDataHash !== currentDataHash, previousDataHash, currentDataHash, currentGzipHash: currentHash, oldRequests, currentRequests, preservedOtherCache: true, separateInitializations: 2 }) + '\n');
    } finally { await context.close(); await browser.close(); }
})().catch(error => { process.stderr.write(error.message + '\n'); process.exitCode = 1; });
