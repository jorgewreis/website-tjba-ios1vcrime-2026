# Gestão de Expedições — ordem de implementação do protótipo

**Projeto Linear:** [WebApp TJBA | Protótipo interno — Gestão de Expedições](https://linear.app/reis-developer/project/webapp-tjba-prototipo-interno-gestao-de-expedicoes-623f0091a8f0)
**Issue de acompanhamento:** [REI-386](https://linear.app/reis-developer/issue/REI-386)
**Estado do backlog:** completo. As 100 issues de implementação e as dez issues de etapa estão em Planejado.

## Limites e decisões

- Protótipo interno no WebApp TJBA, separado do MVP e do projeto Fokus Law.
- Usar somente dados sintéticos; não implica homologação ou publicação em produção.
- A transferência futura para Fokus Law será reconstrução com gate próprio. Não presumir migração de código, banco, contas ou dados.
- Um cadastro gera todas as tarefas e vencimentos atomicamente. A primeira tarefa inicia em andamento; as demais são liberadas em sequência.
- Vencimentos são D+N dias corridos desde a criação, incluindo fins de semana e feriados.
- Cartório e Gabinete operam; manutenção de catálogos, modelos, alocação e duração é restrita a ADMIN/CHEFIA.

## Situação da criação no Linear

As dez issues de etapa e as 100 issues de implementação foram criadas no projeto Linear. As issues ficam em Planejado, cada tarefa vinculada à etapa correspondente.

As issues são filhas de sua issue de etapa. A ordem abaixo é recomendada; não foram criados bloqueios entre issues irmãs. Usar dependências apenas quando a implementação confirmar uma necessidade técnica direta.


## Etapa 01 — Escopo e contratos do protótipo

Issue de etapa: [REI-390](https://linear.app/reis-developer/issue/REI-390)

1. [REI-398](https://linear.app/reis-developer/issue/REI-398) — Registrar a fronteira do protótipo
2. [REI-402](https://linear.app/reis-developer/issue/REI-402) — Mapear as rotas de Cartório e Gabinete
3. [REI-406](https://linear.app/reis-developer/issue/REI-406) — Mapear os padrões de listagem existentes
4. [REI-397](https://linear.app/reis-developer/issue/REI-397) — Definir perfis que operam expedições
5. [REI-405](https://linear.app/reis-developer/issue/REI-405) — Definir permissões administrativas
6. [REI-399](https://linear.app/reis-developer/issue/REI-399) — Definir estados da expedição
7. [REI-400](https://linear.app/reis-developer/issue/REI-400) — Definir estados e ordem das tarefas
8. [REI-404](https://linear.app/reis-developer/issue/REI-404) — Definir composição dos títulos
9. [REI-401](https://linear.app/reis-developer/issue/REI-401) — Definir regra de vencimento
10. [REI-403](https://linear.app/reis-developer/issue/REI-403) — Definir dados sintéticos e critérios internos

## Etapa 02 — Banco de dados e migrações

Issue de etapa: [REI-387](https://linear.app/reis-developer/issue/REI-387)

1. [REI-411](https://linear.app/reis-developer/issue/REI-411) — Criar migração do catálogo de verbos
2. [REI-408](https://linear.app/reis-developer/issue/REI-408) — Criar migração de tipos de documento
3. [REI-409](https://linear.app/reis-developer/issue/REI-409) — Criar migração do catálogo de documentos
4. [REI-410](https://linear.app/reis-developer/issue/REI-410) — Criar migração de modelos
5. [REI-412](https://linear.app/reis-developer/issue/REI-412) — Criar migração de etapas do modelo
6. [REI-407](https://linear.app/reis-developer/issue/REI-407) — Criar migração de regras por etapa
7. [REI-413](https://linear.app/reis-developer/issue/REI-413) — Criar migração de expedições
8. [REI-414](https://linear.app/reis-developer/issue/REI-414) — Criar migração das tarefas geradas
9. [REI-415](https://linear.app/reis-developer/issue/REI-415) — Criar migração do histórico
10. [REI-416](https://linear.app/reis-developer/issue/REI-416) — Adicionar índices e integridade referencial

## Etapa 03 — Serviços dos catálogos

Issue de etapa: [REI-391](https://linear.app/reis-developer/issue/REI-391)

1. [REI-417](https://linear.app/reis-developer/issue/REI-417) — Implementar consulta do catálogo de verbos
2. [REI-418](https://linear.app/reis-developer/issue/REI-418) — Implementar criação de verbo
3. [REI-420](https://linear.app/reis-developer/issue/REI-420) — Implementar alteração de verbo
4. [REI-425](https://linear.app/reis-developer/issue/REI-425) — Implementar desativação de verbo
5. [REI-419](https://linear.app/reis-developer/issue/REI-419) — Implementar consulta de tipos de documento
6. [REI-426](https://linear.app/reis-developer/issue/REI-426) — Implementar criação e alteração de tipo
7. [REI-422](https://linear.app/reis-developer/issue/REI-422) — Implementar desativação de tipo
8. [REI-421](https://linear.app/reis-developer/issue/REI-421) — Implementar leitura do catálogo de documentos
9. [REI-423](https://linear.app/reis-developer/issue/REI-423) — Implementar manutenção de documentos
10. [REI-424](https://linear.app/reis-developer/issue/REI-424) — Aplicar autorização e auditoria aos catálogos

## Etapa 04 — Serviços de modelos e automação

Issue de etapa: [REI-396](https://linear.app/reis-developer/issue/REI-396)

1. [REI-427](https://linear.app/reis-developer/issue/REI-427) — Implementar consulta e criação de modelos
2. [REI-428](https://linear.app/reis-developer/issue/REI-428) — Implementar alteração e desativação de modelos
3. [REI-432](https://linear.app/reis-developer/issue/REI-432) — Implementar operações de etapas ordenadas
4. [REI-433](https://linear.app/reis-developer/issue/REI-433) — Validar componentes de cada etapa
5. [REI-429](https://linear.app/reis-developer/issue/REI-429) — Compor título da tarefa pelo modelo
6. [REI-430](https://linear.app/reis-developer/issue/REI-430) — Configurar alocação por etapa
7. [REI-431](https://linear.app/reis-developer/issue/REI-431) — Configurar duração por etapa
8. [REI-435](https://linear.app/reis-developer/issue/REI-435) — Validar prontidão do modelo
9. [REI-434](https://linear.app/reis-developer/issue/REI-434) — Preservar snapshot da configuração
10. [REI-436](https://linear.app/reis-developer/issue/REI-436) — Aplicar controle ADMIN/CHEFIA aos modelos

## Etapa 05 — Ciclo de vida no backend

Issue de etapa: [REI-393](https://linear.app/reis-developer/issue/REI-393)

1. [REI-437](https://linear.app/reis-developer/issue/REI-437) — Validar dados do cadastro de expedição
2. [REI-438](https://linear.app/reis-developer/issue/REI-438) — Criar o registro principal da expedição
3. [REI-439](https://linear.app/reis-developer/issue/REI-439) — Gerar tarefas no cadastro
4. [REI-440](https://linear.app/reis-developer/issue/REI-440) — Calcular vencimentos das etapas
5. [REI-441](https://linear.app/reis-developer/issue/REI-441) — Aplicar snapshot do modelo
6. [REI-442](https://linear.app/reis-developer/issue/REI-442) — Aplicar alocação configurada
7. [REI-444](https://linear.app/reis-developer/issue/REI-444) — Implementar estado inicial sequencial
8. [REI-445](https://linear.app/reis-developer/issue/REI-445) — Concluir a etapa ativa
9. [REI-446](https://linear.app/reis-developer/issue/REI-446) — Liberar próxima tarefa e finalizar fluxo
10. [REI-447](https://linear.app/reis-developer/issue/REI-447) — Tornar mutações idempotentes e cancelamento auditável

## Etapa 06 — Rotas, acesso e menu lateral

Issue de etapa: [REI-388](https://linear.app/reis-developer/issue/REI-388)

1. [REI-448](https://linear.app/reis-developer/issue/REI-448) — Adicionar rotas das páginas do módulo
2. [REI-449](https://linear.app/reis-developer/issue/REI-449) — Adicionar política de acesso das páginas
3. [REI-450](https://linear.app/reis-developer/issue/REI-450) — Proteger APIs de leitura
4. [REI-451](https://linear.app/reis-developer/issue/REI-451) — Proteger APIs operacionais de mutação
5. [REI-452](https://linear.app/reis-developer/issue/REI-452) — Proteger APIs administrativas
6. [REI-453](https://linear.app/reis-developer/issue/REI-453) — Aplicar validação CSRF
7. [REI-454](https://linear.app/reis-developer/issue/REI-454) — Validar acesso por registro
8. [REI-455](https://linear.app/reis-developer/issue/REI-455) — Adicionar Gestão de Expedições ao menu
9. [REI-456](https://linear.app/reis-developer/issue/REI-456) — Alinhar visibilidade com permissões
10. [REI-457](https://linear.app/reis-developer/issue/REI-457) — Cobrir matriz de negação de rotas e APIs

## Etapa 07 — Interface administrativa

Issue de etapa: [REI-394](https://linear.app/reis-developer/issue/REI-394)

1. [REI-458](https://linear.app/reis-developer/issue/REI-458) — Criar listagem de verbos
2. [REI-459](https://linear.app/reis-developer/issue/REI-459) — Criar formulário de verbo
3. [REI-460](https://linear.app/reis-developer/issue/REI-460) — Criar listagem de tipos de documento
4. [REI-461](https://linear.app/reis-developer/issue/REI-461) — Criar formulário de tipo de documento
5. [REI-462](https://linear.app/reis-developer/issue/REI-462) — Criar listagem de documentos
6. [REI-463](https://linear.app/reis-developer/issue/REI-463) — Criar formulário de documento
7. [REI-464](https://linear.app/reis-developer/issue/REI-464) — Criar listagem de modelos
8. [REI-465](https://linear.app/reis-developer/issue/REI-465) — Criar formulário de modelo
9. [REI-466](https://linear.app/reis-developer/issue/REI-466) — Criar editor de etapas do modelo
10. [REI-467](https://linear.app/reis-developer/issue/REI-467) — Criar editor de alocação e duração

## Etapa 08 — Interface operacional: lista e cadastro

Issue de etapa: [REI-389](https://linear.app/reis-developer/issue/REI-389)

1. [REI-468](https://linear.app/reis-developer/issue/REI-468) — Criar estrutura da página de Gestão de Expedições
2. [REI-469](https://linear.app/reis-developer/issue/REI-469) — Criar card de nova expedição
3. [REI-470](https://linear.app/reis-developer/issue/REI-470) — Criar formulário de cadastro
4. [REI-471](https://linear.app/reis-developer/issue/REI-471) — Carregar modelos ativos no formulário
5. [REI-472](https://linear.app/reis-developer/issue/REI-472) — Mostrar prévia das etapas do modelo
6. [REI-473](https://linear.app/reis-developer/issue/REI-473) — Mostrar prévia dos vencimentos calculados
7. [REI-474](https://linear.app/reis-developer/issue/REI-474) — Implementar confirmação do cadastro
8. [REI-475](https://linear.app/reis-developer/issue/REI-475) — Criar listagem paginada
9. [REI-476](https://linear.app/reis-developer/issue/REI-476) — Criar filtros por estado, processo, modelo e vencimento
10. [REI-477](https://linear.app/reis-developer/issue/REI-477) — Implementar estados vazios e de erro

## Etapa 09 — Detalhe, tarefas e histórico

Issue de etapa: [REI-392](https://linear.app/reis-developer/issue/REI-392)

1. [REI-478](https://linear.app/reis-developer/issue/REI-478) — Criar página de detalhe da expedição
2. [REI-479](https://linear.app/reis-developer/issue/REI-479) — Exibir sequência de tarefas
3. [REI-480](https://linear.app/reis-developer/issue/REI-480) — Diferenciar etapa ativa, pendente e finalizada
4. [REI-481](https://linear.app/reis-developer/issue/REI-481) — Implementar ação de concluir tarefa
5. [REI-482](https://linear.app/reis-developer/issue/REI-482) — Atualizar detalhe após conclusão
6. [REI-483](https://linear.app/reis-developer/issue/REI-483) — Exibir responsáveis e origem da alocação
7. [REI-484](https://linear.app/reis-developer/issue/REI-484) — Exibir vencimentos e atraso
8. [REI-485](https://linear.app/reis-developer/issue/REI-485) — Implementar cancelamento da expedição
9. [REI-486](https://linear.app/reis-developer/issue/REI-486) — Exibir histórico de alterações
10. [REI-487](https://linear.app/reis-developer/issue/REI-487) — Ajustar responsividade e navegação por teclado

## Etapa 10 — Validação interna e transferência futura

Issue de etapa: [REI-395](https://linear.app/reis-developer/issue/REI-395)

1. [REI-488](https://linear.app/reis-developer/issue/REI-488) — Criar testes de autorização das páginas
2. [REI-489](https://linear.app/reis-developer/issue/REI-489) — Criar testes de autorização e CSRF das APIs
3. [REI-490](https://linear.app/reis-developer/issue/REI-490) — Criar testes de migração e integridade
4. [REI-491](https://linear.app/reis-developer/issue/REI-491) — Criar testes de catálogos e modelos
5. [REI-492](https://linear.app/reis-developer/issue/REI-492) — Criar testes de prazo
6. [REI-493](https://linear.app/reis-developer/issue/REI-493) — Criar testes de atomicidade e idempotência
7. [REI-494](https://linear.app/reis-developer/issue/REI-494) — Criar testes das transições sequenciais
8. [REI-495](https://linear.app/reis-developer/issue/REI-495) — Fazer inspeção visual e acessível
9. [REI-496](https://linear.app/reis-developer/issue/REI-496) — Executar percurso interno com dados sintéticos
10. [REI-497](https://linear.app/reis-developer/issue/REI-497) — Documentar aprendizados e critérios para reconstrução no Fokus Law

## Gates recomendados

1. Fechar escopo/contratos antes do esquema persistente.
2. Concluir migrações antes de serviços e ciclo de vida.
3. Concluir serviços de catálogo e modelos antes da geração de tarefas.
4. Integrar rotas e autorização antes de abrir o fluxo pelas telas.
5. Validar o percurso sintético completo antes de encerrar o protótipo.
6. Produzir a documentação de transferência como insumo para decisão futura do Fokus Law, sem tratar este protótipo como migração concluída.

## Verificação ao retomar

- Confirmar que cada issue pendente foi criada no projeto acima e sob a issue de etapa indicada.
- Preencher o ID no lugar de **Pendente — não criada** e conferir o link de retorno.
- Confirmar dez issues de implementação por etapa (100 no total), além das issues de acompanhamento/etapa.
