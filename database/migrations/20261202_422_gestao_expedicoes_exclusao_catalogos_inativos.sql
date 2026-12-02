-- Permite excluir cadastros inativos sem apagar expedições e tarefas já materializadas.
-- Os nomes são congelados antes de as referências ficarem nulas.

ALTER TABLE `gestao_expedicoes`
    ADD COLUMN `categoria_nome_snapshot` VARCHAR(160) NULL AFTER `categoria_id`,
    ADD COLUMN `regra_nome_snapshot` VARCHAR(160) NULL AFTER `regra_id`;

ALTER TABLE `gestao_expedicoes_tarefas`
    ADD COLUMN `regra_nome_snapshot` VARCHAR(160) NULL AFTER `regra_id`,
    ADD COLUMN `verbo_nome_snapshot` VARCHAR(80) NULL AFTER `verbo_id`,
    ADD COLUMN `tipo_tarefa_nome_snapshot` VARCHAR(160) NULL AFTER `tipo_tarefa_id`,
    ADD COLUMN `destino_nome_snapshot` VARCHAR(160) NULL AFTER `destino_id`,
    ADD COLUMN `meio_nome_snapshot` VARCHAR(160) NULL AFTER `meio_id`;

UPDATE `gestao_expedicoes` e
LEFT JOIN `gestao_expedicoes_categorias` c ON c.`id` = e.`categoria_id`
LEFT JOIN `gestao_expedicoes_regras_tarefas` r ON r.`id` = e.`regra_id`
SET e.`categoria_nome_snapshot` = COALESCE(e.`categoria_nome_snapshot`, c.`nome`),
    e.`regra_nome_snapshot` = COALESCE(e.`regra_nome_snapshot`, r.`nome`);

UPDATE `gestao_expedicoes_tarefas` t
LEFT JOIN `gestao_expedicoes_regras_tarefas` r ON r.`id` = t.`regra_id`
LEFT JOIN `gestao_expedicoes_verbos` v ON v.`id` = t.`verbo_id`
LEFT JOIN `gestao_expedicoes_tipos_tarefa` tt ON tt.`id` = t.`tipo_tarefa_id`
LEFT JOIN `gestao_expedicoes_destinos` d ON d.`id` = t.`destino_id`
LEFT JOIN `gestao_expedicoes_meios` m ON m.`id` = t.`meio_id`
SET t.`regra_nome_snapshot` = COALESCE(t.`regra_nome_snapshot`, r.`nome`),
    t.`verbo_nome_snapshot` = COALESCE(t.`verbo_nome_snapshot`, v.`nome`),
    t.`tipo_tarefa_nome_snapshot` = COALESCE(t.`tipo_tarefa_nome_snapshot`, tt.`nome`),
    t.`destino_nome_snapshot` = COALESCE(t.`destino_nome_snapshot`, d.`nome`),
    t.`meio_nome_snapshot` = COALESCE(t.`meio_nome_snapshot`, m.`nome`);

ALTER TABLE `gestao_expedicoes_tarefas`
    DROP FOREIGN KEY `fk_gestao_expedicoes_tarefas_expedicao_regra`,
    DROP FOREIGN KEY `fk_gestao_expedicoes_tarefas_etapa_regra`,
    DROP FOREIGN KEY `fk_gestao_expedicoes_tarefas_verbo`,
    DROP FOREIGN KEY `fk_gestao_expedicoes_tarefas_tipo`,
    DROP FOREIGN KEY `fk_gestao_expedicoes_tarefas_destino`,
    DROP FOREIGN KEY `fk_gestao_expedicoes_tarefas_meio`;

ALTER TABLE `gestao_expedicoes`
    DROP FOREIGN KEY `fk_gestao_expedicoes_categoria_regra`;
ALTER TABLE `gestao_expedicoes_regras_tarefas`
    DROP FOREIGN KEY `fk_gestao_expedicoes_regras_tarefas_categoria`;

