'use strict';

// REI-753: csrf-fetch.js acrescenta X-CSRF-Token em escritas de mesma origem
// (fetch, XHR e formulário POST) e nunca envia o token para outra origem.
// Navegador simulado em vm; sem rede.

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../../public/assets/js/shared/csrf-fetch.js'), 'utf8');
const TOKEN = 'a1'.repeat(16);

function makeWindow({ ownToken = TOKEN, topToken = null } = {}) {
    const fetchCalls = [];
    const xhrSent = [];

    class FakeElement {
        constructor(tag) { this.tagName = tag; this.attrs = {}; this.children = []; }
        getAttribute(name) { return Object.prototype.hasOwnProperty.call(this.attrs, name) ? this.attrs[name] : null; }
        setAttribute(name, value) { this.attrs[name] = String(value); }
    }

    function makeDocument(token) {
        const listeners = {};
        return {
            listeners,
            querySelector(selector) {
                if (selector === 'meta[name="csrf-token"]' && token !== null) {
                    const meta = new FakeElement('meta');
                    meta.setAttribute('content', token);
                    return meta;
                }
                return null;
            },
            addEventListener(type, fn) { (listeners[type] = listeners[type] || []).push(fn); },
            createElement(tag) { return new FakeElement(tag); },
        };
    }

    class FakeXHR {
        constructor() { this.headers = {}; }
        open(method, url) { this.method = method; this.url = url; }
        setRequestHeader(name, value) { this.headers[name.toLowerCase()] = value; }
        send(body) { xhrSent.push({ method: this.method, url: this.url, headers: { ...this.headers }, body }); }
    }

    class FakeForm extends FakeElement {
        constructor(attrs) { super('form'); Object.assign(this.attrs, attrs); this.submitted = 0; }
        querySelector(selector) {
            const m = /^input\[name="([^"]+)"\]$/.exec(selector);
            return m ? this.children.find((c) => c.name === m[1]) || null : null;
        }
        appendChild(child) { this.children.push(child); }
        submit() { this.submitted++; }
    }

    const win = {
        location: { href: 'https://vara.example.invalid/frame.php?page=cejuscedit', origin: 'https://vara.example.invalid' },
        URL, Headers, Request, Object,
        fetch(input, init) { fetchCalls.push({ input, init }); return Promise.resolve({ ok: true }); },
        XMLHttpRequest: FakeXHR,
        HTMLFormElement: FakeForm,
        document: makeDocument(ownToken),
    };
    win.window = win;
    win.top = topToken === null ? win : { document: makeDocument(topToken) };
    vm.createContext(win);
    vm.runInContext(source, win, { filename: 'csrf-fetch.js' });
    return { win, fetchCalls, xhrSent, FakeForm };
}

function headerOf(call) {
    const headers = call.init && call.init.headers;
    if (!headers) return null;
    return typeof headers.get === 'function' ? headers.get('X-CSRF-Token') : headers['X-CSRF-Token'] || null;
}

