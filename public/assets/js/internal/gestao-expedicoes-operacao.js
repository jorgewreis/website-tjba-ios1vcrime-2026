(function () {
    'use strict';

    var root = document.getElementById('ge-admin');
    if (!root) {
        return;
    }
    var form = document.getElementById('ge-form-expedicao');
    var csrf = root.getAttribute('data-csrf') || '';
    var processoId = document.getElementById('ge-processo-id');
    var processoNumero = document.getElementById('ge-processo-numero');
    var categoria = document.getElementById('ge-expedicao-categoria');
    var regra = document.getElementById('ge-expedicao-regra');
    var salvar = document.getElementById('ge-expedicao-salvar');
    var previsao = document.getElementById('ge-previsao');
    var previsaoLista = document.getElementById('ge-previsao-lista');
    var previsaoVencimentos = document.getElementById('ge-previsao-vencimentos');
    var drawer = document.getElementById('ge-expedicao-drawer');
    var enviando = false;
    var pedidoProcesso = 0;

    function prioridadeAtual() {
        var selecionada = form.querySelector('input[name="prioridade"]:checked');
        return selecionada ? selecionada.value : '';
    }

    function dataVencimento(valor) {
        if (!valor) return 'Sem prazo';
        var data = new Date(String(valor).replace(' ', 'T') + (String(valor).includes('Z') ? '' : '-03:00'));
        if (Number.isNaN(data.getTime())) return String(valor);
        return new Intl.DateTimeFormat('pt-BR', {
            timeZone: 'America/Bahia', day: '2-digit', month: '2-digit', year: 'numeric'
        }).format(data);
    }

    function toast(type, title, message) {
        if (typeof window.showToast === 'function') {
            window.showToast({ type: type, title: title, message: message });
        }
    }

    function getJson(url) {
        return fetch(url, {
            method: 'GET',
            credentials: 'same-origin',
            headers: { Accept: 'application/json' }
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
                Accept: 'application/json',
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

    function erro(payload) {
        toast('error', 'Erro', payload && payload.error ? String(payload.error) : 'Não foi possível concluir a operação.');
    }

    function pronto() {
        var ok = processoId.value !== '' && categoria.value !== '' && regra.value !== '' && prioridadeAtual() !== '';
        salvar.disabled = enviando || !ok;
    }

    function limparPrevisao() {
        previsao.hidden = true;
        previsaoLista.textContent = '';
        previsaoVencimentos.textContent = '';
    }

    function desenharPrevisao(tarefas) {
        previsaoLista.textContent = '';
        (tarefas || []).forEach(function (tarefa, index) {
            var linha = document.createElement('li');
            linha.className = 'ge-preview-step';
            var indice = document.createElement('span');
            indice.className = 'ge-step-index';
            indice.setAttribute('aria-hidden', 'true');
            indice.textContent = String(index + 1);
            var titulo = document.createElement('span');
            titulo.className = 'ge-step-copy';
            var tipo = document.createElement('small');
            tipo.textContent = tarefa.natureza === 'agrupadora' ? 'Tarefa agrupadora' : 'Tarefa';
            var nome = document.createElement('strong');
            nome.textContent = String(tarefa.titulo || '');
            titulo.appendChild(tipo);
            titulo.appendChild(nome);
            linha.appendChild(indice);
            linha.appendChild(titulo);
            previsaoLista.appendChild(linha);

            var vencimento = document.createElement('li');
            var nomePrazo = document.createElement('span');
            nomePrazo.className = 'ge-due-title';
            nomePrazo.textContent = String(tarefa.titulo || 'Etapa');
            var valorPrazo = document.createElement('span');
            valorPrazo.className = 'ge-due-value';
            valorPrazo.textContent = tarefa.vencimento_em ? dataVencimento(tarefa.vencimento_em) : (tarefa.prazo_dias ? 'Após liberação' : 'Sem prazo');
            vencimento.appendChild(nomePrazo);
            vencimento.appendChild(valorPrazo);
            previsaoVencimentos.appendChild(vencimento);
        });
        previsao.hidden = false;
    }

    function resolverProcesso() {
        var numero = String(processoNumero.value || '').trim();
        var pedido = ++pedidoProcesso;
        processoId.value = '';
        pronto();
        if (numero === '') {
            return;
        }
        getJson(form.getAttribute('data-ge-processo') + '?numero=' + encodeURIComponent(numero)).then(function (result) {
            if (pedido !== pedidoProcesso) {
                return;
            }
            if (!result.ok || !result.payload.data) {
                erro(result.payload);
                return;
            }
            processoId.value = String(result.payload.data.id || '');
            processoNumero.value = String(result.payload.data.numero_processo || numero);
            document.getElementById('ge-processo-ajuda').textContent = result.payload.data.vara_nome || 'Processo localizado no cadastro.';
            pronto();
        });
    }

    function carregarRegras() {
        regra.innerHTML = '<option value="">Selecione o tipo primeiro</option>';
        regra.disabled = true;
        limparPrevisao();
        pronto();
        if (categoria.value === '') {
            return;
        }
        getJson(form.getAttribute('data-ge-regras') + '?categoria_id=' + encodeURIComponent(categoria.value)).then(function (result) {
            if (!result.ok) {
                erro(result.payload);
                return;
            }
            var itens = result.payload.data || [];
            regra.innerHTML = '';
            var vazio = document.createElement('option');
            vazio.value = '';
            vazio.textContent = itens.length ? 'Selecione a regra' : 'Nenhuma regra ativa para este tipo';
            regra.appendChild(vazio);
            itens.forEach(function (item) {
                var option = document.createElement('option');
                option.value = String(item.id || '');
                option.textContent = String(item.nome || '');
                regra.appendChild(option);
            });
            regra.disabled = itens.length === 0;
            pronto();
        });
    }

    function carregarPrevisao() {
        limparPrevisao();
        if (categoria.value === '' || regra.value === '') {
            return;
        }
        getJson(form.getAttribute('data-ge-previsao') + '?categoria_id=' + encodeURIComponent(categoria.value) + '&regra_id=' + encodeURIComponent(regra.value)).then(function (result) {
            if (!result.ok || !result.payload.data) {
                erro(result.payload);
                return;
            }
            desenharPrevisao(result.payload.data.tarefas || []);
            pronto();
        });
    }

    function garantirDrawerNoPortal(dialogo) {
        if (!dialogo) {
            return;
        }
        if (window.GeDrawerPortal && typeof window.GeDrawerPortal.mount === 'function') {
            window.GeDrawerPortal.mount(dialogo);
            return;
        }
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
        if (dialogo.parentNode !== portal) {
            portal.appendChild(dialogo);
        }
        dialogo.setAttribute('data-ge-drawer-ready', '1');
        dialogo.setAttribute('aria-modal', 'true');
    }

    function abrirDrawer(dialogo, acionador) {
        if (!dialogo) {
            return;
        }
        if (window.GeDrawerPortal && typeof window.GeDrawerPortal.open === 'function') {
            window.GeDrawerPortal.open(dialogo, acionador);
            return;
        }
        garantirDrawerNoPortal(dialogo);
        if (dialogo.showModal && !dialogo.open) {
            dialogo.classList.remove('ge-drawer-open');
            dialogo.showModal();
            void dialogo.offsetWidth;
            dialogo.classList.add('ge-drawer-open');
        }
    }

    if (form) {
    processoNumero.addEventListener('change', resolverProcesso);
    processoNumero.addEventListener('blur', resolverProcesso);
    processoNumero.addEventListener('input', function () {
        processoId.value = '';
        document.getElementById('ge-processo-ajuda').textContent = 'Informe o número completo do processo.';
        pronto();
    });
    categoria.addEventListener('change', carregarRegras);
    regra.addEventListener('change', carregarPrevisao);
    form.addEventListener('input', pronto);
    form.addEventListener('submit', function (event) {
        event.preventDefault();
        if (enviando) {
            return;
        }
        pronto();
        if (salvar.disabled) {
            toast('error', 'Erro', 'Preencha processo, tipo, regra e prioridade.');
            return;
        }
        enviando = true;
        salvar.disabled = true;
        postJson(form.getAttribute('data-ge-criar'), {
            processo_id: processoId.value,
            categoria_id: categoria.value,
            regra_id: regra.value,
            prioridade: prioridadeAtual()
        }).then(function (result) {
            if (!result.ok) {
                enviando = false;
                erro(result.payload);
                pronto();
                return;
            }
            toast('success', 'Sucesso', 'Expedição cadastrada.');
            window.setTimeout(function () {
                window.location.href = '/frame.php?page=gestaoexpedicoes';
            }, 400);
        });
    });

    if (drawer) {
        garantirDrawerNoPortal(drawer);
        if (root.getAttribute('data-page') === 'gestaoexpedicoescreate'
            && window.GeDrawerPortal && typeof window.GeDrawerPortal.setCloseHandler === 'function') {
            window.GeDrawerPortal.setCloseHandler(drawer, function () {
                window.location.href = '/frame.php?page=gestaoexpedicoes';
            });
        }
        var abrirPainel = function (acionador) {
            form.reset();
            processoId.value = '';
            regra.innerHTML = '<option value="">Selecione o tipo primeiro</option>';
            regra.disabled = true;
            pedidoProcesso += 1;
            document.getElementById('ge-processo-ajuda').textContent = 'Informe o número completo do processo.';
            limparPrevisao();
            abrirDrawer(drawer, acionador);
            pronto();
        }
        var abrir = document.getElementById('ge-open-create');
        var abrirVazio = document.getElementById('ge-empty-create');
        if (abrir) abrir.addEventListener('click', function () { abrirPainel(abrir); });
        if (abrirVazio) abrirVazio.addEventListener('click', function () { abrirPainel(abrirVazio); });
        if (!(window.GeDrawerPortal && typeof window.GeDrawerPortal.mount === 'function')) {
            Array.prototype.forEach.call(drawer.querySelectorAll('[data-ge-close-drawer]'), function (botao) {
                botao.addEventListener('click', function () {
                    if (root.getAttribute('data-page') === 'gestaoexpedicoescreate') {
                        window.location.href = '/frame.php?page=gestaoexpedicoes';
                        return;
                    }
                    drawer.close();
                });
            });
            drawer.addEventListener('click', function (event) {
                if (event.target === drawer) drawer.close();
            });
        }
        if (drawer.hasAttribute('data-ge-auto-open')) abrirDrawer(drawer, null);
    }
    }

    var detalheAtualId = '';

    function recarregarDetalhe() {
        toast('success', 'Sucesso', 'Atualizado.');
        if (detalheDrawer && detalheDrawer.open && detalheAtualId && detalheConteudo) {
            getJson(detalheConteudo.getAttribute('data-ge-detalhe-api') + '?id=' + encodeURIComponent(detalheAtualId)).then(function (result) {
                if (!result.ok || !result.payload.data) {
                    window.location.reload();
                    return;
                }
                montarDetalhe(result.payload.data, detalheConteudo, !!result.payload.data.pode_cancelar);
            });
            return;
        }
        window.setTimeout(function () { window.location.reload(); }, 400);
    }

    function acaoTarefa(url, body) {
        return postJson(url, body).then(function (result) {
            if (!result.ok) {
                erro(result.payload);
                return;
            }
            recarregarDetalhe();
        });
    }

    function htmlEscape(valor) {
        return String(valor || '').replace(/[&<>"']/g, function (ch) {
            return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[ch];
        });
    }

    function rotuloEstado(status) {
        return ({
            bloqueada: 'Bloqueada',
            pendente: 'Pendente',
            planejada: 'Planejada',
            a_fazer: 'A fazer',
            em_andamento: 'Em andamento',
            concluida: 'Concluída',
            cancelada: 'Cancelada'
        })[status] || status;
    }

    function classeBadgeEstado(status) {
        return ({
            concluida: 'ge-badge--success',
            em_andamento: 'ge-badge--active',
            pendente: 'ge-badge--warning',
            planejada: 'ge-badge--warning',
            a_fazer: 'ge-badge--warning',
            bloqueada: 'ge-badge--muted',
            cancelada: 'ge-badge--muted'
        })[status] || 'ge-badge--muted';
    }

    function montarDetalhe(data, destino, podeCancelar) {
        var tarefas = data.tarefas || [];
        var historico = data.historico || [];
        var processo = data.processo || {};
        var expedicao = data.expedicao || {};
        var linhas = tarefas.map(function (tarefa) {
            var status = String(tarefa.status || '');
            var id = htmlEscape(tarefa.id);
            var acoes = '';
            if (tarefa.natureza === 'executavel') {
                if (['pendente', 'planejada', 'a_fazer'].indexOf(status) !== -1) {
                    acoes += '<button type="button" class="btn btn-secondary-outline ge-row-link" data-ge-iniciar-tarefa="' + id + '">Iniciar</button>';
                }
                if (['pendente', 'planejada', 'a_fazer', 'em_andamento'].indexOf(status) !== -1) {
                    acoes += '<button type="button" class="btn btn-primary ge-row-link ge-row-link--primary" data-ge-concluir-tarefa="' + id + '">Concluir</button>';
                }
                if (podeCancelar && status !== 'concluida' && status !== 'cancelada') {
                    acoes += '<button type="button" class="btn btn-danger-outline ge-row-link ge-row-link--danger" data-ge-cancelar-tarefa="' + id + '">Cancelar</button>';
                }
            } else {
                acoes = '<span class="ge-badge ge-badge--muted">Agrupadora</span>';
            }
            return '<tr><td class="ge-col-ordem">' + htmlEscape(tarefa.ordem) + '</td><td class="ge-task-cell"><strong>' + htmlEscape(tarefa.titulo) + '</strong><small>' + htmlEscape(tarefa.responsavel_nome || 'Não atribuído') + '</small></td><td><span class="ge-badge ' + classeBadgeEstado(status) + '">' + htmlEscape(rotuloEstado(status)) + '</span></td><td>' + htmlEscape(tarefa.vencimento_em || 'Sem prazo') + '</td><td class="ge-actions-cell"><div class="ge-table-actions">' + acoes + '</div></td></tr>';
        }).join('');
        var hist = historico.map(function (item) {
            return '<li class="ge-preview-step"><span class="ge-step-copy"><small>' + htmlEscape(item.ocorrido_em) + '</small><strong>' + htmlEscape(item.evento) + '</strong></span></li>';
        }).join('');
        destino.innerHTML = '<div class="ge-detail-meta"><span><strong>' + htmlEscape(processo.numero_processo) + '</strong> · ' + htmlEscape(processo.classe_nome || 'Classe não informada') + '</span>'
            + (podeCancelar && expedicao.situacao === 'em_andamento' ? '<button type="button" class="btn btn-danger-outline ge-danger" data-ge-cancelar-expedicao-id="' + htmlEscape(expedicao.id) + '">Cancelar expedição</button>' : '')
            + '</div>'
            + '<div class="ge-list"><div class="ge-table-scroll" tabindex="0"><table class="ge-table"><thead><tr><th class="ge-col-ordem" scope="col">Ordem</th><th scope="col">Tarefa</th><th scope="col">Estado</th><th scope="col">Vencimento</th><th class="ge-actions-cell" scope="col">Ações</th></tr></thead><tbody>' + linhas + '</tbody></table></div></div>'
            + '<h3 class="ge-detail-section-title">Histórico</h3><ol class="ge-preview ge-history-list">' + (hist || '<li class="ge-preview-step"><span class="ge-step-copy"><small>Sem registros</small><strong>Nenhuma alteração registrada.</strong></span></li>') + '</ol>';
    }

    function ligarAcoesDetalhe(escopo) {
        if (!escopo) {
            return;
        }
        escopo.addEventListener('click', function (event) {
            var iniciar = event.target.closest('[data-ge-iniciar-tarefa]');
            var concluir = event.target.closest('[data-ge-concluir-tarefa]');
            var cancelarTarefa = event.target.closest('[data-ge-cancelar-tarefa]');
            var cancelarExp = event.target.closest('[data-ge-cancelar-expedicao-id]');
            if (iniciar) acaoTarefa(escopo.getAttribute('data-ge-iniciar') || document.getElementById('ge-detalhe-conteudo').getAttribute('data-ge-iniciar'), { tarefa_id: iniciar.getAttribute('data-ge-iniciar-tarefa') });
            if (concluir) acaoTarefa(escopo.getAttribute('data-ge-concluir') || document.getElementById('ge-detalhe-conteudo').getAttribute('data-ge-concluir'), { tarefa_id: concluir.getAttribute('data-ge-concluir-tarefa') });
            if (cancelarTarefa) acaoTarefa(escopo.getAttribute('data-ge-cancelar-tarefa') || document.getElementById('ge-detalhe-conteudo').getAttribute('data-ge-cancelar-tarefa'), { tarefa_id: cancelarTarefa.getAttribute('data-ge-cancelar-tarefa') });
            if (cancelarExp) acaoTarefa(escopo.getAttribute('data-ge-cancelar-expedicao') || document.getElementById('ge-detalhe-conteudo').getAttribute('data-ge-cancelar-expedicao'), { expedicao_id: cancelarExp.getAttribute('data-ge-cancelar-expedicao-id') });
        });
    }

    var detalheDrawer = document.getElementById('ge-detalhe-drawer');
    var detalheConteudo = document.getElementById('ge-detalhe-conteudo');
    if (detalheDrawer && detalheConteudo) {
        garantirDrawerNoPortal(detalheDrawer);
        ligarAcoesDetalhe(detalheConteudo);
        Array.prototype.forEach.call(document.querySelectorAll('[data-ge-abrir-detalhe]'), function (botao) {
            botao.addEventListener('click', function () {
                var id = botao.getAttribute('data-ge-abrir-detalhe');
                getJson(detalheConteudo.getAttribute('data-ge-detalhe-api') + '?id=' + encodeURIComponent(id)).then(function (result) {
                    if (!result.ok || !result.payload.data) {
                        window.location.href = '/frame.php?page=gestaoexpedicoesdetalhe&id=' + encodeURIComponent(id);
                        return;
                    }
                    detalheAtualId = id;
                    montarDetalhe(result.payload.data, detalheConteudo, !!result.payload.data.pode_cancelar);
                    abrirDrawer(detalheDrawer, botao);
                });
            });
        });
        if (!(window.GeDrawerPortal && typeof window.GeDrawerPortal.mount === 'function')) {
            Array.prototype.forEach.call(detalheDrawer.querySelectorAll('[data-ge-close-drawer]'), function (botao) {
                botao.addEventListener('click', function () { detalheDrawer.close(); });
            });
        }
    }
    ligarAcoesDetalhe(document.getElementById('ge-detalhe-pagina'));

    if (root.getAttribute('data-page') === 'gestaoexpedicoes') {
        var filtroForm = document.querySelector('form.ge-filters[method="get"]');
        if (filtroForm) {
            var filtroTimer = null;
            function aplicarFiltros() {
                if (typeof filtroForm.requestSubmit === 'function') {
                    filtroForm.requestSubmit();
                } else {
                    filtroForm.submit();
                }
            }
            function agendarFiltros() {
                window.clearTimeout(filtroTimer);
                filtroTimer = window.setTimeout(aplicarFiltros, 2000);
            }
            Array.prototype.forEach.call(filtroForm.querySelectorAll('select'), function (campo) {
                campo.addEventListener('change', agendarFiltros);
            });
            Array.prototype.forEach.call(filtroForm.querySelectorAll('input'), function (campo) {
                campo.addEventListener('input', agendarFiltros);
                campo.addEventListener('change', agendarFiltros);
            });
            var botaoFiltrar = filtroForm.querySelector('.ge-filter-submit');
            if (botaoFiltrar) {
                botaoFiltrar.addEventListener('click', function () {
                    window.clearTimeout(filtroTimer);
                });
            }
        }
    }
}());
