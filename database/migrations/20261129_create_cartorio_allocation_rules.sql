CREATE TABLE IF NOT EXISTS `alocacoes_regras` (
    `id` CHAR(30) NOT NULL PRIMARY KEY,
    `regra` VARCHAR(120) NOT NULL,
    `descricao` VARCHAR(255) NOT NULL,
    `usuario_id` CHAR(30) NOT NULL,
    `usuario_atualiza_id` CHAR(30) DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY `idx_alocacoes_regras_regra` (`regra`),
    KEY `idx_alocacoes_regras_usuario` (`usuario_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cartorio_alocacoes_regras_historico` (
    `id` CHAR(30) NOT NULL PRIMARY KEY,
    `regra` VARCHAR(120) NOT NULL,
    `usuario_anterior_id` CHAR(30) DEFAULT NULL,
    `usuario_novo_id` CHAR(30) DEFAULT NULL,
    `autor_id` CHAR(30) NOT NULL,
    `acao` VARCHAR(20) NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY `idx_cartorio_regras_historico_regra_data` (`regra`, `created_at`),
    KEY `idx_cartorio_regras_historico_autor` (`autor_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cejusc_registros_alocados` (
    `id` CHAR(30) NOT NULL PRIMARY KEY,
    `registro_id` CHAR(30) NOT NULL,
    `usuario_id` CHAR(30) NOT NULL,
    `tipo` VARCHAR(30) NOT NULL DEFAULT 'rule',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `unique_cejusc_registro_usuario` (`registro_id`, `usuario_id`),
    KEY `idx_cejusc_registros_alocados_usuario` (`usuario_id`),
    CONSTRAINT `fk_cejusc_registros_alocados_registro` FOREIGN KEY (`registro_id`) REFERENCES `cejusc_registros` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
