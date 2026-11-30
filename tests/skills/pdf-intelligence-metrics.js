(function (root, factory) {
    'use strict';
    const api = factory();
    if (typeof module === 'object' && module.exports) module.exports = api;
    if (root) root.PdfIntelligenceMetrics = api;
}(typeof globalThis !== 'undefined' ? globalThis : this, function () {
'use strict';

function normalizeForMetric(value) {
    return String(value == null ? '' : value)
        .normalize('NFKC')
        .toLocaleLowerCase('pt-BR')
        .replace(/^\s*\|?\s*:?-{3,}:?\s*(?:\|\s*:?-{3,}:?\s*)+\|?\s*$/gm, ' ')
        .replace(/\|/g, ' ')
        .replace(/\s+/g, ' ')
        .trim();
}

function editDistance(expected, actual) {
    const left = Array.from(expected);
    const right = Array.from(actual);
    let previous = Array.from({ length: right.length + 1 }, (_value, index) => index);
    for (let row = 1; row <= left.length; row += 1) {
        const current = [row];
        for (let column = 1; column <= right.length; column += 1) {
            current[column] = Math.min(
                current[column - 1] + 1,
                previous[column] + 1,
                previous[column - 1] + (left[row - 1] === right[column - 1] ? 0 : 1)
            );
        }
        previous = current;
    }
    return previous[right.length];
}

function errorRate(expected, actual, unit) {
    const reference = normalizeForMetric(expected);
    const candidate = normalizeForMetric(actual);
    const referenceUnits = unit(reference);
    const candidateUnits = unit(candidate);
    if (!referenceUnits.length) return candidateUnits.length ? 1 : 0;
    return editDistance(referenceUnits, candidateUnits) / referenceUnits.length;
}

function cer(expected, actual) {
    return errorRate(expected, actual, value => Array.from(value));
}

function wer(expected, actual) {
    return errorRate(expected, actual, value => value ? value.split(' ') : []);
}

function containsFieldValue(text, value) {
    const normalized = normalizeForMetric(value);
    if (!normalized) return false;
    const escaped = normalized.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    return new RegExp('(?:^|[^\\p{L}\\p{N}])' + escaped + '(?=$|[^\\p{L}\\p{N}])', 'u').test(text);
}

function criticalFieldRecall(expectedFields, actualText) {
    const candidate = normalizeForMetric(actualText);
    const fields = Object.entries(expectedFields || {});
    if (!fields.length) return { total: 0, preserved: 0, missing: [], recall: null };
    const missing = fields.filter(([, value]) => !containsFieldValue(candidate, value)).map(([name]) => name);
    const preserved = fields.length - missing.length;
    return { total: fields.length, preserved, missing, recall: preserved / fields.length };
}

return { normalizeForMetric, editDistance, cer, wer, containsFieldValue, criticalFieldRecall };
}));
