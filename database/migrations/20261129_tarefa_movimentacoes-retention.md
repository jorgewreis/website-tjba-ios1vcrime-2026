# Trilha de movimentações: execução e retenção

## Política

`tarefa_movimentacoes` guarda eventos mínimos de ciclo de tarefa por um ano. A aplicação calcula `expires_at_utc` a partir de `occurred_at_utc` em UTC; o expurgo físico é executado diariamente pelo cron do servidor. O horário do cron segue o fuso configurado no host, enquanto a condição de expiração compara UTC no MySQL. A rotina remove lotes de até 5.000 linhas por instrução e pode ser repetida sem alterar o resultado já expurgado.

O histórico não é preenchido com `updated_at` nem reconstruído retrospectivamente. Eventos contêm somente códigos e IDs opacos; nomes, números de processo e payloads ficam fora da trilha.
Como a retenção é de um ano, a idade exata de uma fila aberta por mais de um ano deixa de ser reconstruível depois do expurgo do `stage_started`; o Dashboard 2 deve mostrar idade indisponível nesse caso, salvo se houver decisão futura para manter um estado operacional durável separado.

Cada linha associa tipo/ID da tarefa, subtarefa quando houver, etapa, tipo de movimentação, estado anterior/novo, ator (`usuario_id`), responsável designado, processo quando existente, instante UTC e chave SHA-256 de idempotência. Atribuições registram origem (regra, manual ou automática), código da regra e responsável anterior quando conhecidos. As alterações da configuração global mantêm também seu histórico próprio em `cartorio_alocacoes_regras_historico`; alterar a configuração só afeta novas atribuições e etapas futuras. Os tipos de movimentação permitidos são cadastro, início/conclusão de etapa, mudança de estado, atribuição, atualização operacional, cancelamento e exclusão.

O escopo inicial cobre cartas expedidas e recebidas, guias, ofícios de Cartório e Gabinete, editais, audiências, monitoramentos eletrônicos e registros CEJUSC/Medidas Protetivas. O evento guarda o ID interno do processo, nunca número/CNJ. O CEJUSC passa a persistir a relação com `processos.id` para novos registros e atualizações; registros anteriores não recebem backfill. Quando o domínio não possui responsável designado, `responsavel_usuario_id` permanece nulo; o ator continua obrigatório.

## Agendamento

O workflow de produção aplica a migration aditiva antes da sincronização do código, enviando o script e o SQL para uma pasta temporária privada. Após o sync, `scripts/migrate-task-movements.php` confere novamente a estrutura e grava, uma única vez, o marco prospectivo `tarefa_movimentacoes` em `dashboard2_metric_coverage`; a ausência de eventos anterior a esse marco não significa zero. Em seguida, `scripts/install-cron-task-movements.sh` instala/substitui apenas a entrada com marcador `ios1vcrime-task-movements-retention`. O expurgo grava a saída em `storage/logs/task-movements-retention.log`. Nenhuma etapa foi executada em produção por este trabalho.

## Privilégios e recuperação

O usuário do app precisa de `INSERT` e `SELECT` na tabela; o processo agendado precisa de `DELETE` e `SELECT` nela. A tabela não usa FK para `processos` ou `usuarios`: os schemas versionados disponíveis não comprovam tipos compatíveis em todos os ambientes. O repository verifica as relações quando IDs são fornecidos. A migration não remove nem reescreve tabelas existentes; para rollback funcional, interrompa o cron e reverta a versão de aplicação. A tabela deve ser preservada para recuperação/auditoria, não removida automaticamente.
