# REI-351 — planejamento e auditoria inicial

Data: 27/11/2026
Base auditada: `main` em `283ae8a248a78124b07ed271fe958ac8053a49b8`
Execução: branch `feat/rei-351-dashboard2`, worktree isolada `D:\Projects\Clients\website-tjba-ios1vcrime-2026-rei351-dashboard2`.

## Escopo e critérios

- Criar página interna paralela `dashboard2`; manter `dashboard` como padrão e preservar shell, menus e barra superior.
- Ordem desktop aprovada: faixa 1 (Visão geral, Meu trabalho, Fluxo); faixa 2 (Lotação, Criticidade, Radar, Qualidade, Prontidão); faixa 3 (Agenda, Próxima ação, Evolução de produtividade, Alertas críticos). Empilhar sem perda ou overflow em celular.
- Reutilizar apenas valores com contrato de fonte demonstrável. Indicar indisponível para fonte ausente, falha de consulta, histórico incompleto ou regra não definida. Zero só quando a fonte e a consulta forem confiáveis.
- Proteger página e endpoint com política interna e flag `DASHBOARD2_ENABLED` desligada por padrão.
- Validar dados sintéticos em isolamento; não consultar dados judiciais reais, não migrar banco de produção, não publicar a imagem, não fazer merge/deploy nem remover a página anterior.
- Evidências finais necessárias: testes, conciliação com filtros/listas sob dados sintéticos, desktop e celular, e convivência de ambas as páginas na homologação isolada.

## Plano sequencial

| Etapa | Saída | Estado nesta revisão |
| --- | --- | --- |
| Planejamento | Escopo, ordem, segurança, critérios e branch isolada | Feito; este documento e worktree dedicada |
| Auditoria de fontes e métricas | Matriz por bloco e limites de cada fonte | Auditoria inicial feita; lacunas registradas abaixo |
| Desenvolvimento | Página/endpoints isolados, sem alterar o painel atual | Candidato local revisado em branch separada; aguardando PR de acompanhamento |
| Testes | Acesso, estados, responsividade e regressão de dashboard | PASS local: acesso/flag, contrato de agenda, JavaScript e Playwright desktop/mobile para ambas as páginas |
| Correções e novos testes | Corrigir resultados observados e repetir | PASS local: serviço v2 falha fechado, totais conciliados com 30 dias, filas parciais e alternativa HTML acessível |
| Homologação isolada | Ambas as páginas, sintético, desktop/mobile e conciliação | Pendente; a prévia Playwright local é sintética e não constitui homologação |
| PR revisável | Branch publicada e PR atualizado com evidências | Pendente; sem merge por esta execução |

## Auditoria de fontes

Fontes examinadas: `public/frame.php`, `app/access/AccessEvaluator.php`, `app/access/PageAccessRegistry.php`, `app/views/internal/dashboard.php`, `public/api/dashboard/resumo.php`, `app/services/DashboardResumoService.php`, `app/helpers/CartasExpedidasEstadoFluxo.php` e `app/helpers/CartasExpedidasEnvioRegra.php`. A auditoria foi somente leitura antes da criação da branch. Nenhuma conexão com banco ou ambiente real foi feita.

