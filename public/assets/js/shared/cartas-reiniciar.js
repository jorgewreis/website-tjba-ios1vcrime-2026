(function (window) {
    'use strict';
    window.App=window.App||{};
    function confirmText(module) {
        var start=module==='expedidas'?'Aguardando envio':'Aguardando cumprimento';
        return 'A carta voltará para '+start+' e os formulários da nova rodada ficarão em branco. Os dados atuais serão preservados no histórico, com autor e data, e poderão ser consultados por usuários autorizados. Deseja continuar?';
    }
    function historyDialog(entries) {
        var dialog=document.createElement('dialog');
        dialog.setAttribute('aria-label','Histórico de reinícios da carta');
        var title=document.createElement('h2'); title.textContent='Histórico de reinícios'; dialog.appendChild(title);
        if(!entries.length){var empty=document.createElement('p');empty.textContent='Nenhum reinício anterior registrado.';dialog.appendChild(empty);}
        entries.forEach(function(entry,index){
            var section=document.createElement('section');
            var heading=document.createElement('h3');heading.textContent='Rodada encerrada '+(entries.length-index);section.appendChild(heading);
            var meta=document.createElement('p');meta.textContent='Reiniciada em '+String(entry.reiniciada_em||'')+' por '+String(entry.reiniciada_por_nome||'Usuário indisponível');section.appendChild(meta);
            ((entry.dados||{}).subtasks||[]).forEach(function(task){
                var item=document.createElement('details');var summary=document.createElement('summary');summary.textContent=String(task.tipo||'Etapa')+' — '+String(task.status||'');item.appendChild(summary);
                if(task.dados_especificos!==null&&task.dados_especificos!=='') {var pre=document.createElement('pre');pre.textContent=typeof task.dados_especificos==='string'?task.dados_especificos:JSON.stringify(task.dados_especificos,null,2);item.appendChild(pre);}
                section.appendChild(item);
            });
            dialog.appendChild(section);
        });
        var close=document.createElement('button');close.type='button';close.textContent='Fechar';close.addEventListener('click',function(){dialog.close();dialog.remove();});dialog.appendChild(close);
        document.body.appendChild(dialog);dialog.addEventListener('close',function(){dialog.remove();},{once:true});dialog.showModal();
    }
    function bind(ctx) {
        document.querySelectorAll('.js-historico-reinicio-carta').forEach(function(button){
            if(button.dataset.historyBound)return;
            button.dataset.historyBound='1';
            button.addEventListener('click',async function(){
                if(button.disabled)return;
                var cartaId=String(button.dataset.cartaId||'').trim(),module=String(button.dataset.modulo||'').trim();
                if(!cartaId||!module)return;
                button.disabled=true;
                try {
                    var url='/api/cartorio-cartas/historico-reinicios.php?'+new URLSearchParams({carta_id:cartaId,modulo:module});
                    var response=await fetch(url,{credentials:'same-origin',headers:{'Accept':'application/json'}}),data=await response.json();
                    if(!response.ok||!Array.isArray(data.data))throw new Error(data.error||'Não foi possível consultar o histórico.');
                    historyDialog(data.data);
                } catch(error) { ctx.notify('error','Erro',error.message||'Não foi possível consultar o histórico.'); }
                finally { button.disabled=false; }
            });
        });
        document.querySelectorAll('.js-reiniciar-carta').forEach(function(button){
            if(button.dataset.restartBound)return;
            button.dataset.restartBound='1';
            button.addEventListener('click',async function(){
                if(button.disabled)return;
                var cartaId=String(button.dataset.cartaId||'').trim();
                var module=String(button.dataset.modulo||'').trim();
                if(!cartaId||!module)return;
                if(!window.confirm(confirmText(module)))return;
                var row=button.closest('.register-line');
                var controls=Array.from((row||button.parentElement).querySelectorAll('.js-reiniciar-carta,.js-continuar-subtarefa,.js-mover-carta-recebida'));
                var states=controls.map(function(control){return control.disabled;});
                controls.forEach(function(control){control.disabled=true;});
                try {
                    var response=await fetch('/api/cartorio-cartas/reiniciar.php',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json'},body:JSON.stringify({carta_id:cartaId,modulo:module})});
                    var data=await response.json();
                    if(!response.ok||!data.success)throw new Error(data.error||'Não foi possível reiniciar a carta.');
                    ctx.queuePostReloadToast('success','Sucesso',module==='expedidas'?'Carta reiniciada: aguardando envio.':'Carta reiniciada: aguardando cumprimento.');
                    window.location.reload();
                } catch(error) {
                    ctx.notify('error','Erro',error.message||'Não foi possível reiniciar a carta.');
                    controls.forEach(function(control,index){control.disabled=states[index];});
                }
            });
        });
    }
    window.App.CartasReiniciar={bind:bind};
})(window);
