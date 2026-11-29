'use strict';

const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');

const CORE_PATH = '/assets/ocr/tesseract/7.0.0/core/tesseract-core-lstm.wasm.js';
const MAX_BYTES = 16 * 1024 * 1024;

function createAlternativeCore(input, expectedHash) {
    if (!input && !expectedHash) return null;
    if (typeof input !== 'string' || !input.trim() || !/^[a-f0-9]{64}$/.test(expectedHash || '')) {
        throw new Error('Core alternativo exige arquivo local e SHA-256 em PDFI_ALTERNATIVE_CORE_SHA256.');
    }
    const file = fs.realpathSync.native(path.resolve(input));
    const stat = fs.statSync(file);
    if (!stat.isFile() || stat.size < 1 || stat.size > MAX_BYTES) throw new Error('Core alternativo inválido ou maior que 16 MiB.');
    const bytes = fs.readFileSync(file);
    if (bytes.length !== stat.size || crypto.createHash('sha256').update(bytes).digest('hex') !== expectedHash) {
        throw new Error('O SHA-256 do core alternativo diverge.');
    }
    let requests = 0;
    function matches(requestUrl, method) {
        const url = new URL(requestUrl);
        return method === 'GET' && url.protocol === 'http:' && url.hostname === 'pdfi.test' && !url.port &&
            !url.username && !url.password && url.pathname === CORE_PATH && !url.search && !url.hash;
    }
    return {
        matches,
        body() { return Buffer.from(bytes); },
        recordFulfilled(requestUrl, method) { if (matches(requestUrl, method)) requests += 1; },
        summary() { return { sha256: expectedHash, requests }; },
        assertUsed() { if (!requests) throw new Error('O core alternativo não foi solicitado pelo navegador.'); }
    };
}

module.exports = { CORE_PATH, MAX_BYTES, createAlternativeCore };
