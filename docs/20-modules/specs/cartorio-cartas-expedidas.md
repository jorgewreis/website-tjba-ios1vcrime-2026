# Especificação: Submódulo Cartas Expedidas (m4)

## 1. Visão geral

Submódulo do Módulo de Cartório (m4) para gestão de **cartas expedidas** (precatórias, rogatórias e de ordem expedidas pelo cartório). Fluxo operacional: cadastro/expedição, assinatura, envio, juntada do termo de envio e juntada/devolução.

## 2. Fluxo geral

1. **Cadastro/Expedição** — registro da carta e preparação do envio.
2. **Aguardando assinatura** — confirmação de que a carta foi assinada.
3. **Envio** — método de envio (e-mail, malote, PJe, etc.).
4. **Juntada de Termo de Envio** — confirmação do comprovante de envio; mantém o responsável da etapa Envio.
5. **Juntada/Devolução** — resultado da devolução da carta; aplica a regra própria de devolução.

## 3. Entidade principal: Carta Expedida

- **Tabela:** `cartas_expedidas`
- **Identificador:** `id` (prefixo CPE, 30 caracteres)
- **Campos principais:** processo_origem_id, numero_processo_origem, finalidade, cidade_destino, uf_destino, comarca_destino_id, prazo_dias, status, observacoes, created_at, updated_at.

## 4. Status da tarefa principal

| Status (BD) | Exibição (UI) | Classe CSS |
|-------------|---------------|------------|
| `em_andamento` | Cadastro/Expedição ou Aguardando assinatura/envio | status-current |
| `aguardando juntada do termo de envio` | Aguardando juntada do termo de envio | status-current |
| `aguardando cumprimento` | Aguardando juntada/devolução | status-pending |
| `concluída` | Finalizada | status-finished |
| `cancelada` | Cancelada | status-cancelled |

A UI **não** exibe o rótulo genérico «Em andamento» nem o valor bruto `em_andamento` ao usuário.

Quando as cinco etapas estão concluídas, a tarefa passa a **concluída**.

Quando o status visível é diferente de **Aguardando envio**, a linha principal mostra o PNG `Button-Previous--Streamline-Ultimate.png` antes do botão de avançar. A ação reinicia o registro existente: principal em `em_andamento`, cadastro em `em_andamento`, assinatura, envio, termo de envio e juntada/devolução em `pendente`. O reinício é transacional e preserva os eventos de conclusão já registrados no dashboard.

## 5. Subtarefas (5 etapas)

Tipos em `CartasExpedidasSubtarefasRepository`: `cadastro_expedicao` (ordem **0**), `aguardando_assinatura` (ordem **1**), `aguardando_envio` (ordem **2**), `juntada_termo_envio` (ordem **3**), `aguardando_devolucao` (ordem **4**).

O módulo **não** registra produtividade (`CartorioProdutividade`).

### 5.1 Aguardando assinatura (ordem 1)

- **Status da subtarefa (ativa):** `em_andamento` — confirmação de assinatura.
- **Status da tarefa:** `em_andamento` — badge «Aguardando assinatura».
- **Title da Tarefa (lista):** Aguardando assinatura.
- **Botão:** **Confirmar assinatura**.
- **Timeline:** Aguardando assinatura / Assinatura confirmada por [usuário] em [data].

### 5.2 Envio (ordem 2)

- **Status da subtarefa (ativa):** `em_andamento` — span «Aguardando envio de documentos» (status-current)  
- **Status da tarefa:** `em_andamento` — badge «Aguardando envio»  
- **Title da Tarefa (lista):** Aguardando envio  
- **Botão:** **Enviar**  
- **Complemento:** Select — E-mail, Malote Digital, PJe, eSAJ, ePROC  
- **Timeline (pendente):** Aguardando envio de documentos  
- **Timeline (concluída):** Carta enviada para [tribunal]… / Envio realizado por [usuario] em [data]  

### 5.3 Juntada de Termo de Envio (ordem 3)

- **Status da subtarefa ativa:** `em_andamento` — confirmação do comprovante de envio.
- **Responsável:** o mesmo usuário definido pela regra de Envio.
- **Botão:** **Juntar termo de envio**.
- **Complemento:** transição de estado; não introduz upload de arquivo.

### 5.4 Juntada/Devolução (ordem 4)

- **Status da subtarefa (ativa):** `pendente` — span «Aguardando cumprimento» (status-pending)  
- **Status da tarefa:** `aguardando cumprimento` — badge «Aguardando cumprimento» (status-pending)  
- **Title da Tarefa (lista):** Aguardando cumprimento  
- **Botão:** **Juntar**  
- **Complemento:** Select — Não cumprida, Cumprida negativamente, Cumprida parcialmente, Cumprida integralmente  
- **Timeline (pendente):** Aguardando cumprimento  
- **Timeline (concluída):** Carta devolvida [resultado] / Juntada de carta devolvida realizada por [usuario] em [data]  

### Dados legados

Fluxos antigos de duas etapas permanecem identificáveis até serem migrados ou reiniciados; nenhuma etapa histórica é marcada como concluída sem evidência.

### 5.3 Valores de resultado de devolução (backend)

| Valor (backend)              | Rótulo exibido           |
|------------------------------|--------------------------|
| `devolvida_sem_cumprimento`  | Não cumprida             |
| `cumprida_negativamente`    | Cumprida negativamente   |
| `cumprida_parcialmente`     | Cumprida parcialmente    |
| `cumprida_positivamente`    | Cumprida integralmente   |

## 6. Filtros da listagem

- Aguardando envio (`em_andamento` + `aguardando envio`)  
- Aguardando assinatura
- Aguardando cumprimento  
- Finalizada / Cancelada  

## 7. Regras de validação

- Ao concluir envio ou devolução, o complemento obrigatório (método de envio ou resultado) deve estar preenchido.

## 8. Migração de dados legados

Script único: `scripts/migrate-cartas-expedidas-fluxo-2-etapas.php` — remove subtarefas antigas, renumerar ordens 1/2 e normaliza status de tarefas abertas.

## 9. Textos de UI (fonte única)

- [CartasExpedidasUiCopy.php](../../../app/helpers/CartasExpedidasUiCopy.php) — títulos, timeline, botões Enviar/Juntar, badges.

## 10. Referências

- [CartasExpedidasSubtarefasRepository](../../../app/repositories/CartasExpedidasSubtarefasRepository.php)
- A única interface de listagem abre em `/frame.php?page=cartasexpedidas`. O endereço `cartasexpedidasnova` continua compatível, com a mesma tela e os mesmos filtros, sem item próprio no menu.
- Cadastro, edição, detalhes e regra de envio abrem em um painel flutuante à direita, sem modificar a largura da lista. Ao fechar cadastro ou edição, a lista é atualizada mantendo endereço, filtros e rolagem.
- Views: [cartorio-cartas-expedidas-list.php](../../../app/views/internal/cartorio-cartas-expedidas-list.php), [cartorio-cartas-expedidas-edit.php](../../../app/views/internal/cartorio-cartas-expedidas-edit.php)
- [cartorio-cartas-recebidas.md](cartorio-cartas-recebidas.md)

A transição do painel começa integralmente fora da tela: 1,3 s na entrada, 1,7 s na saída; desativada quando o usuário prefere movimento reduzido.
