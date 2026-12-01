-- Reversão REI-413 (somente banco descartável).

DROP TABLE IF EXISTS `gestao_expedicoes`;

ALTER TABLE `gestao_expedicoes_regras_tarefas`
    DROP INDEX `uq_gestao_expedicoes_regras_tarefas_id_categoria`;