| Bloco/métrica | Fonte/semântica comprovada | Decisão de primeira entrega | Lacuna/limite |
| --- | --- | --- | --- |
| Visão geral — cartas | `cartas_expedidas` e `cartas_recebidas`, `created_at`; séries de 30 dias no resumo | Mostrar soma somente se ambas as métricas e séries existirem; rotular como cadastro | Não significa expedição nem evento produtivo; fuso segue o SQL existente, ainda sem equivalência Bahia/PHP demonstrada |
| Visão geral — ofícios | `oficios_cartorio` e `oficios_gabinete`, `created_at`, contagem do ano | Mostrar cadastros do ano se ambas as fontes retornarem valor | Não comprova expedição; tabela ausente/falha deve continuar indisponível |
| Visão geral — filas | Resumo agregado por subtarefas executáveis; cartas expedidas via `CartasExpedidasEstadoFluxo`; falha de módulo propaga `null`/parcial | Reutilizar total somente quando não parcial; rótulo “Filas executáveis” | Não representa produção nem necessariamente pendência por pessoa |
| Visão geral — pendências operacionais | Sem definição unificada e snapshot de referência comprovados | Indisponível | Definir estoque e denominador antes de ativar |
| Meu trabalho — oito eventos | `dashboard_conclusoes` registra conclusões parciais de cartas/ofícios, sem carga retroativa; campos de usuário do resumo não comprovam expedição. Pessoas, guias, editais, medidas e consultas não têm eventos auditados aqui | Oito métricas indisponíveis | Mapear origem, autor do evento, duplicidade, janela/fuso, completude, histórico e consultas manuais concluídas |
| Fluxo | Estado efetivo de cartas expedidas classifica envio/devolução; outras fontes são subtarefas ativas. Não há trilha íntegra para todas as transições | Renderizar estágios sem contagem/conversão; explicar indisponibilidade | Coorte, cancelamento, pulo, reabertura e idade da etapa sem histórico completo |
| Lotação | Filas e algumas regras de responsável existem no resumo, restritas por área do perfil | Exibir fila de Cartório só se a resposta indicar setor conectado; estado da fila vem da mesma resposta | Não é mapa completo de lotação; outras áreas e total pessoal atribuído carecem de filtros/contrato |
| Criticidade | Há prioridades de tarefa/processo em módulos diferentes | Indisponível | Sem mapeamento dos cinco níveis e sem denominador/deduplicação |
| Radar | Alguns prazos de cartas expedidas/recebidas; não há lista unificada | Indisponível | Cobertura, calendários, regras e limites das faixas requerem auditoria por módulo |
| Qualidade | Não existe trilha completa de reabertura/reemissão/checklist | Indisponível | Sem denominadores ou histórico confiável |
| Prontidão | Pauta pode contar audiências ativas em janela; partes dão informações de expediente/cumprimento; link pode existir na pauta | Bloco geral indisponível | AudIn, semântica de parte/expediente/audiência e disponibilidade de link exigem confirmação |
| Agenda | `sala_audiencias_pauta`, resumo legado inclui D0..D+7 via `CURDATE()` | Indisponível até implementar e conciliar D0..D+6 em `America/Bahia` | Limite atual conta uma data além da faixa visual e não prova fuso nem lista autorizada correspondente |
| Próxima ação | Não há filtro unificado comprovado para tarefas executáveis atribuídas ao usuário | Indisponível | Ordenação e conciliação com links necessitam contrato por módulo |
| Evolução de produtividade | Série semanal global parcial e conclusões individuais parciais | Indisponível no novo painel | Não usar comparação entre pares: sem coorte elegível, cobertura nem limiar de privacidade |
| Alertas críticos | Alertas atuais limitam-se a cartas e prazos correlatos | Reutilizar lista apenas como alertas cobertos pelo resumo, sem chamá-la de cobertura global | Não inclui todas as filas/prazos; idade de fila e vencimento devem permanecer distintos |

## Acesso e isolamento

- O painel atual usa `AccessEvaluator::canAccessPage('dashboard')` e a API atual valida perfil interno e áreas.
- A nova rota e API usam chave de página própria, mesma regra interna, negam perfis externos e exigem `DASHBOARD2_ENABLED` explícito. O valor padrão é `0`.
- A API nova é somente GET, com cache desabilitado, e reaproveita `DashboardResumoService` sem alterar contrato nem resposta do painel atual.
- A homologação precisa ativar a flag apenas no ambiente isolado, com usuários/perfis e registros sintéticos. Não executar migrações por este PR.

## Fontes e validação pendente

- Referência visual local aprovada em `C:\Users\jorge\Documents\Fokus\REI-351\image(20261127-224744).png`; não foi copiada ao repositório.
- A issue REI-351 tem descrição inicial de protótipo que diverge do escopo aprovado em seu corpo em 27/11/2026; prevalece o texto aprovado mais recente e a sequência indicada pelo usuário.
- Notion pesquisado nesta sessão; conector respondeu HTTP 401, portanto decisões do Notion não puderam ser recuperadas.
- A trilha de `dashboard_conclusoes` declara explicitamente que não há carga retroativa (`scripts/migrate-dashboard-conclusoes.php`). Não projetar séries completas a partir dela.
- A tabela de agenda atual não demonstra escopo por Vara nem deduplicação de prazos/compromissos. A contagem legada inclui D+7 e usa `CURDATE()`; Dashboard 2 força `null` até existir intervalo D0..D+6 em `America/Bahia` conciliado com o detalhe. O dashboard atual permanece inalterado.

