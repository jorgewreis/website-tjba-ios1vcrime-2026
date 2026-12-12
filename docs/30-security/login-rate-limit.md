# Sessões e limite de tentativas de login

O login usa a tabela compartilhada `login_rate_limits`. Se ela não estiver
disponível, o login é recusado e o erro é registrado no log do PHP. A publicação
de produção verifica a leitura da tabela antes de sincronizar arquivos.

O endereço remoto é usado como IP do cliente por padrão. Quando houver proxy
reverso, configure `TRUSTED_PROXIES` no ambiente do servidor com os endereços
IP exatos dos proxies confiáveis, separados por vírgulas. O proxy de borda deve
remover os cabeçalhos encaminhados fornecidos pelo cliente e construir uma
cadeia `X-Forwarded-For` confiável. Endereços fora da lista não são aceitos como
proxies; intervalos CIDR não são suportados.

Sem essa configuração, um proxy compartilhado pode fazer vários usuários
dividirem o mesmo limite por IP. Verifique a topologia antes da publicação.

As sessões autenticadas são validadas no banco em cada requisição protegida;
contas inativas, tokens revogados e tokens expirados não são aceitos.

## Normalização, relógio e expiração (REI-754)

- O escopo de CPF só é gravado para CPF com exatamente 11 dígitos. Qualquer outra
  entrada (vazia, curta, longa) fica sujeita somente ao escopo de IP e não cria
  linha em `login_rate_limits`.
- O IP é validado (`FILTER_VALIDATE_IP`, no máximo 45 caracteres) e canonizado;
  valor inválido vira `0.0.0.0`. Assim `scope_value` (VARCHAR(191)) nunca estoura.
- Todas as datas vêm do relógio do banco (`NOW()`), lidas uma vez por operação e
  comparadas em UTC fixo no PHP. `time()`/`strtotime()` não participam da decisão,
  então o fuso do PHP não altera janelas nem bloqueios.
- Linhas sem bloqueio ativo e sem tentativa há mais de 24 horas (prazo em que o
  nível de bloqueio já zera) são removidas por `LoginRateLimiter::purgeExpired()`,
  chamada em 1% das falhas registradas (lote de 500). Não há migração: o esquema
  atual (`database/migrations/20261109_create_login_rate_limits.sql`) já tem o
  que a rotina precisa.
- Na virada para esta versão, linhas gravadas antes com `NOW()` continuam válidas
  (mesma fonte de tempo).

Teste: `tests/auth/login-rate-limiter-scopes.test.php` (exige um MySQL local
descartável, banco `rl_test*`; variáveis `RL_TEST_*` no cabeçalho do arquivo).

## Bloqueio por IP e por CPF+IP; CPF só desacelera (REI-752)

No login, três escopos são gravados a cada falha:

| Escopo (`scope_type`) | Valor | Efeito |
|---|---|---|
| `ip` | IP do cliente | bloqueio duro (5 falhas em 15 min; 15 min dobrando até 8 h) |
| `cpfip` | `<cpf>@<ip>` | bloqueio duro, mesmos parâmetros |
| `cpf` | CPF (11 dígitos) | **nunca bloqueia**; conta falhas na janela de 15 min |

Com 5 ou mais falhas no CPF (de qualquer IP), cada tentativa seguinte espera
1, 2, 4 e no máximo 4 segundos antes de verificar a senha. O titular continua
podendo entrar; um terceiro que apenas conheça o CPF não consegue travar a conta.
A mensagem de recusa continua genérica (`CPF ou senha inválidos.` ou a de excesso
de tentativas, que não cita CPF).

Reset de senha e cadastro de estudantes (limitador com prefixo de escopo) mantêm
o bloqueio por CPF: ali ele impede inundar a vítima de e-mails.

Limite conhecido: um ataque distribuído por muitos IPs contra um único CPF não é
mais cortado após 5 tentativas, só desacelerado e limitado a 5 tentativas por IP.
Linhas antigas de escopo `cpf` com bloqueio gravado antes desta versão deixam de
valer no login e expiram pela rotina de limpeza. Desbloqueio administrativo não é
necessário para o CPF; um IP ou par CPF+IP bloqueado expira sozinho (máx. 8 h).
