-- Reversão REI-416 (somente banco descartável).

ALTER TABLE `gestao_expedicoes_historico`
    DROP INDEX `idx_gestao_expedicoes_historico_ocorrido`;

ALTER TABLE `gestao_expedicoes_tarefas`
    DROP INDEX `idx_gestao_expedicoes_tarefas_area_vencimento`;

ALTER TABLE `gestao_expedicoes`
    DROP INDEX `idx_gestao_expedicoes_processo_situacao`,
    DROP INDEX `idx_gestao_expedicoes_situacao_created`;
