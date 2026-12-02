(function () {
    'use strict';

    var root = document.getElementById('ge-admin');
    if (!root) {
        return;
    }
    var csrf = root.getAttribute('data-csrf') || '';
    var pageApi = window.App && window.App.Page ? window.App.Page : null;

    if (!root.dataset.geToastFlushed && pageApi && typeof pageApi.flushPostReloadToast === 'function') {
        root.dataset.geToastFlushed = '1';
        pageApi.flushPostReloadToast();
    }

    function avisar(type, title, message) {
        if (pageApi && typeof pageApi.notify === 'function') {
            pageApi.notify(type, title, message);
            return;
        }
        if (typeof window.showToast === 'function') {
            window.showToast({ type: type, title: title, message: message });
        }
    }

    function erroServidor(payload) {
        var message = payload && payload.error ? String(payload.error) : 'Não foi possível concluir a operação.';
        avisar('error', 'Erro', message);
    }

    function postJson(url, body) {
        var dados = { csrf_token: csrf };
        Object.keys(body || {}).forEach(function (chave) {
            dados[chave] = body[chave];
        });
        return fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-Token': csrf
            },
            body: JSON.stringify(dados)
        }).then(function (response) {
            return response.json().then(function (payload) {
                return { ok: response.ok, payload: payload || {} };
            }).catch(function () {
                return { ok: false, payload: { error: 'Não foi possível concluir a operação.' } };
            });
        }).catch(function () {
            return { ok: false, payload: { error: 'Não foi possível concluir a operação.' } };
        });
    }

    function recarregar(message, destinoUrl) {
        if (pageApi && typeof pageApi.queuePostReloadToast === 'function') {
            pageApi.queuePostReloadToast('success', 'Sucesso', message);
            if (destinoUrl) {
                window.location.href = destinoUrl;
            } else {
                window.location.reload();
            }
            return;
        }
        avisar('success', 'Sucesso', message);
        window.setTimeout(function () {
            if (destinoUrl) {
                window.location.href = destinoUrl;
            } else {
                window.location.reload();
            }
        }, 400);
    }

    function criarPortalDrawers() {
        var vinculados = new WeakSet();
        var fechando = new WeakSet();
        var acionadores = new WeakMap();
        var handlersFechar = new WeakMap();
        var callbacksUnicos = new WeakMap();

        function ensurePortal() {
            var portal = document.getElementById('ge-drawer-portal');
            if (!portal) {
                portal = document.createElement('div');
                portal.id = 'ge-drawer-portal';
                portal.className = 'ge-drawer-portal ge-operational-root';
                portal.setAttribute('data-ge-drawer-portal', '1');
            }
            if (document.body && portal.parentNode !== document.body) {
                document.body.appendChild(portal);
            }
            return portal;
        }

        function finalizarFechamento(dialogo) {
            if (!dialogo) {
                return;
            }
            fechando.delete(dialogo);
            dialogo.classList.remove('ge-drawer-open');
            var acionador = acionadores.get(dialogo);
            acionadores.delete(dialogo);
            if (acionador && acionador.isConnected && typeof acionador.focus === 'function') {
                try {
                    acionador.focus({ preventScroll: true });
                } catch (_) {
                    acionador.focus();
                }
            }
            var unico = callbacksUnicos.get(dialogo);
            callbacksUnicos.delete(dialogo);
            if (typeof unico === 'function') {
                unico();
            }
            var handler = handlersFechar.get(dialogo);
            if (typeof handler === 'function') {
                handler();
            }
        }

        function close(dialogo, aoConcluir) {
            if (!dialogo || !dialogo.open || fechando.has(dialogo)) {
                return;
            }
            fechando.add(dialogo);
            if (typeof aoConcluir === 'function') {
                callbacksUnicos.set(dialogo, aoConcluir);
            }
            dialogo.classList.remove('ge-drawer-open');
            var reduzido = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            var concluir = function () {
                if (dialogo.open) {
                    dialogo.close();
                } else {
                    finalizarFechamento(dialogo);
                }
            };
            if (reduzido || !dialogo.hasAttribute('data-ge-drawer-ready')) {
                concluir();
                return;
            }
            var encerrado = false;
            var timer = null;
            var aoTerminar = function (event) {
                if (event && (event.target !== dialogo || event.propertyName !== 'transform')) {
                    return;
                }
                if (encerrado) {
                    return;
                }
                encerrado = true;
                if (timer) {
                    window.clearTimeout(timer);
                }
                dialogo.removeEventListener('transitionend', aoTerminar);
                concluir();
            };
            dialogo.addEventListener('transitionend', aoTerminar);
            timer = window.setTimeout(function () {
                aoTerminar(null);
            }, 320);
        }

        function mount(dialogo) {
            if (!dialogo) {
                return null;
            }
            var portal = ensurePortal();
            if (portal && dialogo.parentNode !== portal) {
                portal.appendChild(dialogo);
            }
            dialogo.setAttribute('data-ge-drawer-ready', '1');
            dialogo.setAttribute('aria-modal', 'true');
            if (!vinculados.has(dialogo)) {
                vinculados.add(dialogo);
                var apontouFora = false;
                dialogo.addEventListener('pointerdown', function (event) {
                    apontouFora = event.target === dialogo;
                });
                dialogo.addEventListener('click', function (event) {
                    if (event.target.closest('[data-ge-close-drawer]')) {
                        close(dialogo);
                        apontouFora = false;
                        return;
                    }
                    if (apontouFora && event.target === dialogo) {
                        close(dialogo);
                    }
                    apontouFora = false;
                });
                dialogo.addEventListener('cancel', function (event) {
                    event.preventDefault();
                    close(dialogo);
                });
                dialogo.addEventListener('close', function () {
                    finalizarFechamento(dialogo);
                });
            }
            return dialogo;
        }

        function mountAll() {
            ensurePortal();
            Array.prototype.forEach.call(document.querySelectorAll('dialog.ge-drawer'), function (dialogo) {
                mount(dialogo);
            });
        }

        function focarDrawer(dialogo) {
            var primeiro = dialogo.querySelector('input:not([type="hidden"]):not(:disabled), select:not(:disabled), textarea:not(:disabled), button:not([data-ge-close-drawer]):not(:disabled)')
                || dialogo.querySelector('button:not(:disabled), a[href]');
            if (primeiro && typeof primeiro.focus === 'function') {
                try {
                    primeiro.focus({ preventScroll: true });
                } catch (_) {
                    primeiro.focus();
                }
            }
        }

        function revelarDrawer(dialogo, aoVisivel) {
            dialogo.classList.remove('ge-drawer-open');
            if (!dialogo.open) {
                dialogo.showModal();
            }
            void dialogo.offsetWidth;
            dialogo.classList.add('ge-drawer-open');
            focarDrawer(dialogo);
            if (typeof aoVisivel === 'function') {
                aoVisivel();
            }
            window.requestAnimationFrame(function () {
                dialogo.classList.add('ge-drawer-open');
            });
        }

        function open(dialogo, acionador) {
            if (!dialogo || !dialogo.showModal) {
                return;
            }
            mount(dialogo);
            if (dialogo.open) {
                dialogo.classList.add('ge-drawer-open');
                focarDrawer(dialogo);
                return;
            }
            fechando.delete(dialogo);
            acionadores.set(dialogo, acionador || document.activeElement || null);
            revelarDrawer(dialogo);
        }

        function setCloseHandler(dialogo, fn) {
            if (!dialogo) {
                return;
            }
            if (typeof fn === 'function') {
                handlersFechar.set(dialogo, fn);
            } else {
                handlersFechar.delete(dialogo);
            }
        }

        return Object.freeze({
            ensurePortal: ensurePortal,
            mount: mount,
            mountAll: mountAll,
            open: open,
            close: close,
            setCloseHandler: setCloseHandler
        });
    }

    var drawerPortal = window.GeDrawerPortal || criarPortalDrawers();
    window.GeDrawerPortal = drawerPortal;
    drawerPortal.mountAll();

    function abrirDialogo(id, acionador) {
        var dialogo = document.getElementById(id);
        if (dialogo) {
            drawerPortal.open(dialogo, acionador);
        }
    }

    function fecharDialogo(dialogo) {
        if (dialogo) {
            drawerPortal.close(dialogo);
        }
    }

    var abrirEtapa = root.querySelector('[data-ge-open-etapa]');
    if (abrirEtapa) {
        abrirEtapa.addEventListener('click', function () {
            abrirDialogo('ge-etapa-drawer', abrirEtapa);
        });
    }

    function valor(form, name) {
        var campo = form.elements[name];
        if (!campo) {
            return '';
        }
        if (typeof RadioNodeList !== 'undefined' && campo instanceof RadioNodeList) {
            var marcado = form.querySelector('input[name="' + name + '"]:checked');
            return marcado ? String(marcado.value || '').trim() : '';
        }
        return String(campo.value || '').trim();
    }

    function catalogoPronto(form, bloqueado) {
        var botao = form.querySelector('[data-ge-salvar]');
        if (!botao) {
            return;
        }
        botao.disabled = !!bloqueado || valor(form, 'nome') === '';
    }

    function coletarCategoriasCatalogo(form) {
        if (!form || form.getAttribute('data-ge-vinculo-categorias') !== '1') {
            return null;
        }
        var marcados = form.querySelectorAll('input[name="categoria_ids[]"]:checked');
        var ids = [];
        Array.prototype.forEach.call(marcados, function (input) {
            var valor = String(input.value || '').trim();
            if (valor !== '') {
                ids.push(valor);
            }
        });
        return ids;
    }

    function limparCategoriasCatalogo(form) {
        if (!form || form.getAttribute('data-ge-vinculo-categorias') !== '1') {
            return;
        }
        Array.prototype.forEach.call(form.querySelectorAll('input[name="categoria_ids[]"]'), function (input) {
            input.checked = false;
        });
    }

    function aplicarCategoriasCatalogo(form, ids) {
        if (!form || form.getAttribute('data-ge-vinculo-categorias') !== '1') {
            return;
        }
        var conjunto = {};
        (ids || []).forEach(function (id) {
            conjunto[String(id)] = true;
        });
        Array.prototype.forEach.call(form.querySelectorAll('input[name="categoria_ids[]"]'), function (input) {
            input.checked = !!conjunto[String(input.value || '')];
        });
    }

    var formCatalogo = document.getElementById('ge-form-catalogo');
    if (formCatalogo) {
        var enviandoCatalogo = false;
        formCatalogo.addEventListener('input', function () {
            catalogoPronto(formCatalogo, enviandoCatalogo);
        });
        formCatalogo.addEventListener('submit', function (event) {
            event.preventDefault();
            if (enviandoCatalogo) {
                return;
            }
            var id = valor(formCatalogo, 'id');
            var nome = valor(formCatalogo, 'nome');
            if (nome === '') {
                avisar('error', 'Erro', 'Informe o nome.');
                return;
            }
            var url = id === '' ? formCatalogo.getAttribute('data-ge-criar') : formCatalogo.getAttribute('data-ge-atualizar');
            var body = id === '' ? { nome: nome } : { id: id, nome: nome };
            var categorias = coletarCategoriasCatalogo(formCatalogo);
            if (categorias !== null) {
                body.categoria_ids = categorias;
            }
            enviandoCatalogo = true;
            catalogoPronto(formCatalogo, true);
            postJson(url, body).then(function (resultado) {
                if (!resultado.ok) {
                    enviandoCatalogo = false;
                    erroServidor(resultado.payload);
                    catalogoPronto(formCatalogo, false);
                    return;
                }
                recarregar(id === '' ? 'Cadastro concluído.' : 'Alteração salva.');
            });
        });
        document.addEventListener('click', function (event) {
            var alvo = event.target.closest('button[data-ge-editar], button[data-ge-desativar], button[data-ge-novo], button[data-ge-limpar]');
            if (!alvo || !formCatalogo) {
                return;
            }
            if (alvo.hasAttribute('data-ge-editar')) {
                enviandoCatalogo = false;
                formCatalogo.elements.id.value = alvo.getAttribute('data-ge-id') || '';
                formCatalogo.elements.nome.value = alvo.getAttribute('data-ge-nome') || '';
                var categoriaIdsRaw = alvo.getAttribute('data-ge-categoria-ids') || '[]';
                var categoriaIds = [];
                try {
                    var parseado = JSON.parse(categoriaIdsRaw);
                    categoriaIds = Array.isArray(parseado) ? parseado : [];
                } catch (_) {
                    categoriaIds = [];
                }
                aplicarCategoriasCatalogo(formCatalogo, categoriaIds);
                var salvar = formCatalogo.querySelector('[data-ge-salvar]');
                if (salvar) {
                    salvar.textContent = 'Salvar';
                }
                catalogoPronto(formCatalogo, false);
                abrirDialogo('ge-catalogo-drawer', alvo);
            } else if (alvo.hasAttribute('data-ge-desativar')) {
                if (alvo.disabled) {
                    return;
                }
                alvo.disabled = true;
                postJson(formCatalogo.getAttribute('data-ge-url-desativar'), { id: alvo.getAttribute('data-ge-desativar') }).then(function (resultado) {
                    if (!resultado.ok) {
                        alvo.disabled = false;
                        erroServidor(resultado.payload);
                        return;
                    }
                    recarregar('Item desativado.');
                });
            } else if (alvo.hasAttribute('data-ge-novo') || alvo.hasAttribute('data-ge-limpar')) {
                enviandoCatalogo = false;
                formCatalogo.reset();
                formCatalogo.elements.id.value = '';
                limparCategoriasCatalogo(formCatalogo);
                var salvarLimpo = formCatalogo.querySelector('[data-ge-salvar]');
                if (salvarLimpo) {
                    salvarLimpo.textContent = 'Cadastrar';
                    salvarLimpo.disabled = true;
                }
                if (alvo.hasAttribute('data-ge-novo')) {
                    abrirDialogo('ge-catalogo-drawer', alvo);
                } else {
                    fecharDialogo(document.getElementById('ge-catalogo-drawer'));
                }
            }
        });
    }

    var filtro = root.querySelector('[data-ge-filtro-categoria]');
    if (filtro) {
        filtro.addEventListener('change', function () {
            var params = new URLSearchParams(window.location.search);
            params.set('page', 'gestaoexpedicoesregras');
            if (filtro.value) {
                params.set('categoria_id', filtro.value);
            } else {
                params.delete('categoria_id');
            }
            window.location.href = '/frame.php?' + params.toString();
        });
    }

    function alternarTitulo(form, blocoId) {
        var estrutura = valor(form, 'estrutura');
        var bloco = document.getElementById(blocoId);
        if (!bloco) {
            return;
        }
        if (estrutura === 'hierarquica') {
            bloco.classList.remove('display-none');
        } else {
            bloco.classList.add('display-none');
        }
    }

    var formRegra = document.getElementById('ge-form-regra');
    if (formRegra) {
        var enviandoRegra = false;

        function regraPronta(form) {
            var nome = valor(form, 'nome');
            var categoria = valor(form, 'categoria_id');
            var estrutura = valor(form, 'estrutura');
            var titulo = valor(form, 'titulo_tarefa_principal');
            var estadoInicial = valor(form, 'estado_inicial_tarefa_principal');
            var botao = form.querySelector('[type="submit"]');
            if (!botao) {
                return;
            }
            var hierarquiaOk = estrutura !== 'hierarquica' || (titulo !== '' && estadoInicial !== '');
            botao.disabled = enviandoRegra || nome === '' || categoria === '' || estrutura === '' || !hierarquiaOk;
        }

        function resetarFormRegra() {
            var filtroCategoria = document.getElementById('ge-filtro-categoria');
            var categoriaPadrao = filtroCategoria ? String(filtroCategoria.value || '').trim() : valor(formRegra, 'categoria_id');
            enviandoRegra = false;
            formRegra.reset();
            formRegra.elements.id.value = '';
            formRegra.elements.categoria_id.disabled = false;
            if (categoriaPadrao !== '') {
                formRegra.elements.categoria_id.value = categoriaPadrao;
            }
            if (formRegra.elements.estado_inicial_tarefa_principal) {
                formRegra.elements.estado_inicial_tarefa_principal.value = 'a_fazer';
            }
            if (formRegra.elements.ativo) {
                formRegra.elements.ativo.value = '0';
            }
            alternarTitulo(formRegra, 'ge-regra-titulo-bloco');
            var botao = formRegra.querySelector('[type="submit"]');
            if (botao) {
                botao.textContent = 'Cadastrar';
            }
            regraPronta(formRegra);
        }

        alternarTitulo(formRegra, 'ge-regra-titulo-bloco');
        regraPronta(formRegra);

        formRegra.addEventListener('input', function () {
            alternarTitulo(formRegra, 'ge-regra-titulo-bloco');
            regraPronta(formRegra);
        });
        formRegra.addEventListener('change', function () {
            alternarTitulo(formRegra, 'ge-regra-titulo-bloco');
            regraPronta(formRegra);
        });
        formRegra.addEventListener('submit', function (event) {
            event.preventDefault();
            if (enviandoRegra) {
                return;
            }
            var id = valor(formRegra, 'id');
            var categoriaAtual = valor(formRegra, 'categoria_id');
            var nome = valor(formRegra, 'nome');
            var estrutura = valor(formRegra, 'estrutura');
            var titulo = valor(formRegra, 'titulo_tarefa_principal');
            var estadoInicial = estrutura === 'hierarquica'
                ? (valor(formRegra, 'estado_inicial_tarefa_principal') || 'a_fazer')
                : 'a_fazer';
            var ativo = valor(formRegra, 'ativo') || '0';

            if (id === '' && categoriaAtual === '') {
                avisar('error', 'Erro', 'Selecione o tipo de expedição.');
                return;
            }
            if (nome === '') {
                avisar('error', 'Erro', 'Informe o nome.');
                return;
            }
            if (estrutura === '') {
                avisar('error', 'Erro', 'Selecione a estrutura da regra.');
                return;
            }
            if (estrutura === 'hierarquica' && titulo === '') {
                avisar('error', 'Erro', 'Informe o título da tarefa agrupadora.');
                return;
            }

            var body = {
                nome: nome,
                estrutura: estrutura,
                titulo_tarefa_principal: estrutura === 'hierarquica' ? titulo : null,
                estado_inicial_tarefa_principal: estadoInicial,
                ativo: ativo
            };
            if (id === '') {
                body.categoria_id = categoriaAtual;
            } else {
                body.id = id;
            }
            var url = id === '' ? formRegra.getAttribute('data-ge-criar') : formRegra.getAttribute('data-ge-atualizar');
            enviandoRegra = true;
            regraPronta(formRegra);
            postJson(url, body).then(function (resultado) {
                if (!resultado.ok) {
                    enviandoRegra = false;
                    erroServidor(resultado.payload);
                    regraPronta(formRegra);
                    return;
                }
                var params = new URLSearchParams(window.location.search);
                params.set('page', 'gestaoexpedicoesregras');
                if (categoriaAtual !== '') {
                    params.set('categoria_id', categoriaAtual);
                }
                recarregar(id === '' ? 'Regra cadastrada.' : 'Regra salva.', '/frame.php?' + params.toString());
            });
        });
        document.addEventListener('click', function (event) {
            var alvo = event.target.closest('button[data-ge-editar-regra], button[data-ge-desativar-regra], button[data-ge-novo], button[data-ge-limpar]');
            if (!alvo) {
                return;
            }
            if (alvo.hasAttribute('data-ge-editar-regra')) {
                enviandoRegra = false;
                var filtroCategoria = document.getElementById('ge-filtro-categoria');
                formRegra.elements.id.value = alvo.getAttribute('data-ge-id') || '';
                formRegra.elements.categoria_id.value = alvo.getAttribute('data-ge-categoria-id') || (filtroCategoria ? filtroCategoria.value : '');
                formRegra.elements.nome.value = alvo.getAttribute('data-ge-nome') || '';
                var estrutura = alvo.getAttribute('data-ge-estrutura') || 'plana';
                var radio = formRegra.querySelector('input[name="estrutura"][value="' + estrutura + '"]');
                if (radio) {
                    radio.checked = true;
                }
                formRegra.elements.titulo_tarefa_principal.value = alvo.getAttribute('data-ge-titulo') || '';
                if (formRegra.elements.estado_inicial_tarefa_principal) {
                    formRegra.elements.estado_inicial_tarefa_principal.value = alvo.getAttribute('data-ge-estado-inicial') || 'a_fazer';
                }
                formRegra.elements.ativo.value = alvo.getAttribute('data-ge-ativo') || '0';
                formRegra.elements.categoria_id.disabled = true;
                alternarTitulo(formRegra, 'ge-regra-titulo-bloco');
                var botao = formRegra.querySelector('[type="submit"]');
                if (botao) {
                    botao.textContent = 'Salvar';
                }
                regraPronta(formRegra);
                abrirDialogo('ge-regra-drawer', alvo);
            } else if (alvo.hasAttribute('data-ge-desativar-regra')) {
                if (alvo.disabled) {
                    return;
                }
                alvo.disabled = true;
                postJson(formRegra.getAttribute('data-ge-url-desativar'), { id: alvo.getAttribute('data-ge-desativar-regra') }).then(function (resultado) {
                    if (!resultado.ok) {
                        alvo.disabled = false;
                        erroServidor(resultado.payload);
                        return;
                    }
                    recarregar('Regra desativada.');
                });
            } else if (alvo.hasAttribute('data-ge-novo') || alvo.hasAttribute('data-ge-limpar')) {
                resetarFormRegra();
                if (alvo.hasAttribute('data-ge-novo')) {
                    abrirDialogo('ge-regra-drawer', alvo);
                } else {
                    fecharDialogo(document.getElementById('ge-regra-drawer'));
                }
            }
        });
    }

    var formEstrutura = document.getElementById('ge-form-estrutura');
    if (formEstrutura) {
        var enviandoEstrutura = false;
        formEstrutura.addEventListener('change', function () {
            alternarTitulo(formEstrutura, 'ge-modo-titulo-bloco');
        });
        formEstrutura.addEventListener('submit', function (event) {
            event.preventDefault();
            if (enviandoEstrutura) {
                return;
            }
            var estrutura = valor(formEstrutura, 'estrutura') || 'plana';
            var titulo = valor(formEstrutura, 'titulo_tarefa_principal');
            if (estrutura === 'hierarquica' && titulo === '') {
                avisar('error', 'Erro', 'Informe o título da tarefa agrupadora.');
                return;
            }
            var botao = formEstrutura.querySelector('[type="submit"]');
            enviandoEstrutura = true;
            if (botao) {
                botao.disabled = true;
            }
            postJson(formEstrutura.getAttribute('data-ge-atualizar'), {
                id: valor(formEstrutura, 'id'),
                nome: valor(formEstrutura, 'nome'),
                ativo: valor(formEstrutura, 'ativo'),
                estrutura: estrutura,
                titulo_tarefa_principal: estrutura === 'hierarquica' ? titulo : null,
                estado_inicial_tarefa_principal: valor(formEstrutura, 'estado_inicial_tarefa_principal') || 'a_fazer'
            }).then(function (resultado) {
                if (!resultado.ok) {
                    enviandoEstrutura = false;
                    if (botao) {
                        botao.disabled = false;
                    }
                    erroServidor(resultado.payload);
                    return;
                }
                recarregar('Configuração da regra salva.');
            });
        });
    }

    var etapas = document.getElementById('ge-etapas');
    if (etapas) {
        var enviandoEtapaAcao = false;
        etapas.addEventListener('click', function (event) {
            if (enviandoEtapaAcao) {
                return;
            }
            var mover = event.target.closest('button[data-ge-mover]');
            var remover = event.target.closest('button[data-ge-remover]');
            if (mover && etapas.contains(mover)) {
                if (mover.disabled) {
                    return;
                }
                var linhas = Array.prototype.slice.call(etapas.querySelectorAll('[data-ge-etapa]'));
                var ids = linhas.map(function (linha) { return linha.getAttribute('data-ge-etapa'); });
                var linha = mover.closest('[data-ge-etapa]');
                var indice = linhas.indexOf(linha);
                var destino = mover.getAttribute('data-ge-mover') === 'subir' ? indice - 1 : indice + 1;
                if (destino < 0 || destino >= ids.length) {
                    return;
                }
                var atual = ids[indice];
                ids[indice] = ids[destino];
                ids[destino] = atual;
                enviandoEtapaAcao = true;
                mover.disabled = true;
                postJson(etapas.getAttribute('data-ge-reordenar'), {
                    regra_id: etapas.getAttribute('data-ge-regra'),
                    ids: ids
                }).then(function (resultado) {
                    if (!resultado.ok) {
                        enviandoEtapaAcao = false;
                        mover.disabled = false;
                        erroServidor(resultado.payload);
                        return;
                    }
                    recarregar('Sequência atualizada.');
                });
            } else if (remover && etapas.contains(remover)) {
                if (remover.disabled) {
                    return;
                }
                var etapaId = String(remover.getAttribute('data-ge-remover') || '').trim();
                if (etapaId === '') {
                    avisar('error', 'Erro', 'Identificador inválido.');
                    return;
                }
                enviandoEtapaAcao = true;
                remover.disabled = true;
                postJson(etapas.getAttribute('data-ge-excluir'), { id: etapaId }).then(function (resultado) {
                    if (!resultado.ok) {
                        enviandoEtapaAcao = false;
                        remover.disabled = false;
                        erroServidor(resultado.payload);
                        return;
                    }
                    recarregar('Tarefa removida da sequência.');
                });
            }
        });
    }

    var formEtapa = document.getElementById('ge-form-etapa');
    if (formEtapa) {
        var enviandoNovaEtapa = false;
        formEtapa.addEventListener('submit', function (event) {
            event.preventDefault();
            if (enviandoNovaEtapa) {
                return;
            }
            var prazo = valor(formEtapa, 'prazo_dias');
            var titular = valor(formEtapa, 'responsavel_id');
            var botao = formEtapa.querySelector('[type="submit"]');
            enviandoNovaEtapa = true;
            if (botao) {
                botao.disabled = true;
            }
            postJson(formEtapa.getAttribute('data-ge-criar'), {
                regra_id: valor(formEtapa, 'regra_id'),
                verbo_id: valor(formEtapa, 'verbo_id'),
                tipo_tarefa_id: valor(formEtapa, 'tipo_tarefa_id'),
                destino_id: valor(formEtapa, 'destino_id') === '' ? null : valor(formEtapa, 'destino_id'),
                meio_id: valor(formEtapa, 'meio_id'),
                estado_inicial: valor(formEtapa, 'estado_inicial'),
                prioridade_minima: valor(formEtapa, 'prioridade_minima'),
                area: valor(formEtapa, 'area'),
                prazo_dias: prazo === '' ? null : prazo,
                responsavel_id: titular === '' ? null : titular
            }).then(function (resultado) {
                if (!resultado.ok) {
                    enviandoNovaEtapa = false;
                    if (botao) {
                        botao.disabled = false;
                    }
                    erroServidor(resultado.payload);
                    return;
                }
                recarregar('Tarefa incluída na sequência.');
            });
        });
    }

    Array.prototype.forEach.call(root.querySelectorAll('[data-ge-form="alocacao"]'), function (form) {
        var enviandoAlocacao = false;
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            if (enviandoAlocacao) {
                return;
            }
            var etapaId = valor(form, 'etapa_id');
            var titular = valor(form, 'responsavel_id');
            var prazo = valor(form, 'prazo_dias');
            var botao = form.querySelector('[type="submit"]');
            enviandoAlocacao = true;
            if (botao) {
                botao.disabled = true;
            }
            postJson(form.getAttribute('data-ge-alocacao'), {
                etapa_id: etapaId,
                responsavel_id: titular === '' ? null : titular
            }).then(function (alocacaoResultado) {
                if (!alocacaoResultado.ok) {
                    enviandoAlocacao = false;
                    if (botao) {
                        botao.disabled = false;
                    }
                    erroServidor(alocacaoResultado.payload);
                    return null;
                }
                return postJson(form.getAttribute('data-ge-prazo'), {
                    etapa_id: etapaId,
                    prazo_dias: prazo === '' ? null : prazo
                });
            }).then(function (prazoResultado) {
                if (!prazoResultado) {
                    return;
                }
                if (!prazoResultado.ok) {
                    enviandoAlocacao = false;
                    if (botao) {
                        botao.disabled = false;
                    }
                    erroServidor(prazoResultado.payload);
                    return;
                }
                recarregar('Titular e duração salvos.');
            });
        });
    });

    function filtrarTitulares(selectTitular, area) {
        if (!selectTitular) {
            return;
        }
        Array.prototype.forEach.call(selectTitular.options, function (opcao) {
            if (opcao.value === '') {
                opcao.hidden = false;
                return;
            }
            var areas = (opcao.getAttribute('data-areas') || '').split(',').filter(Boolean);
            var esconder = areas.length > 0 && areas.indexOf(area) === -1;
            opcao.hidden = esconder && !opcao.selected;
        });
    }

    var areaNova = document.getElementById('ge-etapa-area');
    var titularNova = document.getElementById('ge-etapa-titular');
    if (areaNova && titularNova) {
        filtrarTitulares(titularNova, areaNova.value || 'cartorio');
        areaNova.addEventListener('change', function () {
            filtrarTitulares(titularNova, areaNova.value || 'cartorio');
        });
    }
}());
