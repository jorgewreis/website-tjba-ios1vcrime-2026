-- REI-407: etapas ordenadas das variantes de regra (prazo e alocação).
-- Depende de `alocacoes_regras` (CHAR(30), InnoDB, utf8mb4_unicode_ci).
-- A FK da regra-pai e os demais vínculos de catálogo entram em REI-410.
-- Exclusão física da regra de alocação referenciada é bloqueada (ON DELETE RESTRICT).

CREATE TABLE IF NOT EXISTS `gestao_expedicoes_regra_etapas` (
    `id` CHAR(30) NOT NULL COMMENT 'Formato EET- + 26 chars (regra padrão 30 chars)' PRIMARY KEY,
    `ordem` INT UNSIGNED NOT NULL,
    `prazo_dias` INT UNSIGNED NULL COMMENT 'Dias corridos opcionais; NULL = sem prazo',
    `alocacao_regra_id` CHAR(30) NULL COMMENT 'FK opcional para alocacoes_regras.id',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY `idx_gestao_expedicoes_regra_etapas_ordem` (`ordem`),
    KEY `idx_gestao_expedicoes_regra_etapas_alocacao` (`alocacao_regra_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- FK fora do CREATE: no MariaDB 10.4 o índice + CONSTRAINT no mesmo
-- CREATE TABLE gera errno 121 (Duplicate key on write or update).
ALTER TABLE `gestao_expedicoes_regra_etapas`
    ADD CONSTRAINT `fk_gestao_expedicoes_regra_etapas_alocacao`
        FOREIGN KEY (`alocacao_regra_id`) REFERENCES `alocacoes_regras` (`id`)
        ON DELETE RESTRICT
        ON UPDATE RESTRICT;
