ALTER TABLE `gestao_expedicoes_regra_etapas`
    MODIFY COLUMN `estado_inicial` ENUM('pendente', 'concluida') NOT NULL DEFAULT 'pendente';

ALTER TABLE `gestao_expedicoes_tarefas`
    MODIFY COLUMN `status` ENUM('bloqueada', 'pendente', 'em_andamento', 'concluida', 'cancelada') NOT NULL DEFAULT 'bloqueada';
