'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const { evaluateLabeledFields } = require('./pdf-intelligence-legal-benchmark.js');
const expected = { processo: '0001234-56.2026.8.05.0103', reu: 'JOSÉ LÚCIO FICTÍCIO', vitima: 'ANA LÍVIA FICTÍCIA', data: '03/02/2025', valor: 'R$ 8.430,75' };
const exact = ['PROCESSO: ' + expected.processo, 'RÉU: ' + expected.reu, 'VÍTIMA: ' + expected.vitima, 'DATA: ' + expected.data, 'VALOR: ' + expected.valor];

test('associa valores à linha e aceita rótulo sem acento e equivalência Unicode canônica', () => {
    const lines = [...exact];
    lines[1] = 'REU: JOSE\u0301 LU\u0301CIO FICTI\u0301CIO';
    lines[2] = 'VITIMA: ANA LI\u0301VIA FICTI\u0301CIA';
    assert.deepEqual(evaluateLabeledFields(expected, lines), { processo: 'match', reu: 'match', vitima: 'match', data: 'match', valor: 'match' });
});
test('rejeita substrings estendidas, perda de acento e alteração de pontuação ou data', () => {
    const lines = [...exact];
    lines[0] += '9'; lines[1] = 'REU: JOSE LÚCIO FICTÍCIO';
    lines[2] = 'VÍTIMA: ANA LÍVIA FIGTÍGIA'; lines[3] = 'DATA: 03/02/20250'; lines[4] = 'VALOR: R$ 8:430,75';
    assert.deepEqual(evaluateLabeledFields(expected, lines), { processo: 'not-exact', reu: 'not-exact', vitima: 'not-exact', data: 'not-exact', valor: 'not-exact' });
    assert.equal(evaluateLabeledFields(expected, ['VALOR: R$ 8.430,750']).valor, 'not-exact');
});
test('valor correto no campo errado não comprova o campo esperado', () => {
    const result = evaluateLabeledFields(expected, ['RÉU: ' + expected.vitima, 'VÍTIMA: OUTRA PESSOA']);
    assert.equal(result.reu, 'not-exact'); assert.equal(result.vitima, 'not-exact');
});
test('rótulos duplicados, concatenação de campos e saída sem linhas não são aceitos como exatos', () => {
    assert.equal(evaluateLabeledFields(expected, [exact[3], exact[3]]).data, 'ambiguous');
    const joined = evaluateLabeledFields(expected, [exact.join(' ')]);
    assert.ok(Object.values(joined).every(value => value === 'ambiguous'));
    assert.equal(evaluateLabeledFields(expected, ['valor sem rótulo'])[ 'valor' ], 'unverifiable');
    assert.equal(evaluateLabeledFields(expected, ['RÉU:']).reu, 'ambiguous');
});
