(() => {
    'use strict';
    const painel = document.querySelector('[data-ficha-datajud]');
    if (!painel) return;
    const status = painel.querySelector('[data-ficha-status]');
    const consultarBotao = painel.querySelector('[data-ficha-consultar]');
    const tentar = painel.querySelector('[data-ficha-tentar]');
    const recentes = painel.querySelector('[data-ficha-recentes]');
    const historico = painel.querySelector('[data-ficha-historico]');
    const todas = painel.querySelector('[data-ficha-todas]');
    const djenStatus = painel.querySelector('[data-ficha-djen-status]');
    const djenTentar = painel.querySelector('[data-ficha-djen-tentar]');
    const vincular = painel.querySelector('[data-ficha-vincular]');
    const consultarRegistros = painel.querySelector('[data-ficha-consultar-registros]');
    const avisoEspera = painel.querySelector('[data-ficha-registros-espera]');
    const selecaoTexto = painel.querySelector('[data-ficha-registro-selecionado]');
    const secaoRegistros = document.querySelector('[data-ficha-registros]');
    const listaRegistros = secaoRegistros?.querySelector('[data-ficha-registros-lista]');
    const visualizar = secaoRegistros?.querySelector('[data-ficha-visualizar]');
    let registros = [], datajudAmbiguo = false, esperasRegistros = 0;
    let datajudClasse = false, datajudVara = false;
    let datajudFinalizado = false, datajudRestrito = false, publicacaoEncontrada = null, respostaDatajud = null;
    const formato = new Intl.DateTimeFormat('pt-BR', {dateStyle:'short', timeZone:'America/Bahia'});
    let dadosMov = [], carregando = false;
    function texto(chave, valor) {
        if (typeof valor !== 'string' || !valor.trim()) return;
        const alvo = document.querySelector('[data-ficha-' + chave + ']');
        if (alvo) alvo.textContent = valor;
    }
    function padronizar(valor) {
        if (typeof valor !== 'string') return '';
        const limpo = valor.trim().replace(/\s+/gu, ' ');
        const letras = Array.from(limpo).filter(letra => /\p{L}/u.test(letra));
        const maiusculas = letras.filter(letra => letra === letra.toLocaleUpperCase('pt-BR'));
        if (!letras.length || maiusculas.length / letras.length < 0.8) return limpo;
        const excecoes = new Set(['de','da','do','das','dos','e','em','na','no']);
        const siglas = new Set(['TJBA','CNJ','STJ','STF','TRF','PJE','MP','MPBA']);
        return limpo.split(' ').map((palavra, i) => {
            if (siglas.has(palavra) || /^[IVX]{2,}$/.test(palavra)) return palavra;
            const minuscula = palavra.toLocaleLowerCase('pt-BR');
            if (i && excecoes.has(minuscula)) return minuscula;
            return minuscula.replace(/\p{L}/u, letra => letra.toLocaleUpperCase('pt-BR'));
        }).join(' ');
    }
    function preencherVazio(chave, valor, remotoDatajud = false) {
        if (painel.dataset['ficha' + (chave === 'classe' ? 'Classe' : 'Vara') + 'Preenchida'] === '1') return;
        if (!remotoDatajud && (datajudRestrito || (chave === 'classe' ? datajudClasse : datajudVara))) return;
        const normalizado = padronizar(valor);
        if (!normalizado) return;
        texto(chave, normalizado);
        if (remotoDatajud) { if (chave === 'classe') datajudClasse = true; else datajudVara = true; }
    }
    function camposVinculaveis() {
        if (!publicacaoEncontrada || !datajudFinalizado || datajudRestrito || datajudAmbiguo) return [];
        const campos = [];
        if (painel.dataset.fichaClassePreenchida !== '1' && !datajudClasse && publicacaoEncontrada.codigo_classe && publicacaoEncontrada.classe) campos.push('classe');
        if (painel.dataset.fichaVaraPreenchida !== '1' && !datajudVara && publicacaoEncontrada.orgao) campos.push('vara');
        return campos;
    }
    function camposDatajudVinculaveis() {
        if (!datajudFinalizado || datajudRestrito || datajudAmbiguo || !respostaDatajud) return [];
        const campos = [];
        if (painel.dataset.fichaClassePreenchida !== '1' && datajudClasse) campos.push('classe');
        if (painel.dataset.fichaVaraPreenchida !== '1' && datajudVara) campos.push('vara');
        if (painel.dataset.fichaAssuntosPreenchidos !== '1' && Array.isArray(respostaDatajud.assuntos) && respostaDatajud.assuntos.some(v => typeof v === 'string' && v.trim())) campos.push('assuntos');
        return campos;
    }
    function atualizarVincular() {
        if (vincular) vincular.hidden = camposVinculaveis().length + camposDatajudVinculaveis().length === 0;
    }
    function exibirDadosComplementares() {
        if (!datajudFinalizado || !publicacaoEncontrada || datajudRestrito || datajudAmbiguo) return;
        preencherVazio('classe', publicacaoEncontrada.classe);
        preencherVazio('vara', publicacaoEncontrada.orgao);
        atualizarVincular();
    }
    function combinarAssuntos(remotos) {
        if (!Array.isArray(remotos)) return;
        const alvo = document.querySelector('[data-ficha-assuntos]');
        const raw = painel.dataset.fichaAssuntosLocais ?? alvo?.dataset?.fichaAssuntosLocais ?? '[]';
        let locais = [];
        try {
            const dadosLocais = JSON.parse(raw);
            if (Array.isArray(dadosLocais)) locais = dadosLocais;
        } catch (_) {
            // Mantém compatibilidade com fichas anteriores sem a lista local em JSON.
        }

        const rotulos = [];
        const vistos = new Set();
        for (const valor of [...remotos, ...locais]) {
            if (typeof valor !== 'string' || !valor.trim()) continue;
            const rotulo = valor.trim();
            const chave = rotulo.normalize('NFC').replace(/\s+/g, ' ').toLocaleLowerCase('pt-BR');
            if (vistos.has(chave)) continue;
            vistos.add(chave);
            rotulos.push(rotulo);
        }
        // Sem rótulos válidos, o texto já renderizado no servidor fica intacto.
        texto('assuntos', rotulos.join('; '));
    }
    function preencher(lista, movimentos) {
        lista.replaceChildren(...movimentos.map(mov => {
            const item = document.createElement('li');
            const data = document.createElement('span');
            data.className = 'ficha-data';
            data.textContent = Number.isFinite(mov.instante) ? formato.format(mov.instante) : 'Data não informada';
            const nome = document.createElement('strong');
            nome.textContent = mov.nome;
            item.append(data, nome);
            if (mov.codigo !== null && mov.codigo !== undefined && String(mov.codigo).trim()) {
                const codigo = document.createElement('span');
                codigo.className = 'ficha-movimento-codigo';
                codigo.textContent = 'Código TPU: ' + String(mov.codigo);
                item.append(codigo);
            }
            if (typeof mov.orgao === 'string' && mov.orgao.trim()) {
                const orgao = document.createElement('span');
                orgao.className = 'ficha-data';
                orgao.textContent = mov.orgao;
                item.append(orgao);
            }
            return item;
        }));
    }
    historico.addEventListener('toggle', () => {
        recentes.hidden = historico.open;
        historico.querySelector('summary').textContent = historico.open
            ? 'Mostrar apenas as recentes' : 'Ver todas as movimentações';
        if (historico.open && !todas.children.length) preencher(todas, dadosMov);
    });
    const falhas = Object.freeze({
        datajud_local_throttled: [429, 'Aguarde antes de iniciar outra consulta ao DataJud.', true],
        datajud_throttled: [503, 'O DataJud limitou a consulta. Aguarde antes de tentar novamente.', true],
        datajud_incomplete: [503, 'O DataJud retornou uma consulta incompleta. Aguarde antes de tentar novamente.', true],
        datajud_transport: [503, 'Não foi possível conectar ao DataJud. Aguarde antes de tentar novamente.', true],
        datajud_unavailable: [503, 'O DataJud está temporariamente indisponível. Aguarde antes de tentar novamente.', true],
        datajud_authorization: [502, 'O DataJud recusou a autenticação da integração. Informe a equipe responsável.', false],
        datajud_not_configured: [503, 'A integração do DataJud não está configurada. Informe a equipe responsável.', false],
        datajud_ambiguous: [409, 'O DataJud retornou mais de um registro. Confira a ficha na fonte institucional.', false],
        datajud_not_queryable: [422, 'Este processo não pôde ser consultado no DataJud. Confira o cadastro.', false]
    });

    async function consultar() {
        if (carregando) return;
        carregando = true;
        datajudFinalizado = false;
        respostaDatajud = null;
        atualizarVincular();
        tentar.hidden = true;
        if (consultarRegistros) consultarRegistros.hidden = true;
        if (avisoEspera) avisoEspera.hidden = true;
        if (consultarBotao) consultarBotao.hidden = true;
        status.textContent = 'Consultando o DataJud…';
        try {
            const res = await fetch('/api/processos/datajud-ficha.php', {
                method:'POST', credentials:'same-origin', cache:'no-store',
                headers:{'Content-Type':'application/json'},
                body:JSON.stringify({processo_id:painel.dataset.fichaDatajud})
            });
            const dados = await res.json();
            if (!res.ok) {
                const code = dados?.estado === 'erro' && typeof dados.code === 'string' ? dados.code : '';
                const falha = Object.hasOwn(falhas, code) ? falhas[code] : null;
                if (!falha || res.status !== falha[0]) throw new Error('Consulta indisponível');
                if (code === 'datajud_ambiguous') {
                    datajudAmbiguo = true;
                    if (consultarRegistros) consultarRegistros.hidden = false;
                    if (avisoEspera) avisoEspera.hidden = false;
                    atualizarVincular();
                }
                const espera = Number.isSafeInteger(dados.retry_after) && dados.retry_after > 0
                    && (code === 'datajud_throttled' || code === 'datajud_local_throttled') ? dados.retry_after : null;
                status.textContent = espera ? falha[1] + ' Tempo de espera: ' + espera + ' s.' : falha[1];
                tentar.hidden = !falha[2];
                return;
            }
            if (dados?.estado !== 'restrito' && dados?.estado !== 'disponivel' && dados?.estado !== 'indisponivel') {
                throw new Error('Resposta de consulta inválida');
            }
            if (dados.estado === 'restrito') {
                datajudRestrito = true;
                if (painel.dataset.fichaClassePreenchida === '0') texto('classe', 'Não informada');
                if (painel.dataset.fichaVaraPreenchida === '0') texto('vara', 'Não informada');
                if (djenStatus) djenStatus.textContent = 'Dados complementares indisponíveis por restrição.';
                atualizarVincular();
                const aviso = document.querySelector('[data-ficha-sigilo-datajud]');
                if (aviso) {
                    const classificacao = typeof dados.sigilo === 'string' && dados.sigilo.trim();
                    aviso.textContent = 'Restrição indicada pelo DataJud · ' + (classificacao || 'nível não informado');
                    aviso.hidden = false;
                    const rotulo = document.getElementById('ficha-sigilo-datajud-rotulo');
                    if (rotulo) rotulo.hidden = false;
                }
                status.textContent = 'Histórico indisponível na base pública por sigilo.';
                return;
            }
            if (dados.estado !== 'disponivel') {
                status.textContent = 'Não há dados públicos verificáveis para este processo.';
                return;
            }
            datajudAmbiguo = false;
            respostaDatajud = dados;
            preencherVazio('vara', dados.vara, true);
            texto('grau', typeof dados.grau === 'string' && dados.grau.trim() ? dados.grau : 'Não informado');
            preencherVazio('classe', dados.classe, true);
            if (painel.dataset.fichaAssuntosPreenchidos !== '1') combinarAssuntos(dados.assuntos);
            dadosMov = (Array.isArray(dados.movimentos) ? dados.movimentos : [])
                .filter(m => m && typeof m.nome === 'string' && m.nome.trim())
                .map(m => ({nome:m.nome, instante: typeof m.data === 'string' ? Date.parse(m.data) : NaN}))
                .sort((a,b) => (Number.isFinite(b.instante) ? b.instante : -Infinity) -
                    (Number.isFinite(a.instante) ? a.instante : -Infinity));
            preencher(recentes, dadosMov.slice(0, 3));
            historico.hidden = dadosMov.length <= 3;
            status.textContent = dadosMov.length ? '' : 'Nenhuma movimentação retornada pelo DataJud.';
        } catch (_) {
            status.textContent = 'Não foi possível consultar o DataJud agora.';
            tentar.hidden = false;
        } finally {
            carregando = false;
            datajudFinalizado = true;
            exibirDadosComplementares();
            atualizarVincular();
        }
    }
    function textoRegistro(valor, alternativa) {
        return typeof valor === 'string' && valor.trim() ? valor.trim() : alternativa;
    }
    function dataRegistro(valor) {
        const instante = typeof valor === 'string' ? Date.parse(valor) : NaN;
        return Number.isFinite(instante) ? formato.format(instante) : 'Não informada';
    }
    async function carregarRegistros() {
        if (carregando || esperasRegistros > 0 || !datajudAmbiguo || !consultarRegistros || !listaRegistros) return;
        carregando = true;
        consultarRegistros.disabled = true;
        status.textContent = 'Consultando os registros do DataJud…';
        try {
            const res = await fetch('/api/processos/datajud-registros.php', {
                method:'POST', credentials:'same-origin', cache:'no-store',
                headers:{'Content-Type':'application/json'},
                body:JSON.stringify({processo_id:painel.dataset.fichaDatajud})
            });
            const dados = await res.json();
            if (!res.ok) {
                const falha = typeof dados?.code === 'string' && Object.hasOwn(falhas, dados.code) ? falhas[dados.code] : null;
                const espera = Number.isSafeInteger(dados?.retry_after) && dados.retry_after > 0 ? dados.retry_after : null;
                const limitada = ['datajud_throttled','datajud_local_throttled'].includes(dados?.code) && falha && res.status === falha[0];
                const tempo = limitada ? (espera || 60) : espera;
                if (limitada) {
                    esperasRegistros++;
                    esperarDepois(tempo, () => { esperasRegistros--; consultarRegistros.disabled = carregando || esperasRegistros > 0; });
                }
                status.textContent = falha && res.status === falha[0]
                    ? falha[1] + (tempo ? ' Tempo de espera: ' + tempo + ' s.' : '')
                    : 'Não foi possível consultar os registros agora. Tente novamente mais tarde.';
                return;
            }
            if (dados?.estado === 'indisponivel') {
                status.textContent = 'Não há registros públicos verificáveis para este processo.';
                return;
            }
            if (dados?.estado !== 'disponivel' || !Array.isArray(dados.registros)) throw new Error('Resposta inválida');
            registros = dados.registros.filter(r => r && typeof r === 'object');
            if (!registros.length) {
                status.textContent = 'Nenhum registro foi encontrado na base pública.';
                return;
            }
            listaRegistros.querySelectorAll('label').forEach(el => el.remove());
            registros.forEach((registro, indice) => {
                const label = document.createElement('label');
                label.className = 'ficha-registro';
                const radio = document.createElement('input');
                radio.type = 'radio'; radio.name = 'ficha-registro'; radio.value = String(indice);
                radio.addEventListener('change', () => { visualizar.disabled = false; });
                const conteudo = document.createElement('span');
                const titulo = document.createElement('strong');
                titulo.textContent = textoRegistro(registro.grau, 'Grau não informado') + ' · ' + textoRegistro(registro.orgao, 'Órgão não informado');
                const descricao = document.createElement('small');
                descricao.textContent = 'Tribunal: ' + textoRegistro(registro.tribunal, 'Não informado') + ' · Classe: ' + textoRegistro(registro.classe, 'Não informada') + ' · Última atualização informada: ' + dataRegistro(registro.ultima_atualizacao);
                conteudo.append(titulo, descricao); label.append(radio, conteudo); listaRegistros.append(label);
            });
            visualizar.disabled = true;
            secaoRegistros.hidden = false;
            consultarRegistros.hidden = true;
            avisoEspera.hidden = true;
            status.textContent = 'Selecione um registro e clique em “Visualizar movimentações”.';
        } catch (_) {
            status.textContent = 'Não foi possível consultar os registros agora. Tente novamente mais tarde.';
        } finally {
            carregando = false;
            consultarRegistros.disabled = esperasRegistros > 0;
        }
    }
    visualizar?.addEventListener('click', () => {
        const selecionado = listaRegistros?.querySelector('input[name="ficha-registro"]:checked');
        const registro = selecionado ? registros[Number(selecionado.value)] : null;
        if (!registro) return;
        selecaoTexto.textContent = textoRegistro(registro.grau, 'Grau não informado') + ' · ' + textoRegistro(registro.orgao, 'Órgão não informado');
        dadosMov = (Array.isArray(registro.movimentos) ? registro.movimentos : [])
            .filter(m => m && typeof m.nome === 'string' && m.nome.trim())
            .map(m => ({nome:m.nome, codigo:m.codigo, orgao:m.orgao, instante:typeof m.data === 'string' ? Date.parse(m.data) : NaN}))
            .sort((a,b) => (Number.isFinite(b.instante) ? b.instante : -Infinity) - (Number.isFinite(a.instante) ? a.instante : -Infinity));
        historico.open = false;
        todas.replaceChildren();
        recentes.hidden = false;
        preencher(recentes, dadosMov.slice(0, 3));
        historico.hidden = dadosMov.length <= 3;
        status.textContent = registro.movimentos_disponiveis === false ? 'Movimentações indisponíveis para este registro.' : dadosMov.length ? '' : 'Nenhuma movimentação retornada para este registro.';
    });
    consultarRegistros?.addEventListener('click', carregarRegistros);
    let consultandoDjen = false;
    let esperasDjen = 0, esperasVinculoDatajud = 0, vinculando = false;
    function atualizarBloqueio() {
        if (djenTentar) djenTentar.disabled = esperasDjen > 0;
        if (vincular) vincular.disabled = vinculando || esperasDjen > 0 || esperasVinculoDatajud > 0;
    }
    // setTimeout aceita no máximo 2^31-1 ms; divida esperas longas sem antecipar a liberação.
    function esperarDepois(segundos, liberar) {
        const etapa = Math.min(segundos, 2147483);
        setTimeout(() => {
            if (segundos > etapa) esperarDepois(segundos - etapa, liberar);
            else liberar();
        }, etapa * 1000);
    }
    function bloquearDjen(segundos) {
        esperasDjen++;
        atualizarBloqueio();
        if (segundos === null) return; // Sem representação segura, só uma nova sessão pode tentar novamente.
        esperarDepois(segundos, () => { esperasDjen--; atualizarBloqueio(); });
    }
    async function consultarDjen() {
        if (consultandoDjen || esperasDjen > 0 || !djenStatus) return;
        consultandoDjen = true;
        publicacaoEncontrada = null;
        djenTentar.hidden = true;
        if (vincular) vincular.hidden = true;
        djenStatus.textContent = 'Consultando dados complementares…';
        try {
            const res = await fetch('/api/processos/djen-ficha.php', {
                method:'POST', credentials:'same-origin', cache:'no-store',
                headers:{'Content-Type':'application/json'},
                body:JSON.stringify({processo_id:painel.dataset.fichaDatajud})
            });
            const dados = await res.json();
            if (!res.ok) {
                if (dados?.code === 'djen_throttled') {
                    const espera = Number.isSafeInteger(dados.retry_after) && dados.retry_after >= 0 ? dados.retry_after : 60;
                    djenStatus.textContent = 'A consulta foi limitada. Aguarde antes de tentar novamente. Tempo de espera: ' + espera + ' s.';
                    bloquearDjen(espera);
                } else if (dados?.code === 'djen_retry_unrepresentable') {
                    djenStatus.textContent = 'O prazo de espera informado pelo DJEN não pode ser exibido. Consulte o suporte antes de tentar novamente.';
                    bloquearDjen(null);
                } else if (dados?.code === 'djen_incomplete') {
                    djenStatus.textContent = 'A consulta complementar ficou incompleta. Tente novamente mais tarde.';
                } else {
                    djenStatus.textContent = 'Não foi possível consultar dados complementares agora.';
                }
                djenTentar.hidden = false;
                return;
            }
            if (dados?.estado === 'sem_publicacoes') {
                djenStatus.textContent = 'Nenhum dado complementar encontrado.';
                return;
            }
            if (dados?.estado !== 'encontrado' || !dados.publicacao || typeof dados.publicacao !== 'object') throw new Error('Resposta inválida');
            publicacaoEncontrada = dados.publicacao;
            if (datajudRestrito) { djenStatus.textContent = 'Dados complementares indisponíveis por restrição.'; return; }
            exibirDadosComplementares();
            djenStatus.textContent = 'Dados encontrados. Campos ainda não cadastrados são exibidos temporariamente.';
            atualizarVincular();
        } catch (_) {
            djenStatus.textContent = 'Não foi possível consultar dados complementares agora.';
            djenTentar.hidden = false;
        } finally {
            consultandoDjen = false;
        }
    }
    async function vincularDados() {
        const campos = camposVinculaveis(), camposDatajud = camposDatajudVinculaveis();
        if (vinculando || esperasDjen > 0 || esperasVinculoDatajud > 0 || (!campos.length && !camposDatajud.length)) return;
        vinculando = true;
        vincular.disabled = true;
        djenStatus.textContent = 'Vinculando dados ao processo…';
        let gravados = 0, esperaDatajud = 0, esperaDjen = 0, falhou = false, bloquearComplementar = false, djenSemVerificacao = false;
        try {
            if (camposDatajud.length) {
              try {
                const resDatajud = await fetch('/api/processos/datajud-sync.php', {
                    method:'POST', credentials:'same-origin', cache:'no-store',
                    headers:{'Content-Type':'application/json'},
                    body:JSON.stringify({origem:'ficha', somente_vazios:true, processo_id:painel.dataset.fichaDatajud,
                        numero:painel.dataset.fichaNumero, campos:camposDatajud,
                        snapshot:{classe:respostaDatajud.classe ?? null,vara:respostaDatajud.vara ?? null,assuntos:respostaDatajud.assuntos ?? []}})
                });
                const retornoDatajud = await resDatajud.json();
                if (!resDatajud.ok && ['datajud_local_throttled','datajud_throttled'].includes(retornoDatajud?.code)) {
                    const valor = Number(resDatajud.headers.get('Retry-After'));
                    esperaDatajud = Number.isSafeInteger(valor) && valor > 0 ? valor : 60;
                }
                if (!resDatajud.ok && [401,403,409,422].includes(resDatajud.status)) bloquearComplementar = true;
                if (!resDatajud.ok || retornoDatajud?.success !== true || !Array.isArray(retornoDatajud.alterados) || !retornoDatajud.efetivos) throw new Error('Vinculação indisponível');
                gravados += retornoDatajud.alterados.length;
                for (const campo of ['classe','vara','assuntos']) {
                    const valor = retornoDatajud.efetivos[campo];
                    const exibido = campo === 'assuntos' ? (Array.isArray(valor) ? valor.join('; ') : '') : valor;
                    if (typeof exibido === 'string' && exibido.trim()) texto(campo, exibido);
                    painel.dataset[campo === 'classe' ? 'fichaClassePreenchida' : campo === 'vara' ? 'fichaVaraPreenchida' : 'fichaAssuntosPreenchidos'] = typeof exibido === 'string' && exibido.trim() ? '1' : '0';
                }
              } catch (_) { falhou = true; }
            }
            if (campos.length && !bloquearComplementar) {
              try {
            const res = await fetch('/api/processos/djen-vincular.php', {
                method:'POST', credentials:'same-origin', cache:'no-store',
                headers:{'Content-Type':'application/json'},
                body:JSON.stringify({processo_id:painel.dataset.fichaDatajud, campos, publicacao:{
                    data:publicacaoEncontrada.data, codigo_classe:publicacaoEncontrada.codigo_classe, orgao:publicacaoEncontrada.orgao
                }})
            });
            const dados = await res.json();
            if (!res.ok && dados?.code === 'djen_throttled') {
                esperaDjen = Number.isSafeInteger(dados.retry_after) && dados.retry_after >= 0 ? dados.retry_after : 60;
                bloquearDjen(esperaDjen);
            } else if (!res.ok && dados?.code === 'djen_retry_unrepresentable') {
                esperaDjen = null;
                bloquearDjen(null);
                djenStatus.textContent = 'O prazo de espera informado pelo DJEN não pode ser exibido. Consulte o suporte antes de tentar novamente.';
            }
            if (!res.ok || dados?.estado !== 'vinculado' || !Array.isArray(dados.alterados)) throw new Error('Vinculação indisponível');
            for (const chave of campos) {
                const presente = typeof dados[chave] === 'string' && !!dados[chave].trim();
                texto(chave, presente ? dados[chave] : 'Não informada');
                painel.dataset[chave === 'classe' ? 'fichaClassePreenchida' : 'fichaVaraPreenchida'] = presente ? '1' : '0';
            }
            gravados += dados.alterados.length;
            djenSemVerificacao = dados.alterados.length > 0 && dados.datajud_verificacao === 'indisponivel';
              } catch (_) { falhou = true; }
            } else if (campos.length) falhou = true;
            atualizarVincular();
            if (falhou && esperaDjen === null) djenStatus.textContent = 'O prazo de espera informado pelo DJEN não pode ser exibido. Consulte o suporte antes de tentar novamente.';
            else if (falhou && (esperaDatajud || esperaDjen)) djenStatus.textContent = (gravados ? 'Parte dos dados foi vinculada. ' : '') + 'Aguarde ' + Math.max(esperaDatajud, esperaDjen) + ' s antes de tentar novamente.';
            else if (falhou) djenStatus.textContent = gravados ? 'Parte dos dados foi vinculada; os demais não puderam ser vinculados. Consulte novamente.' : 'Não foi possível vincular os dados. Consulte novamente.';
            else { djenStatus.textContent = gravados ? 'Dados vinculados ao processo.' : 'Não há campos vazios disponíveis para vincular.'; vincular.hidden = true; }
            if (djenSemVerificacao) djenStatus.textContent += ' A vinculação pelo DJEN foi feita sem verificação pelo DataJud, que estava indisponível.';
        } finally {
            vinculando = false;
            if (esperaDatajud) {
                esperasVinculoDatajud++;
                esperarDepois(esperaDatajud, () => { esperasVinculoDatajud--; atualizarBloqueio(); });
            }
            atualizarBloqueio();
        }
    }
    tentar.addEventListener('click', consultar);
    djenTentar?.addEventListener('click', consultarDjen);
    vincular?.addEventListener('click', vincularDados);
    consultarBotao?.addEventListener('click', () => Promise.all([consultar(), consultarDjen()]));
})();
