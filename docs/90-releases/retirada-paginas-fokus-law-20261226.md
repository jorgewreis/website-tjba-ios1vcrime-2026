# Retirada das páginas substituídas pelo Fokus Law

Decisão de 26/12/2026: as páginas de editais, cartas recebidas, ofícios do cartório e ofícios do gabinete saem deste sistema, porque o Fokus Law já as substitui. Não há migração de registros para o Fokus Law.

## O que sai

- As quatro páginas, com cadastro, edição, listagem e exportação, os itens de menu, as APIs e os indicadores do painel.
- O recálculo de decurso de editais ao alterar um feriado.
- No servidor, a publicação apaga os arquivos correspondentes: o envio não remove o que deixou de existir no repositório.

## O que fica

- Cartas expedidas, CEJUSC, guias, pauta e os demais módulos.
- O histórico em `tarefa_movimentacoes`, inclusive o dos módulos retirados.

## Tabelas

`scripts/migrate-paginas-fokus-law-quarentena.php` renomeia onze tabelas com o prefixo `quarentena_`. Nenhum dado é apagado. O mesmo script com `--reverter` devolve os nomes originais.

A eliminação definitiva é uma mudança separada, com cópia de segurança conferida e confirmação própria, seguindo o precedente da Gestão de Expedições (30 dias em quarentena).

## Voltar atrás

Reverter o commit, executar o script com `--reverter` e publicar.

## Guias (26/12/2026, segunda parte)

Depois da migração manual, saem a listagem, a edição, o cadastro, as regras de alocação e a exportação de guias, os itens de menu e os contadores do painel. As APIs correspondentes também saem, exceto `cartorio-guias/reus-por-processo.php` e o script `cartorio-guias-create-ui.js`, que o cadastro do CEJUSC usa.

As tabelas `guias`, `guias_subtarefas` e `guias_alocados` ficam como estão, com os dados. As classes de serviço ficam até a decisão sobre as tabelas.

## Eliminação das tabelas

Pedido do Jorge em 26/12/2026, sem esperar os 30 dias. O painel deixa de ler as tabelas de guias e a publicação deixa de recriar as duas auxiliares. `scripts/drop-paginas-fokus-law-tables.php` apaga dezesseis tabelas: as onze em quarentena, `guias`, `guias_subtarefas`, `guias_alocados`, `guias_expedicao_historico` e `guia_criacao_idempotencia`.

A execução é manual, pelo fluxo de produção com `eliminar_tabelas_fokus_law`, e só depois de restaurar em banco isolado a cópia informada. O script recusa cópia com mais de 24 horas ou que não contenha cada tabela, e recusa se outra tabela ou visão depender delas. Depois disso, voltar atrás exige restaurar a cópia.
