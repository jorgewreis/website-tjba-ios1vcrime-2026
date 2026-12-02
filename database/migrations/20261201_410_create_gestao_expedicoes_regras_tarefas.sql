-- REI-410: variantes de regras de tarefa por categoria de expedição.
-- Depende de REI-408 (categorias), REI-411 (verbos), REI-409 (destinos/meios)
-- e REI-407 (tabela base de etapas).
-- Alterações futuras de regra não atualizam tarefas já materializadas (REI-414).

CREATE TABLE IF NOT EXISTS `gestao_expedicoes_regras_tarefas` (
    `id` CHAR(30) NOT NULL COMMENT 'Formato EGR- + 26 chars (regra padrão 30 chars)' PRIMARY KEY,
    `categoria_id` CHAR(30) NOT NULL,
    `nome` VARCHAR(160) NOT NULL,
    `estrutura` ENUM('plana', 'hierarquica') NOT NULL DEFAULT 'plana',
    `titulo_tarefa_principal` VARCHAR(255) NULL COMMENT 'Título do agrupador; uso em estrutura hierárquica',
    `ativo` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_gestao_expedicoes_regras_tarefas_categoria_nome` (`categoria_id`, `nome`),
    KEY `idx_gestao_expedicoes_regras_tarefas_categoria_ativo` (`categoria_id`, `ativo`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `gestao_expedicoes_regras_tarefas`
    ADD CONSTRAINT `fk_gestao_expedicoes_regras_tarefas_categoria`
        FOREIGN KEY (`categoria_id`) REFERENCES `gestao_expedicoes_categorias` (`id`)
        ON DELETE RESTRICT
        ON UPDATE RESTRICT;

-- Enriquecimento das etapas: vínculo à variante e componentes do título/execução.
-- Tabela nasce vazia em REI-407; colunas obrigatórias podem ser NOT NULL sem default.
ALTER TABLE `gestao_expedicoes_regra_etapas`
    ADD COLUMN `regra_id` CHAR(30) NOT NULL COMMENT 'FK para gestao_expedicoes_regras_tarefas.id' AFTER `id`,
    ADD COLUMN `verbo_id` CHAR(30) NOT NULL AFTER `regra_id`,
    ADD COLUMN `tipo_tarefa_id` CHAR(30) NOT NULL AFTER `verbo_id`,
    ADD COLUMN `destino_id` CHAR(30) NULL AFTER `tipo_tarefa_id`,
    ADD COLUMN `meio_id` CHAR(30) NULL AFTER `destino_id`,
    ADD COLUMN `estado_inicial` ENUM('pendente', 'concluida') NOT NULL DEFAULT 'pendente' AFTER `meio_id`,
    ADD COLUMN `prioridade_minima` ENUM('baixo', 'medio', 'alto', 'urgente', 'critico') NOT NULL DEFAULT 'medio' AFTER `estado_inicial`;

ALTER TABLE `gestao_expedicoes_regra_etapas`
    ADD KEY `idx_gestao_expedicoes_regra_etapas_regra_ordem` (`regra_id`, `ordem`),
    ADD UNIQUE KEY `uq_gestao_expedicoes_regra_etapas_regra_ordem` (`regra_id`, `ordem`),
    ADD KEY `idx_gestao_expedicoes_regra_etapas_verbo` (`verbo_id`),
    ADD KEY `idx_gestao_expedicoes_regra_etapas_tipo` (`tipo_tarefa_id`),
    ADD KEY `idx_gestao_expedicoes_regra_etapas_destino` (`destino_id`),
    ADD KEY `idx_gestao_expedicoes_regra_etapas_meio` (`meio_id`);

ALTER TABLE `gestao_expedicoes_regra_etapas`
    ADD CONSTRAINT `fk_gestao_expedicoes_regra_etapas_regra`
        FOREIGN KEY (`regra_id`) REFERENCES `gestao_expedicoes_regras_tarefas` (`id`)
        ON DELETE RESTRICT
        ON UPDATE RESTRICT,
    ADD CONSTRAINT `fk_gestao_expedicoes_regra_etapas_verbo`
        FOREIGN KEY (`verbo_id`) REFERENCES `gestao_expedicoes_verbos` (`id`)
        ON DELETE RESTRICT
        ON UPDATE RESTRICT,
    ADD CONSTRAINT `fk_gestao_expedicoes_regra_etapas_tipo`
        FOREIGN KEY (`tipo_tarefa_id`) REFERENCES `gestao_expedicoes_tipos_tarefa` (`id`)
        ON DELETE RESTRICT
        ON UPDATE RESTRICT,
    ADD CONSTRAINT `fk_gestao_expedicoes_regra_etapas_destino`
        FOREIGN KEY (`destino_id`) REFERENCES `gestao_expedicoes_destinos` (`id`)
        ON DELETE RESTRICT
        ON UPDATE RESTRICT,
    ADD CONSTRAINT `fk_gestao_expedicoes_regra_etapas_meio`
        FOREIGN KEY (`meio_id`) REFERENCES `gestao_expedicoes_meios` (`id`)
        ON DELETE RESTRICT
        ON UPDATE RESTRICT;
