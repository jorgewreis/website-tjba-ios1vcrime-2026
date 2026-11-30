# Dashboard 2 — pessoas cadastradas

O indicador pessoal considera registros de pessoas cadastradas com autoria atribuída ao usuário autenticado e data de criação dentro do período selecionado. A coleta é prospectiva e não atribui autoria a registros históricos sem evidência.

Até o início da janela selecionada ser posterior ao marco de cobertura, a série é apresentada como mínimo identificado: dias sem evidência ficam sem cobertura, não são convertidos em zero. Depois que a janela inteira está coberta, o serviço valida a autoria e as datas dos registros antes de preencher dias sem cadastro com zero. Se encontrar registro sem autoria na janela, data desconhecida, data futura ou fuso divergente, a série volta ao estado parcial/indisponível.

A tabela `partes` não possui rota de exclusão do cadastro base na aplicação. O total completo e o comparativo só são liberados em janelas integralmente cobertas; o comparativo ainda exige três colegas ativos com mesmo conjunto de perfis, setor e instituição, e não expõe nomes ou contagens individuais.
