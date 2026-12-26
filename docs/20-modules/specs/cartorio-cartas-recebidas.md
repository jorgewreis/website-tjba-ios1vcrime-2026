# Especificação: Submódulo Cartas Recebidas (m4)

> **Retirado em 26/12/2026.** Cartas recebidas, editais e ofícios passaram ao Fokus Law. Este documento fica como registro histórico; o código e as telas citados não existem mais neste repositório. Ver [retirada das páginas](../../90-releases/retirada-paginas-fokus-law-20261226.md).

## 1. Visão geral

Submódulo do Módulo de Cartório (m4) para gestão de **cartas recebidas** (precatórias recebidas de outros tribunais). Fluxo: **Cadastro** → **Cumprimento** → **Devolução** → **Juntada do termo de devolução** → **Baixa**.

Textos canônicos: `app/helpers/CartasRecebidasUiCopy.php`.

## 2. Entidade principal: Carta Recebida

- **Tabela:** `cartas_recebidas`
- **Identificador:** `id` (prefixo CPR, 30 caracteres)
- **Campos principais:** processo_origem_id, numero_processo_origem, comarca_origem_id, cidade_origem, uf_origem, data_recebimento, finalidade, prazo_dias, status, observacoes, created_at, updated_at.

## 3. Status da tarefa principal

| Status | Quando |
|--------|--------|
| `aguardando cumprimento` | Após cadastro; subtarefa 1 (`cumprimento`) em andamento |
| `aguardando devolução` | Após concluir cumprimento; subtarefa 2 (`devolucao`) em andamento |
| `aguardando juntada do termo de devolução` | Após concluir a devolução; subtarefa 3 em andamento |
| `aguardando baixa` | Após juntar o termo; subtarefa 4 em andamento |
| `concluída` | Após concluir a baixa |
| `cancelada` | Cancelamento da tarefa |

(Exclusão padrão na listagem: concluída e cancelada; usuário filtra se quiser ver.)

## 4. Subtarefas (4 etapas ativas)

| Ordem | Tipo | Título da tarefa (UI) | Botão na listagem | Complemento |
|-------|------|------------------------|-------------------|-------------|
| 1 | `cumprimento` | Aguardando cumprimento | Cumprir | Nenhum |
| 2 | `devolucao` | Aguardando devolução | Devolver | Nenhum |
| 3 | `juntada_termo_devolucao` | Aguardando juntada do termo de devolução | Juntar termo de devolução | Nenhum |
| 4 | `baixa` | Aguardando baixa | Dar baixa | Nenhum |

- Cadastro cria quatro subtarefas em sequência: ordem 1 `em_andamento`, ordens 2–4 `pendente`.
- Concluir cada etapa ativa inicia a próxima; concluir a baixa encerra a tarefa.
- A etapa de Devolução aplica `ALLOCATE-CARTASRECEBIDAS-DEVOLUCAO`; Juntada do termo mantém esse responsável; Baixa aplica `ALLOCATE-CARTASRECEBIDAS-BAIXA`.
- Quando o status visível é diferente de `Aguardando cumprimento`, a linha principal mostra o PNG `Button-Previous--Streamline-Ultimate.png` antes do botão de avançar. Reiniciar retorna a primeira etapa para `em_andamento`, as demais para `pendente` e o registro principal para `aguardando cumprimento`, em transação. Os eventos de produção registrados permanecem preservados.
- Cadastro duplicado é bloqueado pelo número do processo de origem normalizado para os 20 dígitos CNJ, independentemente da finalidade ou do status do registro existente. A verificação inclui concluídas e canceladas e usa bloqueio de banco por CNJ durante a criação, evitando cadastros concorrentes repetidos.

## 5. Timeline (edição)

- Cadastro: «Carta recebida e cadastrada».
- Quatro linhas de subtarefa com textos de `CartasRecebidasUiCopy` / `CartorioTimelineHelper` (`cartas_recebidas`).
- Concluídas: «Cumprimento registrado» e «Carta devolvida ao juízo deprecante».

## 6. Migração de dados legados

O script histórico de duas subtarefas é somente de referência e não deve ser repetido; o fluxo atual preserva registros legados e cria fases seguintes quando o usuário conclui a etapa ativa.

## 7. Alocação

- Cumprimento usa `ALLOCATE-CARTASRECEBIDAS`; Devolução usa `ALLOCATE-CARTASRECEBIDAS-DEVOLUCAO`; Juntada do termo mantém o responsável da Devolução; Baixa usa `ALLOCATE-CARTASRECEBIDAS-BAIXA`.

## 8. Permissões

- **Cancelar tarefa:** SERVIDOR, ADMIN, DIRETORA, MAGISTRADA.
- **Excluir tarefa:** ADMIN, DIRETORA, MAGISTRADA.

## 9. Referências

- [cartorio-cartas-expedidas.md](cartorio-cartas-expedidas.md) — padrão de helper de textos (`CartasExpedidasUiCopy`).
- [docs/00-foundation/escopo-produto.md](../../00-foundation/escopo-produto.md)
