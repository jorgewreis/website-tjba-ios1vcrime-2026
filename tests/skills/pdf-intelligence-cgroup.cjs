'use strict';
const fs = require('node:fs');
const path = require('node:path').posix;

function unescapeMount(value) { return value.replace(/\\([0-7]{3})/g, (_, code) => String.fromCharCode(parseInt(code, 8))); }

// Resolve o cgroup efetivo do processo; não assume que /sys/fs/cgroup seja o grupo do processo.
function resolveMemoryCgroup(cgroups, mountinfo) {
    const entries = String(cgroups).split('\n').map(line => line.match(/^\d+:([^:]*):(.+)$/)).filter(Boolean);
    const memory = entries.find(entry => entry[1].split(',').includes('memory'));
    const unified = entries.find(entry => entry[1] === '');
    const mounts = String(mountinfo).split('\n').map(line => {
        const parts = line.split(' - '); if (parts.length !== 2) return null;
        const before = parts[0].split(' '), after = parts[1].split(' ');
        if (before.length < 6 || after.length < 3) return null;
        return { root: unescapeMount(before[3]), mount: unescapeMount(before[4]), type: after[0], superOptions: after[2].split(',') };
    }).filter(Boolean);
    for (const [entry, version] of [[unified, 2], [memory, 1]]) {
        if (!entry) continue;
        const group = path.normalize(entry[2]);
        const mount = mounts.find(item => item.type === (version === 2 ? 'cgroup2' : 'cgroup') &&
            (version === 2 || item.superOptions.includes('memory')) &&
            (item.root === '/' || group === item.root || group.startsWith(item.root + '/')));
        if (!mount || !group.startsWith('/') || !mount.root.startsWith('/') || !mount.mount.startsWith('/')) continue;
        const relative = mount.root === '/' ? group.slice(1) : group.slice(mount.root.length).replace(/^\//, '');
        return { version, directory: path.join(mount.mount, relative) };
    }
    return null;
}

function parseBytes(value) {
    const text = String(value).trim();
    if (text === 'max') return null;
    if (!/^\d+$/.test(text)) throw new Error('Valor cgroup inválido');
    const number = Number(text);
    return Number.isSafeInteger(number) ? number : null;
}

function readMemory({ readFile = filename => fs.readFileSync(filename, 'utf8'), platform = process.platform } = {}) {
    const unavailable = { available: false, reason: 'cgroup-memory-unavailable', scope: 'process-cgroup-cumulative' };
    if (platform !== 'linux') return { ...unavailable, reason: 'non-linux' };
    try {
        const resolved = resolveMemoryCgroup(readFile('/proc/self/cgroup'), readFile('/proc/self/mountinfo'));
        if (!resolved) return unavailable;
        const read = name => readFile(path.join(resolved.directory, name));
        const optional = name => { try { return parseBytes(read(name)); } catch (_) { return null; } };
        const result = { available: true, version: resolved.version, scope: 'process-cgroup-cumulative',
            containerIsolationVerified: false, peakBytes: parseBytes(read(resolved.version === 2 ? 'memory.peak' : 'memory.max_usage_in_bytes')),
            limitBytes: parseBytes(read(resolved.version === 2 ? 'memory.max' : 'memory.limit_in_bytes')) };
        if (result.peakBytes === null) return unavailable;
        if (resolved.version === 1) {
            result.limitFailCount = optional('memory.failcnt');
            result.memoryPlusSwapPeakBytes = optional('memory.memsw.max_usage_in_bytes');
            result.memoryPlusSwapLimitBytes = optional('memory.memsw.limit_in_bytes');
        } else {
            const events = {};
            try { for (const line of read('memory.events').trim().split('\n')) { const m = line.match(/^(max|oom|oom_kill) (\d+)$/); if (m) events[m[1]] = parseBytes(m[2]); } } catch (_) { /* informação opcional */ }
            result.events = events;
            result.swapPeakBytes = optional('memory.swap.peak');
            result.swapLimitBytes = optional('memory.swap.max');
        }
        return result;
    } catch (_) { return unavailable; }
}

module.exports = { resolveMemoryCgroup, parseBytes, readMemory };
