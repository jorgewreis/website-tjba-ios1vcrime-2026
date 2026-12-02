-- Titular vigente da etapa (fila da regra). Não altera tarefas já materializadas.
-- A coluna alocacao_regra_id permanece por compatibilidade e deixa de ser o caminho da UI.

ALTER TABLE `gestao_expedicoes_regra_etapas`
    ADD COLUMN `responsavel_id` CHAR(30) NULL
        COMMENT 'Titular vigente da etapa; copiado para a tarefa na materialização'
        AFTER `alocacao_regra_id`;

ALTER TABLE `gestao_expedicoes_regra_etapas`
    ADD KEY `idx_gestao_expedicoes_regra_etapas_responsavel` (`responsavel_id`);

ALTER TABLE `gestao_expedicoes_regra_etapas`
    ADD CONSTRAINT `fk_gestao_expedicoes_regra_etapas_responsavel`
        FOREIGN KEY (`responsavel_id`) REFERENCES `usuarios` (`id_usuario`)
        ON DELETE RESTRICT
        ON UPDATE RESTRICT;

ALTER TABLE `gestao_expedicoes_tarefas`
    ADD KEY `idx_gestao_expedicoes_tarefas_regra_status_vencimento`
        (`regra_id`, `natureza`, `status`, `vencimento_em`);