## Atualização de implementação e evidências locais

- Follow-up isolado a partir de `origin/main` em `d2e11b56034cb5d0b59496a9e32a0afe0165a822`, branch `feat/rei-351-dashboard2-followup-20261127`; o checkout compartilhado e as outras worktrees não foram alterados.
- O endpoint Dashboard 2 passa a usar o modo estrito do serviço de resumo para cartas: tabela ausente, consulta com erro ou data sem correspondência no intervalo resulta em contagem/série `null`. O construtor padrão do resumo legado não muda, preservando o dashboard atual.
- Cartões e gráfico de cartas só mostram valores quando há 30 pontos válidos e a soma de cada série coincide com seu total. Uma tabela semântica com os 30 dias expõe os mesmos valores a leitores de tela; o canvas fica oculto da árvore de acessibilidade.
- Testes executados nesta revisão: `php -l` no serviço, view e endpoint; `php tests/dashboard/rei351-dashboard2-frame.test.php`; `php tests/dashboard/rei351-dashboard2-payload.test.php`; `node tests/dashboard/rei351-dashboard2.test.cjs`; `node tests/dashboard/rei351-dashboard2-browser.test.cjs`; `git diff --check`.
- Resultado do Playwright 1.65.1: PASS em desktop (1680 px) e celular (390 px), sem overflow nem erros de console/JavaScript, para as duas páginas. Totais de cartas sintéticas 105 e 73 conciliam com suas séries de 30 pontos. A flag visual informa que a prévia é local e sintética, não homologação.
- Capturas locais: `C:\Users\jorge\AppData\Local\Temp\rei351-followup-20261127-final\dashboard2-desktop.png`, `dashboard2-mobile.png`, `dashboard-desktop.png` e `dashboard-mobile.png`.
- Permanecem pendentes: executar a suíte com falha real de PDO em ambiente descartável, validar fuso `America/Bahia` e contratos com o banco de homologação, conciliar listas autorizadas e registrar resultado da homologação. Notion continuou inacessível (HTTP 401 reportado pela consulta anterior); nenhuma credencial ou dado real foi usado.

## REI-351 — reconciliação de dados reais (28/11/2026)

Esta atualização foi feita no checkout isolado de integração `codex/dashboard2-real-data-20261128`, baseado em `a16e5c66f940b5b6d9db11a31c05dfc4bef0e722`. O estado abaixo descreve o código candidato e não implica homologação, commit, push ou deploy.

### Fontes, regras e limites atuais

| Card/área | Fonte e regra disponível no candidato | Estado e bloqueio restante |
| --- | --- | --- |
| Cartas | `cartas_expedidas` e `cartas_recebidas`, `created_at`; séries por dia | Implementado no resumo estrito; depende de schema/fuso consistentes no ambiente de execução |
| Ofícios | `oficios_cartorio` + `oficios_gabinete`, `created_at`, conforme regra aprovada de cadastro | Série diária estrita implementada; precisa de prova MySQL com schema real do ambiente e reconciliação autenticada |
| Editais | `editais.created_at`, conforme decisão de contar cadastro | Série diária estrita implementada; mesma validação de schema/fuso ainda pendente |
| Medidas protetivas | `cejusc_registros.created_at`, conforme decisão do usuário | Série diária e mensal estrita implementada; conferir contrato atual da tabela CEJUSC no banco alvo |
| Audiências | `sala_audiencias_pauta.created_at` para cadastros; `data_audiencia` para agenda | Série de cadastro e agenda D0–D+6 implementadas no modo estrito; listagem não retorna processo, partes ou link de audiência. Falta validar schema real e escopo autorizado |
| Guias | Contar somente a movimentação/conclusão da etapa `expedicao_guia` | Migration cria as tabelas vazias antes da publicação. O primeiro evento e seu marcador de cobertura UTC são gravados juntos, na transação de expedição, pelo novo código. Não há backfill; a série fica indisponível até o primeiro evento. O teste MySQL/InnoDB passou. |
| Meu trabalho | Séries pessoais usam `criado_por` + `created_at`; guia usa o histórico transacional com cobertura explícita; pessoas usam autoria capturada após a migração | O período pessoal inteiro fica indisponível se houver cadastro sem autoria. Consultas, média da unidade e histórico retroativo de guias seguem sem fonte/regra completa |
| Fluxo, evolução da fila e envelhecimento | Snapshots atuais e trilha parcial de conclusão | Não há histórico completo para conversão, entradas/saídas, saldo ou início da etapa atual |
| Radar de prazos | Cartas expedidas e recebidas; contagem de prazos vencidos e próximos 7 dias | Escopo explicitamente limitado a cartas. O donut e a legenda mostram vencidos, vence hoje, próximas 48 horas e dias 3–7. As três faixas futuras precisam reconciliar com o total D0..D+6; o card identifica o escopo. A fonte falha fechada quando o fuso, as tabelas ou o início do prazo de cartas recebidas não podem ser verificados. |
| Prontidão, agenda e visão geral | Fontes agregadas não uniformes/incompletas | Permanecem indisponíveis até haver escopo e contrato verificáveis. Valores de preview não são dados operacionais. |
| Pendências e lotação | Snapshot de filas executáveis do Cartório, filtrado por perfil; cartas vencidas derivam do Radar estrito de cartas expedidas/recebidas | O card exige contagens de fila e Radar verificáveis, nomeia o escopo de cartas e não representa o universo completo da unidade |

