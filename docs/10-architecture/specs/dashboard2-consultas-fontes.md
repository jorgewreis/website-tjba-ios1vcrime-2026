# Dashboard 2 — consultas realizadas

O indicador soma, por usuário e período selecionado, aberturas de fichas de processo, de parte e de instituição após o carregamento autorizado da ficha. O evento guarda categoria, usuário e instante UTC; não guarda identificador, nome ou número da ficha. A chave de idempotência deriva de um nonce aleatório e evita contar uma tentativa repetida como outra abertura.

A coleta começa prospectivamente com o primeiro evento registrado. Datas anteriores ao início de cobertura ficam desconhecidas; não existe histórico retroativo confiável. A entrega pelo navegador admite retentativas limitadas, mas pode falhar se a sessão ou a conexão terminar. Por isso o indicador é apresentado como registro parcial, mesmo após o início da coleta, e não comprova o total integral de consultas. A data do marco é informada separadamente do total filtrado no período.

A migração cria somente a tabela de eventos e valida a tabela compartilhada de cobertura e os índices exigidos. Deve ocorrer antes da publicação do código. Um rollback de código preserva as tabelas e os eventos; o período em que uma versão sem instrumentação receber tráfego não terá cobertura completa. A recuperação de cobertura exige decisão e verificação explícitas, sem inferir eventos ausentes.
