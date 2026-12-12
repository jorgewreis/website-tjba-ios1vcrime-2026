# Checklist de desligamento do ios1vcrime.com.br

**Contexto:** o piloto da 1ª Vara Crime de Ilhéus é da Fokus Law e é implementado em `dev.fokuscloud.com.br`.
O site atual `ios1vcrime.com.br` será desativado quando o piloto terminar por completo.
Este checklist só deve ser executado depois do marco "piloto concluído" (item 0).

Origem dos itens: auditoria `docs/auditoria-piloto-2026-12-11.md`, workflows em `.github/workflows/`,
scripts em `scripts/` e variáveis de `.env.example`. Itens marcados **(verificar)** dependem de
informação que o repositório não tem (painel de hospedagem, DNS, contratos).

Legenda: `[ ]` pendente · responsável e data entram ao lado de cada item ao executar.

---

## 0. Condição de partida (não desligar antes)

- [ ] Piloto declarado concluído por quem decide (Fokus Law / Vara). Registrar data e quem aprovou.
- [ ] Todos os módulos usados no legado existem e foram aceitos no `dev.fokuscloud.com.br`.
- [ ] Período de operação em paralelo definido (sugestão: pelo menos um ciclo completo das rotinas semanais, como a revisão de réus presos por e-mail).
- [ ] **Dependências do piloto no domínio do legado resolvidas (item 0.1 abaixo).** Sem isso, desligar o `ios1vcrime.com.br` derruba o piloto.
- [ ] Comunicação aos usuários (servidores, estagiários/estudantes) com a data de corte e o novo endereço.

### 0.1 Dependência do piloto no domínio `ios1vcrime.com.br`

A auditoria do monorepo `jorgewreis/fokus` (`develop`, commit `1a5df849`, 2026-12-11) encontrou usos do domínio do legado no próprio piloto FOKUS-VARA. Valem como **hipótese a confirmar**: foram lidos no código, não observados em execução, e o ambiente do piloto informado é `dev.fokuscloud.com.br`.

| Onde (no monorepo `fokus`) | O que depende do domínio |
|---|---|
| `.github/workflows/law-dev-deploy.yml` | publica em `law.ios1vcrime.com.br`; fallback `https://dev.ios1vcrime.com.br` para a origem do site legado |
| `apps/law-web/app/app-shell.tsx` (perto da linha 301) | trata `https://dev.ios1vcrime.com.br` como origem legada fixa no código |
| `apps/law-web/app/legado/legacy-frame.tsx` e `NEXT_PUBLIC_LAW_LEGACY_SITE_ORIGIN` | o piloto embute o site legado em iframe a partir dessa origem |
| `LAW_WEB_FRAME_ANCESTORS` | lista de origens autorizadas a embutir o piloto, hoje com hosts do legado |
| `docs/.../vara-modulo-embutido.md` | cita `law.fokuscloud.com.br`, divergindo do workflow (documentação e código discordam) |

Antes do corte:

- [ ] Confirmar com o time qual é o endereço efetivo do piloto (`dev.fokuscloud.com.br`, `law.fokuscloud.com.br` ou `law.ios1vcrime.com.br`) e quais secrets/variáveis `LAW_DEV_*` apontam para o domínio antigo.
- [ ] Mover o deploy do piloto para domínio próprio (workflow, vhost, certificado TLS e DNS) **antes** de desligar o legado, com período de convivência.
- [ ] Trocar o domínio fixo no código (`app-shell.tsx`) por configuração e atualizar `NEXT_PUBLIC_LAW_LEGACY_SITE_ORIGIN` e `LAW_WEB_FRAME_ANCESTORS`.
- [ ] Definir o destino do iframe legado: remover a integração no corte, ou apontar para uma página de encerramento.
- [ ] Corrigir a documentação que diverge do workflow (`vara-modulo-embutido.md`).
- [ ] Revisar cookies e OIDC: `redirect_uri` registrado no Cloud, `Origin` aceito pela API (`CORS_ORIGIN`) e `Secure`/prefixo `__Host-` dependem do host. Trocar de domínio exige reregistrar o cliente OIDC.
- [ ] Reduzir o TTL do DNS dos dois domínios alguns dias antes e testar o login completo (OIDC, TOTP, sessão) no domínio novo.
- [ ] Só depois de tudo acima verde, seguir para a seção 1.

