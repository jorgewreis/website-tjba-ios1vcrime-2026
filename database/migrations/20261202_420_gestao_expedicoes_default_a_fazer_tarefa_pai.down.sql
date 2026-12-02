ALTER TABLE `gestao_expedicoes_regras_tarefas`
    MODIFY COLUMN `estado_inicial_tarefa_principal` ENUM(
        'planejada',
        'a_fazer',
        'em_andamento',
        'pendente',
        'concluida'
    ) NOT NULL DEFAULT 'em_andamento'
        COMMENT 'Etapa inicial da tarefa pai / expedição ao materializar a regra';