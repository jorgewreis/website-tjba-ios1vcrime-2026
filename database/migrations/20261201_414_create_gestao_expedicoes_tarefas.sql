-- REI-414: tarefas materializadas da expedição (agrupadoras e executáveis).
-- REI-412: não há segunda tabela de sequência; ordem/prazo/prioridade/alocação
-- ficam no snapshot desta tabela e não dependem de releitura futura da regra.
-- Depende de REI-413 (expedições), REI-407/410 (etapas/regras) e catálogos.

-- Área operacional configurada na etapa da regra e copiada para a tarefa.
ALTER TABLE `gestao_expedicoes_regra_etapas`
    ADD COLUMN `area` ENUM('cartorio', 'gabinete') NOT NULL DEFAULT 'cartorio'
        COMMENT 'Área responsável copiada para a tarefa materializada'
        AFTER `prioridade_minima`;

-- Suporte a FK composta (etapa_id, regra_id) -> (id, regra_id).
ALTER TABLE `gestao_expedicoes_regra_etapas`
    ADD UNIQUE KEY `uq_gestao_expedicoes_regra_etapas_id_regra` (`id`, `regra_id`);

CREATE TABLE IF NOT EXISTS `gestao_expedicoes_tarefas` (
    `id` CHAR(30) NOT NULL COMMENT 'Formato GET- + 26 chars (regra padrão 30 chars)' PRIMARY KEY,
    `expedicao_id` CHAR(30) NOT NULL,
    `regra_id` CHAR(30) NOT NULL COMMENT 'Variante aplicada no cadastro (snapshot)',
    `etapa_id` CHAR(30) NULL COMMENT 'NULL em tarefas corretivas sem etapa de regra',
    `tarefa_pai_id` CHAR(30) NULL COMMENT 'Agrupadora; NULL na raiz ou em sequência plana',
    `ordem` INT UNSIGNED NOT NULL,
    `natureza` ENUM('agrupadora', 'executavel') NOT NULL DEFAULT 'executavel',
    `titulo` VARCHAR(255) NOT NULL COMMENT 'Título congelado na materialização',
    `verbo_id` CHAR(30) NULL,
    `tipo_tarefa_id` CHAR(30) NULL,
    `destino_id` CHAR(30) NULL,
    `destino_outro` VARCHAR(160) NULL COMMENT 'Texto quando UI usa Outro',
    `meio_id` CHAR(30) NULL,
    `meio_outro` VARCHAR(160) NULL COMMENT 'Texto quando UI usa Outro',
    `area` ENUM('cartorio', 'gabinete') NULL COMMENT 'Obrigatória em executáveis',
    `prazo_dias` INT UNSIGNED NULL COMMENT 'Snapshot; NULL = sem prazo',
    `vencimento_em` DATETIME NULL,
    `prioridade_minima` ENUM('baixo', 'medio', 'alto', 'urgente', 'critico') NULL,
    `prioridade` ENUM('baixo', 'medio', 'alto', 'urgente', 'critico') NULL,
    `alocacao_regra_id` CHAR(30) NULL,
    `responsavel_id` CHAR(30) NULL COMMENT 'FK usuarios.id_usuario',
    `status` ENUM('bloqueada', 'pendente', 'em_andamento', 'concluida', 'cancelada') NOT NULL DEFAULT 'bloqueada',
    `iniciada_em` DATETIME NULL,
    `iniciada_por` CHAR(30) NULL,
    `concluida_em` DATETIME NULL,
    `concluida_por` CHAR(30) NULL,
    `cancelada_em` DATETIME NULL,
    `cancelada_por` CHAR(30) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_gestao_expedicoes_tarefas_expedicao_ordem` (`expedicao_id`, `ordem`),
    KEY `idx_gestao_expedicoes_tarefas_expedicao_status_ordem` (`expedicao_id`, `status`, `ordem`),
    KEY `idx_gestao_expedicoes_tarefas_status_area_prioridade_vencimento` (`status`, `area`, `prioridade`, `vencimento_em`),
    KEY `idx_gestao_expedicoes_tarefas_titulo` (`titulo`),
    KEY `idx_gestao_expedicoes_tarefas_pai` (`tarefa_pai_id`),
    KEY `idx_gestao_expedicoes_tarefas_regra_etapa` (`regra_id`, `etapa_id`),
    KEY `idx_gestao_expedicoes_tarefas_responsavel` (`responsavel_id`),
    KEY `idx_gestao_expedicoes_tarefas_alocacao` (`alocacao_regra_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `gestao_expedicoes_tarefas`
    ADD CONSTRAINT `fk_gestao_expedicoes_tarefas_expedicao_regra`
        FOREIGN KEY (`expedicao_id`, `regra_id`) REFERENCES `gestao_expedicoes` (`id`, `regra_id`)
        ON DELETE RESTRICT
        ON UPDATE RESTRICT,
    ADD CONSTRAINT `fk_gestao_expedicoes_tarefas_etapa_regra`
        FOREIGN KEY (`etapa_id`, `regra_id`) REFERENCES `gestao_expedicoes_regra_etapas` (`id`, `regra_id`)
        ON DELETE RESTRICT
        ON UPDATE RESTRICT,
    ADD CONSTRAINT `fk_gestao_expedicoes_tarefas_pai`
        FOREIGN KEY (`tarefa_pai_id`) REFERENCES `gestao_expedicoes_tarefas` (`id`)
        ON DELETE RESTRICT
        ON UPDATE RESTRICT,
    ADD CONSTRAINT `fk_gestao_expedicoes_tarefas_verbo`
        FOREIGN KEY (`verbo_id`) REFERENCES `gestao_expedicoes_verbos` (`id`)
        ON DELETE RESTRICT
        ON UPDATE RESTRICT,
    ADD CONSTRAINT `fk_gestao_expedicoes_tarefas_tipo`
        FOREIGN KEY (`tipo_tarefa_id`) REFERENCES `gestao_expedicoes_tipos_tarefa` (`id`)
        ON DELETE RESTRICT
        ON UPDATE RESTRICT,
    ADD CONSTRAINT `fk_gestao_expedicoes_tarefas_destino`
        FOREIGN KEY (`destino_id`) REFERENCES `gestao_expedicoes_destinos` (`id`)
        ON DELETE RESTRICT
        ON UPDATE RESTRICT,
    ADD CONSTRAINT `fk_gestao_expedicoes_tarefas_meio`
        FOREIGN KEY (`meio_id`) REFERENCES `gestao_expedicoes_meios` (`id`)
        ON DELETE RESTRICT
        ON UPDATE RESTRICT,
    ADD CONSTRAINT `fk_gestao_expedicoes_tarefas_alocacao`
        FOREIGN KEY (`alocacao_regra_id`) REFERENCES `alocacoes_regras` (`id`)
        ON DELETE RESTRICT
        ON UPDATE RESTRICT,
    ADD CONSTRAINT `fk_gestao_expedicoes_tarefas_responsavel`
        FOREIGN KEY (`responsavel_id`) REFERENCES `usuarios` (`id_usuario`)
        ON DELETE RESTRICT
        ON UPDATE RESTRICT,
    ADD CONSTRAINT `fk_gestao_expedicoes_tarefas_iniciada_por`
        FOREIGN KEY (`iniciada_por`) REFERENCES `usuarios` (`id_usuario`)
        ON DELETE RESTRICT
        ON UPDATE RESTRICT,
    ADD CONSTRAINT `fk_gestao_expedicoes_tarefas_concluida_por`
        FOREIGN KEY (`concluida_por`) REFERENCES `usuarios` (`id_usuario`)
        ON DELETE RESTRICT
        ON UPDATE RESTRICT,
    ADD CONSTRAINT `fk_gestao_expedicoes_tarefas_cancelada_por`
        FOREIGN KEY (`cancelada_por`) REFERENCES `usuarios` (`id_usuario`)
        ON DELETE RESTRICT
        ON UPDATE RESTRICT;
