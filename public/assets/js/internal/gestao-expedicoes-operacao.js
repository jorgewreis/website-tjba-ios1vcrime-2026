(function () {
    'use strict';

    var root = document.getElementById('ge-admin');
    if (!root) {
        return;
    }
    ligarFiltrosOperacao();
    var form = document.getElementById('ge-form-expedicao');
    var csrf = root.getAttribute('data-csrf') || '';
    var pageApi = window.App && window.App.Page ? window.App.Page : null;
    var processoId = document.getElementById('ge-processo-id');
    var processoNumero = document.getElementById('ge-processo-numero');
    var categoria = document.getElementById('ge-expedicao-categoria');
    var regra = document.getElementById('ge-expedicao-regra');
    var salvar = document.getElementById('ge-expedicao-salvar');
    var previsao = document.getElementById('ge-previsao');
    var previsaoEstadoPai = document.getElementById('ge-previsao-estado-pai');
    var previsaoLista = document.getElementById('ge-previsao-lista');
    var previsaoVencimentos = document.getElementById('ge-previsao-vencimentos');
    var drawer = document.getElementById('ge-expedicao-drawer');
    var enviando = false;
    var pedidoProcesso = 0;
    var processoDigitosResolvido = '';
    var processoResolvidoPorId = false;
    var processoResolucaoPromessa = null;

    var ROTULOS_ESTADO = {
        bloqueada: 'Bloqueada',
        planejada: 'Planejada',
        a_fazer: 'A fazer',
        em_andamento: 'Em andamento',
        pendente: 'Pendente',
        concluida: 'Concluída',
        cancelada: 'Cancelada'
    };
    var SITUACOES_ABERTAS = ['planejada', 'a_fazer', 'em_andamento', 'pendente'];

    if (!root.dataset.geToastFlushed && pageApi && typeof pageApi.flushPostReloadToast === 'function') {
        root.dataset.geToastFlushed = '1';
        pageApi.flushPostReloadToast();
    }

    function ligarFiltrosOperacao() {
        var filtroForm = document.querySelector('form[data-ge-filtros-operacao="1"]');
        if (!filtroForm || filtroForm.getAttribute('data-ge-filtros-ligados') === '1') {
            return;
        }
        filtroForm.setAttribute('data-ge-filtros-ligados', '1');
        var filtroTimer = null;
        function aplicarFiltros() {
            filtroTimer = null;
            if (typeof filtroForm.requestSubmit === 'function') {
                try {
                    filtroForm.requestSubmit();
                    return;
                } catch (erroSubmit) {
                    filtroForm.submit();
                    return;
                }
            }
            filtroForm.submit();
        }
        function agendarFiltros() {
            window.clearTimeout(filtroTimer);
            filtroTimer = window.setTimeout(aplicarFiltros, 2000);
        }
        function campoDeFiltro(alvo) {
            if (!alvo || !filtroForm.contains(alvo) || alvo.disabled) {
                return false;
            }
            var tag = alvo.tagName;
            if (tag === 'SELECT' || tag === 'TEXTAREA') {
                return true;
            }
            if (tag !== 'INPUT') {
                return false;
            }
            var tipo = String(alvo.getAttribute('type') || 'text').toLowerCase();
            return tipo !== 'hidden' && tipo !== 'submit' && tipo !== 'button' && tipo !== 'reset' && tipo !== 'image';
        }
        filtroForm.addEventListener('change', function (event) {
            if (campoDeFiltro(event.target)) {
                agendarFiltros();
            }
        });
        filtroForm.addEventListener('input', function (event) {
            if (campoDeFiltro(event.target)) {
                agendarFiltros();
            }
        });
        filtroForm.addEventListener('submit', function () {
            window.clearTimeout(filtroTimer);
            filtroTimer = null;
        });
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

    function rotuloEstado(valor) {
        var chave = String(valor || '');
        return ROTULOS_ESTADO[chave] || chave;
    }

    function isSituacaoAberta(situacao) {
        return SITUACOES_ABERTAS.indexOf(String(situacao || '')) !== -1;
    }

    function prioridadeAtual() {
        if (!form) {
            return '';
        }
        var selecionada = form.querySelector('input[name="prioridade"]:checked');
        return selecionada ? selecionada.value : '';
    }

    function idGeValido(valor, prefixo) {
        var re = new RegExp('^' + prefixo + '-[A-Z0-9]{26}$');
        return re.test(String(valor || '').trim().toUpperCase());
    }

    function idGeNormalizar(valor) {
        return String(valor || '').trim().toUpperCase();
    }

    function digitosProcesso(valor) {
        return String(valor || '').replace(/\D/g, '');
    }

    function processoEstaLocalizado() {
        if (!processoId || !processoNumero || !idGeValido(processoId.value, 'PRC')) {
            return false;
        }
        var digitosAtuais = digitosProcesso(processoNumero.value);
        if (digitosAtuais === '' || processoDigitosResolvido === '') {
            return false;
        }
        if (digitosAtuais === processoDigitosResolvido) {
            return true;
        }
        return processoResolvidoPorId === true;
    }

    function dataVencimento(valor) {
        if (!valor) return 'Sem prazo';
        var data = new Date(String(valor).replace(' ', 'T') + (String(valor).includes('Z') ? '' : '-03:00'));
        if (Number.isNaN(data.getTime())) return String(valor);
        return new Intl.DateTimeFormat('pt-BR', {
            timeZone: 'America/Bahia', day: '2-digit', month: '2-digit', year: 'numeric'
        }).format(data);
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
        avisar('error', 'Erro', payload && payload.error ? String(payload.error) : 'Não foi possível concluir a operação.');
    }

    function recarregarPagina(message, destinoUrl) {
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

    function pronto() {
        if (!salvar || !processoId || !categoria || !regra) {
            return;
        }
        var ok = processoEstaLocalizado() && categoria.value !== '' && regra.value !== '' && prioridadeAtual() !== '';
        salvar.disabled = enviando || !ok;
    }

    function limparPrevisao() {
        if (!previsao || !previsaoLista || !previsaoVencimentos) {
            return;
        }
        previsao.hidden = true;
        if (previsaoEstadoPai) {
            previsaoEstadoPai.textContent = '';
        }
        previsaoLista.textContent = '';
        previsaoVencimentos.textContent = '';
    }

    function desenharPrevisao(tarefas, regraDados) {
        previsaoLista.textContent = '';
        previsaoVencimentos.textContent = '';
        if (previsaoEstadoPai) {
            var estadoPai = regraDados && regraDados.estado_inicial_tarefa_principal
                ? regraDados.estado_inicial_tarefa_principal
                : 'em_andamento';
            previsaoEstadoPai.textContent = 'Etapa inicial da tarefa pai: ' + rotuloEstado(estadoPai);
        }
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
            var papel = tarefa.natureza === 'agrupadora' ? 'Tarefa agrupadora' : 'Tarefa';
            var estadoTarefa = tarefa.estado_inicial ? ' · ' + rotuloEstado(tarefa.estado_inicial) : '';
            tipo.textContent = papel + estadoTarefa;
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
        resolverProcessoAsync().catch(function () {});
    }

    function resolverProcessoAsync() {
        if (!form || !processoNumero || !processoId) {
            return Promise.resolve(false);
        }
        var numero = String(processoNumero.value || '').trim();
        var digitosAtuais = digitosProcesso(numero);
        if (digitosAtuais === '') {
            processoId.value = '';
            processoDigitosResolvido = '';
            pronto();
            return Promise.resolve(false);
        }
        if (processoEstaLocalizado()) {
            pronto();
            return Promise.resolve(true);
        }
        if (processoResolucaoPromessa) {
            return processoResolucaoPromessa;
        }
        var pedido = ++pedidoProcesso;
        var digitosConsulta = digitosAtuais;
        if (digitosConsulta !== processoDigitosResolvido) {
            processoId.value = '';
            processoDigitosResolvido = '';
            processoResolvidoPorId = false;
        }
        pronto();
        processoResolucaoPromessa = getJson(
            form.getAttribute('data-ge-processo') + '?numero=' + encodeURIComponent(numero)
        ).then(function (result) {
            processoResolucaoPromessa = null;
            if (pedido !== pedidoProcesso) {
                return processoEstaLocalizado();
            }
            if (!result.ok || !result.payload.data) {
                erro(result.payload);
                processoDigitosResolvido = '';
                processoResolvidoPorId = false;
                pronto();
                return false;
            }
            var idResolvido = String(result.payload.data.id || '').trim().toUpperCase();
            if (!idGeValido(idResolvido, 'PRC')) {
                processoId.value = '';
                processoDigitosResolvido = '';
                processoResolvidoPorId = false;
                erro({ error: 'Identificador inválido.' });
                pronto();
                return false;
            }
            processoId.value = idResolvido;
            var numeroRetornado = String(result.payload.data.numero_processo || '');
            var digitosRetornados = digitosProcesso(numeroRetornado);
            if (digitosRetornados !== '' && digitosRetornados === digitosConsulta) {
                processoNumero.value = numeroRetornado;
            }
            processoDigitosResolvido = digitosConsulta;
            processoResolvidoPorId = true;
            var ajuda = document.getElementById('ge-processo-ajuda');
            if (ajuda) {
                ajuda.textContent = result.payload.data.vara_nome || 'Processo localizado no cadastro.';
            }
            pronto();
            return processoEstaLocalizado();
        }).catch(function () {
            processoResolucaoPromessa = null;
            return processoEstaLocalizado();
        });
        return processoResolucaoPromessa;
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
            desenharPrevisao(result.payload.data.tarefas || [], result.payload.data.regra || null);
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
        if (!dialogo.showModal) {
            return;
        }
        if (dialogo.open) {
            dialogo.classList.add('ge-drawer-open');
            return;
        }
        dialogo.classList.remove('ge-drawer-open');
        dialogo.showModal();
        void dialogo.offsetWidth;
        dialogo.classList.add('ge-drawer-open');
        window.requestAnimationFrame(function () {
            dialogo.classList.add('ge-drawer-open');
        });
    }

    function abrirPainelCadastro(acionador) {
        if (form) {
            form.reset();
            if (processoId) {
                processoId.value = '';
            }
            processoDigitosResolvido = '';
            processoResolvidoPorId = false;
            processoResolucaoPromessa = null;
            if (regra) {
                regra.innerHTML = '<option value="">Selecione o tipo primeiro</option>';
                regra.disabled = true;
            }
            pedidoProcesso += 1;
            var ajuda = document.getElementById('ge-processo-ajuda');
            if (ajuda) {
                ajuda.textContent = 'Informe o número completo do processo.';
            }
            limparPrevisao();
            pronto();
        }
        abrirDrawer(drawer, acionador);
    }

    if (drawer) {
        garantirDrawerNoPortal(drawer);
        if (root.getAttribute('data-page') === 'gestaoexpedicoescreate'
            && window.GeDrawerPortal && typeof window.GeDrawerPortal.setCloseHandler === 'function') {
            window.GeDrawerPortal.setCloseHandler(drawer, function () {
                window.location.href = '/frame.php?page=gestaoexpedicoes';
            });
        }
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
        if (drawer.hasAttribute('data-ge-auto-open')) {
            abrirDrawer(drawer, null);
        }
    }

    if (form && processoNumero && processoId && categoria && regra && salvar) {
        processoNumero.addEventListener('change', resolverProcesso);
        processoNumero.addEventListener('blur', resolverProcesso);
        processoNumero.addEventListener('input', function () {
            processoId.value = '';
            processoDigitosResolvido = '';
            processoResolvidoPorId = false;
            var ajuda = document.getElementById('ge-processo-ajuda');
            if (ajuda) {
                ajuda.textContent = 'Informe o número completo do processo.';
            }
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
                avisar('error', 'Erro', 'Preencha processo, tipo, regra e prioridade.');
                return;
            }
            enviando = true;
            salvar.disabled = true;
            function enviarCadastroExpedicao() {
                var procId = String(processoId.value || '').trim().toUpperCase();
                var catId = String(categoria.value || '').trim().toUpperCase();
                var regId = String(regra.value || '').trim().toUpperCase();
                if (!processoEstaLocalizado() || !idGeValido(procId, 'PRC')) {
                    enviando = false;
                    avisar('error', 'Erro', 'Localize o processo pelo número antes de cadastrar.');
                    pronto();
                    return;
                }
                if (!idGeValido(catId, 'ECA') || !idGeValido(regId, 'EGR')) {
                    enviando = false;
                    avisar('error', 'Erro', 'Selecione tipo e regra válidos antes de cadastrar.');
                    pronto();
                    return;
                }
                postJson(form.getAttribute('data-ge-criar'), {
                    processo_id: procId,
                    categoria_id: catId,
                    regra_id: regId,
                    prioridade: prioridadeAtual()
                }).then(function (result) {
                    if (!result.ok) {
                        enviando = false;
                        erro(result.payload);
                        pronto();
                        return;
                    }
                    recarregarPagina('Expedição cadastrada.', '/frame.php?page=gestaoexpedicoes');
                });
            }
            if (processoEstaLocalizado()) {
                enviarCadastroExpedicao();
                return;
            }
            resolverProcessoAsync().then(function (processoOk) {
                if (!processoOk && !processoEstaLocalizado()) {
                    enviando = false;
                    avisar('error', 'Erro', 'Localize o processo pelo número antes de cadastrar.');
                    pronto();
                    return;
                }
                enviarCadastroExpedicao();
            });
        });
    }

    var detalheAtualId = '';
    var detalheCarregando = false;
    var detalheDrawer = document.getElementById('ge-detalhe-drawer');
    var detalheConteudo = document.getElementById('ge-detalhe-conteudo');

    function urlDetalhe(escopo, atributo) {
        var direta = escopo ? escopo.getAttribute(atributo) : '';
        if (direta) {
            return direta;
        }
        return detalheConteudo ? (detalheConteudo.getAttribute(atributo) || '') : '';
    }

    function resumoSubtarefas(tarefas) {
        var executaveis = (tarefas || []).filter(function (tarefa) {
            return String((tarefa && tarefa.natureza) || '') === 'executavel';
        });
        var total = executaveis.length;
        var concluidas = executaveis.filter(function (tarefa) {
            return String((tarefa && tarefa.status) || '') === 'concluida';
        }).length;
        return {
            total: total,
            concluidas: concluidas,
            percentual: total > 0 ? Math.min(100, Math.round((concluidas / total) * 100)) : 0
        };
    }

    function iconeListagemStatus(status) {
        if (status === 'em_andamento') return 'status-em-andamento.png';
        if (status === 'pendente') return 'status-pendente.png';
        if (status === 'concluida') return 'status-concluido.png';
        if (status === 'cancelada') return 'status-cancelado.png';
        return 'status-planejado.png';
    }

    function statusVisualLista(situacao, tarefas) {
        if (situacao === 'em_andamento' || situacao === 'concluida' || situacao === 'cancelada') {
            return situacao;
        }
        var abertos = { em_andamento: 0, a_fazer: 1, pendente: 2, planejada: 3, bloqueada: 4 };
        var escolhida = null;
        var rank = 99;
        (tarefas || []).forEach(function (tarefa) {
            if (String((tarefa && tarefa.natureza) || '') !== 'executavel') {
                return;
            }
            var status = String((tarefa && tarefa.status) || '');
            if (!Object.prototype.hasOwnProperty.call(abertos, status)) {
                return;
            }
            if (escolhida === null || abertos[status] < rank) {
                escolhida = status;
                rank = abertos[status];
            }
        });
        return escolhida || situacao || 'a_fazer';
    }

    function nomeResponsavelLista(tarefas) {
        var abertos = ['em_andamento', 'a_fazer', 'pendente', 'planejada', 'bloqueada'];
        var aberto = '';
        var agrupadora = '';
        var concluida = '';
        (tarefas || []).forEach(function (tarefa) {
            var nome = String((tarefa && tarefa.responsavel_nome) || '').trim();
            if (nome === '') {
                return;
            }
            if (String(tarefa.natureza || '') === 'agrupadora') {
                agrupadora = nome;
                return;
            }
            if (String(tarefa.natureza || '') !== 'executavel') {
                return;
            }
            if (aberto === '' && abertos.indexOf(String(tarefa.status || '')) !== -1) {
                aberto = nome;
            }
            if (String(tarefa.status || '') === 'concluida') {
                concluida = nome;
            }
        });
        return aberto || agrupadora || concluida;
    }

    function atualizarProgressoLinha(expedicaoId, tarefas, expedicao) {
        expedicaoId = idGeNormalizar(expedicaoId);
        if (!expedicaoId) {
            return;
        }
        var linha = root.querySelector('tr[data-ge-expedicao-id="' + expedicaoId + '"]');
        if (!linha) {
            var abrir = root.querySelector('button[data-ge-abrir-detalhe="' + expedicaoId + '"]');
            linha = abrir ? abrir.closest('tr') : null;
        }
        if (!linha) {
            return;
        }
        var resumo = resumoSubtarefas(tarefas);
        var progress = linha.querySelector('.ge-progress');
        if (progress) {
            var count = progress.querySelector('.ge-progress-count');
            var fill = progress.querySelector('.ge-progress-fill');
            if (count) {
                count.textContent = resumo.concluidas + '/' + resumo.total;
            }
            if (fill) {
                fill.style.width = resumo.percentual + '%';
            }
            progress.setAttribute('aria-label', resumo.concluidas + ' de ' + resumo.total + ' etapas concluídas');
        }
        var situacao = String((expedicao && expedicao.situacao) || '');
        if (situacao !== '') {
            var icone = linha.querySelector('[data-ge-status-icon]');
            if (icone) {
                icone.src = '/assets/icons/gestao-expedicoes/status/' + iconeListagemStatus(statusVisualLista(situacao, tarefas));
            }
            var rotulo = linha.querySelector('[data-ge-situacao-rotulo]');
            if (rotulo) {
                rotulo.textContent = rotuloEstado(situacao);
            }
        }
        var nome = nomeResponsavelLista(tarefas);
        var nomeEl = linha.querySelector('.ge-responsible-name');
        if (nomeEl && nome !== '') {
            nomeEl.textContent = nome;
        }
    }

    function recarregarDetalhe() {
        if (detalheDrawer && detalheDrawer.open && detalheAtualId && detalheConteudo) {
            avisar('success', 'Sucesso', 'Atualizado.');
            getJson(detalheConteudo.getAttribute('data-ge-detalhe-api') + '?id=' + encodeURIComponent(detalheAtualId)).then(function (result) {
                if (!result.ok || !result.payload.data) {
                    window.location.reload();
                    return;
                }
                montarDetalhe(result.payload.data, detalheConteudo, !!result.payload.data.pode_cancelar);
                atualizarProgressoLinha(detalheAtualId, result.payload.data.tarefas || [], result.payload.data.expedicao || null);
            });
            return;
        }
        recarregarPagina('Atualizado.');
    }

    function acaoTarefa(url, body) {
        return postJson(url, body).then(function (result) {
            if (!result.ok) {
                erro(result.payload);
                return false;
            }
            recarregarDetalhe();
            return true;
        });
    }

    function htmlEscape(valor) {
        return String(valor || '').replace(/[&<>"']/g, function (ch) {
            return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[ch];
        });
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

    function textoPrazoTarefa(tarefa) {
        var raw = String((tarefa && tarefa.vencimento_em) || '').trim();
        if (!raw) {
            return { texto: 'Sem prazo', atrasada: false };
        }
        var data = new Date(raw.replace(' ', 'T') + (raw.includes('Z') ? '' : '-03:00'));
        if (Number.isNaN(data.getTime())) {
            return { texto: raw, atrasada: false };
        }
        var texto = new Intl.DateTimeFormat('pt-BR', {
            timeZone: 'America/Bahia',
            day: '2-digit',
            month: '2-digit',
            year: 'numeric',
            hour: '2-digit',
            minute: '2-digit'
        }).format(data);
        var status = String((tarefa && tarefa.status) || '');
        var aberta = ['pendente', 'planejada', 'a_fazer', 'em_andamento', 'bloqueada'].indexOf(status) !== -1;
        var atrasada = aberta && data.getTime() < Date.now();
        if (atrasada) {
            texto += ' · atrasada';
        }
        return { texto: texto, atrasada: atrasada };
    }

    function htmlBarraSubtarefas(resumo) {
        return '<span class="ge-progress" role="img" aria-label="' + resumo.concluidas + ' de ' + resumo.total + ' subtarefas concluídas">'
            + '<span class="ge-progress-count">' + resumo.concluidas + '/' + resumo.total + '</span>'
            + '<span class="ge-progress-track" aria-hidden="true"><span class="ge-progress-fill" style="width:' + resumo.percentual + '%"></span></span></span>';
    }

    function htmlCardTarefaDetalhe(tarefa, podeCancelar, situacaoAberta, resumoPai) {
        var status = String(tarefa.status || '');
        var id = htmlEscape(tarefa.id);
        var titulo = htmlEscape(tarefa.titulo);
        var tituloAria = htmlEscape(tarefa.titulo);
        var ordem = htmlEscape(tarefa.ordem);
        var responsavel = htmlEscape(tarefa.responsavel_nome || 'Não atribuído');
        var prazo = textoPrazoTarefa(tarefa);
        var acoes = '';
        if (tarefa.natureza === 'executavel') {
            if (['pendente', 'planejada', 'a_fazer'].indexOf(status) !== -1) {
                acoes += '<button type="button" class="btn btn-secondary-outline ge-row-link" data-ge-iniciar-tarefa="' + id + '" aria-label="Iniciar tarefa ' + tituloAria + '">Iniciar</button>';
            }
            if (['pendente', 'planejada', 'a_fazer', 'em_andamento'].indexOf(status) !== -1) {
                acoes += '<button type="button" class="btn btn-primary ge-row-link ge-row-link--primary" data-ge-concluir-tarefa="' + id + '" aria-label="Concluir tarefa ' + tituloAria + '">Concluir</button>';
            }
            if (podeCancelar && situacaoAberta && status !== 'concluida' && status !== 'cancelada') {
                acoes += '<button type="button" class="btn btn-danger-outline ge-row-link ge-row-link--danger" data-ge-cancelar-tarefa="' + id + '" aria-label="Cancelar tarefa ' + tituloAria + '">Cancelar</button>';
            }
        } else {
            acoes = htmlBarraSubtarefas(resumoPai || { concluidas: 0, total: 0, percentual: 0 })
                + '<span class="ge-badge ge-badge--muted">Agrupadora</span>';
        }
        var classeCard = 'ge-task-card ge-task-' + htmlEscape(status) + (prazo.atrasada ? ' ge-task-atrasada' : '');
        return '<li class="' + classeCard + '" role="listitem">'
            + '<div class="ge-task-card__primary">'
            + '<span class="ge-task-card__ordem" aria-label="Ordem ' + ordem + '">' + ordem + '</span>'
            + '<div class="ge-task-card__copy"><strong>' + titulo + '</strong><small>' + responsavel + '</small></div>'
            + '</div>'
            + '<div class="ge-task-card__meta">'
            + '<div class="ge-task-card__meta-item"><span class="ge-task-card__meta-label">Estado</span><span class="ge-badge ' + classeBadgeEstado(status) + '">' + htmlEscape(rotuloEstado(status)) + '</span></div>'
            + '<div class="ge-task-card__meta-item ge-task-card__prazo"><span class="ge-task-card__meta-label">Vencimento</span><span>' + htmlEscape(prazo.texto) + '</span></div>'
            + '<div class="ge-task-card__actions">' + acoes + '</div>'
            + '</div></li>';
    }

    function montarDetalhe(data, destino, podeCancelar) {
        var tarefas = data.tarefas || [];
        var historico = data.historico || [];
        var processo = data.processo || {};
        var expedicao = data.expedicao || {};
        var situacaoAberta = isSituacaoAberta(expedicao.situacao);
        var resumoPai = resumoSubtarefas(tarefas);
        var cards = tarefas.map(function (tarefa) {
            return htmlCardTarefaDetalhe(tarefa, podeCancelar, situacaoAberta, resumoPai);
        }).join('');
        var listaTarefas = tarefas.length
            ? '<ul class="ge-task-list" role="list" tabindex="0" aria-label="Tarefas da expedição">' + cards + '</ul>'
            : '<div class="ge-empty"><h2>Nenhuma tarefa</h2></div>';
        var hist = historico.map(function (item) {
            return '<li class="ge-preview-step"><span class="ge-step-copy"><small>' + htmlEscape(item.ocorrido_em) + '</small><strong>' + htmlEscape(item.evento) + '</strong></span></li>';
        }).join('');
        destino.innerHTML = '<div class="ge-detail-meta"><span><strong>' + htmlEscape(processo.numero_processo) + '</strong> · ' + htmlEscape(processo.classe_nome || 'Classe não informada') + ' · ' + htmlEscape(rotuloEstado(expedicao.situacao)) + '</span>'
            + (podeCancelar && situacaoAberta ? '<button type="button" class="btn btn-danger-outline ge-danger" data-ge-cancelar-expedicao-id="' + htmlEscape(expedicao.id) + '">Cancelar expedição</button>' : '')
            + '</div>'
            + '<div class="ge-list ge-list--tasks">' + listaTarefas + '</div>'
            + '<h3 class="ge-detail-section-title">Histórico</h3><ol class="ge-preview ge-history-list">' + (hist || '<li class="ge-preview-step"><span class="ge-step-copy"><small>Sem registros</small><strong>Nenhuma alteração registrada.</strong></span></li>') + '</ol>';
    }

    function ligarAcoesDetalhe(escopo) {
        if (!escopo) {
            return;
        }
        var acaoEmAndamento = false;
        escopo.addEventListener('click', function (event) {
            if (acaoEmAndamento) {
                return;
            }
            var iniciar = event.target.closest('button[data-ge-iniciar-tarefa]');
            var concluir = event.target.closest('button[data-ge-concluir-tarefa]');
            var cancelarTarefa = event.target.closest('button[data-ge-cancelar-tarefa]');
            var cancelarExp = event.target.closest('button[data-ge-cancelar-expedicao-id]');
            var botao = null;
            var url = '';
            var body = null;

            if (iniciar && escopo.contains(iniciar)) {
                botao = iniciar;
                url = urlDetalhe(escopo, 'data-ge-url-iniciar');
                body = { tarefa_id: idGeNormalizar(iniciar.getAttribute('data-ge-iniciar-tarefa')) };
            } else if (concluir && escopo.contains(concluir)) {
                botao = concluir;
                url = urlDetalhe(escopo, 'data-ge-url-concluir');
                body = { tarefa_id: idGeNormalizar(concluir.getAttribute('data-ge-concluir-tarefa')) };
            } else if (cancelarTarefa && escopo.contains(cancelarTarefa)) {
                botao = cancelarTarefa;
                url = urlDetalhe(escopo, 'data-ge-url-cancelar-tarefa');
                body = { tarefa_id: idGeNormalizar(cancelarTarefa.getAttribute('data-ge-cancelar-tarefa')) };
            } else if (cancelarExp && escopo.contains(cancelarExp)) {
                botao = cancelarExp;
                url = urlDetalhe(escopo, 'data-ge-url-cancelar-expedicao');
                body = { expedicao_id: idGeNormalizar(cancelarExp.getAttribute('data-ge-cancelar-expedicao-id')) };
            } else {
                return;
            }

            if (botao.disabled) {
                return;
            }
            if (!url) {
                erro({ error: 'Identificador inválido.' });
                return;
            }
            if (body.tarefa_id && !idGeValido(body.tarefa_id, 'GET')) {
                erro({ error: 'Identificador inválido.' });
                return;
            }
            if (body.expedicao_id && !idGeValido(body.expedicao_id, 'GEX')) {
                erro({ error: 'Identificador inválido.' });
                return;
            }
            if (!body.tarefa_id && !body.expedicao_id) {
                erro({ error: 'Identificador inválido.' });
                return;
            }
            acaoEmAndamento = true;
            botao.disabled = true;
            acaoTarefa(url, body).then(function (ok) {
                acaoEmAndamento = false;
                if (!ok) {
                    botao.disabled = false;
                }
            });
        });
    }

    function abrirDetalheExpedicao(botao) {
        if (!detalheDrawer || !detalheConteudo || detalheCarregando) {
            return;
        }
        var id = idGeNormalizar(botao.getAttribute('data-ge-abrir-detalhe'));
        if (id === '' || !idGeValido(id, 'GEX')) {
            return;
        }
        var api = detalheConteudo.getAttribute('data-ge-detalhe-api') || '';
        if (api === '') {
            return;
        }
        detalheCarregando = true;
        botao.disabled = true;
        getJson(api + '?id=' + encodeURIComponent(id)).then(function (result) {
            detalheCarregando = false;
            botao.disabled = false;
            if (!result.ok || !result.payload.data) {
                window.location.href = '/frame.php?page=gestaoexpedicoesdetalhe&id=' + encodeURIComponent(id);
                return;
            }
            detalheAtualId = id;
            montarDetalhe(result.payload.data, detalheConteudo, !!result.payload.data.pode_cancelar);
            atualizarProgressoLinha(id, result.payload.data.tarefas || [], result.payload.data.expedicao || null);
            abrirDrawer(detalheDrawer, botao);
        });
    }

    if (detalheDrawer && detalheConteudo) {
        garantirDrawerNoPortal(detalheDrawer);
        ligarAcoesDetalhe(detalheConteudo);
        if (!(window.GeDrawerPortal && typeof window.GeDrawerPortal.mount === 'function')) {
            Array.prototype.forEach.call(detalheDrawer.querySelectorAll('[data-ge-close-drawer]'), function (botao) {
                botao.addEventListener('click', function () { detalheDrawer.close(); });
            });
        }
    }
    ligarAcoesDetalhe(document.getElementById('ge-detalhe-pagina-root') || document.getElementById('ge-detalhe-pagina'));

    document.addEventListener('click', function (event) {
        var alvo = event.target;
        if (!alvo || typeof alvo.closest !== 'function') {
            return;
        }
        var criar = alvo.closest('#ge-open-create, #ge-empty-create');
        if (criar && drawer) {
            event.preventDefault();
            abrirPainelCadastro(criar);
            return;
        }
        var botao = alvo.closest('button[data-ge-abrir-detalhe]');
        if (botao && detalheDrawer && detalheConteudo) {
            event.preventDefault();
            abrirDetalheExpedicao(botao);
        }
    }, true);
}());
