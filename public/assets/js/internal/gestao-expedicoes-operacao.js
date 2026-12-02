(function () {
    'use strict';

    var root = document.getElementById('ge-admin');
    var form = document.getElementById('ge-form-expedicao');
    if (!root || !form) {
        return;
    }
    var csrf = root.getAttribute('data-csrf') || '';
    var processoId = document.getElementById('ge-processo-id');
    var processoNumero = document.getElementById('ge-processo-numero');
    var categoria = document.getElementById('ge-expedicao-categoria');
    var regra = document.getElementById('ge-expedicao-regra');
    var salvar = document.getElementById('ge-expedicao-salvar');
    var previsao = document.getElementById('ge-previsao');
    var previsaoLista = document.getElementById('ge-previsao-lista');
    var confirmacao = document.getElementById('ge-confirmacao');
    var confirmado = false;
    var enviando = false;
    var pedidoProcesso = 0;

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
        var ok = processoId.value !== '' && categoria.value !== '' && regra.value !== '' && document.getElementById('ge-expedicao-prioridade').value !== '';
        salvar.disabled = enviando || !ok;
        if (!ok && !enviando) {
            confirmado = false;
            confirmacao.classList.add('display-none');
            salvar.textContent = 'Revisar cadastro';
        }
    }

    function limparPrevisao() {
        previsao.hidden = true;
        previsaoLista.textContent = '';
        confirmado = false;
        confirmacao.classList.add('display-none');
        salvar.textContent = 'Revisar cadastro';
    }

    function desenharPrevisao(tarefas) {
        previsaoLista.textContent = '';
        (tarefas || []).forEach(function (tarefa) {
            var linha = document.createElement('div');
            linha.className = 'display-flex row row-full padding-x-sm padding-y-sm flex-wrap gap-y-sm';
            var titulo = document.createElement('div');
            titulo.className = 'col width-700';
            titulo.innerHTML = '<span class="minor-info">' + (tarefa.natureza === 'agrupadora' ? 'Tarefa agrupadora' : 'Tarefa') + '</span>'
                + '<span class="major-info"></span>';
            titulo.querySelector('.major-info').textContent = String(tarefa.titulo || '');
            var venc = document.createElement('div');
            venc.className = 'col width-400';
            venc.innerHTML = '<span class="minor-info">Vencimento estimado</span><span class="major-info"></span>';
            venc.querySelector('.major-info').textContent = tarefa.vencimento_em ? String(tarefa.vencimento_em) : 'Sem prazo';
            linha.appendChild(titulo);
            linha.appendChild(venc);
            previsaoLista.appendChild(linha);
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

    processoNumero.addEventListener('change', resolverProcesso);
    processoNumero.addEventListener('blur', resolverProcesso);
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
        if (!confirmado) {
            confirmado = true;
            confirmacao.classList.remove('display-none');
            salvar.textContent = 'Confirmar cadastro';
            return;
        }
        enviando = true;
        salvar.disabled = true;
        postJson(form.getAttribute('data-ge-criar'), {
            processo_id: processoId.value,
            categoria_id: categoria.value,
            regra_id: regra.value,
            prioridade: document.getElementById('ge-expedicao-prioridade').value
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
}());
