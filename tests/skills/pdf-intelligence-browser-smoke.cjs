'use strict';

const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');
const MarkdownIt = require('markdown-it');
const textMetrics = require('./pdf-intelligence-metrics.js');
const { beginMeasurement } = require('./pdf-intelligence-memory.cjs');
const { createAlternativeCore } = require('./pdf-intelligence-alternative-core.cjs');

const ROOT = path.resolve(__dirname, '../..');
const JSZip = require(path.join(ROOT, 'public/assets/pdf-intelligence/jszip/3.10.1/jszip.min.js'));
const SMOKE_URL = 'http://pdfi.test/tests/skills/pdf-intelligence-pdfjs-smoke.html';
const UI_SMOKE_URL = 'http://pdfi.test/tests/skills/pdf-intelligence-ui-smoke.html';
const INTEGRATION_SMOKE_URL = 'http://pdfi.test/tests/skills/pdf-intelligence-integration-smoke.html';
const LEGACY_SMOKE_URL = 'http://pdfi.test/tests/skills/pdf-markdown-regression-smoke.html';
const SMOKE_TIMEOUT_MS = 90_000;
const MODEL_PATH = '/assets/ocr/tesseract/7.0.0/lang/tessdata-best-e12c65a915945e4c28e237a9b52bc4a8f39a0cec/por.traineddata.gz';
let alternativeModelRequests = 0;
let alternativeModel = null;
let alternativeCore = null;

function responseBody(request, filePath) {
    if (request.method() === 'HEAD') return undefined;
    if (alternativeCore && alternativeCore.matches(request.url(), request.method())) return alternativeCore.body();
    return fs.readFileSync(filePath);
}

function configureAlternativeModel() {
    const input = process.env.PDFI_ALTERNATIVE_MODEL;
    const expectedHash = process.env.PDFI_ALTERNATIVE_MODEL_SHA256;
    if (!input && !expectedHash) return;
    if (!input || !/^[a-f0-9]{64}$/.test(expectedHash || '')) throw new Error('Benchmark alternativo exige arquivo gzip local e SHA-256 em PDFI_ALTERNATIVE_MODEL_SHA256.');
    const modelPath = fs.realpathSync.native(path.resolve(input));
    const stat = fs.statSync(modelPath);
    if (!stat.isFile() || stat.size < 2 || stat.size > 16 * 1024 * 1024) throw new Error('Arquivo de modelo alternativo inválido ou maior que 16 MiB.');
    const data = fs.readFileSync(modelPath);
    if (data[0] !== 0x1f || data[1] !== 0x8b || crypto.createHash('sha256').update(data).digest('hex') !== expectedHash) throw new Error('Modelo alternativo não corresponde ao gzip e SHA-256 informados.');
    alternativeModel = { path: modelPath, sha256: expectedHash };
}

async function readDownload(download) {
    const stream = await download.createReadStream();
    if (!stream) throw new Error('O navegador não disponibilizou o fluxo de download.');
    const chunks = [];
    for await (const chunk of stream) chunks.push(Buffer.from(chunk));
    return Buffer.concat(chunks);
}

function loadPlaywright() {
    const moduleName = process.env.PDFI_PLAYWRIGHT_MODULE || process.env.PLAYWRIGHT_MODULE || 'playwright';
    const specifier = path.isAbsolute(moduleName) || moduleName.startsWith('.')
        ? path.resolve(process.cwd(), moduleName)
        : moduleName;
    let playwright;
    try {
        playwright = require(specifier);
    } catch (error) {
        if (error && error.code === 'MODULE_NOT_FOUND' && error.message.includes("'" + specifier + "'")) {
            throw new Error(
                'Playwright não encontrado. Instale/configure o pacote ou informe PDFI_PLAYWRIGHT_MODULE com o caminho de playwright-core. ' +
                'Exemplo PowerShell: $env:PDFI_PLAYWRIGHT_MODULE="C:/caminho/playwright-core"; ' +
                '$env:PDFI_BROWSER_EXECUTABLE="C:/caminho/msedge.exe".'
            );
        }
        throw error;
    }
    if (!playwright.chromium || typeof playwright.chromium.launch !== 'function') {
        throw new Error('O módulo Playwright configurado não exporta chromium.launch().');
    }
    return playwright;
}

function resolveLocalFile(requestUrl) {
    const url = new URL(requestUrl);
    if (url.protocol !== 'http:' || url.hostname !== 'pdfi.test' || url.port) {
        throw new Error('Host ou protocolo externo/bloqueado: ' + requestUrl);
    }
    if (alternativeModel && url.pathname === MODEL_PATH && !url.search) {
        alternativeModelRequests += 1;
        return alternativeModel.path;
    }

    let routeRoot;
    let relativePath;
    if (url.pathname.startsWith('/assets/')) {
        routeRoot = path.join(ROOT, 'public');
        relativePath = url.pathname.slice(1);
    } else if (url.pathname.startsWith('/tests/skills/')) {
        routeRoot = path.join(ROOT, 'tests', 'skills');
        relativePath = url.pathname.slice('/tests/skills/'.length);
    } else {
        throw new Error('Rota fora da allowlist local: ' + url.pathname);
    }

    let decodedPath;
    try {
        decodedPath = decodeURIComponent(relativePath);
    } catch (_error) {
        throw new Error('Caminho local contém escape de URL inválido.');
    }

    const canonicalRoot = fs.realpathSync.native(routeRoot);
    const filePath = path.resolve(canonicalRoot, decodedPath);
    const relativeToRoot = path.relative(canonicalRoot, filePath);
    if (!relativeToRoot || relativeToRoot.startsWith('..' + path.sep) || relativeToRoot === '..' || path.isAbsolute(relativeToRoot)) {
        throw new Error('Caminho solicitado saiu da raiz permitida: ' + url.pathname);
    }
    if (!fs.existsSync(filePath) || !fs.statSync(filePath).isFile()) {
        throw new Error('Arquivo local não encontrado: ' + url.pathname);
    }
    const canonicalFile = fs.realpathSync.native(filePath);
    const canonicalRelative = path.relative(canonicalRoot, canonicalFile);
    if (!canonicalRelative || canonicalRelative.startsWith('..' + path.sep) || canonicalRelative === '..' || path.isAbsolute(canonicalRelative)) {
        throw new Error('Arquivo solicitado aponta para fora da raiz permitida: ' + url.pathname);
    }
    return canonicalFile;
}

function contentType(filePath) {
    const extension = path.extname(filePath).toLowerCase();
    const types = {
        '.bcmap': 'application/octet-stream',
        '.css': 'text/css; charset=utf-8',
        '.gz': 'application/gzip',
        '.html': 'text/html; charset=utf-8',
        '.js': 'text/javascript; charset=utf-8',
        '.mjs': 'text/javascript; charset=utf-8',
        '.json': 'application/json; charset=utf-8',
        '.pfb': 'application/octet-stream',
        '.ttf': 'font/ttf',
        '.wasm': 'application/wasm'
    };
    return types[extension] || 'application/octet-stream';
}

