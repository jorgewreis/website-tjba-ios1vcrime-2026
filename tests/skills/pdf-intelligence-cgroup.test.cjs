'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const crypto = require('node:crypto');
const zlib = require('node:zlib');
const { resolveMemoryCgroup, parseBytes, readMemory } = require('./pdf-intelligence-cgroup.cjs');
const { loadModels } = require('./pdf-intelligence-cgroup-models.cjs');

test('resolve cgroup v1 pelo root efetivo do mount e lê pico e limites', () => {
    const groups = '19:memory:/docker/abc\n0::/docker/abc\n';
    const mounts = '10 1 0:71 /docker/abc /sys/fs/cgroup/memory ro - cgroup cgroup rw,memory\n';
    assert.deepEqual(resolveMemoryCgroup(groups, mounts), { version: 1, directory: '/sys/fs/cgroup/memory' });
    const files = { '/proc/self/cgroup': groups, '/proc/self/mountinfo': mounts,
        '/sys/fs/cgroup/memory/memory.max_usage_in_bytes': '377352192\n',
        '/sys/fs/cgroup/memory/memory.limit_in_bytes': '536870912\n',
        '/sys/fs/cgroup/memory/memory.failcnt': '0\n',
        '/sys/fs/cgroup/memory/memory.memsw.max_usage_in_bytes': '377405440\n',
        '/sys/fs/cgroup/memory/memory.memsw.limit_in_bytes': '536870912\n' };
    const result = readMemory({ platform: 'linux', readFile: filename => { if (!(filename in files)) throw new Error('ausente'); return files[filename]; } });
    assert.deepEqual(result, { available: true, version: 1, scope: 'process-cgroup-cumulative', containerIsolationVerified: false,
        peakBytes: 377352192, limitBytes: 536870912, limitFailCount: 0,
        memoryPlusSwapPeakBytes: 377405440, memoryPlusSwapLimitBytes: 536870912 });
});

test('resolve cgroup v2 aninhado e registra indisponibilidade de campos opcionais', () => {
    const groups = '0::/team/job\n';
    const mounts = '10 1 0:30 /team /sys/fs/cgroup ro - cgroup2 cgroup rw\n';
    assert.deepEqual(resolveMemoryCgroup(groups, mounts), { version: 2, directory: '/sys/fs/cgroup/job' });
    const files = { '/proc/self/cgroup': groups, '/proc/self/mountinfo': mounts,
        '/sys/fs/cgroup/job/memory.peak': '423309312', '/sys/fs/cgroup/job/memory.max': 'max',
        '/sys/fs/cgroup/job/memory.events': 'low 0\nmax 2\noom 1\noom_kill 0\n' };
    const result = readMemory({ platform: 'linux', readFile: filename => { if (!(filename in files)) throw new Error('ausente'); return files[filename]; } });
    assert.equal(result.available, true); assert.equal(result.version, 2); assert.equal(result.peakBytes, 423309312); assert.equal(result.limitBytes, null);
    assert.deepEqual(result.events, { max: 2, oom: 1, oom_kill: 0 }); assert.equal(result.swapPeakBytes, null);
});

test('indisponibilidade e valores não representáveis não viram zero', () => {
    assert.equal(readMemory({ platform: 'win32' }).reason, 'non-linux');
    assert.equal(readMemory({ platform: 'linux', readFile: () => { throw new Error('indisponível'); } }).available, false);
    assert.equal(resolveMemoryCgroup('1:memory:/other/job', '10 1 0:71 /docker/abc /sys/fs/cgroup/memory ro - cgroup cgroup rw,memory'), null);
    assert.equal(parseBytes('max'), null); assert.equal(parseBytes('9223372036854771712'), null);
    assert.throws(() => parseBytes('indisponível'));
});

test('seleção individual carrega somente o peso necessário; alternativo exige hash correto', () => {
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'pdfi-model-select-'));
    const current = path.join(dir, 'current.gz'), alternative = path.join(dir, 'alternative.gz');
    try {
        fs.writeFileSync(current, zlib.gzipSync('atual fictício'));
        fs.writeFileSync(alternative, zlib.gzipSync('alternativo fictício'));
        const hash = crypto.createHash('sha256').update(fs.readFileSync(alternative)).digest('hex');
        const opts = { currentPath: current, alternativePath: alternative, alternativeSha256: hash };
        assert.deepEqual(loadModels({ ...opts }).map(m => m.name), ['atual', 'alternativo']);
        assert.deepEqual(loadModels({ ...opts, order: 'alternativo-primeiro' }).map(m => m.name), ['alternativo', 'atual']);
        assert.deepEqual(loadModels({ only: 'atual', currentPath: current }).map(m => m.name), ['atual']);
        assert.deepEqual(loadModels({ only: 'alternativo', currentPath: path.join(dir, 'inexistente'), alternativePath: alternative, alternativeSha256: hash }).map(m => m.name), ['alternativo']);
        assert.throws(() => loadModels({ ...opts, only: 'alternativo', alternativeSha256: '0'.repeat(64) }), /Hash/);
        assert.throws(() => loadModels({ only: 'alternativo', alternativePath: alternative }), /SHA256/);
        assert.throws(() => loadModels({ ...opts, only: 'desconhecido' }), /COMPARE_ONLY/);
        assert.throws(() => loadModels({ ...opts, order: 'desconhecido' }), /COMPARE_ORDER/);
    } finally { fs.unlinkSync(current); fs.unlinkSync(alternative); fs.rmdirSync(dir); }
});
