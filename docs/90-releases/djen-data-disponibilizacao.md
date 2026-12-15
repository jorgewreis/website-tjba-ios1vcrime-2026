# DJEN: coluna de data de disponibilização

O código novo aceita o esquema legado e o aditivo. Quando existe e está validada, `processo_djen_vinculos.data_disponibilizacao` recebe a data informada pelo DJEN; a coluna legada `data_publicacao` continua recebendo o mesmo valor por compatibilidade. Nenhum registro anterior é preenchido automaticamente. Uma data de disponibilização não é, por si só, a data de publicação ou início de prazo.

A execução da migração DJEN permanece protegida pelos gates existentes do workflow opt-in, incluindo verificação de versão, backup, restauração e janela. O deploy normal não aplica essa alteração. A alteração do script protegido deve ser executada e registrada com SHA, versão efetiva do banco e evidências de backup e restauração antes de qualquer operação de produção. O DDL MySQL não é transacional.

Em reversão de código após o DDL, preserve a coluna nova e os registros. O migrador antigo pode recusar o esquema pela coluna adicional; não remova a coluna para satisfazê-lo. Reavalie o estado com o migrador correspondente à versão nova e os gates de recuperação antes de qualquer ação. Escritores antigos deixam a coluna nova nula.

Em 06/12/2026, a migração e a escrita dupla foram verificadas em MySQL 8.4.13/InnoDB descartável e isolado, com dados sintéticos. A classe de serviço e o migrador reais do HEAD `8f9edc24` foram exercitados de forma exploratória após o DDL: a classe antiga escreveu o campo legado, o migrador antigo recusou o esquema sem alterar os dados e o novo migrador foi reaplicado. Essa prova adicional ainda não está em teste versionado nem demonstra o banco efetivo de produção ou MariaDB.
