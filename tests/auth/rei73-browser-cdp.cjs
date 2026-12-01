'use strict';
// Runs only in the isolated browser container provisioned by run-isolated-auth-e2e.ps1.
const { spawn } = require('node:child_process');
const fs = require('node:fs');
const http = require('node:http');
const path = require('node:path');
const pdfFixtures = require('/tmp/pdf-intelligence-fixtures.js');
const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));
function chromeBinary() {
  const preferred = '/ms-playwright/chromium_headless_shell-1248/chrome-headless-shell-linux64/chrome-headless-shell';
  if (fs.existsSync(preferred)) return preferred;
  const rootDir = '/ms-playwright';
  if (!fs.existsSync(rootDir)) return '';
  for (const entry of fs.readdirSync(rootDir)) {
    for (const relative of ['chrome-headless-shell-linux64/chrome-headless-shell', 'chrome-linux64/chrome', 'chrome-linux/chrome']) {
      const candidate = path.join(rootDir, entry, relative);
      if (fs.existsSync(candidate)) return candidate;
    }
  }
  return '';
}
async function eventually(fn, message, attempts = 100) {
  for (let i = 0; i < attempts; i++) { try { const value = await fn(); if (value) return value; } catch {} await sleep(100); }
  throw new Error(message);
}
let phase = 'init';
let browserProcess;
const watchdog = setTimeout(() => {
  console.log('FAIL navegador etapa=timeout-global');
  if (browserProcess && browserProcess.exitCode === null && browserProcess.signalCode === null) browserProcess.kill('SIGKILL');
  process.exit(1);
}, 90000);
async function main() {
  phase = 'browser-binary';
  const binary = chromeBinary();
  if (!binary) throw new Error('binary');
  const browser = spawn(binary, [
    '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server',
    '--disable-features=NetworkServiceInProcess', '--no-first-run', '--no-default-browser-check',
    '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE auth-sandbox.test, EXCLUDE localhost',
    '--remote-debugging-address=127.0.0.1', '--remote-debugging-port=9222',
    '--user-data-dir=/tmp/rei73-browser-profile', 'about:blank'
  ], { stdio: 'ignore' });
  browserProcess = browser;
  browser.on('error', () => {});
  try {
    phase = 'browser-start';
    const targets = await eventually(() => new Promise(resolve => {
      const request = http.get('http://127.0.0.1:9222/json/list', response => { let raw = ''; response.on('data', x => { raw += x; if (raw.length > 65536) request.destroy(); }); response.on('end', () => { try { resolve(JSON.parse(raw)); } catch { resolve(null); } }); response.on('error', () => resolve(null)); }); request.setTimeout(1000, () => request.destroy()); request.on('error', () => resolve(null));
    }), 'Chromium nao iniciou', 200);
    const page = targets.find(x => x.type === 'page');
    if (!page || !page.webSocketDebuggerUrl.startsWith('ws://127.0.0.1:9222/')) throw new Error('Alvo CDP invalido');
    phase = 'websocket';
    const ws = new WebSocket(page.webSocketDebuggerUrl); await Promise.race([new Promise((resolve, reject) => { ws.onopen = resolve; ws.onerror = reject; }), sleep(10000).then(() => { throw new Error('timeout'); })]);
    let sequence = 0; let homeStatus = null; let loginStatus = null; let pdfRouteStatus = null; let exceptions = 0; let blockedExternalRequests = 0; let oxrRequests = 0; const pdfAssets = new Map(); const pdfAssetMimeTypes = new Map(); const pending = new Map();
    const assetPathname = asset => new URL(asset, 'http://auth-sandbox.test').pathname;
    ws.onmessage = event => {
      const message = JSON.parse(event.data);
      if (message.id && pending.has(message.id)) { const p = pending.get(message.id); pending.delete(message.id); message.error ? p.reject(new Error('CDP: ' + message.error.message)) : p.resolve(message.result); }
      if (message.method === 'Network.responseReceived' && message.params.type === 'Document' && message.params.response.url === 'http://auth-sandbox.test:8080/home.php') homeStatus = message.params.response.status;
      if (message.method === 'Network.responseReceived' && message.params.response.url === 'http://auth-sandbox.test:8080/login.php') loginStatus = message.params.response.status;
      if (message.method === 'Network.responseReceived' && message.params.type === 'Document' && message.params.response.url === 'http://auth-sandbox.test:8080/frame.php?page=skillspdfintelligence') pdfRouteStatus = message.params.response.status;
      if (message.method === 'Network.requestWillBeSent' && new URL(message.params.request.url).pathname.includes('/api/internal/pdf-intelligence/oxr/')) oxrRequests++;
      if (message.method === 'Network.responseReceived' && message.params.response.url.startsWith('http://auth-sandbox.test:8080/assets/')) {
        const assetPath = new URL(message.params.response.url).pathname;
        pdfAssets.set(assetPath, message.params.response.status);
        pdfAssetMimeTypes.set(assetPath, message.params.response.mimeType || '');
      }
      if (message.method === 'Runtime.exceptionThrown') exceptions++;
      if (message.method === 'Fetch.requestPaused') {
        const u = new URL(message.params.request.url);
        const allowed = u.protocol === 'http:' && u.hostname === 'auth-sandbox.test' && u.port === '8080';
        if (!allowed) blockedExternalRequests++;
        if (!allowed) console.log('DIAG navegador: bloqueado ' + JSON.stringify({http:u.protocol === 'http:', app:u.hostname === 'auth-sandbox.test', port:u.port === '8080'}));
        send(allowed ? 'Fetch.continueRequest' : 'Fetch.failRequest', allowed ? {requestId: message.params.requestId} : {requestId: message.params.requestId, errorReason: 'BlockedByClient'}).catch(() => {});
      }
    };
    function send(method, params = {}) { const id = ++sequence; return new Promise((resolve, reject) => { const timer = setTimeout(() => { pending.delete(id); reject(new Error('timeout')); }, 10000); pending.set(id, {resolve: v => { clearTimeout(timer); resolve(v); }, reject: e => { clearTimeout(timer); reject(e); }}); ws.send(JSON.stringify({id, method, params})); }); }
    async function evaluate(expression) { const result = await send('Runtime.evaluate', {expression, returnByValue:true, awaitPromise:true}); if (result.exceptionDetails) throw new Error('Falha de script na pagina'); return result.result.value; }
    phase = 'cdp-setup';
    await send('Page.enable'); await send('Runtime.enable'); await send('Network.enable');
    await send('Fetch.enable', {patterns:[{urlPattern:'*',requestStage:'Request'}]});
    const navigation = await send('Page.navigate', {url:'http://auth-sandbox.test:8080/index.php'});
    if (navigation.errorText) { const known = ['net::ERR_NAME_NOT_RESOLVED','net::ERR_CONNECTION_REFUSED','net::ERR_CONNECTION_CLOSED','net::ERR_BLOCKED_BY_CLIENT','net::ERR_ADDRESS_UNREACHABLE','net::ERR_ABORTED']; console.log('DIAG navegador: ' + (known.includes(navigation.errorText) ? navigation.errorText : 'erro de rede nao classificado')); throw new Error('navegação falhou'); }
    phase = 'form';
    await eventually(() => evaluate("!!document.querySelector('#login-iframe')?.contentWindow?.App?.CPF && !!document.querySelector('#login-iframe')?.contentDocument?.querySelector('#loginForm button[type=submit]')"), 'form not loaded');
    phase = 'invalid-login';
    await evaluate("(()=>{const d=document.querySelector('#login-iframe').contentDocument; d.querySelector('#cpf').value='529.982.247-25'; d.querySelector('#senha').value='SenhaIncorreta!123'; d.querySelector('#loginForm').requestSubmit(); return true;})()");
    try { await eventually(() => evaluate("(()=>{const d=document.querySelector('#login-iframe').contentDocument; return d.querySelector('#erro')?.textContent.trim().length > 0 && d.defaultView.getComputedStyle(d.querySelector('#alert-login')).display !== 'none' && !d.querySelector('#loginForm button[type=submit]').disabled;})()"), 'invalid login validation failed'); } catch (error) { let flags = {}; try { flags = await evaluate("(()=>{const d=document.querySelector('#login-iframe').contentDocument; return JSON.stringify({message:!!d.querySelector('#erro')?.textContent.trim(),visible:d.defaultView.getComputedStyle(d.querySelector('#alert-login')).display !== 'none',enabled:!d.querySelector('#loginForm button[type=submit]').disabled});})()"); } catch {} console.log('DIAG navegador: login status=' + (Number.isInteger(loginStatus) ? loginStatus : 'none') + ' exceptions=' + exceptions + ' flags=' + flags); throw error; }
    console.log('PASS navegador: erro de login visivel e botao recuperado');
    phase = 'valid-login';
    await evaluate("(()=>{const d=document.querySelector('#login-iframe').contentDocument; d.querySelector('#senha').value='Ativo!12345'; d.querySelector('#loginForm').requestSubmit(); return true;})()");
    await eventually(async () => homeStatus === 200 && await evaluate("location.pathname === '/home.php' && document.readyState === 'complete' && document.documentElement.outerHTML.includes('USR-11111111111111111111111111')"), 'home validation failed');
    console.log('PASS navegador: home 200 com marcador sintetico');

    phase = 'pdf-intelligence-authenticated-route';
    const pdfRouteUrl = 'http://auth-sandbox.test:8080/frame.php?page=skillspdfintelligence';
    const pdfNavigation = await send('Page.navigate', {url:pdfRouteUrl});
    if (pdfNavigation.errorText) throw new Error('navegação para PDF Intelligence falhou');
    await eventually(async () => pdfRouteStatus === 200 && await evaluate("!!document.getElementById('pdfi-input') && !!document.querySelector('input[name=pdfi-mode][value=hybrid]') && window.pdfjsLib?.version === '6.5.438'"), 'rota PDF Intelligence autenticada não carregou view e PDF.js locais');
    const modeState = JSON.parse(await evaluate("JSON.stringify({fast:!!document.querySelector('input[name=pdfi-mode][value=fast]'),ocr:!!document.querySelector('input[name=pdfi-mode][value=ocr]'),hybrid:!!document.querySelector('input[name=pdfi-mode][value=hybrid]'),oxrDisabled:!!document.querySelector('input[name=pdfi-mode][value=oxr]')?.disabled})"));
    if (!modeState.fast || !modeState.ocr || !modeState.hybrid || !modeState.oxrDisabled) throw new Error('modalidades da view autenticada divergiram da configuração experimental');
    const requiredAssets = [
      '/assets/css/shared/skills-pdf-intelligence.css',
      '/assets/pdf-intelligence/jszip/3.10.1/jszip.min.js',
      '/assets/ocr/tesseract/7.0.0/tesseract.min.js',
      '/assets/js/modules/skills/pdf-intelligence-core.js',
      '/assets/js/modules/skills/pdf-intelligence.js',
      '/assets/pdf-intelligence/pdfjs/6.5.438/pdfjs-bootstrap.js?v=6.5.438.1'
    ];
    const missingAssets = requiredAssets.filter(asset => pdfAssets.get(assetPathname(asset)) !== 200);
    if (missingAssets.length) throw new Error('assets locais da view autenticada não carregaram');
    const pdfJsModuleAssets = [
      '/assets/pdf-intelligence/pdfjs/6.5.438/pdfjs-bootstrap.js?v=6.5.438.1',
      '/assets/pdf-intelligence/pdfjs/6.5.438/build/pdf.min.js?v=6.5.438.1',
      '/assets/pdf-intelligence/pdfjs/6.5.438/build/pdf.worker.min.js?v=6.5.438.1'
    ];
    const invalidModuleMimeAssets = pdfJsModuleAssets.filter(asset => {
      const mime = String(pdfAssetMimeTypes.get(assetPathname(asset)) || '').toLowerCase();
      return !mime.includes('javascript');
    });
    if (invalidModuleMimeAssets.length) throw new Error('PDF.js ESM precisa ser servido com MIME JavaScript; ativos inválidos: ' + invalidModuleMimeAssets.join(', '));

    phase = 'pdf-intelligence-synthetic-processing';
    const pdfFixtureBase64 = Buffer.from(pdfFixtures.createTextPdf([{lines:[
      {text:'FICHA FICTICIA 2026',x:72,y:720},
      {text:'PROCESSO FICTICIO 0000000-00.2026.8.05.0001',x:72,y:700}
    ]}])).toString('base64');
    await evaluate(`(()=>{
      const bytes = Uint8Array.from(atob('${pdfFixtureBase64}'), character => character.charCodeAt(0));
      const transfer = new DataTransfer();
      transfer.items.add(new File([bytes], 'Ficha Ficticia.pdf', {type:'application/pdf', lastModified:1}));
      const input = document.getElementById('pdfi-input');
      input.files = transfer.files;
      input.dispatchEvent(new Event('change', {bubbles:true}));
      return true;
    })()`);
    await eventually(async () => await evaluate("!document.getElementById('pdfi-results').hidden && document.getElementById('pdfi-markdown').textContent.includes('PROCESSO FICTICIO 0000000-00.2026.8.05.0001')"), 'PDF sintético não foi processado pela rota autenticada');
    await eventually(() => evaluate("document.getElementById('pdfi-original-canvas')?.dataset.pageNumber === '1'"), 'prévia do PDF sintético não foi renderizada');
    const pdfResult = JSON.parse(await evaluate(`(async()=>{
      const markdown = document.getElementById('pdfi-markdown').textContent;
      const status = document.querySelector('.pdfi-file-info')?.textContent || '';
      const preview = document.getElementById('pdfi-original-canvas');
      const report = document.getElementById('pdfi-report').textContent;
      return JSON.stringify({markdownHasSyntheticCase:markdown.includes('PROCESSO FICTICIO 0000000-00.2026.8.05.0001'), selectedNativeEngine:status.includes('pdf.js'), markdownValid:report.includes('Canônico estrutural válido'), originalPreviewAttached:preview.dataset.pageNumber === '1' && preview.width > 0 && preview.height > 0});
    })()`));
    if (!pdfResult.markdownHasSyntheticCase || !pdfResult.selectedNativeEngine || !pdfResult.markdownValid || !pdfResult.originalPreviewAttached) throw new Error('resultado sintético da rota PDF Intelligence não corresponde à fixture');
    console.log('PASS navegador: rota PHP autenticada, assets locais e processamento PDF fictício');

    phase = 'pdf-intelligence-authenticated-ocr';
    const jpegBase64 = await evaluate(`(()=>{
      const canvas = document.createElement('canvas'); canvas.width = 1100; canvas.height = 240;
      const ctx = canvas.getContext('2d'); ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, canvas.width, canvas.height);
      ctx.fillStyle = '#111'; ctx.font = 'bold 48px Arial'; ctx.textBaseline = 'top';
      ctx.fillText('CERTIDAO FICTICIA 2026', 24, 24); ctx.fillText('VALOR R$ 200,00', 24, 112);
      return canvas.toDataURL('image/jpeg', 0.96).split(',')[1];
    })()`);
    const scannedPdf = Buffer.from(pdfFixtures.createJpegImagePdf(Buffer.from(jpegBase64, 'base64'), 1100, 240)).toString('base64');
    await evaluate(`(()=>{
      document.querySelector('input[name=pdfi-mode][value=ocr]').click();
      const transfer = new DataTransfer();
      transfer.items.add(new File([Uint8Array.from(atob('${scannedPdf}'), c => c.charCodeAt(0))], 'Digitalizacao Ficticia.pdf', {type:'application/pdf', lastModified:2}));
      const input = document.getElementById('pdfi-input'); input.files = transfer.files;
      input.dispatchEvent(new Event('change', {bubbles:true})); return true;
    })()`);
    await eventually(() => evaluate("document.getElementById('pdfi-result-file').textContent === 'Digitalizacao Ficticia.pdf' && document.getElementById('pdfi-markdown').textContent.includes('CERTIDAO FICTICIA 2026') && document.getElementById('pdfi-markdown').textContent.includes('VALOR R$ 200,00') && [...document.querySelectorAll('.pdfi-file-info')].some(el => el.textContent.includes('Digitalizacao Ficticia.pdf') && el.textContent.includes('tesseract.js'))"), 'OCR da digitalização fictícia não concluiu pela rota autenticada', 500);
    console.log('PASS navegador: OCR local de digitalização fictícia na rota autenticada');

    phase = 'pdf-intelligence-authenticated-hybrid-critical-divergence';
    blockedExternalRequests = 0;
    oxrRequests = 0;
    const hybridJpegBase64 = await evaluate(`(()=>{
      const canvas = document.createElement('canvas'); canvas.width = 1400; canvas.height = 300;
      const ctx = canvas.getContext('2d'); ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, canvas.width, canvas.height);
      ctx.fillStyle = '#111'; ctx.font = 'bold 56px Arial'; ctx.textBaseline = 'top';
      ctx.fillText('DESPACHO FICTICIO 2026', 28, 24);
      ctx.fillText('AUDIENCIA FICTICIA 18/12/2026 AS 14h30', 28, 120);
      return canvas.toDataURL('image/jpeg', 0.98).split(',')[1];
    })()`);
    const hybridPdf = Buffer.from(pdfFixtures.createRasterOverlayPdf(
      Buffer.from(hybridJpegBase64, 'base64'), 1400, 300,
      [
        {text:'AUDIENCIA FICTICIA 18/12/2026 AS 14h00', x:24, y:170, size:20, invisible:true},
        {text:'RODAPE NATIVO UNICO FICTICIO', x:24, y:32, size:12, invisible:true}
      ]
    )).toString('base64');
    await evaluate(`(()=>{
      document.querySelector('input[name=pdfi-mode][value=hybrid]').click();
      const transfer = new DataTransfer();
      transfer.items.add(new File([Uint8Array.from(atob('${hybridPdf}'), c => c.charCodeAt(0))], 'Audiencia Hibrida Ficticia.pdf', {type:'application/pdf', lastModified:3}));
      const input = document.getElementById('pdfi-input'); input.files = transfer.files;
      input.dispatchEvent(new Event('change', {bubbles:true})); return true;
    })()`);
    await eventually(() => evaluate("document.getElementById('pdfi-result-file').textContent === 'Audiencia Hibrida Ficticia.pdf' && document.getElementById('pdfi-markdown').textContent.includes('14h30') && document.getElementById('pdfi-markdown').textContent.includes('14h00') && document.getElementById('pdfi-report').textContent.includes('Alertas')"), 'PDF híbrido autenticado não preservou as leituras divergentes', 600);
    const hybridPreview = JSON.parse(await evaluate(`(()=>{
      const markdown = document.getElementById('pdfi-markdown').textContent;
      const report = document.getElementById('pdfi-report').textContent;
      const pageReport = document.getElementById('pdfi-page-report').textContent;
      const fileInfo = [...document.querySelectorAll('.pdfi-file-info')].find(el => el.textContent.includes('Audiencia Hibrida Ficticia.pdf'))?.textContent || '';
      const footerCount = (markdown.match(/RODAPE NATIVO UNICO FICTICIO/g) || []).length;
      return JSON.stringify({markdown, report, pageReport, fileInfo, footerCount});
    })()`));
    if (!hybridPreview.markdown.includes('Leituras divergentes (time)') || !hybridPreview.markdown.includes('Não confirmado; confira a página 1')
      || hybridPreview.footerCount !== 1 || !hybridPreview.pageReport.includes('pdf.js')
      || !hybridPreview.pageReport.includes('tesseract.js') || /oxr/i.test(hybridPreview.fileInfo)
      || !/Alertas\s*[1-9]/.test(hybridPreview.report) || blockedExternalRequests !== 0 || oxrRequests !== 0) {
      throw new Error('prévia híbrida não alertou a divergência crítica ou perdeu proveniência/rodapé');
    }
    await evaluate(`(()=>{
      const original = URL.createObjectURL.bind(URL); window.__pdfiCreatedBlobs = [];
      URL.createObjectURL = blob => { window.__pdfiCreatedBlobs.push(blob); return original(blob); };
      document.getElementById('pdfi-download-json').click(); return true;
    })()`);
    const hybridJson = JSON.parse(await evaluate(`(async()=>{
      const blob = window.__pdfiCreatedBlobs.findLast(item => item.type.includes('application/json'));
      return blob ? await blob.text() : '';
    })()`));
    const hybridPage = hybridJson.pages?.find(page => page.pageNumber === 1);
    const timeOccurrence = hybridJson.occurrences?.find(item => item.code === 'critical-field-divergence:time' && item.pageNumber === 1);
    const candidateTimes = new Set((timeOccurrence?.candidates || []).flatMap(candidate => candidate.values || []));
    const candidateEngines = new Set((timeOccurrence?.candidates || []).map(candidate => candidate.engine));
    const jsonFooterCount = (hybridPage?.blocks || []).filter(block => block.text === 'RODAPE NATIVO UNICO FICTICIO').length;
    if (hybridJson.mode !== 'hybrid' || !hybridPage || !timeOccurrence || !candidateTimes.has('14h00') || !candidateTimes.has('14h30')
      || !candidateEngines.has('pdf.js') || !candidateEngines.has('tesseract.js') || !hybridPage.engine || !(hybridPage.alternatives || []).length
      || jsonFooterCount !== 1 || blockedExternalRequests !== 0 || oxrRequests !== 0) {
      throw new Error('JSON híbrido não preservou página, motores e ambas as candidatas do campo crítico');
    }
    console.log('PASS navegador: reconciliação híbrida autenticada preserva divergência crítica, proveniência, página e exportação JSON');

    phase = 'pdf-intelligence-unauthenticated-denial';
    await send('Network.clearBrowserCookies');
    pdfRouteStatus = null;
    await send('Page.navigate', {url:pdfRouteUrl});
    await eventually(async () => pdfRouteStatus === 401 && await evaluate("location.pathname === '/index.php'"), 'rota PDF Intelligence não recusou a sessão removida');
    console.log('PASS navegador: rota PDF Intelligence recusada sem sessão');
    ws.close();
  } finally { if (browser.exitCode === null && browser.signalCode === null) { const exited = new Promise(resolve => browser.once('exit', resolve)); browser.kill('SIGTERM'); await Promise.race([exited, sleep(3000)]); if (browser.exitCode === null && browser.signalCode === null) { browser.kill('SIGKILL'); await Promise.race([exited, sleep(3000)]); } if (browser.exitCode === null && browser.signalCode === null) throw new Error('Chromium ainda ativo'); } }
}
main().then(() => { clearTimeout(watchdog); }, () => { clearTimeout(watchdog); const etapa = /^[a-z0-9-]+$/.test(phase) ? phase : 'desconhecida'; console.log('FAIL navegador etapa=' + etapa); process.exitCode = 1; });
