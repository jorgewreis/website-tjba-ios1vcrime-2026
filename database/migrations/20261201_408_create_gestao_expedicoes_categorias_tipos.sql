-- REI-408: catálogos separados de categorias de expedição e tipos/objetos de tarefa.
-- Ambos começam vazios; Admin/Chefia cadastra antes de configurar fluxos.
-- Não há seeds. Arquivamento via ativo=0; sem exclusão histórica.

CREATE TABLE IF NOT EXISTS `gestao_expedicoes_categorias` (
    `id` CHAR(30) NOT NULL COMMENT 'Formato ECA- + 26 chars (regra padrão 30 chars)' PRIMARY KEY,
    `nome` VARCHAR(160) NOT NULL,
    `ordem` INT UNSIGNED NOT NULL DEFAULT 0,
    `ativo` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_gestao_expedicoes_categorias_nome` (`nome`),
    KEY `idx_gestao_expedicoes_categorias_ativo_ordem` (`ativo`, `ordem`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `gestao_expedicoes_tipos_tarefa` (
    `id` CHAR(30) NOT NULL COMMENT 'Formato ETP- + 26 chars (regra padrão 30 chars)' PRIMARY KEY,
    `nome` VARCHAR(160) NOT NULL,
    `ordem` INT UNSIGNED NOT NULL DEFAULT 0,
    `ativo` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_gestao_expedicoes_tipos_tarefa_nome` (`nome`),
    KEY `idx_gestao_expedicoes_tipos_tarefa_ativo_ordem` (`ativo`, `ordem`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
