-- Reversão REI-422 (somente banco descartável).
--
-- ATENÇÃO: perde os snapshots de nome (*_nome_snapshot) e restaura FKs RESTRICT
-- e colunas NOT NULL. Falha, por desenho, se existir expedição/tarefa cujo
-- catálogo já foi excluído (categoria_id/regra_id NULL): nesse caso os dados
-- históricos dependem dos snapshots e a reversão NÃO deve ser forçada.
-- Em produção, reverter o código não exige reverter o banco; preserve as colunas.

-- 1) Etapas de regra: destino/meio voltam a RESTRICT (estado de 20261201_410).
--    verbo/tipo nunca foram alterados pela 422.
ALTER TABLE `gestao_expedicoes_regra_etapas`
    DROP FOREIGN KEY `fk_gestao_expedicoes_regra_etapas_destino`,
    DROP FOREIGN KEY `fk_gestao_expedicoes_regra_etapas_meio`;
-- MySQL 8 recusa DROP e ADD do mesmo nome no mesmo ALTER (erro 1826): passo separado.
ALTER TABLE `gestao_expedicoes_regra_etapas`
    ADD CONSTRAINT `fk_gestao_expedicoes_regra_etapas_destino`
        FOREIGN KEY (`destino_id`) REFERENCES `gestao_expedicoes_destinos` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
    ADD CONSTRAINT `fk_gestao_expedicoes_regra_etapas_meio`
        FOREIGN KEY (`meio_id`) REFERENCES `gestao_expedicoes_meios` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT;

-- 2) Remove as FKs introduzidas pela 422.
ALTER TABLE `gestao_expedicoes_tarefas`
    DROP FOREIGN KEY `fk_gestao_expedicoes_tarefas_expedicao`,
    DROP FOREIGN KEY `fk_gestao_expedicoes_tarefas_etapa`,
    DROP FOREIGN KEY `fk_gestao_expedicoes_tarefas_regra`,
    DROP FOREIGN KEY `fk_gestao_expedicoes_tarefas_verbo`,
    DROP FOREIGN KEY `fk_gestao_expedicoes_tarefas_tipo`,
    DROP FOREIGN KEY `fk_gestao_expedicoes_tarefas_destino`,
    DROP FOREIGN KEY `fk_gestao_expedicoes_tarefas_meio`;
ALTER TABLE `gestao_expedicoes`
    DROP FOREIGN KEY `fk_gestao_expedicoes_categoria`,
    DROP FOREIGN KEY `fk_gestao_expedicoes_regra`;
ALTER TABLE `gestao_expedicoes_regras_tarefas`
    DROP FOREIGN KEY `fk_gestao_expedicoes_regras_tarefas_categoria`;

-- 3) Colunas voltam a NOT NULL (falha se houver NULL; ver aviso acima).
ALTER TABLE `gestao_expedicoes`
    MODIFY `categoria_id` CHAR(30) NOT NULL,
    MODIFY `regra_id` CHAR(30) NOT NULL;
ALTER TABLE `gestao_expedicoes_regras_tarefas`
    MODIFY `categoria_id` CHAR(30) NOT NULL;
ALTER TABLE `gestao_expedicoes_tarefas`
    MODIFY `regra_id` CHAR(30) NOT NULL COMMENT 'Variante aplicada no cadastro (snapshot)';

-- 4) Restaura as FKs originais de 413/414/410.
ALTER TABLE `gestao_expedicoes_regras_tarefas`
    ADD CONSTRAINT `fk_gestao_expedicoes_regras_tarefas_categoria`
        FOREIGN KEY (`categoria_id`) REFERENCES `gestao_expedicoes_categorias` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT;
ALTER TABLE `gestao_expedicoes`
    ADD CONSTRAINT `fk_gestao_expedicoes_categoria_regra`
        FOREIGN KEY (`regra_id`, `categoria_id`) REFERENCES `gestao_expedicoes_regras_tarefas` (`id`, `categoria_id`) ON DELETE RESTRICT ON UPDATE RESTRICT;
ALTER TABLE `gestao_expedicoes_tarefas`
    ADD CONSTRAINT `fk_gestao_expedicoes_tarefas_expedicao_regra`
        FOREIGN KEY (`expedicao_id`, `regra_id`) REFERENCES `gestao_expedicoes` (`id`, `regra_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
    ADD CONSTRAINT `fk_gestao_expedicoes_tarefas_etapa_regra`
        FOREIGN KEY (`etapa_id`, `regra_id`) REFERENCES `gestao_expedicoes_regra_etapas` (`id`, `regra_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
    ADD CONSTRAINT `fk_gestao_expedicoes_tarefas_verbo`
        FOREIGN KEY (`verbo_id`) REFERENCES `gestao_expedicoes_verbos` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
    ADD CONSTRAINT `fk_gestao_expedicoes_tarefas_tipo`
        FOREIGN KEY (`tipo_tarefa_id`) REFERENCES `gestao_expedicoes_tipos_tarefa` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
    ADD CONSTRAINT `fk_gestao_expedicoes_tarefas_destino`
        FOREIGN KEY (`destino_id`) REFERENCES `gestao_expedicoes_destinos` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
    ADD CONSTRAINT `fk_gestao_expedicoes_tarefas_meio`
        FOREIGN KEY (`meio_id`) REFERENCES `gestao_expedicoes_meios` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT;

-- 5) Remove os snapshots.
ALTER TABLE `gestao_expedicoes_tarefas`
    DROP COLUMN `meio_nome_snapshot`,
    DROP COLUMN `destino_nome_snapshot`,
    DROP COLUMN `tipo_tarefa_nome_snapshot`,
    DROP COLUMN `verbo_nome_snapshot`,
    DROP COLUMN `regra_nome_snapshot`;
ALTER TABLE `gestao_expedicoes`
    DROP COLUMN `regra_nome_snapshot`,
    DROP COLUMN `categoria_nome_snapshot`;
