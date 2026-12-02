(function () {
    'use strict';

    var root = document.getElementById('ge-admin');
    if (!root) {
        return;
    }
    var csrf = root.getAttribute('data-csrf') || '';

    function toast(type, title, message) {
        if (typeof window.showToast === 'function') {
            window.showToast({ type: type, title: title, message: message });
        }
    }

    function erroServidor(payload) {
        var message = payload && payload.error ? String(payload.error) : 'Não foi possível concluir a operação.';
        toast('error', 'Erro', message);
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

    function recarregar(message) {
        toast('success', 'Sucesso', message);
        window.setTimeout(function () {
            window.location.reload();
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

        function open(dialogo, acionador) {
            if (!dialogo || !dialogo.showModal) {
                return;
            }
            mount(dialogo);
            if (dialogo.open) {
                dialogo.classList.add('ge-drawer-open');
                return;
            }
            fechando.delete(dialogo);
            acionadores.set(dialogo, acionador || document.activeElement || null);
            dialogo.classList.remove('ge-drawer-open');
            dialogo.showModal();
            void dialogo.offsetWidth;
            dialogo.classList.add('ge-drawer-open');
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
        return campo ? String(campo.value || '').trim() : '';
    }

    function catalogoPronto(form) {
        var botao = form.querySelector('[data-ge-salvar]');
        if (!botao) {
            return;
        }
        botao.disabled = valor(form, 'nome') === '';
    }

    var formCatalogo = document.getElementById('ge-form-catalogo');
    if (formCatalogo) {
        formCatalogo.addEventListener('input', function () {
            catalogoPronto(formCatalogo);
        });
        formCatalogo.addEventListener('submit', function (event) {
            event.preventDefault();
            var id = valor(formCatalogo, 'id');
            var nome = valor(formCatalogo, 'nome');
            if (nome === '') {
                toast('error', 'Erro', 'Informe o nome.');
                return;
            }
            var url = id === '' ? formCatalogo.getAttribute('data-ge-criar') : formCatalogo.getAttribute('data-ge-atualizar');
            var body = id === '' ? { nome: nome } : { id: id, nome: nome };
            var botao = formCatalogo.querySelector('[data-ge-salvar]');
            if (botao) {
                botao.disabled = true;
            }
            postJson(url, body).then(function (resultado) {
                if (!resultado.ok) {
                    erroServidor(resultado.payload);
                    catalogoPronto(formCatalogo);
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
                formCatalogo.elements.id.value = alvo.getAttribute('data-ge-id') || '';
                formCatalogo.elements.nome.value = alvo.getAttribute('data-ge-nome') || '';
                var salvar = formCatalogo.querySelector('[data-ge-salvar]');
                if (salvar) {
                    salvar.textContent = 'Salvar';
                }
                catalogoPronto(formCatalogo);
                abrirDialogo('ge-catalogo-drawer', alvo);
            }
            if (alvo.hasAttribute('data-ge-desativar')) {
                postJson(formCatalogo.getAttribute('data-ge-url-desativar'), { id: alvo.getAttribute('data-ge-desativar') }).then(function (resultado) {
                    if (!resultado.ok) {
                        erroServidor(resultado.payload);
                        return;
                    }
                    recarregar('Item desativado.');
                });
            }
            if (alvo.hasAttribute('data-ge-novo') || alvo.hasAttribute('data-ge-limpar')) {
                formCatalogo.reset();
                formCatalogo.elements.id.value = '';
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

    function regraPronta(form) {
        var nome = valor(form, 'nome');
        var categoria = valor(form, 'categoria_id');
        var estrutura = valor(form, 'estrutura');
        var titulo = valor(form, 'titulo_tarefa_principal');
        var botao = form.querySelector('[type="submit"]');
        if (!botao) {
            return;
        }
        var tituloOk = estrutura !== 'hierarquica' || titulo !== '';
        botao.disabled = nome === '' || categoria === '' || estrutura === '' || !tituloOk;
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
            var id = valor(formRegra, 'id');
            var categoriaAtual = valor(formRegra, 'categoria_id');
            var body = {
                nome: valor(formRegra, 'nome'),
                estrutura: valor(formRegra, 'estrutura'),
                titulo_tarefa_principal: valor(formRegra, 'titulo_tarefa_principal'),
                ativo: valor(formRegra, 'ativo')
            };
            if (id === '') {
                body.categoria_id = categoriaAtual;
            } else {
                body.id = id;
            }
            var url = id === '' ? formRegra.getAttribute('data-ge-criar') : formRegra.getAttribute('data-ge-atualizar');
            postJson(url, body).then(function (resultado) {
                if (!resultado.ok) {
                    erroServidor(resultado.payload);
                    return;
                }
                var params = new URLSearchParams(window.location.search);
                params.set('page', 'gestaoexpedicoesregras');
                params.set('categoria_id', categoriaAtual);
                toast('success', 'Sucesso', id === '' ? 'Regra cadastrada.' : 'Regra salva.');
                window.setTimeout(function () {
                    window.location.href = '/frame.php?' + params.toString();
                }, 400);
            });
        });
        document.addEventListener('click', function (event) {
            var alvo = event.target.closest('button[data-ge-editar-regra], button[data-ge-desativar-regra], button[data-ge-novo], button[data-ge-limpar]');
            if (!alvo) {
                return;
            }
            if (alvo.hasAttribute('data-ge-editar-regra')) {
                formRegra.elements.id.value = alvo.getAttribute('data-ge-id') || '';
                formRegra.elements.categoria_id.value = document.getElementById('ge-filtro-categoria') ? document.getElementById('ge-filtro-categoria').value : '';
                formRegra.elements.nome.value = alvo.getAttribute('data-ge-nome') || '';
                var estrutura = alvo.getAttribute('data-ge-estrutura') || 'plana';
                var radio = formRegra.querySelector('input[name="estrutura"][value="' + estrutura + '"]');
                if (radio) {
                    radio.checked = true;
                }
                formRegra.elements.titulo_tarefa_principal.value = alvo.getAttribute('data-ge-titulo') || '';
                formRegra.elements.ativo.value = alvo.getAttribute('data-ge-ativo') || '0';
                formRegra.elements.categoria_id.disabled = true;
                alternarTitulo(formRegra, 'ge-regra-titulo-bloco');
                var botao = formRegra.querySelector('[type="submit"]');
                if (botao) {
                    botao.textContent = 'Salvar';
                }
                regraPronta(formRegra);
                abrirDialogo('ge-regra-drawer', alvo);
            }
            if (alvo.hasAttribute('data-ge-desativar-regra')) {
                postJson(formRegra.getAttribute('data-ge-url-desativar'), { id: alvo.getAttribute('data-ge-desativar-regra') }).then(function (resultado) {
                    if (!resultado.ok) {
                        erroServidor(resultado.payload);
                        return;
                    }
                    recarregar('Regra desativada.');
                });
            }
            if (alvo.hasAttribute('data-ge-novo') || alvo.hasAttribute('data-ge-limpar')) {
                var categoria = formRegra.elements.categoria_id.value;
                formRegra.reset();
                formRegra.elements.id.value = '';
                formRegra.elements.categoria_id.disabled = false;
                formRegra.elements.categoria_id.value = categoria;
                alternarTitulo(formRegra, 'ge-regra-titulo-bloco');
                var limpo = formRegra.querySelector('[type="submit"]');
                if (limpo) {
                    limpo.textContent = 'Cadastrar';
                }
                regraPronta(formRegra);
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
        formEstrutura.addEventListener('change', function () {
            alternarTitulo(formEstrutura, 'ge-modo-titulo-bloco');
        });
        formEstrutura.addEventListener('submit', function (event) {
            event.preventDefault();
            postJson(formEstrutura.getAttribute('data-ge-atualizar'), {
                id: valor(formEstrutura, 'id'),
                nome: valor(formEstrutura, 'nome'),
                ativo: valor(formEstrutura, 'ativo'),
                estrutura: valor(formEstrutura, 'estrutura'),
                titulo_tarefa_principal: valor(formEstrutura, 'titulo_tarefa_principal')
            }).then(function (resultado) {
                if (!resultado.ok) {
                    erroServidor(resultado.payload);
                    return;
                }
                recarregar('Modo da sequência salvo.');
            });
        });
    }

    var etapas = document.getElementById('ge-etapas');
    if (etapas) {
        etapas.addEventListener('click', function (event) {
            var mover = event.target.closest('[data-ge-mover]');
            var remover = event.target.closest('[data-ge-remover]');
            var linhas = Array.prototype.slice.call(etapas.querySelectorAll('[data-ge-etapa]'));
            var ids = linhas.map(function (linha) { return linha.getAttribute('data-ge-etapa'); });
            if (mover) {
                var linha = mover.closest('[data-ge-etapa]');
                var indice = linhas.indexOf(linha);
                var destino = mover.getAttribute('data-ge-mover') === 'subir' ? indice - 1 : indice + 1;
                if (destino < 0 || destino >= ids.length) {
                    return;
                }
                var atual = ids[indice];
                ids[indice] = ids[destino];
                ids[destino] = atual;
                postJson(etapas.getAttribute('data-ge-reordenar'), {
                    regra_id: etapas.getAttribute('data-ge-regra'),
                    ids: ids
                }).then(function (resultado) {
                    if (!resultado.ok) {
                        erroServidor(resultado.payload);
                        return;
                    }
                    recarregar('Sequência atualizada.');
                });
            }
            if (remover) {
                postJson(etapas.getAttribute('data-ge-excluir'), { id: remover.getAttribute('data-ge-remover') }).then(function (resultado) {
                    if (!resultado.ok) {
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
        formEtapa.addEventListener('submit', function (event) {
            event.preventDefault();
            var prazo = valor(formEtapa, 'prazo_dias');
            var titular = valor(formEtapa, 'responsavel_id');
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
                    erroServidor(resultado.payload);
                    return;
                }
                recarregar('Tarefa incluída na sequência.');
            });
        });
    }

    Array.prototype.forEach.call(root.querySelectorAll('[data-ge-form="alocacao"]'), function (form) {
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            var etapaId = valor(form, 'etapa_id');
            var titular = valor(form, 'responsavel_id');
            var prazo = valor(form, 'prazo_dias');
            postJson(form.getAttribute('data-ge-alocacao'), {
                etapa_id: etapaId,
                responsavel_id: titular === '' ? null : titular
            }).then(function (alocacaoResultado) {
                if (!alocacaoResultado.ok) {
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
