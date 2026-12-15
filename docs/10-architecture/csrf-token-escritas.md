# Token CSRF nas escritas internas (REI-753)

Desde dezembro de 2026, toda escrita interna passa a exigir **mesma origem e token CSRF da sessão**.

## Regra do servidor

- `bootstrapRequireTrustedPostRequest()` (`app/helpers/BootstrapHelper.php`) exige:
  1. método POST;
  2. Origin ou Referer da mesma origem exata (`bootstrapIsSameOriginPostRequest()`);
  3. com usuário na sessão, o token `$_SESSION['csrf_token']` no header `X-CSRF-Token` ou no campo `csrf_token` (`bootstrapRequestHasValidCsrfToken()`). Sessão autenticada sem token é recusada.
- `ApiAccessGuard::requireAccess($pages, true)` usa essa regra. Com a origem certa e o token ausente ou divergente, responde 403 com "A página expirou. Recarregue a página e tente novamente.".
- Sem usuário na sessão (por exemplo, `api/cadastro_estudantes.php`) continua valendo só a origem.
- O token gira a cada login (`Security::initializeAuthenticatedSession`) e é apagado no logout (`Security::clearAuthenticatedSession`).

## Cliente

- `public/assets/js/shared/csrf-fetch.js` acrescenta `X-CSRF-Token` a todo `fetch` e `XMLHttpRequest` de mesma origem com método diferente de GET/HEAD/OPTIONS, e o campo oculto `csrf_token` a formulários POST de mesma origem. O script nunca envia o token para outra origem e mantém um header definido pelo próprio chamador.
- `public/frame.php` injeta `<meta name="csrf-token">` e esse script logo após o `<head>` de toda tela interna (`app/helpers/CsrfHeadInjector.php`). `public/home.php` carrega o script no shell.

## Ao criar algo novo

- **Endpoint de escrita:** use `ApiAccessGuard::requireAccess([...], true)` ou `bootstrapRequireTrustedPostRequest()`. Não crie verificação própria de origem.
- **Tela interna nova:** sirva pelo `frame.php`. Não é preciso enviar o token à mão.
- **Página autenticada fora do `frame.php` que faz escrita:** inclua a meta `csrf-token` com `Security::generateCSRFToken()` e o `csrf-fetch.js` como primeiro script do `<head>`.
- **Testes sintéticos de escrita autenticada:** ponha `csrf_token` na sessão e o mesmo valor em `$_SERVER['HTTP_X_CSRF_TOKEN']` (ou no header `X-CSRF-Token` da requisição HTTP).

## Depois de publicar

Telas abertas antes da publicação não carregaram o script. A primeira escrita nessas telas recebe 403 "A página expirou"; basta recarregar.

Testes: `tests/api-security/rei753-csrf-token.test.php` e `tests/api-security/rei753-csrf-fetch.test.cjs`. Não os coloque em `tests/auth/`: essa pasta é dos pontos de entrada que exigem o sandbox atestado, e `tests/auth/sandbox-guard-rejection.test.py` recusa qualquer `.php` novo que não esteja classificado lá.
