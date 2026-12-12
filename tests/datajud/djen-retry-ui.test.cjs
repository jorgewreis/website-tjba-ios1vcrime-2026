'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const script = fs.readFileSync(path.join(__dirname, '../../public/assets/js/shared/processo-ficha.js'), 'utf8');

async function exercise(retryAfter, code = 'djen_throttled') {
    const timers = [];
    const button = () => ({hidden:false, disabled:false, addEventListener(_e, fn) { this.click = fn; }});
    const start = button(), retry = button(), djenRetry = button(), history = button();
    const status = {textContent:''}, djenStatus = {textContent:''};
    const list = {children:[], replaceChildren(){}};
    const pane = {dataset:{fichaDatajud:'synthetic'}, querySelector(s) { return ({
        '[data-ficha-status]':status, '[data-ficha-consultar]':start, '[data-ficha-tentar]':retry,
        '[data-ficha-recentes]':list, '[data-ficha-historico]':history, '[data-ficha-todas]':list,
        '[data-ficha-djen-status]':djenStatus, '[data-ficha-djen-tentar]':djenRetry
    })[s]; }};
    const document = {querySelector(s) {return s === '[data-ficha-datajud]' ? pane : null;}, getElementById(){return null;}};
    let djenCalls = 0;
    const fetch = async url => url.includes('djen-ficha')
        ? (djenCalls++, {ok:false, status:429, json:async()=>({code, retry_after:retryAfter})})
        : {ok:true, status:200, json:async()=>({estado:'indisponivel'})};
    vm.runInNewContext(script, {document, fetch, setTimeout(fn, ms) { timers.push({fn, ms}); }});
    await start.click();
    await start.click();
    assert.equal(djenCalls, 1, 'consulta principal não deve contornar a espera DJEN');
    return {djenRetry, djenStatus, timers};
}
async function exerciseOverlapping() {
    const timers = [], pending = {};
    const button = () => ({hidden:false, disabled:false, addEventListener(_e, fn) { this.click = fn; }});
    const start = button(), retry = button(), djenRetry = button(), history = button(), link = button();
    const list = {children:[], replaceChildren(){}};
    const pane = {dataset:{fichaDatajud:'synthetic'}, querySelector(s) { return ({
        '[data-ficha-status]':{textContent:''}, '[data-ficha-consultar]':start, '[data-ficha-tentar]':retry,
        '[data-ficha-recentes]':list, '[data-ficha-historico]':history, '[data-ficha-todas]':list,
        '[data-ficha-djen-status]':{textContent:''}, '[data-ficha-djen-tentar]':djenRetry, '[data-ficha-vincular]':link
    })[s]; }};
    const document = {querySelector(s) {return s === '[data-ficha-datajud]' ? pane : null;}, getElementById(){return null;}};
    let djenCalls = 0;
    const fetch = async url => {
        if (url.includes('djen-vincular')) return new Promise(resolve => {pending.link = resolve;});
        if (url.includes('djen-ficha')) {
            if (++djenCalls > 1) return new Promise(resolve => {pending.lookup = resolve;});
            return {ok:true, status:200, json:async()=>({estado:'encontrado', publicacao:{classe:'Classe', codigo_classe:'42', data:'2026-01-01'}})};
        }
        return {ok:true, status:200, json:async()=>({estado:'indisponivel'})};
    };
    vm.runInNewContext(script, {document, fetch, setTimeout(fn, ms) { timers.push({fn, ms}); }});
    await start.click();
    const linking = link.click();
    const lookup = djenRetry.click();
    pending.link({ok:false, status:429, json:async()=>({code:'djen_throttled', retry_after:10})});
    await linking;
    pending.lookup({ok:false, status:429, json:async()=>({code:'djen_throttled', retry_after:20})});
    await lookup;
    assert.equal(link.disabled, true);
    assert.equal(djenRetry.disabled, true);
    timers[0].fn();
    assert.equal(link.disabled, true, 'timer antigo não libera durante espera posterior');
    assert.equal(djenRetry.disabled, true);
    timers[1].fn();
    assert.equal(link.disabled, false);
    assert.equal(djenRetry.disabled, false);
}
async function exerciseDualSourceCooldown() {
    const timers = [];
    const button = () => ({hidden:false, disabled:false, addEventListener(_e, fn) { this.click = fn; }});
    const start = button(), retry = button(), djenRetry = button(), history = button(), link = button();
    const status = {textContent:''}, djenStatus = {textContent:''};
    const list = {children:[], replaceChildren(){}};
    const pane = {dataset:{fichaDatajud:'synthetic', fichaNumero:'00000000000000000000'}, querySelector(s) {return ({
        '[data-ficha-status]':status, '[data-ficha-consultar]':start, '[data-ficha-tentar]':retry,
        '[data-ficha-recentes]':list, '[data-ficha-historico]':history, '[data-ficha-todas]':list,
        '[data-ficha-djen-status]':djenStatus, '[data-ficha-djen-tentar]':djenRetry, '[data-ficha-vincular]':link
    })[s]; }};
    const document = {querySelector(s) {return s === '[data-ficha-datajud]' ? pane : null;}, getElementById(){return null;}};
    const fetch = async url => {
        if (url.includes('datajud-sync')) return {ok:false, status:429, headers:{get:()=> '7200'}, json:async()=>({code:'datajud_local_throttled'})};
        if (url.includes('djen-vincular')) return {ok:false, status:429, json:async()=>({code:'djen_throttled', retry_after:60})};
        if (url.includes('djen-ficha')) return {ok:true, status:200, json:async()=>({estado:'encontrado', publicacao:{orgao:'Vara', data:'2026-01-01'}})};
        return {ok:true, status:200, json:async()=>({estado:'disponivel', classe:'Classe', vara:'', assuntos:[], movimentos:[]})};
    };
    vm.runInNewContext(script, {document, fetch, setTimeout(fn, ms) { timers.push({fn, ms}); }});
    await start.click();
    await link.click();
    assert.match(djenStatus.textContent, /7200 s/);
    assert.deepEqual(timers.map(t=>t.ms), [60000, 7200000]);
    assert.equal(link.disabled, true);
    timers[0].fn();
    assert.equal(link.disabled, true, 'aguarda também o prazo maior do DataJud');
    timers[1].fn();
    assert.equal(link.disabled, false);
}
async function exerciseVinculo() {
    const timers = [];
    const button = () => ({hidden:false, disabled:false, addEventListener(_e, fn) { this.click = fn; }});
    const start = button(), retry = button(), djenRetry = button(), history = button(), link = button();
    const status = {textContent:''}, djenStatus = {textContent:''};
    const list = {children:[], replaceChildren(){}};
    const pane = {dataset:{fichaDatajud:'synthetic'}, querySelector(s) { return ({
        '[data-ficha-status]':status, '[data-ficha-consultar]':start, '[data-ficha-tentar]':retry,
        '[data-ficha-recentes]':list, '[data-ficha-historico]':history, '[data-ficha-todas]':list,
        '[data-ficha-djen-status]':djenStatus, '[data-ficha-djen-tentar]':djenRetry, '[data-ficha-vincular]':link
    })[s]; }};
    const document = {querySelector(s) {return s === '[data-ficha-datajud]' ? pane : null;}, getElementById(){return null;}};
    const fetch = async url => url.includes('djen-vincular')
        ? {ok:false, status:429, json:async()=>({code:'djen_throttled', retry_after:7200})}
        : url.includes('djen-ficha')
        ? {ok:true, status:200, json:async()=>({estado:'encontrado', publicacao:{classe:'Classe', codigo_classe:'42', data:'2026-01-01'}})}
        : {ok:true, status:200, json:async()=>({estado:'indisponivel'})};
    vm.runInNewContext(script, {document, fetch, setTimeout(fn, ms) { timers.push({fn, ms}); }});
    await start.click();
    await link.click();
    assert.equal(link.disabled, true);
    assert.match(djenStatus.textContent, /7200 s/);
    assert.equal(timers[0].ms, 7200000);
    timers[0].fn();
    assert.equal(link.disabled, false);
}
(async () => {
    const twoHours = await exercise(7200);
    assert.equal(twoHours.djenRetry.disabled, true);
    assert.match(twoHours.djenStatus.textContent, /7200 s/);
    assert.equal(twoHours.timers[0].ms, 7200000);
    twoHours.timers[0].fn();
    assert.equal(twoHours.djenRetry.disabled, false);
    const long = await exercise(2147484);
    assert.equal(long.timers[0].ms, 2147483000);
    long.timers[0].fn();
    assert.equal(long.djenRetry.disabled, true);
    assert.equal(long.timers[1].ms, 1000);
    long.timers[1].fn();
    assert.equal(long.djenRetry.disabled, false);
    const overflow = await exercise(null, 'djen_retry_unrepresentable');
    assert.equal(overflow.djenRetry.disabled, true);
    assert.equal(overflow.timers.length, 0);
    await exerciseVinculo();
    await exerciseOverlapping();
    await exerciseDualSourceCooldown();
    console.log('PASS: espera DJEN longa e irrepresentável na ficha.');
})().catch(error => {console.error(error); process.exitCode = 1;});