(async () => {
    // fetch: POST de mesma origem (relativo e absoluto) recebe o token.
    {
        const { win, fetchCalls } = makeWindow();
        await win.fetch('/api/cartorio-cejusc/update.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: '{}' });
        await win.fetch('https://vara.example.invalid/api/x.php', { method: 'delete' });
        await win.fetch('/api/cartorio-cejusc/list.php');
        await win.fetch('/api/x.php', { method: 'GET' });
        await win.fetch('https://outro.example.invalid/api/x.php', { method: 'POST' });
        await win.fetch('//outro.example.invalid/api/x.php', { method: 'POST' });
        await win.fetch('/api/x.php', { method: 'POST', headers: { 'X-CSRF-Token': 'explicito' } });
        await win.fetch(new Request('https://vara.example.invalid/api/req.php', { method: 'POST', headers: { 'X-Teste': '1' } }));

        assert.equal(headerOf(fetchCalls[0]), TOKEN, 'POST relativo deveria levar o token');
        assert.equal(fetchCalls[0].init.headers.get('Content-Type'), 'application/json', 'headers do chamador preservados');
        assert.equal(fetchCalls[0].init.body, '{}', 'corpo preservado');
        assert.equal(headerOf(fetchCalls[1]), TOKEN, 'DELETE absoluto de mesma origem deveria levar o token');
        assert.equal(headerOf(fetchCalls[2]), null, 'GET sem init não leva token');
        assert.equal(headerOf(fetchCalls[3]), null, 'GET explícito não leva token');
        assert.equal(headerOf(fetchCalls[4]), null, 'outra origem nunca recebe o token');
        assert.equal(headerOf(fetchCalls[5]), null, 'URL protocolo-relativa de outra origem não recebe o token');
        assert.equal(headerOf(fetchCalls[6]), 'explicito', 'header explícito do chamador é mantido');
        assert.equal(headerOf(fetchCalls[7]), TOKEN, 'Request POST de mesma origem leva o token');
        assert.equal(fetchCalls[7].init.headers.get('X-Teste'), '1', 'headers do Request preservados');
    }

    // Iframe sem meta própria usa o token do shell de mesma origem.
    {
        const { win, fetchCalls } = makeWindow({ ownToken: null, topToken: 'token-do-shell' });
        await win.fetch('/api/x.php', { method: 'POST' });
        assert.equal(headerOf(fetchCalls[0]), 'token-do-shell');
    }

    // Sem token disponível: não inventa header (o servidor recusa).
    {
        const { win, fetchCalls } = makeWindow({ ownToken: null });
        await win.fetch('/api/x.php', { method: 'POST' });
        assert.equal(headerOf(fetchCalls[0]), null);
    }

    // XHR.
    {
        const { win, xhrSent } = makeWindow();
        const a = new win.XMLHttpRequest(); a.open('POST', '/api/a.php'); a.send('x');
        const b = new win.XMLHttpRequest(); b.open('GET', '/api/b.php'); b.send();
        const c = new win.XMLHttpRequest(); c.open('POST', 'https://outro.example.invalid/c'); c.send();
        const d = new win.XMLHttpRequest(); d.open('POST', '/api/d.php'); d.setRequestHeader('X-CSRF-Token', 'proprio'); d.send();
        assert.equal(xhrSent[0].headers['x-csrf-token'], TOKEN, 'XHR POST leva o token');
        assert.equal(xhrSent[1].headers['x-csrf-token'], undefined, 'XHR GET não leva');
        assert.equal(xhrSent[2].headers['x-csrf-token'], undefined, 'XHR de outra origem não leva');
        assert.equal(xhrSent[3].headers['x-csrf-token'], 'proprio', 'XHR mantém header próprio');
    }

    // Formulários: submit nativo (evento) e form.submit().
    {
        const { win, FakeForm } = makeWindow();
        const post = new FakeForm({ method: 'post', action: '/api/x.php' });
        win.document.listeners.submit.forEach((fn) => fn({ target: post }));
        assert.equal(post.children.length, 1);
        assert.equal(post.children[0].name, 'csrf_token');
        assert.equal(post.children[0].value, TOKEN);
        assert.equal(post.children[0].type, 'hidden');

        const again = new FakeForm({ method: 'POST' });
        again.submit();
        again.submit();
        assert.equal(again.submitted, 2, 'submit original chamado');
        assert.equal(again.children.length, 1, 'campo não duplicado');

        const get = new FakeForm({ method: 'get', action: '/frame.php' });
        get.submit();
        assert.equal(get.children.length, 0, 'GET não recebe campo');

        const external = new FakeForm({ method: 'post', action: 'https://outro.example.invalid/x' });
        external.submit();
        assert.equal(external.children.length, 0, 'formulário para outra origem não recebe o token');
    }

    // Instalar duas vezes não empilha wrappers.
    {
        const { win, fetchCalls } = makeWindow();
        vm.runInContext(source, win);
        await win.fetch('/api/x.php', { method: 'POST' });
        assert.equal(fetchCalls.length, 1);
        assert.equal(win.App.Csrf.getToken(), TOKEN);
    }

    console.log('PASS REI-753 csrf-fetch.js: fetch/XHR/form de mesma origem com token; outra origem sem token');
})().catch((error) => {
    console.error(error);
    process.exit(1);
});
