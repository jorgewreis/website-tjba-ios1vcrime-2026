'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const corpus = require('./pdf-intelligence-model-comparison.js');

test('corpus usa quatro registros fictícios e quatro condições distintas', () => {
    const cases = corpus.cases();
    assert.equal(cases.length, 16);
    assert.equal(new Set(cases.map(sample => sample.name)).size, 16);
    assert.equal(new Set(cases.map(sample => sample.fields.processo)).size, 4);
    assert.deepEqual(new Set(cases.map(sample => sample.style.id)), new Set(['limpo', 'baixa_resolucao', 'baixo_contraste', 'inclinacao']));
    for (const sample of cases) {
        assert.equal(Object.keys(sample.fields).length, 5);
        assert.match(sample.fields.reu, /FICTÍC(?:IO|IA)$/u);
        assert.match(sample.fields.vitima, /FICTÍC(?:IO|IA)$/u);
        assert.match(sample.fields.processo, /^\d{7}-\d{2}\.\d{4}\.\d\.\d{2}\.\d{4}$/);
    }
});
