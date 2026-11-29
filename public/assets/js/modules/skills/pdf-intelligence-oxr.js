(function (root, factory) {
    'use strict';
    var api = factory();
    if (root) {
        root.App = root.App || {};
        root.App.PdfIntelligenceOXR = api;
    }
    if (typeof module === 'object' && module.exports) module.exports = api;
}(typeof globalThis !== 'undefined' ? globalThis : this, function () {
    'use strict';

    var ENGINE = 'oxr';
    var VERSION = '1.0';
    var GATEWAY = '/api/internal/pdf-intelligence/oxr';
    var TYPE_MAP = {
        title: 'heading',
        text: 'text',
        paragraph: 'paragraph',
        table: 'table',
        stamp: 'stamp',
        signature: 'signature',
        picture: 'image',
        image: 'image',
        list: 'list'
    };

    function createError(message) {
        return new Error(message);
    }

    function resolveGateway(root) {
        if (!root.location || !root.location.origin) throw createError('Gateway privado OXR indisponível neste contexto.');
        var target = new URL(GATEWAY, root.location.origin);
        if (target.origin !== root.location.origin || target.pathname !== GATEWAY) {
            throw createError('OXR só pode ser acessado pelo gateway privado desta aplicação.');
        }
        return target;
    }

    function normalizeResponse(payload, core) {
        if (!payload || Number(payload.code) !== 0 || !payload.data || !payload.data.result || !payload.data.result.outputs || !payload.data.result.outputs.json) {
            throw createError('O gateway OXR retornou uma resposta inválida.');
        }
        var rawPages = payload.data.result.outputs.json.pages;
        if (!Array.isArray(rawPages)) throw createError('O gateway OXR não retornou páginas estruturadas.');
        var pages = rawPages.map(function (page, pageIndex) {
            var pageNumber = Number.isInteger(Number(page.page_num)) ? Number(page.page_num) + 1 : pageIndex + 1;
            var pageSize = page.page_size || {};
            var pageWidth = Number(pageSize.w);
            var pageHeight = Number(pageSize.h);
            var occurrences = [];
            var blocks = (Array.isArray(page.blocks) ? page.blocks : []).map(function (block, index) {
                var bbox = Array.isArray(block.bbox) ? block.bbox.map(Number) : [];
                var coordinates = bbox.length === 4 && pageWidth > 0 && pageHeight > 0 ? {
                    x: bbox[0] / pageWidth,
                    y: bbox[1] / pageHeight,
                    width: (bbox[2] - bbox[0]) / pageWidth,
                    height: (bbox[3] - bbox[1]) / pageHeight
                } : null;
                var type = TYPE_MAP[String(block.type || '').toLowerCase()] || 'unknown';
                var order = Number.isInteger(Number(block.idx)) ? Number(block.idx) : index;
                var text = String(block.content || '');
                if (type === 'table' && !core.isMarkdownTable(text)) {
                    occurrences.push({
                        code: 'table-structure-unavailable',
                        severity: 'warning',
                        pageNumber: pageNumber,
                        blockId: 'p' + pageNumber + '-b' + order,
                        engines: [ENGINE],
                        message: 'A tabela foi identificada pelo motor, mas não retornou células estruturadas; o texto não será reconstruído por inferência.'
                    });
                }
                return core.createBlock({
                    pageNumber: pageNumber,
                    order: order,
                    type: type,
                    text: text,
                    coordinates: coordinates,
                    engine: ENGINE,
                    engineVersion: VERSION,
                    confidence: null
                });
            });
            return core.createPageResult({
                pageNumber: pageNumber,
                engine: ENGINE,
                engineVersion: VERSION,
                blocks: blocks,
                occurrences: occurrences.concat(blocks.length ? [] : [{
                    code: 'oxr-page-empty',
                    severity: 'warning',
                    message: 'O OXR não retornou blocos para esta página; confira o PDF original.'
                }])
            });
        }).sort(function (left, right) { return left.pageNumber - right.pageNumber; });
        return { pages: pages, metadata: payload.data.result };
    }

    function createAdapter(options) {
        options = options || {};
        var enabled = options.enabled === true;
        var root = options.root || (typeof globalThis !== 'undefined' ? globalThis : {});
        var fetcher = options.fetch || root.fetch;
        var core = options.core || (root.App && root.App.PdfIntelligenceCore);

        async function checkAvailability(signal) {
            if (!enabled) return { available: false, reason: 'disabled' };
            if (typeof fetcher !== 'function') return { available: false, reason: 'fetch-unavailable' };
            var gateway = resolveGateway(root);
            var response;
            try {
                response = await fetcher(gateway.href + '/health.php', {
                    method: 'GET',
                    credentials: 'same-origin',
                    cache: 'no-store',
                    headers: { Accept: 'application/json' },
                    signal: signal
                });
            } catch (error) {
                if (error && error.name === 'AbortError') throw error;
                return { available: false, reason: 'gateway-unreachable' };
            }
            if (!response.ok) return { available: false, reason: 'gateway-unavailable' };
            var body;
            try { body = await response.json(); } catch (error) { return { available: false, reason: 'invalid-health-response' }; }
            return body && body.available === true
                ? { available: true, reason: null }
                : { available: false, reason: 'private-oxr-unavailable' };
        }

        async function parseDocument(file, signal) {
            if (!enabled) throw createError('A integração OXR está desabilitada.');
            if (!file || typeof file.name !== 'string' || file.type && file.type !== 'application/pdf') throw createError('Arquivo PDF inválido para OXR.');
            if (!core || typeof core.createPageResult !== 'function') throw createError('Contrato de extração PDF Intelligence indisponível.');
            if (typeof fetcher !== 'function' || typeof root.FormData !== 'function') throw createError('Gateway privado OXR indisponível neste navegador.');
            var gateway = resolveGateway(root);
            var form = new root.FormData();
            form.append('file', file, file.name);
            var response;
            try {
                var csrf = root.document && root.document.querySelector('meta[name="csrf-token"]');
                response = await fetcher(gateway.href + '/parse.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    cache: 'no-store',
                    headers: {
                        Accept: 'application/json',
                        'X-CSRF-Token': csrf && csrf.content ? csrf.content : ''
                    },
                    body: form,
                    signal: signal
                });
            } catch (error) {
                if (error && error.name === 'AbortError') throw error;
                throw createError('Não foi possível acessar o gateway privado OXR.');
            }
            if (!response.ok) throw createError('O gateway privado OXR não concluiu o processamento.');
            var payload;
            try { payload = await response.json(); } catch (error) { throw createError('O gateway OXR retornou uma resposta inválida.'); }
            return normalizeResponse(payload, core);
        }

        return {
            name: ENGINE,
            version: VERSION,
            enabled: enabled,
            checkAvailability: checkAvailability,
            parseDocument: parseDocument
        };
    }

    return { createAdapter: createAdapter, normalizeResponse: normalizeResponse };
}));
