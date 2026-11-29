'use strict';
const fs = require('node:fs');
const path = require('node:path');
const root = fs.realpathSync(path.resolve(__dirname, '../..'));
const moduleName = process.env.PDFI_PLAYWRIGHT_MODULE || path.join(root, 'tests/ata/node_modules/playwright-core');
const modulePath = path.isAbsolute(moduleName) || moduleName.startsWith('.') ? path.resolve(process.cwd(), moduleName) : moduleName;
const { chromium } = require(modulePath);
const html = `<!doctype html><html lang="pt-BR"><meta charset="utf-8"><title>Benchmark de contraste sintético</title><script src="/assets/ocr/tesseract/7.0.0/tesseract.min.js"></script><script src="/assets/js/modules/skills/pdf-intelligence-core.js"></script><script src="/assets/js/modules/skills/pdf-intelligence-tesseract.js"></script><script src="/tests/skills/pdf-intelligence-fixtures.js"></script><script src="/tests/skills/pdf-intelligence-metrics.js"></script><script src="/tests/skills/pdf-intelligence-legal-benchmark.js"></script><script type="module" src="/assets/pdf-intelligence/pdfjs/6.5.438/pdfjs-bootstrap.mjs"></script></html>`;
(async () => {
  const launchOptions = { headless: true };
  if (process.env.PDFI_BROWSER_EXECUTABLE) launchOptions.executablePath = path.resolve(process.cwd(), process.env.PDFI_BROWSER_EXECUTABLE);
  const browser = await chromium.launch(launchOptions);
  const context = await browser.newContext({serviceWorkers:'block'});
  const page = await context.newPage(); const errors=[];
  page.on('pageerror',error=>errors.push(error.message));
  await page.route('**/*', async route => {
    const url=new URL(route.request().url());
    if (url.protocol !== 'http:' || url.hostname !== 'pdfi.test' || url.port) { errors.push('external request blocked'); return route.abort(); }
    if (url.pathname === '/') return route.fulfill({status:200,contentType:'text/html; charset=utf-8',body:html});
    let base, relative;
    if (url.pathname.startsWith('/assets/')) {base=path.join(root,'public');relative=url.pathname.slice(1);}
    else if (url.pathname.startsWith('/tests/skills/')) {base=path.join(root,'tests','skills');relative=url.pathname.slice('/tests/skills/'.length);}
    else {errors.push('blocked local path');return route.abort();}
    try {
      const realBase=fs.realpathSync(base), file=fs.realpathSync(path.resolve(realBase,decodeURIComponent(relative))), rel=path.relative(realBase,file);
      if (!rel || rel === '..' || rel.startsWith('..'+path.sep) || path.isAbsolute(rel) || !fs.statSync(file).isFile()) {errors.push('blocked out-of-root');return route.abort();}
      const types={'.js':'text/javascript','.mjs':'text/javascript','.wasm':'application/wasm','.gz':'application/gzip'};
      return route.fulfill({status:200,contentType:types[path.extname(file)]||'application/octet-stream',body:fs.readFileSync(file)});
    } catch (_) {errors.push('local asset unavailable: '+url.pathname);return route.abort();}
  });
  try {
    await page.goto('http://pdfi.test/',{waitUntil:'load'});
    await page.waitForFunction(()=>window.pdfjsLib && window.PdfIntelligenceLegalBenchmark);
    const output = await page.evaluate(async () => {
      pdfjsLib.GlobalWorkerOptions.workerSrc='/assets/pdf-intelligence/pdfjs/6.5.438/build/pdf.worker.min.mjs';
      const create = Tesseract.createWorker.bind(Tesseract);
      let strategy = 'original';
      const thresholds = [];
      Tesseract.createWorker = async function (...args) {
        const worker = await create(...args), recognize = worker.recognize.bind(worker);
        worker.recognize = async function (input, ...rest) {
          if (strategy === 'original') return recognize(input,...rest);
          const canvas=document.createElement('canvas');canvas.width=input.width;canvas.height=input.height;
          const ctx=canvas.getContext('2d',{willReadFrequently:true});ctx.drawImage(input,0,0);
          const im=ctx.getImageData(0,0,canvas.width,canvas.height), p=im.data, hist=new Uint32Array(256), n=p.length/4;
          for(let i=0;i<p.length;i+=4){const v=Math.round(.299*p[i]+.587*p[i+1]+.114*p[i+2]);hist[v]++;}
          let low=0,high=255,count=0;
          for(let i=0;i<256;i++){count+=hist[i];if(count>=n*.005){low=i;break;}}
          count=0;for(let i=255;i>=0;i--){count+=hist[i];if(count>=n*.005){high=i;break;}}
          let split=0;
          if(strategy==='otsu'){
            let sum=0;for(let i=0;i<256;i++)sum+=i*hist[i];
            let left=0,leftSum=0,best=-1;
            for(let i=0;i<256;i++){left+=hist[i];if(!left)continue;const right=n-left;if(!right)break;leftSum+=i*hist[i];const d=leftSum/left-(sum-leftSum)/right;const score=left*right*d*d;if(score>best){best=score;split=i;}}
          }
          thresholds.push({strategy,low,high,split});
          for(let i=0;i<p.length;i+=4){let v=Math.round(.299*p[i]+.587*p[i+1]+.114*p[i+2]);if(strategy==='stretch' && high-low>=20)v=Math.max(0,Math.min(255,Math.round((v-low)*255/(high-low))));else if(strategy==='otsu')v=v<=split?0:255;p[i]=p[i+1]=p[i+2]=v;}
          ctx.putImageData(im,0,0);
          try{return await recognize(canvas,...rest);}finally{canvas.width=0;canvas.height=0;}
        };
        return worker;
      };
      const adapter=App.PdfIntelligenceTesseract.createAdapter(), out={};
      try {
        for(const name of ['original','stretch','otsu']) {
          strategy=name;
          out[name]=await PdfIntelligenceLegalBenchmark.run({pdfjsLib,ocr:adapter,fixtures:PdfIntelligenceFixtures,metrics:PdfIntelligenceMetrics});
        }
      } finally {await adapter.terminate();}
      return {out,thresholds};
    });
    const expectedCases = ['limpo','medio','baixa_resolucao','baixo_contraste','pequeno_baixo_contraste','nomes_2_limpo','nomes_2_degradado','nomes_3_limpo','nomes_3_degradado'];
    for (const strategy of ['original','stretch','otsu']) {
      const samples = output.out[strategy];
      if (!Array.isArray(samples) || samples.length !== expectedCases.length || samples.some((sample,index) => sample.name !== expectedCases[index] || !Number.isFinite(sample.cer) || !Number.isFinite(sample.wer) || !Number.isFinite(sample.elapsedMs) || !sample.exactFields || Object.keys(sample.exactFields).length !== 5 || Object.values(sample.exactFields).some(value => typeof value !== 'boolean') || !Array.isArray(sample.warningCodes))) errors.push('Amostras ou métricas inválidas: '+strategy);
    }
    if (!Array.isArray(output.thresholds) || output.thresholds.length !== expectedCases.length * 2) errors.push('Transformações não foram aplicadas às nove amostras.');
    process.stdout.write(JSON.stringify({status:errors.length?'FAIL':'MEASURED',scope:'PDFs sintéticos; uma medição por variante; não é homologação de qualidade',output,errors},null,2)+'\n');
    if(errors.length)process.exitCode=1;
  } finally {await context.close();await browser.close();}
})().catch(error=>{process.stderr.write(error.stack+'\n');process.exitCode=1;});
