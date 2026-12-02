ALTER TABLE `gestao_expedicoes_tarefas`
    DROP INDEX `idx_gestao_expedicoes_tarefas_regra_status_vencimento`;

ALTER TABLE `gestao_expedicoes_regra_etapas`
    DROP FOREIGN KEY `fk_gestao_expedicoes_regra_etapas_responsavel`;

ALTER TABLE `gestao_expedicoes_regra_etapas`
    DROP INDEX `idx_gestao_expedicoes_regra_etapas_responsavel`;

ALTER TABLE `gestao_expedicoes_regra_etapas`
    DROP COLUMN `responsavel_id`;