async function main() {
    configureAlternativeModel();
    alternativeCore = createAlternativeCore(process.env.PDFI_ALTERNATIVE_CORE, process.env.PDFI_ALTERNATIVE_CORE_SHA256);
    const { chromium } = loadPlaywright();
    const executablePath = process.env.PDFI_BROWSER_EXECUTABLE;
    const configuredProfileRoot = process.env.PDFI_BROWSER_PROFILE_ROOT;
    const profileRoot = configuredProfileRoot
        ? path.resolve(process.cwd(), configuredProfileRoot)
        : path.join(ROOT, 'tmp', 'pdf-intelligence', 'browser-profiles');
    fs.mkdirSync(profileRoot, { recursive: true });
    const browserProfileDirectory = fs.mkdtempSync(path.join(fs.realpathSync.native(profileRoot), 'pdfi-edge-'));
    const launchOptions = { headless: true };
    if (executablePath) launchOptions.executablePath = path.resolve(process.cwd(), executablePath);

    let context;
    try {
        context = await chromium.launchPersistentContext(browserProfileDirectory, launchOptions);
    } catch (error) {
        fs.rmSync(browserProfileDirectory, { recursive: true, force: true });
        throw new Error(
            'Não foi possível iniciar o navegador headless. Confirme PDFI_BROWSER_EXECUTABLE, PDFI_BROWSER_PROFILE_ROOT, permissões do processo e disponibilidade de um browser Chromium/Edge. ' +
            (error && error.message ? error.message : String(error))
        );
    }
    const errors = [];
    const served = [];
    try {
        const page = await context.newPage({ viewport: { width: 1280, height: 800 } });
        page.on('pageerror', error => errors.push('pageerror: ' + error.message));
        page.on('console', message => {
            if (message.type() === 'error') errors.push('console.error: ' + message.text());
        });

        await page.route('**/*', async route => {
            const request = route.request();
            let filePath;
            try {
                filePath = resolveLocalFile(request.url());
            } catch (error) {
                errors.push(error.message);
                await route.abort('blockedbyclient');
                return;
            }

            if (request.method() !== 'GET' && request.method() !== 'HEAD') {
                errors.push('Método HTTP não permitido no smoke local: ' + request.method());
                await route.abort('blockedbyclient');
                return;
            }

            served.push(new URL(request.url()).pathname);
            await route.fulfill({
                status: 200,
                contentType: contentType(filePath),
                headers: { 'cache-control': 'no-store', 'x-content-type-options': 'nosniff' },
                body: responseBody(request, filePath)
            });
            if (alternativeCore) alternativeCore.recordFulfilled(request.url(), request.method());
        });

        await page.goto(SMOKE_URL, { waitUntil: 'load', timeout: 30_000 });
        await page.waitForFunction(() => {
            const result = document.querySelector('#result');
            return result && result.dataset.status !== 'pending';
        }, null, { timeout: SMOKE_TIMEOUT_MS });

        const result = await page.locator('#result').evaluate(element => ({
            status: element.dataset.status,
            text: element.textContent.trim(),
            metrics: element.dataset.metrics ? JSON.parse(element.dataset.metrics) : null
        }));
        if (result.status !== 'pass' || !result.text.startsWith('PASS ·')) {
            errors.push('Smoke retornou status diferente de PASS: ' + JSON.stringify(result));
        }
        if (!served.includes('/tests/skills/pdf-intelligence-fixtures.js')) {
            errors.push('A fixture compartilhada não foi carregada pelo smoke.');
        }
        if (!served.includes('/tests/skills/pdf-intelligence-metrics.js') || !result.metrics) {
            errors.push('O cálculo CER/WER do corpus não foi carregado ou não produziu métricas.');
        }
        if (!served.includes('/tests/skills/pdf-intelligence-legal-benchmark.js') || !result.metrics || !Array.isArray(result.metrics.legalBenchmark) || result.metrics.legalBenchmark.length !== 9) {
            errors.push('O benchmark jurídico sintético não foi carregado ou não produziu as nove amostras.');
        }
        if (result.metrics && Array.isArray(result.metrics.legalBenchmark)) {
            const clean = result.metrics.legalBenchmark.filter(sample => ['limpo', 'nomes_2_limpo', 'nomes_3_limpo'].includes(sample.name));
            if (clean.length !== 3 || clean.some(sample => !sample.labeledFields || Object.keys(sample.labeledFields).length !== 5 || Object.values(sample.labeledFields).some(value => value !== 'match'))) errors.push('Uma amostra jurídica sintética limpa perdeu campo crítico ou sua associação ao rótulo.');
        }
        if (result.metrics && (result.metrics.native.length !== 3 || result.metrics.native.some(metric => !Number.isFinite(metric.cer) || !Number.isFinite(metric.wer)) || !Number.isFinite(result.metrics.ocr.cer) || !Number.isFinite(result.metrics.ocr.wer) || !Number.isFinite(result.metrics.lowResolution.cer) || !Number.isFinite(result.metrics.lowResolution.wer))) {
            errors.push('O benchmark retornou métricas ausentes ou inválidas.');
        }
        if (result.metrics && result.metrics.nativeCriticalFields.recall !== 1) {
            errors.push('A fidelidade dos campos críticos nativos divergiu do gabarito sintético.');
        }
        if (result.metrics && (!result.metrics.longNative || result.metrics.longNative.pages !== 100 || !result.metrics.longNative.markdownValid || !Number.isFinite(result.metrics.longNative.durationMs) || result.metrics.longNative.inputBytes <= 0)) {
            errors.push('A fixture nativa extensa não preservou as 100 páginas ou suas métricas.');
        }
        if (result.metrics && (!result.metrics.rotationGeometry || result.metrics.rotationGeometry.rotation !== 90 || result.metrics.rotationGeometry.width <= result.metrics.rotationGeometry.height)) {
            errors.push('A página rotacionada não produziu geometria horizontal na viewport PDF.js.');
        }
        if (result.metrics && (!result.metrics.multirowTable || result.metrics.multirowTable.reconstructedRows !== 2 || result.metrics.multirowTable.criticalFields.recall !== 1 || result.metrics.multirowTable.cer !== 0 || result.metrics.multirowTable.wer !== 0 || !result.metrics.multirowTable.markdownValid)) {
            errors.push('A tabela PDF de múltiplas linhas não preservou texto/campos nem passou na validação Markdown.');
        }
        if (result.metrics && typeof result.metrics.escapedTableMarkdown === 'string') {
            const tokens = new MarkdownIt().parse(result.metrics.escapedTableMarkdown, {});
            let insideTable = false;
            const cells = [];
            for (const token of tokens) {
                if (token.type === 'table_open') insideTable = true;
                else if (token.type === 'table_close') insideTable = false;
                else if (insideTable && token.type === 'inline') cells.push((token.children || []).map(child => child.content).join(''));
            }
            const expectedCells = ['ITEM', 'QTD', 'VALOR', 'A \\| B', '2', 'R$ 100,00', 'C', '3', 'R$ 200,00'];
            if (JSON.stringify(cells) !== JSON.stringify(expectedCells) || tokens.filter(token => token.type === 'table_open').length !== 1 || tokens.filter(token => token.type === 'th_open').length !== 3 || tokens.filter(token => token.type === 'td_open').length !== 6) errors.push('Tabela nativa com barra e pipe perdeu células ou incluiu aviso na grade.');
        } else if (result.metrics) errors.push('Fixture de tabela nativa com barra e pipe ausente.');
        if (result.metrics && (!result.metrics.scannedTable || result.metrics.scannedTable.criticalFields.recall !== 1 || !Number.isFinite(result.metrics.scannedTable.cer) || !Number.isFinite(result.metrics.scannedTable.wer) || !result.metrics.scannedTable.reviewWarning || !result.metrics.scannedTable.reviewMarker || !result.metrics.scannedTable.markdownValid || !result.metrics.scannedTable.emittedStructuredTable || result.metrics.scannedTable.tableCount !== 1 || !result.metrics.scannedTable.separatorValid || result.metrics.scannedTable.reconstructedRows !== 2 || JSON.stringify(result.metrics.scannedTable.fullMatrix) !== JSON.stringify([['ITEM', 'QTD', 'VALOR'], ['SERVICO A', '2', 'R$ 100,00'], ['SERVICO B', '3', 'R$ 200,00']]))) {
            errors.push('A tabela rasterizada não preservou cada célula na coluna esperada, a estrutura Markdown e o aviso de revisão.');
        }
        if (result.metrics && (!result.metrics.hybrid || result.metrics.hybrid.pages.length !== 2 || result.metrics.hybrid.pages[0].engine !== 'pdf.js' || result.metrics.hybrid.pages[1].engine !== 'tesseract.js' || result.metrics.hybrid.criticalFields.recall !== 1 || !result.metrics.hybrid.markdownValidation.valid || !Number.isFinite(result.metrics.hybrid.durationMs) || result.metrics.hybrid.pageDurationsMs.some(page => !Number.isFinite(page.durationMs)))) {
            errors.push('A fixture híbrida não comprovou seleção por página, campos críticos, normalização Markdown e duração medida.');
        }
        if (result.metrics && (!result.metrics.mixedContent || result.metrics.mixedContent.selectedEngine !== 'tesseract.js' || result.metrics.mixedContent.footerOccurrences !== 1 || !result.metrics.mixedContent.pageReferencesPreserved || !result.metrics.mixedContent.markdownValid || result.metrics.mixedContent.conflictCandidates.length !== 2 || !Number.isFinite(result.metrics.mixedContent.durationMs) || !Number.isFinite(result.metrics.mixedContent.conflictDurationMs))) {
            errors.push('As fixtures de conteúdo raster + camada textual não comprovaram rodapé único, rastreabilidade ou conflito não confirmado.');
        }
        if (!served.includes('/assets/pdf-intelligence/pdfjs/6.5.438/pdfjs-bootstrap.js') || !served.includes('/assets/pdf-intelligence/pdfjs/6.5.438/build/pdf.min.js') || !served.includes('/assets/pdf-intelligence/pdfjs/6.5.438/build/pdf.worker.min.js')) {
            errors.push('O bootstrap, build ESM e worker local PDF.js 6.5.438 não foram carregados.');
        }
        if (!served.includes('/assets/ocr/tesseract/7.0.0/worker.min.js')) {
            errors.push('O worker Tesseract local não foi carregado.');
        }
        if (!served.includes('/assets/js/modules/skills/pdf-intelligence-pipeline.js')) {
            errors.push('O pipeline híbrido compartilhado não foi carregado pelo smoke.');
        }

        const uiPage = await context.newPage({ viewport: { width: 1280, height: 800 } });
        const uiServed = [];
        uiPage.on('pageerror', error => errors.push('UI pageerror: ' + error.message));
        uiPage.on('console', message => {
            if (message.type() === 'error') errors.push('UI console.error: ' + message.text());
        });
        await uiPage.route('**/*', async route => {
            const request = route.request();
            let filePath;
            try {
                filePath = resolveLocalFile(request.url());
            } catch (error) {
                errors.push(error.message);
                await route.abort('blockedbyclient');
                return;
            }
            if (request.method() !== 'GET' && request.method() !== 'HEAD') {
                errors.push('Método HTTP não permitido no UI smoke: ' + request.method());
                await route.abort('blockedbyclient');
                return;
            }
            uiServed.push(new URL(request.url()).pathname);
            await route.fulfill({
                status: 200,
                contentType: contentType(filePath),
                headers: { 'cache-control': 'no-store', 'x-content-type-options': 'nosniff' },
                body: responseBody(request, filePath)
            });
            if (alternativeCore) alternativeCore.recordFulfilled(request.url(), request.method());
        });
        await uiPage.goto(UI_SMOKE_URL, { waitUntil: 'load', timeout: 30_000 });
        await uiPage.evaluate(() => window.__pdfiDispatchFiles(window.__pdfiFiles(1, 1024, 'foco')));
        await uiPage.waitForFunction(() => document.querySelector('.pdfi-file-info')?.textContent.includes('Concluído'), null, { timeout: 30_000 });
        const focusResult = await uiPage.evaluate(async () => {
            const button = document.querySelector('button[data-action="preview"]');
            button.focus();
            window.__pdfiDispatchFiles(window.__pdfiFiles(1, 1024, 'segundo'));
            const retainedOnAdmission = document.activeElement === button && button.isConnected;
            await new Promise((resolve, reject) => {
                const deadline = Date.now() + 10000;
                const poll = () => {
                    if (document.querySelectorAll('.pdfi-file-info').length === 2 && Array.from(document.querySelectorAll('.pdfi-file-info')).every(row => row.textContent.includes('Concluído'))) return resolve();
                    if (Date.now() > deadline) return reject(new Error('Tempo esgotado ao verificar foco durante processamento.'));
                    setTimeout(poll, 20);
                };
                poll();
            });
            return { retainedOnAdmission, retainedAfterProcessing: document.activeElement === button && button.isConnected, labels: Array.from(document.querySelectorAll('.pdfi-row-progress progress'), progress => progress.getAttribute('aria-label')) };
        });
        if (!focusResult.retainedOnAdmission || !focusResult.retainedAfterProcessing || !focusResult.labels.includes('Progresso de foco-1.pdf') || !focusResult.labels.includes('Progresso de segundo-1.pdf')) {
            errors.push('A atualização da fila perdeu foco ou deixou progresso sem nome acessível: ' + JSON.stringify(focusResult));
        }
        await uiPage.reload({ waitUntil: 'load', timeout: 30_000 });
        await uiPage.evaluate(() => { window.__pdfiTableWarning = true; });
        await uiPage.evaluate(() => window.__pdfiDispatchFiles(window.__pdfiFiles(5, 20 * 1024 * 1024, 'lote')));
        await uiPage.waitForFunction(() => {
            const count = document.querySelector('#pdfi-count');
            const list = document.querySelector('#pdfi-list');
            return count && count.textContent === '5 arquivos' && list && list.querySelectorAll('.pdfi-file').length === 5 && Array.from(list.querySelectorAll('.pdfi-file-info')).every(row => row.textContent.includes('Concluído'));
        }, null, { timeout: 30_000 });
        await uiPage.waitForFunction(() => {
            const canvas = document.querySelector('#pdfi-original-canvas');
            return canvas && canvas.dataset.pageNumber === '1' && canvas.width > 0 && canvas.height > 0;
        }, null, { timeout: 15_000 });
        const acceptedBatch = await uiPage.locator('#pdfi-announcement').textContent();
        if (!acceptedBatch.includes('Processamento concluído')) errors.push('A fila mista/processamento válido não concluiu após aceitar o lote exato de 100 MiB.');
        const tableWarningVisible = await uiPage.locator('#pdfi-warnings').textContent();
        if (!tableWarningVisible.includes('Confira todas as células no PDF original')) errors.push('A interface não exibiu o aviso da tabela OCR reconstruída para revisão.');
        await uiPage.evaluate(() => {
            window.__pdfiDelayRender = true;
            const input = document.querySelector('#pdfi-preview-page');
            input.value = '2';
            input.dispatchEvent(new Event('change', { bubbles: true }));
        });
        await uiPage.waitForFunction(() => window.__pdfiCanvasRenderActive, null, { timeout: 5_000 });
        const rapidPendingMarkerCleared = await uiPage.evaluate(() => !document.querySelector('#pdfi-original-canvas').hasAttribute('data-page-number'));
        await uiPage.evaluate(() => {
            const input = document.querySelector('#pdfi-preview-page');
            input.value = '1';
            input.dispatchEvent(new Event('change', { bubbles: true }));
            input.value = '2';
            input.dispatchEvent(new Event('change', { bubbles: true }));
            window.__pdfiDelayRender = false;
        });
        await uiPage.waitForFunction(() => {
            const canvas = document.querySelector('#pdfi-original-canvas');
            return canvas && canvas.dataset.pageNumber === '2' && window.__pdfiRenderedPage === 2
                && !window.__pdfiCanvasRenderActive && !document.querySelector('#pdfi-preview-page').disabled;
        }, null, { timeout: 10_000 });
        const renderStartsBeforeDocumentSwitch = await uiPage.evaluate(() => window.__pdfiRenderStarts);
        const destroyCallsBeforeDocumentSwitch = await uiPage.evaluate(() => window.__pdfiDestroyCalls);
        await uiPage.evaluate(() => {
            window.__pdfiDelayRender = true;
            const input = document.querySelector('#pdfi-preview-page');
            input.value = '1';
            input.dispatchEvent(new Event('change', { bubbles: true }));
        });
        await uiPage.waitForFunction(() => window.__pdfiCanvasRenderActive, null, { timeout: 5_000 });
        const documentPendingMarkerCleared = await uiPage.evaluate(() => !document.querySelector('#pdfi-original-canvas').hasAttribute('data-page-number'));
        await uiPage.locator('button[data-action="preview"][aria-label="Prévia de lote-1.pdf"]').click();
        await uiPage.evaluate(() => { window.__pdfiDelayRender = false; });
        await uiPage.waitForFunction(minRenderStarts => {
            const canvas = document.querySelector('#pdfi-original-canvas');
            return document.querySelector('#pdfi-result-file').textContent === 'lote-1.pdf'
                && canvas && canvas.dataset.pageNumber === '1' && canvas.width > 0 && canvas.height > 0
                && window.__pdfiRenderedPage === 1 && window.__pdfiRenderStarts > minRenderStarts
                && !window.__pdfiCanvasRenderActive;
        }, renderStartsBeforeDocumentSwitch + 1, { timeout: 10_000 });
        const previewRace = await uiPage.evaluate(destroyBaseline => ({
            source: document.querySelector('#pdfi-result-file').textContent,
            page: document.querySelector('#pdfi-original-canvas').dataset.pageNumber,
            renderedPage: window.__pdfiRenderedPage,
            overlappingCanvasRender: window.__pdfiCanvasOverlap,
            renderStarts: window.__pdfiRenderStarts,
            renderActive: window.__pdfiCanvasRenderActive,
            documentDestroyed: window.__pdfiDestroyCalls > destroyBaseline
        }), destroyCallsBeforeDocumentSwitch);
        if (!rapidPendingMarkerCleared || !documentPendingMarkerCleared || previewRace.source !== 'lote-1.pdf' || previewRace.page !== '1' || previewRace.renderedPage !== 1 || previewRace.overlappingCanvasRender || previewRace.renderStarts <= renderStartsBeforeDocumentSwitch + 1 || !previewRace.documentDestroyed || previewRace.renderActive) {
            errors.push('Navegação rápida/troca de documento disputou o canvas ou deixou uma renderização pendente: ' + JSON.stringify(previewRace));
        }
        const previewTimeoutDestroyBaseline = await uiPage.evaluate(() => window.__pdfiDestroyCalls);
        await uiPage.evaluate(() => {
            window.PDF_INTELLIGENCE_LOAD_TIMEOUT_MS = 1000;
            window.__pdfiDelayDocument = true;
            document.querySelector('button[data-action="preview"][aria-label="Prévia de lote-2.pdf"]').click();
        });
        await uiPage.waitForFunction(() => document.querySelector('#pdfi-preview-status').textContent.includes('excedeu o prazo local'), null, { timeout: 5_000 });
        const previewLoadTimeout = await uiPage.evaluate(destroyBaseline => ({
            status: document.querySelector('#pdfi-preview-status').textContent,
            canvasCleared: document.querySelector('#pdfi-original-canvas').width === 0 && document.querySelector('#pdfi-original-canvas').height === 0,
            taskDestroyed: window.__pdfiDestroyCalls > destroyBaseline
        }), previewTimeoutDestroyBaseline);
        if (!previewLoadTimeout.canvasCleared || !previewLoadTimeout.taskDestroyed) {
            errors.push('Timeout da prévia não limpou o canvas nem destruiu a tarefa PDF.js: ' + JSON.stringify(previewLoadTimeout));
        }
        await uiPage.evaluate(() => {
            window.__pdfiDelayDocument = false;
            document.querySelector('button[data-action="preview"][aria-label="Prévia de lote-1.pdf"]').click();
        });
        await uiPage.waitForFunction(() => {
            const canvas = document.querySelector('#pdfi-original-canvas');
            return canvas.dataset.pageNumber === '1' && canvas.width > 0
                && document.querySelector('#pdfi-preview-status').textContent.includes('prévia renderizada localmente');
        }, null, { timeout: 10_000 });
        await uiPage.setViewportSize({ width: 320, height: 800 });
        const mobileLayout = await uiPage.evaluate(() => {
            const controls = document.querySelector('.pdfi-original-controls');
            const bounds = controls.getBoundingClientRect();
            return {
                viewportWidth: document.documentElement.clientWidth,
                documentWidth: document.documentElement.scrollWidth,
                controlsWidth: controls.clientWidth,
                controlsScrollWidth: controls.scrollWidth,
                controlsLeft: bounds.left,
                controlsRight: bounds.right,
                columns: getComputedStyle(document.querySelector('.pdfi-compare')).gridTemplateColumns.split(' ').length
            };
        });
        if (mobileLayout.documentWidth > mobileLayout.viewportWidth || mobileLayout.controlsScrollWidth > mobileLayout.controlsWidth || mobileLayout.controlsLeft < 0 || mobileLayout.controlsRight > mobileLayout.viewportWidth || mobileLayout.columns !== 1) {
            errors.push('A comparação em tela estreita apresenta conteúdo fora da área visível: ' + JSON.stringify(mobileLayout));
        }
        await uiPage.setViewportSize({ width: 1280, height: 800 });
        if (process.env.PDFI_UI_SCREENSHOT_PATH) {
            await uiPage.screenshot({ path: path.resolve(process.env.PDFI_UI_SCREENSHOT_PATH), fullPage: true });
        }

        await uiPage.evaluate(() => window.__pdfiDispatchFiles(window.__pdfiFiles(1, 1, 'extra')));
        await uiPage.waitForFunction(() => document.querySelector('#pdfi-announcement').textContent.includes('100 MB'));
        const countAfterBatchRejection = await uiPage.locator('#pdfi-count').textContent();
        if (countAfterBatchRejection !== '5 arquivos') errors.push('A UI não rejeitou o arquivo que ultrapassava o limite agregado de 100 MiB.');
        const securityOptions = await uiPage.evaluate(() => window.__pdfiGetDocumentOptions.slice());
        if (!securityOptions.length || securityOptions.some(options => options.isEvalSupported !== false || Object.prototype.hasOwnProperty.call(options, 'enableScripting'))) {
            errors.push('O processador experimental deve desabilitar avaliação dinâmica sem passar opção de scripting não suportada.');
        }

        const previewDestroyBeforeRemoval = await uiPage.evaluate(() => window.__pdfiDestroyCalls);
        await uiPage.locator('button[data-action="remove"][aria-label="Remover lote-1.pdf"]').click();
        const removedPreview = await uiPage.evaluate(() => ({
            hidden: document.querySelector('#pdfi-results').hidden,
            canvasCleared: document.querySelector('#pdfi-original-canvas').width === 0 && document.querySelector('#pdfi-original-canvas').height === 0,
            destroyCalls: window.__pdfiDestroyCalls,
            createdObjectUrls: window.__pdfiCreatedObjectUrls
        }));
        if (!removedPreview.hidden || !removedPreview.canvasCleared || removedPreview.destroyCalls <= previewDestroyBeforeRemoval || removedPreview.createdObjectUrls !== 0) errors.push('Remover o documento em prévia não limpou o canvas, destruiu o parser ou manteve PDF em URL ativa: ' + JSON.stringify(removedPreview));
        while (await uiPage.locator('button[data-action="remove"]').count()) {
            await uiPage.locator('button[data-action="remove"]').first().click();
        }

        await uiPage.evaluate(() => window.__pdfiDispatchFiles(window.__pdfiFiles(11, 1, 'contagem')));
        await uiPage.waitForFunction(() => {
            const count = document.querySelector('#pdfi-count');
            const list = document.querySelector('#pdfi-list');
            return count && count.textContent === '10 arquivos' && list && list.querySelectorAll('.pdfi-file-info').length === 10 && Array.from(list.querySelectorAll('.pdfi-file-info')).every(row => row.textContent.includes('Concluído'));
        }, null, { timeout: 30_000 });
        const countLimitNotice = await uiPage.locator('#pdfi-announcement').textContent();
        if (!countLimitNotice.includes('até 10 documentos')) errors.push('A UI não manteve o aviso de arquivo(s) rejeitado(s) depois de processar os aceitos.');
        const previewDestroyBeforePagehide = await uiPage.evaluate(() => window.__pdfiDestroyCalls);
        await uiPage.evaluate(() => window.dispatchEvent(new PageTransitionEvent('pagehide')));
        const pagehideCleanup = await uiPage.evaluate(() => ({
            count: document.querySelector('#pdfi-count').textContent,
            empty: document.querySelector('#pdfi-list').querySelector('.pdfi-empty') !== null,
            resultsHidden: document.querySelector('#pdfi-results').hidden,
            canvasCleared: document.querySelector('#pdfi-original-canvas').width === 0 && document.querySelector('#pdfi-original-canvas').height === 0,
            markdownCleared: document.querySelector('#pdfi-markdown').textContent === '',
            destroyCalls: window.__pdfiDestroyCalls,
            createdObjectUrls: window.__pdfiCreatedObjectUrls
        }));
        if (pagehideCleanup.count !== '0 arquivos' || !pagehideCleanup.empty || !pagehideCleanup.resultsHidden || !pagehideCleanup.canvasCleared || !pagehideCleanup.markdownCleared || pagehideCleanup.destroyCalls <= previewDestroyBeforePagehide || pagehideCleanup.createdObjectUrls !== 0) {
            errors.push('pagehide não limpou a fila/prévia rasterizada e não destruiu a tarefa do PDF.js: ' + JSON.stringify(pagehideCleanup));
        }
        const destroyCountBeforeCancel = await uiPage.evaluate(() => window.__pdfiDestroyCalls);
        await uiPage.evaluate(() => {
            window.__pdfiDelayDocument = true;
            window.__pdfiDispatchFiles(window.__pdfiFiles(1, 1, 'cancelamento'));
        });
        await uiPage.waitForFunction(() => typeof window.__pdfiRejectDocument === 'function', null, { timeout: 10_000 });
        await uiPage.evaluate(() => window.dispatchEvent(new PageTransitionEvent('pagehide')));
        await uiPage.waitForFunction(before => document.querySelector('#pdfi-overall').hidden && document.querySelector('#pdfi-count').textContent === '0 arquivos' && window.__pdfiDestroyCalls > before, destroyCountBeforeCancel, { timeout: 10_000 });
        const activePagehide = await uiPage.evaluate(() => ({
            destroyCalls: window.__pdfiDestroyCalls,
            count: document.querySelector('#pdfi-count').textContent,
            overallHidden: document.querySelector('#pdfi-overall').hidden,
            empty: document.querySelector('#pdfi-list').querySelector('.pdfi-empty') !== null
        }));
        if (activePagehide.destroyCalls <= destroyCountBeforeCancel || activePagehide.count !== '0 arquivos' || !activePagehide.overallHidden || !activePagehide.empty) {
            errors.push('pagehide durante processamento não destruiu a tarefa ou não limpou o estado: ' + JSON.stringify(activePagehide));
        }
        const processingTimeoutDestroyBaseline = await uiPage.evaluate(() => window.__pdfiDestroyCalls);
        await uiPage.evaluate(() => {
            window.PDF_INTELLIGENCE_LOAD_TIMEOUT_MS = 1000;
            window.__pdfiDelayDocument = true;
            window.__pdfiDispatchFiles(window.__pdfiFiles(1, 1, 'prazo-processamento'));
        });
        await uiPage.waitForFunction(() => {
            const row = document.querySelector('.pdfi-file-info');
            return row && row.textContent.includes('Leitura interrompida após o prazo máximo local');
        }, null, { timeout: 5_000 });
        const processingLoadTimeout = await uiPage.evaluate(destroyBaseline => ({
            status: document.querySelector('.pdfi-file-info').textContent,
            announcement: document.querySelector('#pdfi-announcement').textContent,
            taskDestroyed: window.__pdfiDestroyCalls > destroyBaseline,
            markdownDisabled: !document.querySelector('button[data-action="md"]') || document.querySelector('button[data-action="md"]').disabled,
            jsonDisabled: !document.querySelector('button[data-action="json"]') || document.querySelector('button[data-action="json"]').disabled
        }), processingTimeoutDestroyBaseline);
        if (!processingLoadTimeout.taskDestroyed || !processingLoadTimeout.markdownDisabled || !processingLoadTimeout.jsonDisabled
            || !processingLoadTimeout.announcement.includes('prazo local')) {
            errors.push('Timeout do parsing não destruiu a tarefa ou não descartou exports parciais: ' + JSON.stringify(processingLoadTimeout));
        }
        await uiPage.locator('button[data-action="remove"][aria-label="Remover prazo-processamento-1.pdf"]').click();
        await uiPage.evaluate(() => { window.__pdfiDelayDocument = false; delete window.PDF_INTELLIGENCE_LOAD_TIMEOUT_MS; });
        await uiPage.evaluate(() => {
            window.__pdfiPageText = 'x'.repeat(1_000_001);
            window.__pdfiDispatchFiles(window.__pdfiFiles(1, 1, 'limite-texto'));
        });
        await uiPage.waitForFunction(() => {
            const row = document.querySelector('.pdfi-file-info');
            return row && row.textContent.includes('Limite local de texto extraído atingido')
                && document.querySelector('#pdfi-announcement').textContent.includes('resultado parcial descartado');
        }, null, { timeout: 10_000 });
        const resourceLimitCleanup = await uiPage.evaluate(() => ({
            row: document.querySelector('.pdfi-file-info') && document.querySelector('.pdfi-file-info').textContent,
            markdownDisabled: !document.querySelector('button[data-action="md"]') || document.querySelector('button[data-action="md"]').disabled,
            jsonDisabled: !document.querySelector('button[data-action="json"]') || document.querySelector('button[data-action="json"]').disabled,
            resultsHidden: document.querySelector('#pdfi-results').hidden
        }));
        if (!resourceLimitCleanup.markdownDisabled || !resourceLimitCleanup.jsonDisabled || !resourceLimitCleanup.resultsHidden) {
            errors.push('A quota de texto não interrompeu a extração com descarte do resultado parcial: ' + JSON.stringify(resourceLimitCleanup));
        }
        await uiPage.locator('button[data-action="remove"][aria-label="Remover limite-texto-1.pdf"]').click();
        await uiPage.evaluate(() => {
            window.__pdfiPageText = null;
            window.__pdfiDelayPage = true;
            window.__pdfiDispatchFiles(window.__pdfiFiles(1, 1, 'pagina-pendente'));
        });
        await uiPage.waitForFunction(() => typeof window.__pdfiRejectPage === 'function', null, { timeout: 10_000 });
        await uiPage.locator('#pdfi-cancel').click();
        await uiPage.waitForFunction(() => document.querySelector('.pdfi-file-info')?.textContent.includes('Processamento cancelado') && document.querySelector('#pdfi-overall').hidden, null, { timeout: 10_000 });
        const pendingPageCancellation = await uiPage.evaluate(() => ({
            markdownDisabled: document.querySelector('button[data-action="md"]').disabled,
            jsonDisabled: document.querySelector('button[data-action="json"]').disabled,
            resultsHidden: document.querySelector('#pdfi-results').hidden
        }));
        if (!pendingPageCancellation.markdownDisabled || !pendingPageCancellation.jsonDisabled || !pendingPageCancellation.resultsHidden) {
            errors.push('Cancelamento de página pendente não descartou o resultado parcial: ' + JSON.stringify(pendingPageCancellation));
        }
        await uiPage.evaluate(() => window.__pdfiRejectPage(new Error('rejeição sintética tardia')));
        if (!uiServed.includes('/assets/js/modules/skills/pdf-intelligence-core.js') || !uiServed.includes('/assets/js/modules/skills/pdf-intelligence-pipeline.js') || !uiServed.includes('/assets/js/modules/skills/pdf-intelligence.js')) {
            errors.push('O smoke UI não serviu o core, pipeline e processador reais.');
        }
        await uiPage.close();

        const integrationPage = await context.newPage({ acceptDownloads: true, viewport: { width: 1280, height: 800 } });
        const integrationServed = [];
        integrationPage.on('pageerror', error => errors.push('integration pageerror: ' + error.message));
        integrationPage.on('console', message => {
            if (message.type() === 'error') errors.push('integration console.error: ' + message.text());
        });
        await integrationPage.route('**/*', async route => {
            const request = route.request();
            let filePath;
            try {
                filePath = resolveLocalFile(request.url());
            } catch (error) {
                errors.push(error.message);
                await route.abort('blockedbyclient');
                return;
            }
            if (request.method() !== 'GET' && request.method() !== 'HEAD') {
                errors.push('Método HTTP não permitido no smoke integrado: ' + request.method());
                await route.abort('blockedbyclient');
                return;
            }
            integrationServed.push(new URL(request.url()).pathname);
            await route.fulfill({
                status: 200,
                contentType: contentType(filePath),
                headers: { 'cache-control': 'no-store', 'x-content-type-options': 'nosniff' },
                body: responseBody(request, filePath)
            });
            if (alternativeCore) alternativeCore.recordFulfilled(request.url(), request.method());
        });
        await integrationPage.goto(INTEGRATION_SMOKE_URL, { waitUntil: 'load', timeout: 30_000 });
        const integrationPdfJsVersion = await integrationPage.evaluate(() => window.pdfjsLib && window.pdfjsLib.version);
        if (integrationPdfJsVersion !== '6.5.438') errors.push('A integração do app não inicializou PDF.js 6.5.438 pelo bootstrap real: ' + integrationPdfJsVersion);
        await integrationPage.evaluate(() => {
            const bytes = window.PdfIntelligenceFixtures.createCorruptPdf();
            const transfer = new DataTransfer();
            transfer.items.add(new File([bytes], 'PDF Corrompido Ficticio.pdf', { type: 'application/pdf', lastModified: 7 }));
            const input = document.querySelector('#pdfi-input');
            input.files = transfer.files;
            input.dispatchEvent(new Event('change', { bubbles: true }));
        });
        await integrationPage.waitForFunction(() => {
            const row = document.querySelector('.pdfi-file-info');
            return row && row.textContent.includes('Falha · PDF_INVALID')
                && document.querySelector('#pdfi-announcement').textContent.includes('PDF_INVALID');
        }, null, { timeout: 15_000 });
        const invalidPdfDiagnostic = await integrationPage.evaluate(() => ({
            row: document.querySelector('.pdfi-file-info').textContent,
            announcement: document.querySelector('#pdfi-announcement').textContent
        }));
        if (/FICHA FICTICIA|arquivo PDF deliberadamente corrompido/i.test(JSON.stringify(invalidPdfDiagnostic))) {
            errors.push('O diagnóstico de PDF inválido expôs conteúdo da fixture.');
        }
        await integrationPage.locator('button[data-action="remove"][aria-label="Remover PDF Corrompido Ficticio.pdf"]').click();
        await integrationPage.evaluate(() => {
            const core = window.App.PdfIntelligenceCore;
            const original = core.assertDocumentAndBatchResourceUsage;
            window.__pdfiUsageChecks = [];
            core.assertDocumentAndBatchResourceUsage = function (batchCurrent, documentCurrent, pageAddition, limits) {
                window.__pdfiUsageChecks.push({ batchCurrent: { ...batchCurrent }, documentCurrent: { ...documentCurrent }, pageAddition: { ...pageAddition } });
                return original(batchCurrent, documentCurrent, pageAddition, limits);
            };
        });
        await integrationPage.evaluate(() => window.__pdfiDispatchRealBatchFixtures());
        await integrationPage.waitForFunction(() => {
            const items = Array.from(document.querySelectorAll('.pdfi-file-info'));
            return items.length === 2 && items.every(item => item.textContent.includes('Concluído'));
        }, null, { timeout: 60_000 });
        const integrationRows = integrationPage.locator('.pdfi-file');
        const integrationStatuses = await integrationPage.locator('.pdfi-file-info').allTextContents();
        const integrationProgress = await integrationPage.locator('.pdfi-row-progress span').allTextContents();
        const usageChecks = await integrationPage.evaluate(() => window.__pdfiUsageChecks.slice());
        const usageDimensions = ['textCharacters', 'blocks', 'records'];
        const usageAggregationIsExact = usageChecks.length === 4 && usageDimensions.every(key =>
            usageChecks[3].batchCurrent[key] === usageChecks[0].pageAddition[key] + usageChecks[1].pageAddition[key] &&
            usageChecks[3].documentCurrent[key] === usageChecks[2].pageAddition[key]
        );
        if (!usageAggregationIsExact) {
            errors.push('A quota integrada não corresponde exatamente ao lote concluído e às páginas anteriores do documento corrente: ' + JSON.stringify(usageChecks));
        }
        if (await integrationRows.count() !== 2) {
            errors.push('A seleção em lote não manteve exatamente dois PDFs na fila.');
        }
        if (integrationStatuses.length !== 2 || !integrationStatuses[0].includes('pdf.js') || !integrationStatuses[0].includes('tesseract.js') || !integrationStatuses[1].includes('pdf.js') || integrationStatuses[1].includes('tesseract.js')) {
            errors.push('A fila integrada não usou a combinação esperada de motores locais: ' + JSON.stringify(integrationStatuses));
        }
        if (integrationProgress.length !== 2 || integrationProgress.some(value => !value.startsWith('100%'))) {
            errors.push('O progresso por PDF não concluiu em 100%: ' + JSON.stringify(integrationProgress));
        }
        await integrationRows.nth(0).locator('button[data-action="preview"]').click();
        await integrationPage.waitForFunction(() => !document.querySelector('#pdfi-results').hidden);
        await integrationPage.waitForFunction(() => {
            const canvas = document.querySelector('#pdfi-original-canvas');
            return canvas && canvas.dataset.pageNumber === '1' && canvas.width > 0 && canvas.height > 0;
        }, null, { timeout: 30_000 });
        const hybridPreview = await integrationPage.evaluate(() => ({
            pdfjsVersion: window.pdfjsLib.version,
            sourceName: document.querySelector('#pdfi-result-file').textContent,
            canvasPage: document.querySelector('#pdfi-original-canvas').dataset.pageNumber,
            canvasSize: [document.querySelector('#pdfi-original-canvas').width, document.querySelector('#pdfi-original-canvas').height],
            canvasHasInk: (function () {
                const canvas = document.querySelector('#pdfi-original-canvas');
                const context = canvas.getContext('2d');
                const pixels = context.getImageData(0, 0, canvas.width, canvas.height).data;
                for (let index = 0; index < pixels.length; index += 4) {
                    if (pixels[index] < 245 || pixels[index + 1] < 245 || pixels[index + 2] < 245) return true;
                }
                return false;
            })(),
            pageCount: document.querySelector('#pdfi-preview-page-count').textContent,
            hasIframe: document.querySelector('#pdfi-original iframe') !== null,
            markdown: document.querySelector('#pdfi-markdown').textContent,
            report: document.querySelector('#pdfi-report').textContent,
            reportValues: Object.fromEntries(Array.from(document.querySelectorAll('#pdfi-report > div'), row => [row.querySelector('dt').textContent, row.querySelector('dd').textContent])),
            pageReport: document.querySelector('#pdfi-page-report').textContent,
            warningHidden: document.querySelector('#pdfi-warnings').hidden
        }));
        if (hybridPreview.sourceName !== 'Lote Ficticio.pdf' || hybridPreview.canvasPage !== '1' || hybridPreview.canvasSize.some(size => size <= 0) || !hybridPreview.canvasHasInk || hybridPreview.pageCount !== 'de 2' || hybridPreview.hasIframe || !hybridPreview.markdown.includes('## Página 1') || !hybridPreview.markdown.includes('## Página 2') || !hybridPreview.markdown.includes('PROCESSO FICTICIO 1111111-11.2026.8.05.0001') || !/CERTIDAO\s+FICTICIA\s+2026/i.test(hybridPreview.markdown) || !hybridPreview.markdown.includes('R$ 200,00') || !hybridPreview.report.includes('Canônico estrutural válido') || !hybridPreview.report.includes('pdf.js, tesseract.js') || !hybridPreview.pageReport.includes('tesseract.js')) {
            errors.push('A prévia rasterizada híbrida não preservou página, pixels, conteúdo, motores ou relatório de qualidade: ' + JSON.stringify(hybridPreview));
        }
        if (hybridPreview.reportValues['Sem texto'] !== '0' || hybridPreview.reportValues['Problemas Markdown'] !== '0' || Number(hybridPreview.reportValues['Alertas']) < 1 || !hybridPreview.markdown.includes('Texto produzido por OCR; confira caracteres e campos no PDF original')) {
            errors.push('O relatório híbrido deve manter os zeros e exigir conferência do OCR: ' + JSON.stringify(hybridPreview.reportValues));
        }
        await integrationPage.locator('#pdfi-preview-next').click();
        await integrationPage.waitForFunction(() => document.querySelector('#pdfi-original-canvas').dataset.pageNumber === '2', null, { timeout: 30_000 });
        const hybridSecondPage = await integrationPage.evaluate(() => ({
            page: document.querySelector('#pdfi-original-canvas').dataset.pageNumber,
            input: document.querySelector('#pdfi-preview-page').value,
            previousEnabled: !document.querySelector('#pdfi-preview-prev').disabled,
            nextDisabled: document.querySelector('#pdfi-preview-next').disabled
        }));
        if (hybridSecondPage.page !== '2' || hybridSecondPage.input !== '2' || !hybridSecondPage.previousEnabled || !hybridSecondPage.nextDisabled) errors.push('A navegação da prévia rasterizada não atualizou a página e os controles: ' + JSON.stringify(hybridSecondPage));
        const hybridJsonPromise = integrationPage.waitForEvent('download', { timeout: 15_000 });
        await integrationRows.nth(0).locator('button[data-action="json"]').click();
        const hybridJsonDownload = await hybridJsonPromise;
        let hybridData = null;
        try { hybridData = JSON.parse((await readDownload(hybridJsonDownload)).toString('utf8')); } catch (_error) { errors.push('O JSON do PDF híbrido não é parseável.'); }
        if (!hybridData || hybridData.schemaVersion !== '1.1' || hybridData.source.pageCount !== 2 || hybridData.pages[0].engine !== 'pdf.js' || hybridData.pages[1].engine !== 'tesseract.js' || !hybridData.validation.valid) {
            errors.push('O JSON híbrido não corresponde às páginas, motores e validação Markdown.');
        }
        const hybridMarkdownPromise = integrationPage.waitForEvent('download', { timeout: 15_000 });
        await integrationRows.nth(0).locator('button[data-action="md"]').click();
        const hybridMarkdownDownload = await hybridMarkdownPromise;
        const hybridMarkdown = (await readDownload(hybridMarkdownDownload)).toString('utf8');
        if (!hybridMarkdownDownload.suggestedFilename().endsWith('.md') || !hybridMarkdown.includes('R$ 200,00')) {
            errors.push('O download individual Markdown híbrido não corresponde à prévia.');
        }

        await integrationRows.nth(1).locator('button[data-action="preview"]').click();
        await integrationPage.waitForFunction(() => {
            const canvas = document.querySelector('#pdfi-original-canvas');
            return canvas && canvas.dataset.pageNumber === '1' && canvas.width > 0 && canvas.height > 0;
        }, null, { timeout: 30_000 });
        const nativePreview = await integrationPage.evaluate(() => ({
            sourceName: document.querySelector('#pdfi-result-file').textContent,
            canvasPage: document.querySelector('#pdfi-original-canvas').dataset.pageNumber,
            canvasSize: [document.querySelector('#pdfi-original-canvas').width, document.querySelector('#pdfi-original-canvas').height],
            markdown: document.querySelector('#pdfi-markdown').textContent,
            report: document.querySelector('#pdfi-report').textContent,
            reportValues: Object.fromEntries(Array.from(document.querySelectorAll('#pdfi-report > div'), row => [row.querySelector('dt').textContent, row.querySelector('dd').textContent])),
            pageReport: document.querySelector('#pdfi-page-report').textContent
        }));
        if (nativePreview.sourceName !== 'Lote Ficticio.pdf' || nativePreview.canvasPage !== '1' || nativePreview.canvasSize.some(size => size <= 0) || nativePreview.canvasSize[0] <= nativePreview.canvasSize[1] || !nativePreview.markdown.includes('AUDIENCIA FICTICIA 2026') || !nativePreview.markdown.includes('PROCESSO FICTICIO 2222222-22.2026.8.05.0002') || !nativePreview.markdown.includes('18/12/2026') || nativePreview.markdown.includes('PROCESSO FICTICIO 1111111-11.2026.8.05.0001') || !nativePreview.report.includes('Canônico estrutural válido') || !nativePreview.pageReport.includes('pdf.js')) {
            errors.push('A prévia PDF.js não preservou o conteúdo ou a geometria horizontal do segundo documento rotacionado do lote: ' + JSON.stringify(nativePreview));
        }
        if (nativePreview.reportValues['Sem texto'] !== '0' || nativePreview.reportValues['Problemas Markdown'] !== '0' || nativePreview.reportValues['Alertas'] !== '0') errors.push('O relatório nativo deve exibir contagens zero: ' + JSON.stringify(nativePreview.reportValues));
        const nativeJsonPromise = integrationPage.waitForEvent('download', { timeout: 15_000 });
        await integrationRows.nth(1).locator('button[data-action="json"]').click();
        const nativeJsonDownload = await nativeJsonPromise;
        let nativeData = null;
        try { nativeData = JSON.parse((await readDownload(nativeJsonDownload)).toString('utf8')); } catch (_error) { errors.push('O JSON do PDF nativo não é parseável.'); }
        if (!nativeData || nativeData.schemaVersion !== '1.1' || nativeData.source.pageCount !== 2 || nativeData.pages.length !== 2 || nativeData.pages[0].engine !== 'pdf.js' || !nativeData.validation.valid || !nativeData.pages[0].blocks.some(block => block.text.includes('PROCESSO FICTICIO 2222222-22.2026.8.05.0002'))) {
            errors.push('O JSON nativo não preservou o segundo documento e seu motor.');
        }
        const nativeMarkdownPromise = integrationPage.waitForEvent('download', { timeout: 15_000 });
        await integrationRows.nth(1).locator('button[data-action="md"]').click();
        const nativeMarkdownDownload = await nativeMarkdownPromise;
        const nativeMarkdown = (await readDownload(nativeMarkdownDownload)).toString('utf8');
        if (!nativeMarkdownDownload.suggestedFilename().endsWith('.md') || !nativeMarkdown.includes('PROCESSO FICTICIO 2222222-22.2026.8.05.0002') || nativeMarkdown.includes('PROCESSO FICTICIO 1111111-11.2026.8.05.0001')) {
            errors.push('O download individual Markdown nativo não corresponde ao segundo PDF.');
        }
        const integrationZipPromise = integrationPage.waitForEvent('download', { timeout: 15_000 });
        await integrationPage.locator('#pdfi-zip').click();
        const integrationZipDownload = await integrationZipPromise;
        const integrationZip = await JSZip.loadAsync(await readDownload(integrationZipDownload));
        const zippedMarkdownFiles = Object.values(integrationZip.files).filter(file => !file.dir && file.name.toLowerCase().endsWith('.md'));
        const zippedMarkdown = Object.fromEntries(await Promise.all(zippedMarkdownFiles.map(async file => [file.name, await file.async('string')])));
        const expectedZipNames = ['Lote Ficticio (2).md', 'Lote Ficticio.md'];
        if (zippedMarkdownFiles.length !== 2 || JSON.stringify(Object.keys(zippedMarkdown).sort()) !== JSON.stringify(expectedZipNames.sort())) {
            errors.push('O ZIP do lote não contém exatamente dois Markdown com nomes de colisão distintos: ' + JSON.stringify(Object.keys(zippedMarkdown)));
        }
        const hybridZipMarkdown = zippedMarkdown['Lote Ficticio.md'] || '';
        const nativeZipMarkdown = zippedMarkdown['Lote Ficticio (2).md'] || '';
        if (!hybridZipMarkdown.includes('PROCESSO FICTICIO 1111111-11.2026.8.05.0001') || !hybridZipMarkdown.includes('R$ 200,00') || !nativeZipMarkdown.includes('PROCESSO FICTICIO 2222222-22.2026.8.05.0002') || nativeZipMarkdown.includes('PROCESSO FICTICIO 1111111-11.2026.8.05.0001')) {
            errors.push('As entradas do ZIP não mantêm o conteúdo do PDF correspondente.');
        }
        await integrationPage.evaluate(() => {
            document.querySelector('input[name="pdfi-mode"][value="fast"]').click();
            const transfer = new DataTransfer();
            transfer.items.add(new File([window.PdfIntelligenceFixtures.createAnnotatedPdf()], 'Anotacoes Ficticias.pdf', { type: 'application/pdf' }));
            const input = document.querySelector('#pdfi-input'); input.files = transfer.files;
            input.dispatchEvent(new Event('change', { bubbles: true }));
        });
        await integrationPage.waitForFunction(() => Array.from(document.querySelectorAll('.pdfi-file-info')).some(item => item.textContent.includes('Anotacoes Ficticias.pdf') && item.textContent.includes('Concluído')), null, { timeout: 30_000 });
        const annotatedRow = integrationPage.locator('.pdfi-file').filter({ hasText: 'Anotacoes Ficticias.pdf' });
        await annotatedRow.locator('button[data-action="preview"]').click();
        await integrationPage.waitForFunction(() => document.querySelector('#pdfi-result-file').textContent === 'Anotacoes Ficticias.pdf' && document.querySelector('#pdfi-preview-status').textContent.includes('prévia renderizada localmente'), null, { timeout: 30_000 });
        const annotatedPreview = await integrationPage.evaluate(() => {
            const canvas = document.querySelector('#pdfi-original-canvas');
            const pixel = Array.from(canvas.getContext('2d').getImageData(Math.round(canvas.width * 120 / 612), Math.round(canvas.height * 272 / 792), 1, 1).data).slice(0, 3);
            return { pixel, hasInteractiveLayer: !!document.querySelector('.pdfi-original-canvas-wrap a, .pdfi-original-canvas-wrap iframe, .pdfi-original-canvas-wrap input'), status: document.querySelector('#pdfi-preview-status').textContent };
        });
        if (annotatedPreview.pixel.join(',') !== '255,0,0' || annotatedPreview.hasInteractiveLayer || !annotatedPreview.status.includes('leitor de PDF completo')) errors.push('A prévia não mostrou a aparência da anotação ou deixou de indicar sua limitação: ' + JSON.stringify(annotatedPreview));
        await annotatedRow.locator('button[data-action="remove"]').click();
        const longMemory = beginMeasurement();
        const longUiStarted = Date.now();
        await integrationPage.evaluate(() => {
            document.querySelector('input[name="pdfi-mode"][value="fast"]').click();
            const fixture = window.PdfIntelligenceFixtures.createTextPdf(Array.from({ length: 100 }, (_, index) => ({ lines: [
                { text: 'PAGINA FICTICIA ' + (index + 1), x: 72, y: 730 },
                { text: 'PROCESSO FICTICIO ' + String(index + 1).padStart(7, '0') + '-00.2026.8.05.0001', x: 72, y: 700 }
            ] })));
            const transfer = new DataTransfer();
            transfer.items.add(new File([fixture], 'Extenso Ficticio.pdf', { type: 'application/pdf', lastModified: 1 }));
            const input = document.querySelector('#pdfi-input');
            input.files = transfer.files;
            input.dispatchEvent(new Event('change', { bubbles: true }));
        });
        await integrationPage.waitForFunction(() => Array.from(document.querySelectorAll('.pdfi-file-info')).some(item => item.textContent.includes('Extenso Ficticio.pdf') && item.textContent.includes('Concluído')), null, { timeout: 60_000 });
        const longUiDurationMs = Date.now() - longUiStarted;
        const longRow = integrationPage.locator('.pdfi-file').filter({ hasText: 'Extenso Ficticio.pdf' });
        const longMarkdownPromise = integrationPage.waitForEvent('download', { timeout: 15_000 });
        await longRow.locator('button[data-action="md"]').click();
        const longMarkdown = (await readDownload(await longMarkdownPromise)).toString('utf8');
        const longJsonPromise = integrationPage.waitForEvent('download', { timeout: 15_000 });
        await longRow.locator('button[data-action="json"]').click();
        const longJson = JSON.parse((await readDownload(await longJsonPromise)).toString('utf8'));
        let lastReference = -1;
        for (let pageNumber = 1; pageNumber <= 100; pageNumber++) {
            const reference = longMarkdown.indexOf('## Página ' + pageNumber + '\n');
            const identifier = String(pageNumber).padStart(7, '0') + '-00.2026.8.05.0001';
            const page = longJson.pages[pageNumber - 1];
            if (reference <= lastReference || !page || page.pageNumber !== pageNumber || !page.blocks.some(block => block.text.includes(identifier)) || !longMarkdown.includes(identifier)) {
                errors.push('Documento extenso perdeu ordem ou identificador fictício na página ' + pageNumber);
                break;
            }
            lastReference = reference;
        }
        if (longJson.source.pageCount !== 100 || longJson.pages.length !== 100 || !longJson.validation.valid) errors.push('Exportação estruturada do PDF extenso inválida.');
        const longMemoryResult = longMemory ? longMemory.stop() : null;
        const scanMemory = beginMeasurement();
        const scanUiStarted = Date.now();
        await integrationPage.evaluate(() => {
            document.querySelector('input[name="pdfi-mode"][value="ocr"]').click();
            const canvas = document.createElement('canvas'); canvas.width = 1200; canvas.height = 220;
            const ctx = canvas.getContext('2d');
            const jpegPages = Array.from({ length: 10 }, (_, index) => {
                ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, canvas.width, canvas.height);
                ctx.fillStyle = '#111'; ctx.font = 'bold 46px Arial'; ctx.textBaseline = 'top';
                ctx.fillText('PAGINA FICTICIA ' + String(index + 1).padStart(2, '0'), 25, 25);
                ctx.fillText('PROCESSO ' + String(index + 1).padStart(7, '0') + '-00.2026.8.05.0001', 25, 120);
                return Uint8Array.from(atob(canvas.toDataURL('image/jpeg', 0.96).split(',')[1]), character => character.charCodeAt(0));
            });
            const fixture = window.PdfIntelligenceFixtures.createJpegPagesPdf(jpegPages, canvas.width, canvas.height);
            const transfer = new DataTransfer();
            transfer.items.add(new File([fixture], 'Digitalizado Ficticio.pdf', { type: 'application/pdf', lastModified: 2 }));
            const input = document.querySelector('#pdfi-input'); input.files = transfer.files;
            input.dispatchEvent(new Event('change', { bubbles: true }));
        });
        await integrationPage.waitForFunction(() => Array.from(document.querySelectorAll('.pdfi-file-info')).some(item => item.textContent.includes('Digitalizado Ficticio.pdf') && item.textContent.includes('Concluído')), null, { timeout: 90_000 });
        const scanUiDurationMs = Date.now() - scanUiStarted;
        const scanRow = integrationPage.locator('.pdfi-file').filter({ hasText: 'Digitalizado Ficticio.pdf' });
        const scanJsonPromise = integrationPage.waitForEvent('download', { timeout: 15_000 });
        await scanRow.locator('button[data-action="json"]').click();
        const scanJson = JSON.parse((await readDownload(await scanJsonPromise)).toString('utf8'));
        const scanMarkdownPromise = integrationPage.waitForEvent('download', { timeout: 15_000 });
        await scanRow.locator('button[data-action="md"]').click();
        const scanMarkdown = (await readDownload(await scanMarkdownPromise)).toString('utf8');
        const scanPages = scanJson.pages.map((page, index) => {
            const number = String(index + 1).padStart(7, '0');
            const identifier = number + '-00.2026.8.05.0001';
            const expected = 'PAGINA FICTICIA ' + String(index + 1).padStart(2, '0') + ' PROCESSO ' + identifier;
            const actual = page.blocks.map(block => block.text).join(' ');
            return { page: page.pageNumber, engine: page.engine, durationMs: page.durationMs, cer: textMetrics.cer(expected, actual), wer: textMetrics.wer(expected, actual), criticalFieldPreserved: actual.includes(identifier) };
        });
        let scanLastReference = -1;
        for (let index = 0; index < scanPages.length; index++) {
            const reference = scanMarkdown.indexOf('## Página ' + (index + 1) + '\n');
            const identifier = String(index + 1).padStart(7, '0') + '-00.2026.8.05.0001';
            if (reference <= scanLastReference || scanPages[index].page !== index + 1 || scanPages[index].engine !== 'tesseract.js' || !Number.isFinite(scanPages[index].cer) || !Number.isFinite(scanPages[index].wer) || !scanPages[index].criticalFieldPreserved || !scanMarkdown.includes(identifier)) {
                errors.push('OCR multipágina perdeu ordem, motor ou métricas na página ' + (index + 1)); break;
            }
            scanLastReference = reference;
        }
        if (scanJson.source.pageCount !== 10 || scanPages.length !== 10 || !scanJson.validation.valid) errors.push('Exportação estruturada do OCR multipágina inválida.');
        const scanMemoryResult = scanMemory ? scanMemory.stop() : null;
        await integrationPage.evaluate(() => {
            document.querySelector('input[name="pdfi-mode"][value="ocr"]').click();
            document.querySelector('#pdfi-ocr-rotation').value = '270';
            const base = document.createElement('canvas'); base.width = 1500; base.height = 320;
            const context = base.getContext('2d'); context.fillStyle = '#fff'; context.fillRect(0, 0, base.width, base.height);
            context.fillStyle = '#111'; context.font = 'bold 48px Arial'; context.textBaseline = 'top';
            ['PROCESSO 0000000-00.2026.8.05.0001', 'RÉU JOÃO FICTÍCIO', 'VALOR R$ 1.200,50'].forEach((line, index) => context.fillText(line, 30, 35 + index * 92));
            const turned = document.createElement('canvas'); turned.width = base.height; turned.height = base.width;
            const rotated = turned.getContext('2d'); rotated.fillStyle = '#fff'; rotated.fillRect(0, 0, turned.width, turned.height);
            rotated.translate(turned.width / 2, turned.height / 2); rotated.rotate(Math.PI / 2); rotated.drawImage(base, -base.width / 2, -base.height / 2);
            const bytes = Uint8Array.from(atob(turned.toDataURL('image/jpeg', 0.95).split(',')[1]), character => character.charCodeAt(0));
            const fixture = window.PdfIntelligenceFixtures.createJpegImagePdf(bytes, turned.width, turned.height);
            const transfer = new DataTransfer(); transfer.items.add(new File([fixture], 'Giro Ficticio.pdf', { type: 'application/pdf', lastModified: 3 }));
            const input = document.querySelector('#pdfi-input'); input.files = transfer.files; input.dispatchEvent(new Event('change', { bubbles: true }));
        });
        await integrationPage.waitForFunction(() => Array.from(document.querySelectorAll('.pdfi-file-info')).some(item => item.textContent.includes('Giro Ficticio.pdf') && item.textContent.includes('Concluído')), null, { timeout: 60_000 });
        const rotatedRow = integrationPage.locator('.pdfi-file').filter({ hasText: 'Giro Ficticio.pdf' });
        const rotatedJsonPromise = integrationPage.waitForEvent('download', { timeout: 15_000 });
        await rotatedRow.locator('button[data-action="json"]').click();
        const rotatedJson = JSON.parse((await readDownload(await rotatedJsonPromise)).toString('utf8'));
        const rotatedText = rotatedJson.pages[0].blocks.map(block => block.text).join(' ');
        const rotatedMarkdownPromise = integrationPage.waitForEvent('download', { timeout: 15_000 });
        await rotatedRow.locator('button[data-action="md"]').click();
        const rotatedMarkdown = (await readDownload(await rotatedMarkdownPromise)).toString('utf8');
        if (!rotatedJson.validation.valid || !['PROCESSO 0000000-00.2026.8.05.0001', 'RÉU JOÃO FICTÍCIO', 'VALOR R$ 1.200,50'].every(field => rotatedText.includes(field) && rotatedMarkdown.includes(field)) || !rotatedJson.pages[0].occurrences.some(item => item.code === 'ocr-manual-rotation' && item.message.includes('270')) || !/Orientação do OCR:.*270°/.test(rotatedMarkdown)) {
            errors.push('A rotação selecionada na interface não preservou os campos fictícios ou seu registro no JSON.');
        }
        await integrationPage.setViewportSize({ width: 320, height: 800 });
        const rotationControlFits = await integrationPage.evaluate(() => {
            const select = document.querySelector('#pdfi-ocr-rotation');
            const bounds = select.getBoundingClientRect();
            return { labels: select.labels.length, left: bounds.left, right: bounds.right, viewport: document.documentElement.clientWidth, documentWidth: document.documentElement.scrollWidth };
        });
        if (rotationControlFits.labels !== 1 || rotationControlFits.left < 0 || rotationControlFits.right > rotationControlFits.viewport || rotationControlFits.documentWidth > rotationControlFits.viewport) errors.push('O seletor de giro não cabe na tela estreita ou não possui rótulo associado: ' + JSON.stringify(rotationControlFits));
        await integrationPage.setViewportSize({ width: 1280, height: 800 });
        if (process.env.PDFI_ROTATION_SCREENSHOT_PATH) await integrationPage.screenshot({ path: path.resolve(process.env.PDFI_ROTATION_SCREENSHOT_PATH), fullPage: true });
        await integrationPage.evaluate(() => {
            document.querySelector('input[name="pdfi-mode"][value="hybrid"]').click();
            document.querySelector('#pdfi-ocr-rotation').value = '0';
            const images = [0, 90, 180].map((angle, index) => {
                const base = document.createElement('canvas'); base.width = 1200; base.height = 280;
                const ctx = base.getContext('2d'); ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, base.width, base.height);
                ctx.fillStyle = '#111'; ctx.font = 'bold 45px Arial'; ctx.textBaseline = 'top';
                ctx.fillText('PROCESSO ' + String(index + 1).padStart(7, '0') + '-00.2026.8.05.0001', 20, 24);
                ctx.fillText('RÉU JOÃO FICTÍCIO', 20, 102); ctx.fillText('VALOR R$ 1.200,50', 20, 180);
                const sheet = document.createElement('canvas'); sheet.width = 1200; sheet.height = 1200;
                const out = sheet.getContext('2d'); out.fillStyle = '#fff'; out.fillRect(0, 0, sheet.width, sheet.height);
                out.translate(600, 600); out.rotate(angle * Math.PI / 180); out.drawImage(base, -base.width / 2, -base.height / 2);
                return Uint8Array.from(atob(sheet.toDataURL('image/jpeg', 0.95).split(',')[1]), character => character.charCodeAt(0));
            });
            const fixture = window.PdfIntelligenceFixtures.createJpegPagesPdf(images, 1200, 1200);
            const transfer = new DataTransfer(); transfer.items.add(new File([fixture], 'Orientações Fictícias.pdf', { type:'application/pdf', lastModified:4 }));
            const input = document.querySelector('#pdfi-input'); input.files = transfer.files; input.dispatchEvent(new Event('change', { bubbles:true }));
        });
        const mixedRow = integrationPage.locator('.pdfi-file').filter({ hasText: 'Orientações Fictícias.pdf' });
        await integrationPage.waitForFunction(() => Array.from(document.querySelectorAll('.pdfi-file-info')).some(item => item.textContent.includes('Orientações Fictícias.pdf') && item.textContent.includes('Concluído')), null, { timeout: 90_000 });
        await mixedRow.locator('button[data-action="preview"]').click();
        for (const [pageNumber, correction] of [[2, '270'], [3, '180']]) {
            await integrationPage.locator('#pdfi-preview-page').fill(String(pageNumber));
            await integrationPage.locator('#pdfi-preview-page').dispatchEvent('change');
            await integrationPage.waitForFunction(page => document.querySelector('#pdfi-original-canvas').dataset.pageNumber === String(page) && !document.querySelector('#pdfi-page-rotation-apply').disabled, pageNumber, { timeout: 15_000 });
            await integrationPage.locator('#pdfi-page-rotation').selectOption(correction);
            await integrationPage.locator('#pdfi-page-rotation-apply').click();
            if (!(await mixedRow.locator('button[data-action="md"]').isDisabled())) errors.push('O Markdown anterior permaneceu disponível durante o reprocessamento.');
            await integrationPage.waitForFunction(() => Array.from(document.querySelectorAll('.pdfi-file-info')).some(item => item.textContent.includes('Orientações Fictícias.pdf') && item.textContent.includes('Concluído')) && document.querySelector('#pdfi-overall').hidden, null, { timeout: 90_000 });
            await mixedRow.locator('button[data-action="preview"]').click();
        }
        const mixedJsonPromise = integrationPage.waitForEvent('download', { timeout: 15_000 });
        await mixedRow.locator('button[data-action="json"]').click();
        const mixedJson = JSON.parse((await readDownload(await mixedJsonPromise)).toString('utf8'));
        const mixedMarkdownPromise = integrationPage.waitForEvent('download', { timeout: 15_000 });
        await mixedRow.locator('button[data-action="md"]').click();
        const mixedMarkdown = (await readDownload(await mixedMarkdownPromise)).toString('utf8');
        for (let index = 0; index < 3; index++) {
            const identifier = String(index + 1).padStart(7, '0') + '-00.2026.8.05.0001';
            const page = mixedJson.pages[index];
            if (!page || !page.blocks.some(block => block.text.includes(identifier)) || !mixedMarkdown.includes(identifier)) errors.push('A correção por página perdeu identificador fictício na página ' + (index + 1));
        }
        if (!mixedJson.pages[1].occurrences.some(item => item.code === 'ocr-manual-rotation' && item.message.includes('270')) || !mixedJson.pages[2].occurrences.some(item => item.code === 'ocr-manual-rotation' && item.message.includes('180')) || !mixedMarkdown.includes('270°') || !mixedMarkdown.includes('180°')) errors.push('Os giros individuais não foram preservados no JSON e no Markdown após reprocessamentos sucessivos.');
        const mixedZipPromise = integrationPage.waitForEvent('download', { timeout: 15_000 });
        await integrationPage.locator('#pdfi-zip').click();
        const mixedZip = await JSZip.loadAsync(await readDownload(await mixedZipPromise));
        const mixedZipFile = mixedZip.file('Orientações Fictícias.md');
        const mixedZipText = mixedZipFile ? await mixedZipFile.async('string') : '';
        if (!mixedZipText.includes('0000002-00.2026.8.05.0001') || !mixedZipText.includes('0000003-00.2026.8.05.0001') || !mixedZipText.includes('270°') || !mixedZipText.includes('180°')) errors.push('O ZIP não contém o resultado corrigido e rastreável das páginas.');
        await rotatedRow.locator('button[data-action="preview"]').click();
        await integrationPage.waitForFunction(() => document.querySelector('#pdfi-result-file').textContent === 'Giro Ficticio.pdf' && document.querySelector('#pdfi-original-canvas').dataset.pageNumber === '1' && !document.querySelector('#pdfi-page-rotation-apply').disabled, null, { timeout: 15_000 });
        await integrationPage.locator('#pdfi-page-rotation').selectOption('270');
        await integrationPage.locator('#pdfi-page-rotation-apply').click();
        await integrationPage.waitForFunction(() => document.querySelector('#pdfi-result-file').textContent === 'Giro Ficticio.pdf' && Array.from(document.querySelectorAll('.pdfi-file-info')).some(item => item.textContent.includes('Giro Ficticio.pdf') && item.textContent.includes('Concluído')) && document.querySelector('#pdfi-overall').hidden, null, { timeout: 60_000 });
        await mixedRow.locator('button[data-action="preview"]').click();
        await integrationPage.locator('#pdfi-preview-page').fill('3');
        await integrationPage.locator('#pdfi-preview-page').dispatchEvent('change');
        await integrationPage.waitForFunction(() => document.querySelector('#pdfi-original-canvas').dataset.pageNumber === '3' && !document.querySelector('#pdfi-page-rotation-apply').disabled, null, { timeout: 15_000 });
        await integrationPage.locator('#pdfi-page-rotation').selectOption('0');
        await integrationPage.locator('#pdfi-page-rotation-apply').click();
        await integrationPage.locator('#pdfi-cancel').click();
        try {
            await integrationPage.waitForFunction(() => Array.from(document.querySelectorAll('.pdfi-file-info')).some(item => item.textContent.includes('Orientações Fictícias.pdf') && item.textContent.includes('Processamento cancelado')) && document.querySelector('#pdfi-overall').hidden, null, { timeout: 15_000 });
        } catch (_error) {
            const state = await integrationPage.evaluate(() => ({ rows: Array.from(document.querySelectorAll('.pdfi-file-info'), item => item.textContent), overallHidden: document.querySelector('#pdfi-overall').hidden, notice: document.querySelector('#pdfi-announcement').textContent }));
            throw new Error('Cancelamento de reprocessamento não concluiu: ' + JSON.stringify(state));
        }
        if (!(await mixedRow.locator('button[data-action="md"]').isDisabled()) || !(await mixedRow.locator('button[data-action="json"]').isDisabled()) || !(await integrationPage.locator('#pdfi-results').isHidden())) errors.push('O cancelamento do reprocessamento deixou resultado parcial ou antigo disponível.');
        await integrationPage.evaluate(() => {
            document.querySelector('input[name="pdfi-mode"][value="ocr"]').click();
            const base = document.createElement('canvas'); base.width = 1200; base.height = 220;
            const ctx = base.getContext('2d'); ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, base.width, base.height);
            ctx.fillStyle = '#111'; ctx.font = 'bold 46px Arial'; ctx.textBaseline = 'top';
            ctx.fillText('PROCESSO 0000000-00.2026.8.05.0001', 25, 40);
            ctx.fillText('RÉU JOÃO FICTÍCIO', 25, 125);
            const turned = document.createElement('canvas'); turned.width = base.height; turned.height = base.width;
            const out = turned.getContext('2d'); out.fillStyle = '#fff'; out.fillRect(0, 0, turned.width, turned.height);
            out.translate(turned.width / 2, turned.height / 2); out.rotate(Math.PI / 2); out.drawImage(base, -base.width / 2, -base.height / 2);
            const input = document.querySelector('#pdfi-input');
            function enqueue(canvas, name, angle) {
                const jpeg = Uint8Array.from(atob(canvas.toDataURL('image/jpeg', 0.95).split(',')[1]), character => character.charCodeAt(0));
                const fixture = window.PdfIntelligenceFixtures.createJpegImagePdf(jpeg, canvas.width, canvas.height);
                document.querySelector('#pdfi-ocr-rotation').value = String(angle);
                const transfer = new DataTransfer(); transfer.items.add(new File([fixture], name, { type:'application/pdf', lastModified:5 }));
                input.files = transfer.files; input.dispatchEvent(new Event('change', { bubbles:true }));
            }
            enqueue(turned, 'Fila Girada Ficticia.pdf', 270);
            enqueue(base, 'Fila Reta Ficticia.pdf', 0);
        });
        await integrationPage.waitForFunction(() => ['Fila Girada Ficticia.pdf', 'Fila Reta Ficticia.pdf'].every(name => Array.from(document.querySelectorAll('.pdfi-file-info')).some(item => item.textContent.includes(name) && item.textContent.includes('Concluído'))) && document.querySelector('#pdfi-overall').hidden, null, { timeout: 90_000 });
        for (const [name, angle] of [['Fila Girada Ficticia.pdf', 270], ['Fila Reta Ficticia.pdf', 0]]) {
            const row = integrationPage.locator('.pdfi-file').filter({ hasText: name });
            const downloadPromise = integrationPage.waitForEvent('download', { timeout: 15_000 });
            await row.locator('button[data-action="json"]').click();
            const result = JSON.parse((await readDownload(await downloadPromise)).toString('utf8'));
            const text = result.pages[0].blocks.map(block => block.text).join(' ');
            const recorded = result.pages[0].occurrences.some(item => item.code === 'ocr-manual-rotation' && item.message.includes(String(angle)));
            if (!text.includes('0000000-00.2026.8.05.0001') || (angle ? !recorded : recorded)) errors.push('O arquivo ' + name + ' não manteve a orientação capturada ao entrar na fila.');
        }
        if (process.env.PDFI_MEASURE_PROCESS_MEMORY === '1' && (!longMemoryResult || !scanMemoryResult || longMemoryResult.peakObservedRssBytes === null || scanMemoryResult.peakObservedRssBytes === null)) {
            errors.push('Medição solicitada não obteve RSS de processos descendentes do runner.');
        }
        for (const required of [
            '/assets/pdf-intelligence/pdfjs/6.5.438/pdfjs-bootstrap.js',
            '/assets/pdf-intelligence/pdfjs/6.5.438/build/pdf.min.js',
            '/assets/pdf-intelligence/pdfjs/6.5.438/build/pdf.worker.min.js',
            '/assets/ocr/tesseract/7.0.0/tesseract.min.js',
            '/assets/js/modules/skills/pdf-intelligence.js',
            '/assets/js/modules/skills/pdf-intelligence-pipeline.js'
        ]) {
            if (!integrationServed.includes(required)) errors.push('O smoke integrado não carregou o recurso local necessário: ' + required);
        }
        const integration = {
            pdfjsVersion: integrationPdfJsVersion,
            files: integrationStatuses,
            rowProgress: integrationProgress,
            previewPdfUrl: hybridPreview.sourceUrl,
            individualMarkdownDownloads: [hybridMarkdownDownload.suggestedFilename(), nativeMarkdownDownload.suggestedFilename()],
            jsonSchemaVersions: [hybridData && hybridData.schemaVersion, nativeData && nativeData.schemaVersion],
            pageEngines: [hybridData && hybridData.pages.map(page => page.engine), nativeData && nativeData.pages.map(page => page.engine)],
            zipMarkdownNames: Object.keys(zippedMarkdown).sort(),
            zipContainsCorrectContents: Boolean(hybridZipMarkdown && nativeZipMarkdown),
            longNativeUi: { pages: longJson.pages.length, durationMs: longUiDurationMs, markdownValid: longJson.validation.valid, processMemory: longMemoryResult },
            scannedMultiPageUi: { pages: scanPages, durationMs: scanUiDurationMs, criticalFieldsPreserved: scanPages.filter(page => page.criticalFieldPreserved).length, markdownValid: scanJson.validation.valid, processMemory: scanMemoryResult },
            localResources: integrationServed.length
        };
        const zipRace = await integrationPage.evaluate(async () => {
            const originalZip = window.JSZip;
            const originalCreate = URL.createObjectURL;
            const pending = [];
            let urlCount = 0;
            window.JSZip = function () {
                this.file = function () {};
                this.generateAsync = function () { return new Promise((resolve, reject) => pending.push({ resolve, reject })); };
            };
            URL.createObjectURL = function () { urlCount += 1; return 'blob:synthetic-zip'; };
            try {
                document.querySelector('#pdfi-zip').click();
                if (pending.length !== 1) throw new Error('ZIP sintético não iniciou.');
                document.querySelector('.pdfi-file button[data-action="remove"]').click();
                pending.shift().resolve(new Blob(['ZIP fictício']));
                await Promise.resolve(); await Promise.resolve();
                const afterRemoval = { urls: urlCount, notice: document.querySelector('#pdfi-announcement').textContent };
                document.querySelector('#pdfi-zip').click();
                if (pending.length !== 1) throw new Error('Segundo ZIP sintético não iniciou.');
                pending.shift().reject(new Error('Falha sintética do ZIP'));
                await Promise.resolve(); await Promise.resolve();
                const afterFailure = { urls: urlCount, notice: document.querySelector('#pdfi-announcement').textContent };
                document.querySelector('#pdfi-zip').click();
                if (pending.length !== 1) throw new Error('Terceiro ZIP sintético não iniciou.');
                window.dispatchEvent(new PageTransitionEvent('pagehide'));
                pending.shift().resolve(new Blob(['ZIP fictício']));
                await Promise.resolve(); await Promise.resolve();
                return { afterRemoval, afterFailure, afterPagehide: { urls: urlCount, rows: document.querySelectorAll('.pdfi-file').length } };
            } finally {
                window.JSZip = originalZip;
                URL.createObjectURL = originalCreate;
            }
        });
        if (zipRace.afterRemoval.urls !== 0 || !zipRace.afterRemoval.notice.includes('mudaram durante') || zipRace.afterFailure.urls !== 0 || !zipRace.afterFailure.notice.includes('Não foi possível gerar o ZIP') || zipRace.afterPagehide.urls !== 0 || zipRace.afterPagehide.rows !== 0) {
            errors.push('O ZIP em geração não foi descartado após alteração da fila ou saída da página: ' + JSON.stringify(zipRace));
        }
        await integrationPage.close();

        const legacyPage = await context.newPage({ acceptDownloads: true });
        const legacyServed = [];
        legacyPage.on('pageerror', error => errors.push('legacy pageerror: ' + error.message));
        legacyPage.on('console', message => {
            if (message.type() === 'error') errors.push('legacy console.error: ' + message.text());
        });
        await legacyPage.route('**/*', async route => {
            const request = route.request();
            let filePath;
            try {
                filePath = resolveLocalFile(request.url());
            } catch (error) {
                errors.push(error.message);
                await route.abort('blockedbyclient');
                return;
            }
            if (request.method() !== 'GET' && request.method() !== 'HEAD') {
                errors.push('Método HTTP não permitido no smoke legado: ' + request.method());
                await route.abort('blockedbyclient');
                return;
            }
            legacyServed.push(new URL(request.url()).pathname);
            await route.fulfill({
                status: 200,
                contentType: contentType(filePath),
                headers: { 'cache-control': 'no-store', 'x-content-type-options': 'nosniff' },
                body: responseBody(request, filePath)
            });
            if (alternativeCore) alternativeCore.recordFulfilled(request.url(), request.method());
        });
        await legacyPage.goto(LEGACY_SMOKE_URL, { waitUntil: 'load', timeout: 30_000 });
        const markdownDownloadPromise = legacyPage.waitForEvent('download', { timeout: 30_000 });
        await legacyPage.evaluate(() => window.__legacyDispatchPdf());
        const markdownDownload = await markdownDownloadPromise;
        const legacyPdfJsOptions = await legacyPage.evaluate(() => window.__legacyPdfJsOptions.slice());
        if (!legacyPdfJsOptions.length || legacyPdfJsOptions.some(options => options.isEvalSupported !== false || Object.prototype.hasOwnProperty.call(options, 'enableScripting'))) {
            errors.push('O conversor original deve desabilitar avaliação dinâmica sem passar opção de scripting não suportada.');
        }
        const markdownBytes = await readDownload(markdownDownload);
        const legacyMarkdown = markdownBytes.toString('utf8');
        if (markdownDownload.suggestedFilename() !== 'regressao-original.md') {
            errors.push('A ferramenta original alterou inesperadamente a normalização do nome de arquivo.');
        }
        if (!legacyMarkdown.includes('# Regressao Original.pdf') || !legacyMarkdown.includes('## Página 1') || !legacyMarkdown.includes('DOCUMENTO FICTICIO DE REGRESSAO') || !legacyMarkdown.includes('PROCESSO 0000000-00.2026.8.05.0001') || !legacyMarkdown.includes('## Página 2')) {
            errors.push('A regressão da ferramenta original perdeu título, conteúdo nativo ou referências de página.');
        }
        await legacyPage.waitForFunction(() => document.querySelector('#skills-pdf-counter').textContent === '1 arquivo' && document.querySelector('#skills-pdf-list').textContent.includes('sem texto nas páginas 2') && !document.querySelector('#btn-skills-pdf-zip').disabled, null, { timeout: 10_000 });
        const zipDownloadPromise = legacyPage.waitForEvent('download', { timeout: 30_000 });
        await legacyPage.locator('#btn-skills-pdf-zip').click();
        const zipDownload = await zipDownloadPromise;
        const zipArchive = await JSZip.loadAsync(await readDownload(zipDownload));
        const zipMarkdownFile = zipArchive.file('regressao-original.md');
        const zipMarkdown = zipMarkdownFile ? await zipMarkdownFile.async('string') : '';
        if (zipDownload.suggestedFilename() !== 'pdf-markdown.zip' || !zipMarkdown.includes('PROCESSO 0000000-00.2026.8.05.0001')) {
            errors.push('A regressão da ferramenta original não preservou o Markdown no download ZIP.');
        }
        if (!legacyServed.includes('/assets/js/modules/skills/pdf-markdown.js') || !legacyServed.includes('/assets/pdf-intelligence/pdfjs/6.5.438/build/pdf.worker.min.js')) {
            errors.push('O smoke não carregou o processador original e o worker PDF.js local.');
        }
        await legacyPage.close();

        if (alternativeModel && !alternativeModelRequests) errors.push('O modelo alternativo não foi solicitado pelo navegador.');
        if (alternativeCore) {
            try { alternativeCore.assertUsed(); } catch (error) { errors.push(error.message); }
        }
        const summary = {
            status: errors.length ? 'FAIL' : 'PASS',
            result,
            benchmark: result.metrics,
            externalRequestsBlocked: errors.filter(message => message.startsWith('Host ou protocolo externo/bloqueado:')).length,
            localResources: served.length,
            alternativeModel: alternativeModel ? { sha256: alternativeModel.sha256, requests: alternativeModelRequests } : null,
            alternativeCore: alternativeCore ? alternativeCore.summary() : null,
            uiLocalResources: uiServed.length,
            legacyRegression: {
                processorLoaded: legacyServed.includes('/assets/js/modules/skills/pdf-markdown.js'),
                securityOptions: legacyPdfJsOptions,
                markdownDownload: markdownDownload.suggestedFilename(),
                zipDownload: zipDownload.suggestedFilename(),
                pageReferencesPreserved: legacyMarkdown.includes('## Página 1') && legacyMarkdown.includes('## Página 2'),
                blankPageWarning: 'sem texto nas páginas 2',
                zipContainsMarkdown: !!zipMarkdownFile
            },
            securityOptions: { experimental: securityOptions, legacy: legacyPdfJsOptions },
            ui: { acceptedBatch: '5 PDFs / 100 MiB', rejectedOverBatchLimit: true, previewRace: previewRace, previewLoadTimeout: previewLoadTimeout, removedPreview: removedPreview, pagehideCleanup: pagehideCleanup, activePagehide: activePagehide, processingLoadTimeout: processingLoadTimeout, resourceLimitCleanup: resourceLimitCleanup },
            integration,
            errors
        };
        process.stdout.write(JSON.stringify(summary, null, 2) + '\n');
        if (errors.length) process.exitCode = 1;
    } finally {
        try {
            await context.close();
        } finally {
            fs.rmSync(browserProfileDirectory, { recursive: true, force: true });
        }
    }
}

main().catch(error => {
    process.stderr.write('PDF Intelligence browser smoke failed: ' + (error && error.stack ? error.stack : String(error)) + '\n');
    process.exitCode = 1;
});