## 1. Congelar o legado

- [ ] Ativar manutenção no legado (`MAINTENANCE_UNTIL` no `.env` de produção) para impedir novas gravações durante a migração final.
- [ ] Desabilitar o deploy automático: workflow `deploy-prod.yml` (gatilho em push na `main`). Desativar o workflow no GitHub ou remover o gatilho **depois** do último deploy necessário.
- [ ] Revisar o environment `production` do GitHub e os secrets de deploy (SSH, host, WireGuard). Revogar ao final (item 6).
- [ ] Registrar a última versão em produção (`SITE_DEPLOYED_AT` e tag/commit) para referência futura.

## 2. Dados: migrar, reter ou descartar

O legado guarda dados pessoais (CPF, e-mail, telefone de usuários e estudantes) e dados de processos criminais, alguns sigilosos.

- [ ] Inventariar as tabelas com dados pessoais e processuais (usar `database/schema.sql`, `database/migrations/` e `docs/00-foundation/documento-regras-exclusao.md`).
- [ ] Definir, por categoria, o destino: migrar para o novo ambiente, arquivar ou descartar. Registrar a base legal/prazo de retenção (LGPD) com o controlador dos dados.
- [ ] Gerar um **dump final completo** do banco com o legado em manutenção. Validar que restaura (restaurar em banco descartável e conferir contagens).
- [ ] Migrar para o `dev.fokuscloud.com.br` apenas o que foi decidido. Conferir contagens por tabela antes x depois e amostras de registros.
- [ ] Arquivos fora do banco (anexos, PDFs gerados, uploads): localizar o diretório no servidor **(verificar)**, copiar e conferir hash/contagem.
- [ ] Backups existentes: o script `scripts/backup-vara-cartas-db.php` e qualquer outro backup agendado. Decidir o que fica retido, onde, e por quanto tempo. Backups também contêm dados pessoais e entram no prazo de descarte.
- [ ] Guardar o dump final cifrado, com responsável pela guarda e data de descarte definidas.
- [ ] Atender pedidos de titulares que estejam em aberto antes de descartar (acesso, correção, eliminação).

## 3. Integrações externas e agendamentos

Cada integração do legado precisa ser **transferida** para o ambiente novo ou **encerrada**, nunca deixada ativa sem dono.

| Item | Onde aparece | Ação |
|---|---|---|
| Consulta MNI/TJBA (`MNI_TJBA_*`) | `.env.example` | Confirmar com o tribunal se a credencial de consultante é reaproveitada no novo ambiente ou se o cadastro do legado deve ser encerrado. **(verificar)** |
| DataJud (`DATAJUD_API_KEY`) | `.env.example` | Revogar a chave do legado e usar uma própria do novo ambiente. |
| SMTP (`MAIL_*`) | `.env.example` | Revogar/trocar a senha da caixa usada pelo legado. Conferir SPF/DKIM do domínio antigo. |
| Open Exchange Rates (`OXR_*`) | `.env.example` | Revogar a chave se não for usada no novo ambiente. |
| Assinatura de sessão (`JWT_SECRET`) | `.env.example` | Descartar com o `.env`. Nunca reutilizar no ambiente novo. |
| E-mail semanal de revisão de réus presos | `scripts/install-cron-gabinete-reus-presos-revisao-email.*` | Garantir que o novo ambiente envia o e-mail **antes** de desligar o cron do legado, para não haver semana sem aviso nem envio duplicado. |

Crons instalados pelo legado (remover do crontab do servidor ao final; conferir com `crontab -l` **(verificar)**):

