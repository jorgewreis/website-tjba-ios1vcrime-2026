-- Reversão REI-414 (somente banco descartável).

DROP TABLE IF EXISTS `gestao_expedicoes_tarefas`;

ALTER TABLE `gestao_expedicoes_regra_etapas`
    DROP INDEX `uq_gestao_expedicoes_regra_etapas_id_regra`,
    DROP COLUMN `area`;
