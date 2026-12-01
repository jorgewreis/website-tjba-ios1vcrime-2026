# Avaliação do PHPMailer 7

Registro da REI-382. Esta nota não troca a dependência.

## Evidência conferida no lock

- `composer.json` exige `phpmailer/phpmailer: ^6.9`.
- `composer.lock` resolve `v6.12.0`.
- A auditoria de 30/11/2026 viu a linha 7 disponível e nenhum aviso do `composer audit` na versão travada.
- `app/services/SmtpTransactionalMailer.php` usa a API estável: `isSMTP`, `Host`, `Port`, `SMTPAuth`, `SMTPSecure`, `setFrom`, `addAddress`, `addBCC`, `isHTML`, `Subject`, `Body`, `AltBody` e `send`.

## Decisão

Permanecer na linha 6. O deploy de produção executa `composer install` a partir do lock. Subir para a versão 7 mudaria o envio transacional em produção sem um teste de SMTP isolado neste repositório. Não há vulnerabilidade conhecida registrada na evidência da auditoria para o `v6.12.0`.

A troca para a linha 7 fica para uma pull request própria, com envio sintético que prove entrega, falha de autenticação e o modo sem criptografia restrito ao sandbox.