### Estado do seletor e da interface

- O endpoint do candidato aceita `dias=7|30|90`, devolve `periodo_dias` e séries com janela Bahia inclusiva D-(n-1)..D0 para os cards com fonte. O modo estrito falha fechado diante de tabela, coluna, data ou fuso incompatível; o modo demo continua separado e identificado.
- O seletor global 7/30/90 consulta a API real, ignora respostas antigas após nova seleção e atualiza valores, gráficos e tabelas acessíveis. Não existe comparação histórica confiável para várias métricas; as variações continuam como indisponíveis.
- A agenda real usa audiências ativas não canceladas em D0..D+6, ordenadas por data e hora. A interface permite selecionar o dia; quando fonte ou horário não podem ser validados, o card informa indisponibilidade em vez de exibir lista parcial.
- O usuário solicitou experiência operacional sem dados fictícios. Portanto, só o modo normal autenticado pode ser considerado para homologação; `visual_demo` não constitui prova de dado real.
- A imagem aprovada inclui gráficos e estados preenchidos. A falta de histórico confiável em alguns módulos é uma divergência funcional objetiva, não uma justificativa para preencher cards com números de demonstração.

### Verificações e gates

- PASS no candidato: `php -l` dos serviços/helpers alterados, `node --check` dos scripts, `rei351-dashboard2-frame.test.php`, `rei351-dashboard2-payload.test.php`, `rei351-dashboard2.test.cjs`, `rei168-estado-fluxo.test.php` e `git diff --check`.
- PASS: `node tests/dashboard/rei351-dashboard2-browser.test.cjs` com Playwright instalado em diretório temporário fora do repositório; Chromium headless, DPR 1, desktop 1468×941 e mobile 390×844. Testou preview sintético local das duas páginas, incluindo controles e reordenação/redimensionamento. Screenshots de evidência: `%TEMP%\rei351-ui-evidence-final\dashboard2-desktop.png` e `dashboard2-mobile.png`. Isso não é homologação autenticada, nem comparação Pixelmatch com a referência.
- PASS: `pwsh -NoProfile -File tests/guias/run-rei105-mysql-isolated.ps1` (MySQL 8.4/InnoDB) valida migration idempotente sem iniciar cobertura, primeira expedição grava evento + marcador UTC iguais na mesma transação, ausência de ator, rollback de falha, retry sem duplicação e série apenas após o primeiro evento. O runner descartável `tests/dashboard/run-dashboard2-offices-mysql-isolated.ps1` também passou: além das séries, a fixture contém cartas expedidas e recebidas e valida o escopo do Radar, contagem D0..D+6, exclusão de D+7, data de recebimento ausente, fuso incompatível e fonte de recebidas ausente. O schema reduzido ainda registra avisos esperados para consultas fora do alvo.
- PASS local nesta atualização: séries e totais de 7/30/90 dias, troca de período em navegação Playwright e renderização da agenda semanal foram verificadas com fixture sintética no navegador. Capturas em `%TEMP%\rei351-ui-evidence-final2\`; são evidência de funcionamento da interface com contrato controlado, não dados reais nem homologação.
- Corrigido: o prazo “próximos 7 dias” passou de D0..D+7 (oito datas) para D0..D+6, alinhado ao contrato de sete datas e à janela Bahia do Dashboard 2. Os testes cobrem o limite na classificação de expedidas e na consulta MySQL conjunta.
- Pendente: integração HTTP autenticada com sessão interna, MySQL descartável com schema real e dados sintéticos, autorização por área, comparação visual no shell TJBA e testes de regressão da suíte do repositório.
- Implementado no candidato: etapa dedicada de staging/aplicação do schema de histórico de guias antes do sync. Ela cria tabelas vazias e idempotentes; a cobertura não começa nessa etapa. O marcador só nasce na primeira expedição registrada pela versão nova, junto com o evento e sob a mesma transação. Antes de publicar, ainda faltam backup/restauração isolada conforme o procedimento de produção, revisão do diff, CI e verificação das proteções atuais do environment.
- WebGL não será adicionado apenas para atender uma lista de ferramentas: os gráficos aprovados são 2D e já usam Chart.js. WebGL só entra se uma interação aprovada exigir renderização 3D mensurável; sua inclusão gratuita aumentaria risco e não melhora a fidelidade da referência.
- A resposta do usuário delimitou o radar a prazos de cartas, com escopo explícito. O candidato identifica cartas expedidas e recebidas, mostra vencidos e próximos 7 dias e falha fechado se fuso/fonte estiver incompleto; teste MySQL sintético isolado cobre ambas as fontes e os limites do período.
- A autoria pessoal em `strictUserDailyTableSeries()` agora falha fechada quando a tabela não tem `criado_por` ou existe qualquer cadastro do período sem autoria; um caso MySQL/InnoDB descartável prova que a métrica e seus pontos ficam indisponíveis, em vez de subcontar. O teste foi executado localmente em 28/11/2026.
- O adaptador `Dashboard2Payload` inclui a contagem “cartas com prazo vencido” somente quando o Radar estrito indica escopo e valor válidos; sem esse Radar, o card de pendências fica indisponível em vez de presumir zero. O teste de contrato e o Playwright desktop/mobile passaram localmente em 28/11/2026; as capturas continuam sintéticas e não são homologação autenticada.
- A consulta Notion foi concluída em 28/11. “Fokus Law | Decisões e prioridades” registra que este repositório é uma instalação institucional customizada e mantém a documentação versionada do repo como referência técnica canônica. “Fokus Law · detalhe funcional por módulo (código)” descreve outro produto/repositório (`fokus-cloud`) e não foi tratado como contrato do TJBA. Nenhuma regra específica do Dashboard 2 foi encontrada no Notion.
- Pendente: integração HTTP autenticada com sessão interna, conferência do schema e dos cálculos no ambiente de execução permitido, autorização por área e inspeção visual no shell TJBA real. As capturas Playwright atuais usam fixtures sintéticas; não são baseline oficial nem aprovam fidelidade Pixelmatch/SSIM.

### REI-351 — segmentação de prazo do Radar (29/11/2026)

- Implementado no candidato: quatro faixas de prazos de cartas sem sobreposição — vencidos, vence hoje, próximas 48 horas (D+1..D+2) e restante da janela de sete dias (D+3..D+6). D+7 permanece excluído.
- Cartas expedidas classificam os prazos a partir do envio concluído; cartas recebidas usam data de recebimento e prazo configurado. A disponibilidade exige as duas fontes, fuso `America/Bahia` compatível e total futuro reconciliado com D0..D+6.
- A tabela, percentuais e donut real usam as mesmas quatro contagens e preservam escopo explícito “cartas expedidas e recebidas”. Se alguma contagem ou soma divergir, a interface não renderiza o gráfico.
- Verificações: teste unitário de classificação cobre D0, D+1, D+2, D+6 e D+7; MySQL descartável/InnoDB valida a soma das fontes e faixas; teste JS valida percentuais, donut e estados incompletos. Playwright local desktop/mobile passou com fixture sintética marcada; essa captura não é homologação autenticada nem baseline oficial.

### Rollback

O rollback inicial deve reverter apenas o SHA do Dashboard 2 no `main` por um commit corretivo, preservando tabelas/eventos novos e outros módulos publicados. Nenhuma migration com histórico deve ser desfeita automaticamente: preservar os eventos, ocultar temporariamente o consumo do dado e abrir procedimento de recuperação específico se necessário. A publicação continua pendente até revisão de diffs, CI, teste isolado da migration, verificação de autorização e evidência de backup/recuperação compatível com o fluxo vigente.
