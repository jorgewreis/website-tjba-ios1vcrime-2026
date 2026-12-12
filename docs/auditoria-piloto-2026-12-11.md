# Auditoria do piloto — 1ª Vara Crime de Ilhéus

> **Nota (2026-12-11, após a #767 / REI-544):** o módulo Gestão de Expedições foi desativado na `main` e suas tabelas ficaram em quarentena. O achado P1 sobre `gestao_expedicoes*` (schema.sql x migrações, migração 422) deixou de ter objeto na `main` e não foi corrigido. Os demais achados P1 seguem válidos, conforme o PR de correções.

- **Data:** 2026-12-11
- **Repositório:** `website-tjba-ios1vcrime-2026` (branch `claude/adaptadores-agentes`)
- **Método:** cinco auditorias independentes, somente leitura (autenticação e autorização; injeção, integrações e PII; banco e migrações; CI/CD e higiene; frontend, testes e regras de domínio). Os achados Altos e Médios marcados como "Conferido" foram verificados diretamente no código. Os demais são relato do auditor.
- **Limites:** revisão por varredura de padrões e leitura dirigida, não linha a linha. O `.env` não foi lido. Nenhum banco, servidor ou API externa foi acessado. A configuração real do nginx e do GitHub não foi vista.

**Resumo:** nenhuma vulnerabilidade crítica. Login, reset de senha, sessão, upload de atas, SQL (PDO) e CSV estão bem construídos. O risco está em lacunas de política (sigilo, perfis, cadastro público) e em deploy e migrações sem rede de segurança.

---

## Prioridade 1 — Alto

| # | Achado | Onde | Conferido |
|---|---|---|---|
| 1 | O cadastro público de estudantes não exige CSRF, rate limit nem verificação de e-mail e cria conta ativa com perfil ESTUDANTE. Quem registrar o CPF de outra pessoa primeiro fica com a conta. Cada requisição executa Argon2id, o que abre DoS. | `public/api/cadastro_estudantes.php` | Em parte (hash e ausência de CSRF/rate limit confirmados; conta ativa e reset não) |
| 2 | O deploy de produção dispara em todo `push` na `main`, roda 8 migrations "staged" e faz rsync. O backup obrigatório só vale nos caminhos manuais (`workflow_dispatch`). Sem rollback e, segundo o auditor, com `rsync --inplace` (não atômico). | `.github/workflows/deploy-prod.yml:4-6,71` | Gatilho e `environment: production` confirmados; rollback e `--inplace` são relato |
| 3 | `schema.sql` diverge das migrações de `gestao_expedicoes*` (sem FKs, sem colunas `*_nome_snapshot`, `NOT NULL` onde a 422 permite `NULL`). A migração 422 não tem `.down.sql` e não é reexecutável (`ADD COLUMN` sem guarda). | `database/schema.sql:566-647`; `database/migrations/20261202_422_*.sql` | Sim |
| 4 | Os ~45 `.sql` de migração não têm runner nem registro de aplicação (`schema_migrations` guarda só `migrate-*.php`). Vários não são idempotentes. | `scripts/schema-migrate*.php` | Relato |
| 5 | `.env.example` versionado contém um e-mail pessoal real e `MNI_TJBA_ID_CONSULTANTE` com 11 dígitos (formato de CPF). O arquivo está replicado em ~57 worktrees irmãos. | `.env.example:31,53` | Sim |

## Prioridade 2 — Médio

### Acesso e sigilo
- **CHEFIA cria, promove e edita ADMIN**, sem restrição nem auditoria (`app/views/internal/usuarios-create.php`, `usuarios-edit.php`). *Relato.*
- **Status "bloqueado" não bloqueia o login.** Grava `cadastro_ativo = 1` e atualiza apenas `tentativas_login`, que `Usuario::autenticar` e `LoginRateLimiter` não leem (`usuarios-edit.php:192,226-237`). *Conferido.*
- **Troca de senha não invalida a sessão ativa** (até 8 h) e `alterar_senha.php` não tem rate limit para a senha atual (`app/models/Usuario.php`). *Relato.*
- **`consulta-processos` lê processo e dados das partes sem aplicar `sigiloso` nem setor responsável** (`public/api/consulta-processos/get.php`, `list.php`). Pode ser regra intencional; decidir. *Relato.*
- **`pje-publico/search-processo.php`** exige apenas sessão e mesma origem, sem perfil e sem filtro de sigilo, e repassa o retorno bruto (`raw=1`). Só responde com `PJE_PUBLIC_TEST_PAGE_ENABLED` ligada. *Conferido.*
- **APIs JSON de cartas recebidas/expedidas alteram estado sem token CSRF**, apoiadas só em SameSite=Lax e Origin; a Gestão de Expedições já usa `X-CSRF-Token`. *Relato.*
- **Sem cabeçalhos de segurança na aplicação** (CSP, HSTS, X-Frame-Options); dependem de um nginx fora do repositório, não verificado. O sistema usa iframe (`frame.php`).
- **`TRUSTED_PROXIES` vazio por padrão** (`.env.example:9`): atrás do nginx, todos compartilham um IP e 5 falhas de login podem travar todos. Depende do valor em produção.

### Regras de negócio
- **Corrida de duplo envio na Gestão de Expedições:** `tarefa()` lê sem `FOR UPDATE` e as linhas afetadas do `UPDATE` não são verificadas; duas requisições simultâneas duplicam o histórico e liberam a próxima tarefa duas vezes (`app/services/GestaoExpedicoesService.php:174-206`; `app/repositories/GestaoExpedicoesRepository.php:58-60`). `CartasRecebidasService` faz o correto. *Conferido.*
- **Conclusão fora de ordem:** `CONCLUIVEIS` inclui `planejada`, `a_fazer` e `pendente`, e `concluirTarefa` não exige a etapa anterior concluída (`app/helpers/GestaoExpedicoesEstados.php:32`). *Conferido no código; não exercitado por requisição.*
- **Prazo de edital (suspeita):** o vencimento pode ficar 1 dia depois do esperado e a liberação 2 dias depois (`app/services/EditaisService.php:1020-1043`). Pode ser a regra do cartório; confirmar e documentar.
- **Nenhum feriado é semeado.** Recesso forense (20/12–20/01), 2 de Julho, São Jorge e feriados nacionais dependem de cadastro manual, sem alerta quando o ano não tem feriados. Nenhum teste cobre recesso, feriado em fim de semana ou virada de ano.
- **Lacunas de domínio:** não existe lógica de prescrição nem de Meta CNJ; só "réu preso" gera prioridade automática.

### Dados
- Faltam FKs em `guias` e `editais`; guias usam `ON DELETE CASCADE` sobre subtarefas e alocados, e a trilha `guias_expedicao_historico` não tem FK.
- Faltam `UNIQUE (edital_id, ordem)` e `(edital_id, usuario_id)` em `editais_subtarefas` e `editais_alocados`.
- `status` e `etapa` são `VARCHAR` em guias/editais, mas `ENUM` em expedições (risco de grafia divergente).
- Collations e tamanhos de ID heterogêneos (`ascii_bin`, `utf8mb4_unicode_ci`, `CHAR(30)`, `VARCHAR(128)`); JOINs entre eles perdem índice.
- Sem `SET time_zone`; mistura de `NOW()` e `UTC_TIMESTAMP`, com risco de 3 h de diferença.
- Dois dos três expurgos (`purge-task-movements.php`, limpeza de usuários externos) não têm dry-run nem auditoria; a limpeza de usuários faz hard delete (LGPD). O purge de atas (`--confirm` + auditoria) é o padrão a seguir.
- Numeração de migrações com lacuna (não existe a 412) e vários arquivos com o mesmo prefixo de data.

### CI, testes e higiene
- **Sem runner de testes.** Contagens divergentes entre auditores (356 arquivos com ~150 não citados em CI; 215 com ~164 referências), mas a conclusão é a mesma: boa parte dos testes, incluindo os de autenticação e `api-security`, não roda em CI.
- Três workflows sem `permissions:` explícito: `deploy-dev.yml`, `php-syntax-check.yml`, `rei329-maintenance-guard.yml`. *Conferido.*
- `dependabot.yml` cobre só `github-actions`; faltam `composer` e `npm`. *Conferido.*
- `tmp/` com ~1,2 GB e ~17,5 mil arquivos, sem rotina de limpeza, abrigando worktrees ativos.
- ~55 worktrees irmãos em `D:\Projects\Clients`, quase todos fora do `git worktree list`; sem fonte da verdade clara.
- ~14 workflows específicos de tickets (`rei*`), alguns de investigação e rodando em todo push.
- Working tree sujo: 4 arquivos modificados e `.openclaw/`, `memory/`, `public/mockups/`, `tests/datajud/sigilo-ambiguo.test.php` não rastreados.

## Prioridade 3 — Baixo e informativo

- **Frontend:** `innerHTML` sem escape em `public/assets/js/shared/partes-instituicoes-create.js:62`; `showNotification` sem escape (hoje só com string fixa); ~101 `fetch` sem tratamento de 401/403, com ao menos 4 variantes de wrapper; ESLint cobre 7 de 104 arquivos JS; `outline` removido globalmente; tabelas sem `<caption>`; ícones de CDN sem SRI; 18 `alert`/`confirm` nativos.
- **Autenticação:** login responde mais rápido para CPF inexistente (enumeração por tempo); bloqueio por CPF permite travar a conta de terceiros; `tjba/metas-cartorio.php` sem autenticação; alguns endpoints conferem só `$_SESSION`, sem validar o token no banco; sessão ociosa de 4 h; exclusões em monitoramento, pauta, pessoas e instituições sem `DeleteAuthorization`; `DIRETORA`/`MAGISTRADA` comparados sem normalizar em alguns arquivos.
- **Integrações:** `app/Mni/MniClient.php:408` usa `CURLOPT_FOLLOWLOCATION => true` em chamada com senha (endpoint hoje suspenso por REI-81; corrigir antes de reativar).
- **Logs:** `error_log` de depuração em `app/rules/RulesAllocator.php:21-91`.
- **Config exposta:** `public/api/datajud/config.php` carrega o `.env` dentro do document root; `public/mockups/` e `public/templates/*.html` expostos.
- **Raiz:** `debug-*.log`, `tmp_dump.py`, `CHANGELOG.md.bak`, `VERSION.bak` (todos ignorados pelo `.gitignore`); `database/estrutura.sql` vazio; `JWT_SECRET` no `.env.example` é código morto.
- **Git:** `.git` com 503 refs e objeto temporário órfão; hook `post-commit` faz `amend` e reescreve commits; `gha_deploy_ed25519.pub` (chave pública) rastreado.
- **Trigger** `trg_historico_senha_update` usa `!=` (falha com `NULL`) e depende de execução manual.

## Controles bem implementados

- **Senhas e sessão:** Argon2id com política de senha; `session_regenerate_id(true)` no login; cookies HttpOnly/SameSite/Secure; `token_acesso` guardado como SHA-256 com sessão única por usuário.
- **Login e reset:** rate limit de login por CPF e IP com fail-closed; reset com token de 256 bits, uso único, TTL de 1 h e resposta uniforme.
- **Acesso:** `ApiAccessGuard` em 212 de 221 endpoints; `frame.php` com *deny* por padrão.
- **SQL e saída:** PDO com prepares reais e `IN()` com placeholders; views escapadas; CSV com neutralização de fórmulas.
- **Arquivos e PDF:** upload e download de atas bem protegidos; dompdf sem acesso remoto.
- **Integrações:** TLS padrão em todo cURL, timeouts presentes, CNJ validado antes de chamada externa; sem `unserialize`, `eval` PHP nem `shell_exec`.
- **CI:** actions fixadas por SHA, sem `pull_request_target`, sem `continue-on-error`, SSH com `StrictHostKeyChecking=yes`, WireGuard removido em `if: always()`.
- **Validadores:** CNJ (mod 97) e CPF corretos; migrador com checksum SHA-256 e manifesto consistente.

## Fora do alcance — verificar

1. Environment `production` do GitHub (revisores obrigatórios) e proteção da branch `main`.
2. Configuração real do nginx (cabeçalhos, `DocumentRoot` em `public/`) e `TRUSTED_PROXIES` de produção.
3. Sigilo nas exportações de cartas, guias e réus presos (só a variante de estudantes foi vista).
4. O commit `943a1a05` removeu um `.env` do repositório; o conteúdo continua no histórico. Confirmar rotação dos segredos.
5. Responsabilidade e alocação (`cartorio_allocation_rules`) e regra de devolução do dashboard 1.
6. `composer audit` e `npm audit` (CVEs de dompdf, phpmailer e `fokus-styles@3.0.0`, que traz `workspaces`, incomum para pacote publicado).
7. Confirmar se `LIMIT`/`OFFSET` concatenados em `GestaoExpedicoesRepository.php:186,314` são inteiros tipados.
8. Se o valor de `MNI_TJBA_ID_CONSULTANTE` é um CPF; se for, tratar como exposição de dado pessoal e avaliar limpeza de histórico.

## Ações recomendadas, em ordem

1. Trocar e-mail e identificador do `.env.example` por placeholders; verificar rotação de segredos do `.env` histórico.
2. Exigir revisores no environment `production`, backup obrigatório antes de migrations e deploy com rollback.
3. Fechar o cadastro público de estudantes: conta pendente de aprovação, rate limit e CSRF.
4. Corrigir o bloqueio de usuários, restringir ADMIN a ADMIN e invalidar sessão na troca de senha.
5. Travar a conclusão de tarefas (`FOR UPDATE` ou checagem de `rowCount`) e exigir ordem das etapas.
6. Definir a política de sigilo em leituras e exportações; aplicar guard de perfil em `pje-publico`.
7. Um runner único de testes e CI que falhe se um teste não for executado; completar `permissions:` e Dependabot.
8. Semear o calendário de feriados e confirmar a regra de contagem de prazos com o cartório.
9. Unificar migrações `.sql` num runner com checksum; regenerar o `schema.sql`; criar o `.down.sql` da 422.
10. Limpeza: worktrees órfãos, `tmp/`, workflows de tickets, refs do `.git`.
