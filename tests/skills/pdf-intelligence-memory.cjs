'use strict';

const fs = require('node:fs');

function parseStatus(text) {
    const pid = /^Pid:\s*(\d+)\s*$/m.exec(text);
    const ppid = /^PPid:\s*(\d+)\s*$/m.exec(text);
    const rss = /^VmRSS:\s*(\d+)\s+kB\s*$/m.exec(text);
    if (!pid || !ppid) return null;
    return { pid: Number(pid[1]), ppid: Number(ppid[1]), rssBytes: rss ? Number(rss[1]) * 1024 : null };
}

function aggregateDescendants(records, rootPid) {
    const found = new Set([rootPid]);
    let changed = true;
    while (changed) {
        changed = false;
        for (const record of records) {
            if (!found.has(record.pid) && found.has(record.ppid)) { found.add(record.pid); changed = true; }
        }
    }
    const descendants = records.filter(record => record.pid !== rootPid && found.has(record.pid));
    if (!descendants.length) return { rssBytes: null, processCount: 0, knownRssCount: 0, missingRss: 0 };
    const missingRss = descendants.filter(record => record.rssBytes === null).length;
    const knownRssCount = descendants.length - missingRss;
    const rssBytes = knownRssCount ? descendants.reduce((sum, record) => sum + (record.rssBytes || 0), 0) : null;
    return { rssBytes, processCount: descendants.length, knownRssCount, missingRss };
}

function readSnapshot() {
    const records = [];
    let unreadable = 0;
    for (const entry of fs.readdirSync('/proc')) {
        if (!/^\d+$/.test(entry)) continue;
        try {
            const record = parseStatus(fs.readFileSync('/proc/' + entry + '/status', 'utf8'));
            if (record) records.push(record); else unreadable++;
        } catch (_error) { unreadable++; }
    }
    return { ...aggregateDescendants(records, process.pid), unreadable };
}

function beginMeasurement() {
    if (process.platform !== 'linux' || process.env.PDFI_MEASURE_PROCESS_MEMORY !== '1') return null;
    const intervalMs = 100;
    let sampleCount = 0, incompleteSamples = 0, peakObservedRssBytes = null, peakIncomplete = null, maxProcessCount = 0;
    function sample() {
        try {
            const snapshot = readSnapshot(); sampleCount++;
            const incomplete = Boolean(snapshot.unreadable || snapshot.missingRss || snapshot.rssBytes === null);
            if (incomplete) incompleteSamples++;
            if (snapshot.rssBytes !== null && (peakObservedRssBytes === null || snapshot.rssBytes > peakObservedRssBytes)) {
                peakObservedRssBytes = snapshot.rssBytes; peakIncomplete = incomplete;
            }
            maxProcessCount = Math.max(maxProcessCount, snapshot.processCount);
            return { rssBytes: snapshot.rssBytes, incomplete };
        } catch (_error) { sampleCount++; incompleteSamples++; return { rssBytes: null, incomplete: true }; }
    }
    const baseline = sample();
    const timer = setInterval(sample, intervalMs);
    timer.unref();
    return {
        stop() {
            clearInterval(timer); sample();
            return { scope: 'runner-descendants', metric: 'sum-rss', intervalMs, sampleCount, incompleteSamples, maxProcessCount, baselineRssBytes: baseline.rssBytes, baselineIncomplete: baseline.incomplete, peakObservedRssBytes, peakIncomplete };
        }
    };
}

module.exports = { parseStatus, aggregateDescendants, beginMeasurement };
