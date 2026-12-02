-- REI-421: vínculo N:N entre documentos (tipos_tarefa) e tipos de expedição (categorias).
-- Documento sem vínculo permanece disponível para todos os tipos de expedição (comportamento legado).

CREATE TABLE IF NOT EXISTS `gestao_expedicoes_tipos_tarefa_categorias` (
    `tipo_tarefa_id` CHAR(30) NOT NULL,
    `categoria_id` CHAR(30) NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`tipo_tarefa_id`, `categoria_id`),
    KEY `idx_ge_tipos_tarefa_categorias_categoria` (`categoria_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `gestao_expedicoes_tipos_tarefa_categorias`
    ADD CONSTRAINT `fk_ge_tipos_tarefa_categorias_tipo`
        FOREIGN KEY (`tipo_tarefa_id`) REFERENCES `gestao_expedicoes_tipos_tarefa` (`id`)
        ON DELETE RESTRICT
        ON UPDATE RESTRICT,
    ADD CONSTRAINT `fk_ge_tipos_tarefa_categorias_categoria`
        FOREIGN KEY (`categoria_id`) REFERENCES `gestao_expedicoes_categorias` (`id`)
        ON DELETE RESTRICT
        ON UPDATE RESTRICT;