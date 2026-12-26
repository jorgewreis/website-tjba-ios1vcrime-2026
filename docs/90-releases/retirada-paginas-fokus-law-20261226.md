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