ALTER TABLE `gestao_expedicoes`
    MODIFY `categoria_id` CHAR(30) NULL,
    MODIFY `regra_id` CHAR(30) NULL;
ALTER TABLE `gestao_expedicoes_regras_tarefas`
    MODIFY `categoria_id` CHAR(30) NULL;
ALTER TABLE `gestao_expedicoes_tarefas`
    MODIFY `regra_id` CHAR(30) NULL;

ALTER TABLE `gestao_expedicoes`
    ADD CONSTRAINT `fk_gestao_expedicoes_categoria`
        FOREIGN KEY (`categoria_id`) REFERENCES `gestao_expedicoes_categorias` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT,
    ADD CONSTRAINT `fk_gestao_expedicoes_regra`
        FOREIGN KEY (`regra_id`) REFERENCES `gestao_expedicoes_regras_tarefas` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT;
ALTER TABLE `gestao_expedicoes_regras_tarefas`
    ADD CONSTRAINT `fk_gestao_expedicoes_regras_tarefas_categoria`
        FOREIGN KEY (`categoria_id`) REFERENCES `gestao_expedicoes_categorias` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT;
ALTER TABLE `gestao_expedicoes_tarefas`
    ADD CONSTRAINT `fk_gestao_expedicoes_tarefas_expedicao`
        FOREIGN KEY (`expedicao_id`) REFERENCES `gestao_expedicoes` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
    ADD CONSTRAINT `fk_gestao_expedicoes_tarefas_etapa`
        FOREIGN KEY (`etapa_id`) REFERENCES `gestao_expedicoes_regra_etapas` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT,
    ADD CONSTRAINT `fk_gestao_expedicoes_tarefas_regra`
        FOREIGN KEY (`regra_id`) REFERENCES `gestao_expedicoes_regras_tarefas` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT,
    ADD CONSTRAINT `fk_gestao_expedicoes_tarefas_verbo`
        FOREIGN KEY (`verbo_id`) REFERENCES `gestao_expedicoes_verbos` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT,
    ADD CONSTRAINT `fk_gestao_expedicoes_tarefas_tipo`
        FOREIGN KEY (`tipo_tarefa_id`) REFERENCES `gestao_expedicoes_tipos_tarefa` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT,
    ADD CONSTRAINT `fk_gestao_expedicoes_tarefas_destino`
        FOREIGN KEY (`destino_id`) REFERENCES `gestao_expedicoes_destinos` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT,
    ADD CONSTRAINT `fk_gestao_expedicoes_tarefas_meio`
        FOREIGN KEY (`meio_id`) REFERENCES `gestao_expedicoes_meios` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT;

ALTER TABLE `gestao_expedicoes_regra_etapas`
    DROP FOREIGN KEY `fk_gestao_expedicoes_regra_etapas_verbo`,
    DROP FOREIGN KEY `fk_gestao_expedicoes_regra_etapas_tipo`,
    DROP FOREIGN KEY `fk_gestao_expedicoes_regra_etapas_destino`,
    DROP FOREIGN KEY `fk_gestao_expedicoes_regra_etapas_meio`,
    ADD CONSTRAINT `fk_gestao_expedicoes_regra_etapas_verbo`
        FOREIGN KEY (`verbo_id`) REFERENCES `gestao_expedicoes_verbos` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT,
    ADD CONSTRAINT `fk_gestao_expedicoes_regra_etapas_tipo`
        FOREIGN KEY (`tipo_tarefa_id`) REFERENCES `gestao_expedicoes_tipos_tarefa` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT,
    ADD CONSTRAINT `fk_gestao_expedicoes_regra_etapas_destino`
        FOREIGN KEY (`destino_id`) REFERENCES `gestao_expedicoes_destinos` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT,
    ADD CONSTRAINT `fk_gestao_expedicoes_regra_etapas_meio`
        FOREIGN KEY (`meio_id`) REFERENCES `gestao_expedicoes_meios` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT;
