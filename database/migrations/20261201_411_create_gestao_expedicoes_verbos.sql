-- REI-411: catálogo de verbos das regras de tarefa (Gestão de Expedições).
-- Seeds determinísticos no infinitivo. Itens posteriores podem ser arquivados
-- (ativo=0); exclusão física é bloqueada por FKs RESTRICT nas etapas (REI-410).

CREATE TABLE IF NOT EXISTS `gestao_expedicoes_verbos` (
    `id` CHAR(30) NOT NULL COMMENT 'Formato EGV- + 26 chars (regra padrão 30 chars)' PRIMARY KEY,
    `nome` VARCHAR(80) NOT NULL,
    `ordem` INT UNSIGNED NOT NULL,
    `ativo` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_gestao_expedicoes_verbos_nome` (`nome`),
    KEY `idx_gestao_expedicoes_verbos_ativo_ordem` (`ativo`, `ordem`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `gestao_expedicoes_verbos` (`id`, `nome`, `ordem`, `ativo`)
VALUES
    ('EGV-00000000000000000000000001', 'Assinar', 1, 1),
    ('EGV-00000000000000000000000002', 'Expedir', 2, 1),
    ('EGV-00000000000000000000000003', 'Enviar', 3, 1),
    ('EGV-00000000000000000000000004', 'Juntar', 4, 1)
ON DUPLICATE KEY UPDATE
    `nome` = VALUES(`nome`),
    `ordem` = VALUES(`ordem`),
    `ativo` = VALUES(`ativo`);
