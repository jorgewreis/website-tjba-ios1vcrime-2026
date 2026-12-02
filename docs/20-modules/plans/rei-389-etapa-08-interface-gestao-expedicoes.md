# REI-389 — Etapa 8: interface de Gestão de Expedições

## Escopo

Implementação da lista operacional e do cadastro de expedições, acessível a Cartório e Gabinete pelos perfis compostos previstos em `PageAccessRegistry`. Esta página deve funcionar em produção após os gates de acesso e validação. Não existe chave de ambiente que a esconda; acesso sem perfil autorizado continua negado.

O acesso aos processos respeita o setor responsável e exclui processos sigilosos até existir uma política explícita de acesso a sigilo para este módulo. A criação repete a validação sob bloqueio transacional, antes de gravar. A entrega deste código não significa deploy nem homologação.

## Decisões visuais aprovadas

- Direção escura inspirada em GitHub e Linear: grafite, divisores discretos e roxo para ações primárias.
- Google Sans Flex para interface e título principal, conforme a referência visual aprovada.
- Tabela compacta com prioridade, processo, etapa e estado, tipo, etapas concluídas, responsável com iniciais e tempo na fila.
- Filtros na mesma linha; em telas estreitas, apenas a área da tabela rola horizontalmente.
- Cadastro em painel lateral alto, com rodapé fixo, prévia das etapas e confirmação antes de gravar.
- Base compartilhada `operational-page-shell.css` para outras páginas operacionais.
- Prioridades com grade 3×3: Leve (1), Média (4,2), Alta (1,2,4,5), Urgente (1,2,3,4,5,7), Crítica (1–9).
- Estados usam PNGs separados, formas circulares inspiradas no Linear e fatias de tamanho variável; a página mapeia somente estados existentes no schema.

## Ativos

- Prioridade: `public/assets/icons/gestao-expedicoes/prioridade/` — cinco PNGs individuais e uma prévia.
- Status: `public/assets/icons/gestao-expedicoes/status/` — oito PNGs individuais e uma prévia.
- Ícones criados especificamente para prioridade/status são a exceção aprovada à biblioteca Streamline Ultimate.

## Implementação da etapa

- Rota `frame.php?page=gestaoexpedicoes`, menu para Cartório e Gabinete e acesso de API protegido por perfil.
- APIs para catálogos, lista paginada, validação de processo e cadastro transacional.
- Filtros por processo, tipo, estado e vencimento; contagem e paginação respeitam setor e sigilo.
- Prévia mostra vencimento às 23:59 de America/Bahia para a etapa liberada; etapas bloqueadas indicam que o prazo começa após a liberação.
- O primeiro vencimento é persistido ao criar a expedição; próximas etapas recebem o vencimento quando liberadas.

## Pendências para homologação

- Validar consulta e gravação com MySQL do ambiente de homologação, perfis reais de Cartório/Gabinete e processos sintéticos, sem usar processos sigilosos.
- Inspecionar a renderização autenticada em desktop e celular e conferir leitores de tela/teclado.
- Reconciliar a ordenação por pontuação operacional previamente decidida com as dependências de prioridade processual e data de liberação. A lista ainda usa início mais recente e não exibe a pontuação.
- Confirmar a matriz de permissões e auditoria do módulo antes de ativar para dados judiciais reais, conforme as decisões de produto registradas no Notion.
- Não publicar nem implantar antes de concluir essas verificações e o gate aplicável.

## Evidências desta revisão

- Testes PHP funcionais executados em SQLite em memória: fluxo transacional, regras/prazos, catálogos e escopo de acesso passaram. Lint PHP nas páginas/API tocadas, `node --check` no módulo e `git diff --check` também passaram.
- Ensaio DDL realizado em MySQL 8.4.13 local com schema-base sintético; migrações aplicadas com sucesso na sequência `407 → 408 → 409 → 411 → 410 → 413 → 414 → 415`. A migração 410 depende da tabela criada em 411, portanto a ordem lexicográfica/numérica não funciona. Não reaplicar migrações parcialmente executadas: há alterações DDL que não são idempotentes.
- Consultas equivalentes ao catálogo, regra e listagem foram exercitadas com registros inteiramente fictícios, incluindo collation UTF-8, junções de responsável, paginação e vencimentos. Isso não substitui consulta à instância MySQL de homologação nem gravação em ambiente TJBA; o conector disponível encerrou o transporte e não forneceu uma conexão de homologação.
- Revisão visual manual da implementação contra a imagem anexada: título/subtítulo, filtros, colunas operacionais, progresso de etapas e painel lateral com sequência e vencimentos separados estão representados. Mantêm-se os cubos de prioridade e a confirmação de cadastro previamente aprovados. A política do navegador bloqueou a abertura do harness local, então não há captura de tela renderizada autenticada nesta revisão.
- O endpoint de validação agora devolve o nome da vara quando disponível, exibido sob o número do processo no painel de cadastro.
- A ordenação por pontuação operacional continua pendente: a lista ainda ordena por início mais recente; fonte confiável de prioridade processual e instante de liberação não foram fechados. Não alterar essa regra sem resolver essas dependências e validar desempates.

## Comparação visual e limites

| Área | Conferência contra o modelo | Resultado |
|---|---|---|
| Cabeçalho e filtros | Título, subtítulo e filtros de situação, processo, tipo/regra e vencimento | Implementado |
| Lista operacional | Processo, etapa, tipo, progresso, responsável e tempo na fila | Implementado; ícone de prioridade permanece como requisito aprovado |
| Cadastro | Painel lateral, processo/vara, categoria, regra, sequência e vencimentos independentes | Implementado |
| Forma de homologação | MySQL sintético e testes isolados | Aprovado localmente; homologação TJBA pendente |
| Fidelidade renderizada | Comparação de captura autenticada em desktop/celular | Pendente; browser bloqueou harness `file:` |
