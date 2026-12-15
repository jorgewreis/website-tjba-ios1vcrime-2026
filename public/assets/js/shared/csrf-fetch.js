/**
 * REI-753: envia o token CSRF da sessão em toda escrita de mesma origem.
 *
 * Carregado como primeiro script do <head> (frame.php injeta em todas as
 * telas internas; home.php no shell), antes de qualquer outro código usar
 * fetch/XHR. Acrescenta o header X-CSRF-Token em requisições de mesma origem
 * com método diferente de GET/HEAD/OPTIONS e o campo oculto csrf_token em
 * formulários POST de mesma origem. Um header já definido pelo chamador é
 * mantido. Nunca envia o token para outra origem.
 */
(function (global) {
    'use strict';

    if (!global || global.__csrfFetchInstalled) {
        return;
    }
    global.__csrfFetchInstalled = true;

    var HEADER = 'X-CSRF-Token';
    var FIELD = 'csrf_token';
    var SAFE_METHODS = { GET: true, HEAD: true, OPTIONS: true, TRACE: true };

    function readMeta(doc) {
        try {
            var meta = doc && doc.querySelector('meta[name="csrf-token"]');
            var value = meta ? String(meta.getAttribute('content') || '').trim() : '';
            return value;
        } catch (_) {
            return '';
        }
    }

    function getToken() {
        var own = readMeta(global.document);
        if (own) {
            return own;
        }
        // Telas em iframe de mesma origem usam o token do shell.
        try {
            if (global.top && global.top !== global) {
                return readMeta(global.top.document);
            }
        } catch (_) {
            // Topo de outra origem (ex.: FokusCloud): sem acesso, sem token emprestado.
        }
        return '';
    }

    function isSameOrigin(url) {
        try {
            var resolved = new global.URL(String(url), global.location.href);
            return resolved.origin === global.location.origin;
        } catch (_) {
            return false;
        }
    }

    function needsToken(method, url) {
        var m = String(method || 'GET').toUpperCase();
        return !SAFE_METHODS[m] && isSameOrigin(url);
    }

    // fetch
    if (typeof global.fetch === 'function') {
        var originalFetch = global.fetch;
        global.fetch = function (input, init) {
            try {
                var isRequest = typeof global.Request === 'function' && input instanceof global.Request;
                var url = isRequest ? input.url : input;
                var method = (init && init.method) || (isRequest ? input.method : 'GET');
                var token = needsToken(method, url) ? getToken() : '';
                if (token) {
                    var headers = new global.Headers((init && init.headers) || (isRequest ? input.headers : undefined));
                    if (!headers.has(HEADER)) {
                        headers.set(HEADER, token);
                        init = Object.assign({}, init || {}, { headers: headers });
                    }
                }
            } catch (_) {
                // Em caso de erro no ajuste, segue com a requisição original.
            }
            return originalFetch.call(this, input, init);
        };
    }

    // XMLHttpRequest
    var XHR = global.XMLHttpRequest;
    if (XHR && XHR.prototype) {
        var originalOpen = XHR.prototype.open;
        var originalSetHeader = XHR.prototype.setRequestHeader;
        var originalSend = XHR.prototype.send;
        XHR.prototype.open = function (method, url) {
            this.__csrfMethod = method;
            this.__csrfUrl = url;
            this.__csrfHeaderSet = false;
            return originalOpen.apply(this, arguments);
        };
        XHR.prototype.setRequestHeader = function (name) {
            if (String(name || '').toLowerCase() === HEADER.toLowerCase()) {
                this.__csrfHeaderSet = true;
            }
            return originalSetHeader.apply(this, arguments);
        };
        XHR.prototype.send = function () {
            try {
                if (!this.__csrfHeaderSet && needsToken(this.__csrfMethod, this.__csrfUrl)) {
                    var token = getToken();
                    if (token) {
                        originalSetHeader.call(this, HEADER, token);
                        this.__csrfHeaderSet = true;
                    }
                }
            } catch (_) {
                // Segue sem o header; o servidor recusa com 403.
            }
            return originalSend.apply(this, arguments);
        };
    }

    // Formulários POST nativos
    function ensureFormToken(form) {
        try {
            // getAttribute: form.method pode ser sombreado por um campo chamado "method".
            if (!form || typeof form.getAttribute !== 'function'
                || String(form.getAttribute('method') || 'GET').toUpperCase() !== 'POST') {
                return;
            }
            var action = form.getAttribute('action') || global.location.href;
            if (!isSameOrigin(action)) {
                return;
            }
            var existing = form.querySelector('input[name="' + FIELD + '"]');
            var token = getToken();
            if (existing || !token) {
                return;
            }
            var input = global.document.createElement('input');
            input.type = 'hidden';
            input.name = FIELD;
            input.value = token;
            form.appendChild(input);
        } catch (_) {
            // Sem campo; o servidor recusa com 403.
        }
    }

    if (global.document && typeof global.document.addEventListener === 'function') {
        global.document.addEventListener('submit', function (event) {
            ensureFormToken(event.target);
        }, true);
    }
    if (global.HTMLFormElement && global.HTMLFormElement.prototype) {
        var originalSubmit = global.HTMLFormElement.prototype.submit;
        global.HTMLFormElement.prototype.submit = function () {
            ensureFormToken(this);
            return originalSubmit.apply(this, arguments);
        };
    }

    global.App = global.App || {};
    global.App.Csrf = { getToken: getToken, headerName: HEADER };
})(typeof window !== 'undefined' ? window : this);
