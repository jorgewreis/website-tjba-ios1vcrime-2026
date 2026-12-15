# Recuperação do bloqueio de frequência DataJud

O serviço pode receber HTTP 429 com `Retry-After` numérico maior do que a aritmética do controle compartilhado consegue representar com segurança. Nesse caso, ele tenta gravar `blocked_unrepresentable=1` no hash Redis `ios1vcrime:datajud:pace:v1`, sem prazo de expiração. Enquanto esse marcador existir, novas consultas pelo controle atualizado são recusadas. A resposta ao usuário informa que o prazo não pôde ser aplicado com segurança. O número do processo e a chave DataJud não fazem parte do marcador.

## Antes de qualquer recuperação

1. Identifique a instância Redis efetivamente usada por **todos** os consumidores e confirme a versão do código de cada um. A implementação atual usa `127.0.0.1:6379`; isso não demonstra compartilhamento entre hosts ou containers. Não presuma coordenação com versões antigas nem com Redis que perdeu seus dados.
2. Investigue o cabeçalho recebido e confirme com a fonte quando a retomada é permitida. **Não remova o marcador para contornar uma espera ainda válida.** A API não fornece confirmação automática de que uma espera irrepresentável terminou.
3. Pare os consumidores de DataJud de modo controlado e confirme que não há chamada em curso nem proprietário ativo. Confirme o Redis e o banco lógico antes de ler ou alterar o hash; os exemplos usam o padrão local da aplicação e não alteram configurações.
4. Registre autorização, motivo, evidência da confirmação externa e resultado da inspeção no procedimento operacional da equipe. Não registre credenciais nem números de processo.

## Inspeção e retomada autorizada

No host e banco Redis efetivamente identificados, com acesso administrativo apropriado:

```sh
redis-cli -h 127.0.0.1 -p 6379 HGET ios1vcrime:datajud:pace:v1 blocked_unrepresentable
redis-cli -h 127.0.0.1 -p 6379 HEXISTS ios1vcrime:datajud:pace:v1 owner
redis-cli -h 127.0.0.1 -p 6379 PTTL ios1vcrime:datajud:pace:v1
```

O marcador deve ser `1`, `owner` deve retornar `0` e o TTL normalmente será `-1`. Se houver divergência, ausência do marcador ou consumidores ativos, interrompa a retomada e investigue. Somente após as confirmações acima e autorização operacional explícita, remova **apenas** o marcador:

```sh
redis-cli -h 127.0.0.1 -p 6379 HDEL ios1vcrime:datajud:pace:v1 blocked_unrepresentable
```

Confirme que `HGET` não retorna valor e reinicie os consumidores conforme o procedimento aprovado. Não use `FLUSHDB`, `FLUSHALL` ou exclusão da chave completa: outros campos podem guardar reservas ou pausas válidas. Um `HDEL` não repara falha do Redis nem confirma que a fonte esteja disponível.

## Limites conhecidos e verificações

Se o Redis falhar quando a resposta 429 chega e o serviço não conseguir gravar o marcador ou o cooldown, a reserva anterior expira em 150 segundos. Não há garantia de que outros processos respeitarão uma espera maior. Perda do estado do Redis, instâncias Redis diferentes e versões antigas em execução também podem impedir a coordenação. Nenhuma destas condições é corrigida por este roteiro.

Verificações locais sem chamadas judiciais reais:

```sh
php tests/datajud/pacer-extreme.test.php
php tests/datajud/service-http.test.php
```

O primeiro teste valida parsing e classificação com transporte e, quando disponível, double do Redis. Os scripts Lua também foram exercitados em container Redis descartável, sem rede, com sistema de arquivos somente leitura e `/data` temporário; essa execução pontual não demonstra topologia de produção ou cobertura automática de CI.
