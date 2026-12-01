-- Reversão REI-410 (somente banco descartável).
-- Remove enriquecimentos das etapas e a tabela de variantes.

ALTER TABLE `gestao_expedicoes_regra_etapas`
    DROP FOREIGN KEY `fk_gestao_expedicoes_regra_etapas_regra`,
    DROP FOREIGN KEY `fk_gestao_expedicoes_regra_etapas_verbo`,
    DROP FOREIGN KEY `fk_gestao_expedicoes_regra_etapas_tipo`,
    DROP FOREIGN KEY `fk_gestao_expedicoes_regra_etapas_destino`,
    DROP FOREIGN KEY `fk_gestao_expedicoes_regra_etapas_meio`;

ALTER TABLE `gestao_expedicoes_regra_etapas`
    DROP INDEX `uq_gestao_expedicoes_regra_etapas_regra_ordem`,
    DROP INDEX `idx_gestao_expedicoes_regra_etapas_regra_ordem`,
    DROP INDEX `idx_gestao_expedicoes_regra_etapas_verbo`,
    DROP INDEX `idx_gestao_expedicoes_regra_etapas_tipo`,
    DROP INDEX `idx_gestao_expedicoes_regra_etapas_destino`,
    DROP INDEX `idx_gestao_expedicoes_regra_etapas_meio`;

ALTER TABLE `gestao_expedicoes_regra_etapas`
    DROP COLUMN `prioridade_minima`,
    DROP COLUMN `estado_inicial`,
    DROP COLUMN `meio_id`,
    DROP COLUMN `destino_id`,
    DROP COLUMN `tipo_tarefa_id`,
    DROP COLUMN `verbo_id`,
    DROP COLUMN `regra_id`;

DROP TABLE IF EXISTS `gestao_expedicoes_regras_tarefas`;