- [ ] `install-cron-catalogo-tjba.sh`
- [ ] `install-cron-gabinete-reus-presos-revisao-email.sh`
- [ ] `install-cron-inactive-external-users.sh`
- [ ] `install-cron-processos-datajud.sh`
- [ ] `install-cron-task-movements.sh`
- [ ] entradas marcadas `# ios1vcrime-cartorio-tarefas-automacao` (o `deploy-prod.yml` já remove esta marca; confirmar)

## 4. Domínio, DNS e servidor

- [ ] Decidir o destino do tráfego de `ios1vcrime.com.br`: redirecionamento 301 para o novo endereço, página de aviso de encerramento ou saída do ar. Definir por quanto tempo.
- [ ] Reduzir o TTL do DNS alguns dias antes do corte. **(verificar)**
- [ ] Planejar o fim do certificado TLS e da renovação automática. **(verificar)**
- [ ] Decidir sobre a renovação do domínio: manter registrado (evita que terceiros o assumam e recebam e-mail/tráfego antigo) ou deixar expirar de forma consciente.
- [ ] Servidor: parar e remover o pool PHP-FPM `ios1vcrime.com.br.conf` e o vhost. **(verificar)**
- [ ] Desmontar o acesso VPN (WireGuard) usado pelo deploy e remover a chave do servidor.
- [ ] Remover o diretório da aplicação e o banco **somente** após o item 2 estar confirmado e o prazo de retenção definido.

## 5. Acessos e segredos

- [ ] Desativar todas as contas de usuários do legado (ou o banco inteiro, ao descartar).
- [ ] Rotacionar ou revogar tudo que passou pelo `.env` do legado: banco (`DB_*`), SMTP, DataJud, MNI, OXR, `JWT_SECRET`.
- [ ] **Histórico do git:** o commit `943a1a05` contém um CPF e um e-mail pessoal que estavam no `.env.example`. Decidir se aceita a exposição ou se reescreve o histórico / troca os dados afetados. Reescrever histórico exige avisar quem tem clones.
- [ ] Remover chaves SSH e usuários de deploy do servidor.
- [ ] Remover os secrets do GitHub ligados ao deploy do legado e, se o environment `production` deixar de ser usado, arquivar/remover.

## 6. Repositório e documentação

- [ ] Marcar o legado como encerrado em `docs/00-foundation/contexto-ativo.md` (data, motivo, destino).
- [ ] Remover ou arquivar o que só serve ao legado: `deploy-prod.yml`, scripts `install-cron-*` do servidor antigo, referências a `ios1vcrime.com.br`. Manter o que migra para o ambiente novo.
- [ ] Tag final no git (por exemplo `legado-ios1vcrime-final`) no último commit implantado.
- [ ] Atualizar `README`/documentos que citam o endereço antigo.

## 7. Encerramento

- [ ] Verificação pós-desligamento: o endereço antigo responde como definido, nenhum cron do legado dispara, nenhum e-mail sai do servidor antigo.
- [ ] Ata de encerramento com data, responsável, o que foi migrado, o que foi descartado e quando, e onde ficou o dump final.
- [ ] Data marcada para descartar o dump final e os backups, com responsável.

---

## Riscos a observar

- **Semana sem aviso:** desligar o cron do e-mail de réus presos antes de o novo ambiente enviá-lo.
- **Dados sem dono:** backups e dumps esquecidos em servidor ou máquina pessoal depois do descarte do banco.
- **Credencial viva:** chaves de DataJud/MNI/SMTP que continuam válidas depois do desligamento.
- **Domínio solto:** deixar o domínio expirar sem decisão e ele ser registrado por terceiros.
- **Piloto preso ao domínio antigo:** desligar o `ios1vcrime.com.br` enquanto o deploy, o iframe ou o OIDC do piloto ainda apontam para ele.
- **Corte sem validação de restore:** descartar o legado sem ter testado a restauração do dump final.
