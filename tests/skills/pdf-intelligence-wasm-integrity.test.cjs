'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');

test('WASM portátil embutido no glue é idêntico ao arquivo auditado', () => {
    const base = path.join(__dirname, '../../public/assets/ocr/tesseract/7.0.0/core');
    const source = fs.readFileSync(path.join(base, 'tesseract-core-lstm.wasm.js'), 'utf8');
    const matches = Array.from(source.matchAll(/"(AGFzbQ[A-Za-z0-9+/]*={0,2})"/g));
    assert.equal(matches.length, 1, 'o glue deve conter exatamente um payload WASM reconhecível');
    const encoded = matches[0][1];
    const embedded = Buffer.from(encoded, 'base64');
    assert.equal(embedded.toString('base64'), encoded, 'base64 deve ser válido e canônico');
    assert.deepEqual(embedded.subarray(0, 4), Buffer.from([0, 97, 115, 109]));
    const external = fs.readFileSync(path.join(base, 'tesseract-core-lstm.wasm'));
    assert.deepEqual(embedded, external, 'alterar somente o WASM externo não atualiza o glue SINGLE_FILE');
    assert.equal(crypto.createHash('sha256').update(embedded).digest('hex'), '66b17df6e20c5329a17ffa9c202a47eaa3e32500b253d4c7f38e7f2bc01457c3');
});

test('PDF.js tem os decodificadores WASM locais referenciados pelo wasmUrl', () => {
    const wasm = path.join(__dirname, '../../public/assets/pdf-intelligence/pdfjs/6.5.438/wasm');
    for (const file of ['jbig2.wasm', 'openjpeg.wasm', 'qcms_bg.wasm', 'quickjs-eval.wasm']) {
        const fullPath = path.join(wasm, file);
        assert.ok(fs.statSync(fullPath).isFile(), file + ' deve existir no pacote local');
        assert.ok(fs.statSync(fullPath).size > 0, file + ' não pode estar vazio');
    }
});
