# Plano de melhorias — DataJud, DJEN e origem CNJ

Data: 06/12/2026. Produto: WebApp 2026 da 1ª Vara Crime de Ilhéus. Plano para revisão; não autoriza, por si só, execução das próximas fases, alteração de permissões ou publicação.

## Execução solicitada: ações 1 a 7

O usuário autorizou a implementação dessas ações após a elaboração do plano. Em 06/12/2026, a candidata original preserva o conjunto de melhorias, e a cópia `codex/datajud-djen-core-20261206` separa correções independentes da base GPL. A `main` remota conferida estava em `8f9edc24`. Os arquivos estão locais, sem commit: a assinatura GPG expirou; não há PR ou deploy.

- **1–2:** candidato core revisado e testado com dados sintéticos: isolamento de configuração, recusa de dados com sigilo desconhecido ou resposta incompleta, roteamento AP/AM, tratamento de sigilo e espera DJEN. `api-error-redaction.test.py` não passou integralmente por inventário preexistente de rotas PDF Intelligence, fora do escopo; não declarar a suíte verde.
- **3:** catálogo histórico preparado, sem publicação. O próprio projeto declara licença proprietária; a base forosCNJ declara GPL-3. Não há conclusão sobre compatibilidade ou obrigações de distribuição.
- **4:** tratamento de `Retry-After` muito grande, bloqueio de valor não representável e interrupção da fila preparados. Testes sintéticos passaram; scripts Lua foram testados em Redis descartável. Se o Redis falhar ao registrar a espera ou perder estado, a coordenação entre consumidores não está comprovada; ver `docs/90-releases/datajud-pacer-recuperacao.md`. A fila passou em MySQL 8.4 isolado, não MariaDB nem produção.
- **5:** testes de paginação mutável, duplicação, cancelamento e teto local do DJEN ampliados. Espera fica restrita à ficha/aba; ainda não há limitador comprovadamente compartilhado por IP entre instâncias, nem confirmação se `itensPorPagina=50` é aceito pelo CNJ. Não há garantia de snapshot estável.
- **6:** migração aditiva e escrita compatível com esquema anterior preparadas; não há backfill. Testadas em SQLite sintético e MySQL 8.4/InnoDB comprovadamente descartável. Verificações exploratórias com classe e migrador antigos reais passaram conforme `docs/90-releases/djen-data-disponibilizacao.md`, mas não estão versionadas como teste reproduzível. Migração é opt-in e não foi aplicada em produção.
- **7:** protótipo visual aprovado pelo usuário; leitura múltipla conectada à ficha e a endpoint próprio, até 10 registros públicos. A seleção é somente para visualização. A vinculação DJEN consulta o DataJud no servidor e bloqueia respostas ambíguas, restritas, vazias ou incompletas. O usuário optou por permitir a vinculação em indisponibilidade técnica: nesse caso a interface informa que o DataJud não foi verificado. Como restrições observadas são guardadas na sessão, uma ambiguidade conhecida em outra sessão não é detectável durante essa indisponibilidade; não se declara proteção compartilhada. Testes são sintéticos; não comprovam acesso autenticado em ambiente real nem a resposta do CNJ.
- A pendência de sessão impede vínculo concorrente na mesma sessão, mas interrupção abrupta do PHP após sua criação pode mantê-la bloqueada até a sessão ser substituída ou expirar; não há TTL independente comprovado. A confirmação usa leitura de registros completos e pode recusar respostas sem grau, órgão ou movimentos válidos, mesmo que o hit pareça público.

## Estado e evidências

- Candidata local em `codex/datajud-sigilo-20261206`, baseada em `8f9edc24`: correções de sigilo ambíguo e roteamento AP/AM, tratamento de espera DJEN, catálogo histórico de origem e respectivos testes. Sem commit, PR ou deploy.
- Testes locais registrados na conversa: transporte e HTTP sintéticos, SQLite em memória, Playwright nas larguras 1440/390/320 e lint. Não comprovam funcionamento autenticado em produção, disponibilidade do CNJ ou MySQL real.
- O catálogo de 279 registros TJBA deriva da base forosCNJ, histórica, sob GPL-3. A fonte e a licença estão documentadas em `catalogo-origem-cnj.md`; compatibilidade e obrigações de distribuição permanecem sem conclusão.
- REI-108 e REI-92 constam como concluídas e arquivadas no Linear. A descrição de REI-108 registra que o TJBA não autorizou MNI para este projeto. Não reabrir nem duplicar essas issues por presunção.

