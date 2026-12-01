# Descontinuação das telas e APIs v1

Registro da REI-379. Esta nota não remove rotas, views ou APIs.

## O que convive hoje

- Ofícios: `public/frame.php` aponta `oficioscartorio` para `cartorio-oficios-list.php` e `oficioscartorio2` para `cartorio-oficios-v2-list.php`. As APIs estão em `public/api/cartorio-oficios/` e `public/api/cartorio-oficios-v2/`.
- Dashboard: `public/api/dashboard/resumo.php` convive com `resumo-v2.php`, e há partials `*-v2-*`.

## Critério para retirar a v1

A v1 de um módulo só sai depois de os quatro itens abaixo estarem registrados na issue de homologação daquele módulo (para o dashboard, REI-351):

1. Homologação explícita da v2 por Jorge, no PR ou na issue.
2. Nenhuma rota de `public/frame.php` nem chamada de interface ainda aponta para a v1.
3. Um teste sintético cobre o fluxo da v2 que substitui a v1.
4. A data de remoção foi definida nessa homologação. Não há data nesta nota.

Até lá, correção de regra de negócio precisa ser conferida nas duas versões. O merge deste registro não apaga a v1 nem altera produção por si só.
