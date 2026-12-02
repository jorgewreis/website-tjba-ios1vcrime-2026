-- Alinha o DEFAULT da etapa inicial da tarefa agrupadora com o produto (A fazer).
-- Registros já gravados não são alterados.

ALTER TABLE `gestao_expedicoes_regras_tarefas`
    MODIFY COLUMN `estado_inicial_tarefa_principal` ENUM(
        'planejada',
        'a_fazer',
        'em_andamento',
        'pendente',
        'concluida'
    ) NOT NULL DEFAULT 'a_fazer'
        COMMENT 'Etapa inicial da tarefa pai / expedição ao materializar a regra';