## Sequência e critérios

| Ordem | Frente e dependências | Aceite observável | Estado |
|---|---|---|---|
| 1 | Revisar e dividir a candidata existente em entregas coerentes; reconciliar com `main` atual sem descartar trabalho. | Diff limitado, revisão de segurança e regressão; teste por alteração; origem dos dados e licença revisadas. Correções independentes podem seguir sem esperar o catálogo. | Candidata local; revisão pendente |
| 2 | Entregar correções de sigilo, tribunal e espera, após 1. | Assinatura GPG, CI e revisões obrigatórias; merge e deploy confirmados pelo SHA; smoke permitido em ambiente comprovadamente isolado. | Pendente; assinatura anteriormente expirou |
| 3 | Resolver catálogo de origem, após 1. | Verificar compatibilidade GPL-3 e obrigações de distribuição; reconciliar base histórica com fonte oficial quando disponível; chave J/TR/OOOO, zeros, 0000/9000, ausentes e duplicatas testados; fonte e versão visíveis sem indicar vara atual. | Implementado localmente; licença e atualidade pendentes |
| 4 | Confiabilidade DataJud, após diagnóstico do estado implantado. | Testar falhas 429/timeout/shards, unicidade e sigilo; demonstrar controle de concorrência compartilhado entre workers e instâncias aplicáveis; não confundir falha ou resultado incompleto com ausência; credencial rotacionável e logs sem segredos. | Pendente |
| 5 | Confiabilidade DJEN, após diagnóstico e confirmação com CNJ/homologação. | Esclarecer `itensPorPagina` (Swagger diz «5 e 100», implementação usa 50); testar contagem, duplicatas, mudança entre páginas, cancelamento e limite local de 500; respeitar rate limit por IP e Retry-After em todas as instâncias relevantes. | Pendente; contrato de página incerto |
| 6 | Procedência e datas DJEN, após 5. | Separar disponibilização, publicação e prazo; avaliar e migrar a coluna legada `processo_djen_vinculos.data_publicacao`, que hoje guarda disponibilização, sem perda ou suposição sobre registros existentes; não calcular prazo automaticamente. | Pendente |
| 7 | Ficha processual, após 3 e 4. | Protótipo visual aprovado; exibir código TPU e registros por grau/órgão quando fonte permitir; evidenciar atualidade e fonte; múltiplos hits apenas para leitura até seleção explícita e validação no servidor; acessibilidade e responsividade testadas. | Aprovação visual obtida; candidata local em validação |
| 8 | Monitoramento opcional, após 4 e 7. | Definir finalidade e autorização; comparar snapshots completos por identidade de processo/tribunal/grau; estado desconhecido quando a consulta falha; limites, histórico, retenção e controle de acesso verificáveis. Ausência de movimento não prova paralisação. | Opcional; não iniciado |
| 9 | Consulta analítica/exportação opcional, após 4. | Definir filtros, limite e destinatários; paginação estável e testes de atualização concorrente; mostrar recorte, data, fonte e incompletude; respeitar dados públicos e permissões. | Opcional; não iniciado |

## Limites e fontes

- DataJud público: [acesso e chave](https://datajud-wiki.cnj.jus.br/api-publica/acesso/), [endpoints](https://datajud-wiki.cnj.jus.br/api-publica/endpoints/). A chave pública não amplia a abrangência para sigilosos.
- DJEN: [Swagger de produção](https://comunicaapi.pje.jus.br/swagger/index.html), versão 1.0.4 consultada em 06/12/2026; a consulta pública é separada dos endpoints autenticados dos tribunais.
- [forosCNJ](https://github.com/abjur/forosCNJ), revisão `7d24f1ed9c9179f2d087f43c8bf8c78217137dfe`: referência histórica, sem presumir município IBGE como comarca ou localização atual.
- Domicílio Judicial e cálculo de prazos são temas separados que dependem de decisão específica, contrato oficial, autorização e validação próprias. Não estão incluídos neste plano de execução do WebApp.
- Sem uso de dados judiciais reais, serviços pagos ou credenciais pessoais para testes; eventual validação de rede ou produção exige ambiente e escopo autorizados.
