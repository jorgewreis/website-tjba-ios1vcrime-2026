-- Reversão da etapa inicial configurável da tarefa pai / expedição.

UPDATE `gestao_expedicoes`
SET `situacao` = 'em_andamento'
WHERE `situacao` IN ('planejada', 'a_fazer', 'pendente');

ALTER TABLE `gestao_expedicoes`
    MODIFY COLUMN `situacao` ENUM('em_andamento', 'concluida', 'cancelada') NOT NULL DEFAULT 'em_andamento';

ALTER TABLE `gestao_expedicoes_regras_tarefas`
    DROP COLUMN `estado_inicial_tarefa_principal`;
