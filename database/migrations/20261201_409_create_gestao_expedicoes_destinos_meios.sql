-- REI-409: catálogos de destino e meio das regras de tarefa.
-- "Outro" permanece opção especial da interface, fora destes catálogos.
-- Seeds iniciais determinísticos; arquivamento via ativo=0.

CREATE TABLE IF NOT EXISTS `gestao_expedicoes_destinos` (
    `id` CHAR(30) NOT NULL COMMENT 'Formato EDT- + 26 chars (regra padrão 30 chars)' PRIMARY KEY,
    `nome` VARCHAR(160) NOT NULL,
    `ordem` INT UNSIGNED NOT NULL,
    `ativo` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_gestao_expedicoes_destinos_nome` (`nome`),
    KEY `idx_gestao_expedicoes_destinos_ativo_ordem` (`ativo`, `ordem`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `gestao_expedicoes_meios` (
    `id` CHAR(30) NOT NULL COMMENT 'Formato EME- + 26 chars (regra padrão 30 chars)' PRIMARY KEY,
    `nome` VARCHAR(160) NOT NULL,
    `ordem` INT UNSIGNED NOT NULL,
    `ativo` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_gestao_expedicoes_meios_nome` (`nome`),
    KEY `idx_gestao_expedicoes_meios_ativo_ordem` (`ativo`, `ordem`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `gestao_expedicoes_destinos` (`id`, `nome`, `ordem`, `ativo`)
VALUES
    ('EDT-00000000000000000000000001', 'VEP', 1, 1),
    ('EDT-00000000000000000000000002', 'SEEU', 2, 1),
    ('EDT-00000000000000000000000003', 'Promotoria de Justiça', 3, 1),
    ('EDT-00000000000000000000000004', 'Delegacia de Polícia', 4, 1),
    ('EDT-00000000000000000000000005', 'Unidade Prisional', 5, 1),
    ('EDT-00000000000000000000000006', 'Juízo destinatário', 6, 1)
ON DUPLICATE KEY UPDATE
    `nome` = VALUES(`nome`),
    `ordem` = VALUES(`ordem`),
    `ativo` = VALUES(`ativo`);

INSERT INTO `gestao_expedicoes_meios` (`id`, `nome`, `ordem`, `ativo`)
VALUES
    ('EME-00000000000000000000000001', 'E-mail', 1, 1),
    ('EME-00000000000000000000000002', 'Malote Digital', 2, 1),
    ('EME-00000000000000000000000003', 'PJe', 3, 1),
    ('EME-00000000000000000000000004', 'eSAJ', 4, 1),
    ('EME-00000000000000000000000005', 'ePROC', 5, 1),
    ('EME-00000000000000000000000006', 'Pessoalmente', 6, 1)
ON DUPLICATE KEY UPDATE
    `nome` = VALUES(`nome`),
    `ordem` = VALUES(`ordem`),
    `ativo` = VALUES(`ativo`);
