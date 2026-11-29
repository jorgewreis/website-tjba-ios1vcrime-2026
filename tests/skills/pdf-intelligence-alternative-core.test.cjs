'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const crypto = require('node:crypto');
const { CORE_PATH, MAX_BYTES, createAlternativeCore } = require('./pdf-intelligence-alternative-core.cjs');

const url = 'http://pdfi.test' + CORE_PATH;
const hash = bytes => crypto.createHash('sha256').update(bytes).digest('hex');

test('modo padrão não configura core alternativo e opções incompletas falham', () => {
    assert.equal(createAlternativeCore(), null);
    assert.throws(() => createAlternativeCore('arquivo.js'), /exige arquivo local/);
    assert.throws(() => createAlternativeCore(undefined, 'a'.repeat(64)), /exige arquivo local/);
    assert.throws(() => createAlternativeCore('arquivo.js', 'A'.repeat(64)), /exige arquivo local/);
});

test('valida arquivo regular, tamanho e hash, incluindo alteração posterior do arquivo', () => {
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'pdfi-core-test-'));
    const file = path.join(dir, 'core.js');
    const large = path.join(dir, 'large.js');
    try {
        const original = Buffer.from('core fictício validado');
        fs.writeFileSync(file, original);
        assert.throws(() => createAlternativeCore(dir, hash(original)), /inválido/);
        assert.throws(() => createAlternativeCore(file, '0'.repeat(64)), /diverge/);
        const fd = fs.openSync(large, 'w');
        try { fs.ftruncateSync(fd, MAX_BYTES + 1); } finally { fs.closeSync(fd); }
        assert.throws(() => createAlternativeCore(large, hash(original)), /maior que 16 MiB/);
        const selected = createAlternativeCore(file, hash(original));
        fs.writeFileSync(file, 'alteração posterior');
        assert.deepEqual(selected.body(), original, 'os bytes servidos são os mesmos verificados');
    } finally {
        for (const target of [file, large]) if (fs.existsSync(target)) fs.unlinkSync(target);
        fs.rmdirSync(dir);
    }
});

test('somente GET do host e caminho exatos, sem parâmetros, conta após entrega', () => {
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'pdfi-core-test-'));
    const file = path.join(dir, 'core.js');
    try {
        const bytes = Buffer.from('core fictício'); fs.writeFileSync(file, bytes);
        const selected = createAlternativeCore(file, hash(bytes));
        for (const [candidate, method] of [
            [url, 'HEAD'], ['https://pdfi.test' + CORE_PATH, 'GET'],
            ['http://outro.test' + CORE_PATH, 'GET'], [url + '?v=1', 'GET'],
            ['http://pdfi.test:8080' + CORE_PATH, 'GET'], ['http://a@pdfi.test' + CORE_PATH, 'GET'],
            ['http://pdfi.test/qualquer.js', 'GET']
        ]) {
            assert.equal(selected.matches(candidate, method), false);
            selected.recordFulfilled(candidate, method);
        }
        assert.throws(() => selected.assertUsed(), /não foi solicitado/);
        assert.equal(selected.matches(url, 'GET'), true);
        assert.equal(selected.summary().requests, 0, 'correspondência não é entrega');
        selected.recordFulfilled(url, 'GET');
        assert.doesNotThrow(() => selected.assertUsed());
        assert.deepEqual(selected.summary(), { sha256: hash(bytes), requests: 1 });
    } finally { fs.unlinkSync(file); fs.rmdirSync(dir); }
});
