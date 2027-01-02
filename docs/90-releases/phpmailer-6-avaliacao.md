# Atualização de segurança do PHPMailer 7

Registro da avaliação que substituiu a decisão da REI-382 de permanecer na linha 6.

## Evidência

- O deploy de produção interrompeu o fluxo porque `composer audit --locked --no-dev` encontrou oito avisos de segurança no `phpmailer/phpmailer` v6.12.0.
- `composer.json` exige `phpmailer/phpmailer: ^7.4` e `composer.lock` resolve v7.5.3 (atualizado em 01/01/2027, por aviso de segurança que alcança até a v7.5.0).
- `app/services/SmtpTransactionalMailer.php` usa chamadas compatíveis com a API mantida: `isSMTP`, `Host`, `Port`, `SMTPAuth`, `SMTPSecure`, `setFrom`, `addAddress`, `addBCC`, `isHTML`, `Subject`, `Body`, `AltBody` e `send`.
- O teste `tests/auth/smtp-capture.test.php` cobre a entrega de uma mensagem sintética ao Mailpit isolado.

## Decisão

Atualizar para PHPMailer v7.5.3 para remover os avisos que bloqueiam o deploy. A etapa de SMTP deve continuar restrita ao ambiente de teste isolado; a mudança não altera os parâmetros de produção.
