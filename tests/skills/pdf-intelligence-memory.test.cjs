'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const { parseStatus, aggregateDescendants } = require('./pdf-intelligence-memory.cjs');

test('leitura de status usa PPid e VmRSS sem inferir RSS ausente', () => {
    assert.deepEqual(parseStatus('Name:\ttest\nPid:\t10\nPPid:\t1\nVmRSS:\t42 kB\n'), { pid: 10, ppid: 1, rssBytes: 43008 });
    assert.deepEqual(parseStatus('Pid:\t11\nPPid:\t10\n'), { pid: 11, ppid: 10, rssBytes: null });
    assert.equal(parseStatus('Name:\ttest\nPid:\t10\n'), null);
});

test('soma somente descendentes e sinaliza processos sem RSS', () => {
    const records = [{ pid: 2, ppid: 1, rssBytes: 10 }, { pid: 3, ppid: 2, rssBytes: null }, { pid: 9, ppid: 8, rssBytes: 1000 }];
    assert.deepEqual(aggregateDescendants(records, 1), { rssBytes: 10, processCount: 2, knownRssCount: 1, missingRss: 1 });
    assert.deepEqual(aggregateDescendants([{ pid: 2, ppid: 1, rssBytes: null }], 1), { rssBytes: null, processCount: 1, knownRssCount: 0, missingRss: 1 });
    assert.deepEqual(aggregateDescendants(records, 100), { rssBytes: null, processCount: 0, knownRssCount: 0, missingRss: 0 });
});
