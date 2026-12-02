-- REI-413: expedições vinculadas a processo, categoria e variante de regra.
-- Depende de REI-408/410 e das tabelas-base `processos` e `usuarios`.
-- Sem vínculo com modelos ou documentos. Exclusão física de processo/usuário
-- referenciados é bloqueada (ON DELETE RESTRICT).

-- Suporte a FK composta (categoria_id, regra_id) -> (categoria_id, id).
ALTER TABLE `gestao_expedicoes_regras_tarefas`
    ADD UNIQUE KEY `uq_gestao_expedicoes_regras_tarefas_id_categoria` (`id`, `categoria_id`);

CREATE TABLE IF NOT EXISTS `gestao_expedicoes` (
    `id` CHAR(30) NOT NULL COMMENT 'Formato GEX- + 26 chars (regra padrão 30 chars)' PRIMARY KEY,
    `processo_id` CHAR(30) NOT NULL COMMENT 'FK processos.id (prefixo PRC)',
    `categoria_id` CHAR(30) NOT NULL,
    `regra_id` CHAR(30) NOT NULL,
    `situacao` ENUM('em_andamento', 'concluida', 'cancelada') NOT NULL DEFAULT 'em_andamento',
    `prioridade` ENUM('baixo', 'medio', 'alto', 'urgente', 'critico') NOT NULL DEFAULT 'medio',
    `criado_por` CHAR(30) NOT NULL COMMENT 'FK usuarios.id_usuario',
    `iniciada_em` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `concluida_em` DATETIME NULL,
    `cancelada_em` DATETIME NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_gestao_expedicoes_id_regra` (`id`, `regra_id`),
    KEY `idx_gestao_expedicoes_processo` (`processo_id`),
    KEY `idx_gestao_expedicoes_categoria_regra` (`categoria_id`, `regra_id`),
    KEY `idx_gestao_expedicoes_criado_por` (`criado_por`),
    KEY `idx_gestao_expedicoes_situacao_iniciada` (`situacao`, `iniciada_em`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `gestao_expedicoes`
    ADD CONSTRAINT `fk_gestao_expedicoes_processo`
        FOREIGN KEY (`processo_id`) REFERENCES `processos` (`id`)
        ON DELETE RESTRICT
        ON UPDATE RESTRICT,
    ADD CONSTRAINT `fk_gestao_expedicoes_categoria_regra`
        FOREIGN KEY (`regra_id`, `categoria_id`) REFERENCES `gestao_expedicoes_regras_tarefas` (`id`, `categoria_id`)
        ON DELETE RESTRICT
        ON UPDATE RESTRICT,
    ADD CONSTRAINT `fk_gestao_expedicoes_criado_por`
        FOREIGN KEY (`criado_por`) REFERENCES `usuarios` (`id_usuario`)
        ON DELETE RESTRICT
        ON UPDATE RESTRICT;
