-- REI-415: histórico append-only da Gestão de Expedições.
-- Entidade tipada sem FK (preserva trilha independente do ciclo operacional).
-- Ator com FK RESTRICT. UPDATE/DELETE bloqueados por triggers.

CREATE TABLE IF NOT EXISTS `gestao_expedicoes_historico` (
    `id` CHAR(30) NOT NULL COMMENT 'Formato GEH- + 26 chars (regra padrão 30 chars)' PRIMARY KEY,
    `ator_id` CHAR(30) NOT NULL COMMENT 'FK usuarios.id_usuario',
    `entidade_tipo` VARCHAR(40) NOT NULL COMMENT 'Ex.: expedicao, tarefa, regra, catalogo',
    `entidade_id` CHAR(30) NOT NULL,
    `evento` VARCHAR(80) NOT NULL,
    `estado_anterior` VARCHAR(80) NULL,
    `estado_novo` VARCHAR(80) NULL,
    `campos_anteriores` JSON NULL COMMENT 'Somente campos alterados',
    `campos_novos` JSON NULL COMMENT 'Somente campos alterados',
    `ocorrido_em` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY `idx_gestao_expedicoes_historico_entidade` (`entidade_tipo`, `entidade_id`, `ocorrido_em`),
    KEY `idx_gestao_expedicoes_historico_ator` (`ator_id`, `ocorrido_em`),
    KEY `idx_gestao_expedicoes_historico_evento` (`evento`, `ocorrido_em`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `gestao_expedicoes_historico`
    ADD CONSTRAINT `fk_gestao_expedicoes_historico_ator`
        FOREIGN KEY (`ator_id`) REFERENCES `usuarios` (`id_usuario`)
        ON DELETE RESTRICT
        ON UPDATE RESTRICT;

CREATE TRIGGER `trg_gestao_expedicoes_historico_no_update`
BEFORE UPDATE ON `gestao_expedicoes_historico`
FOR EACH ROW
SIGNAL SQLSTATE '45000'
SET MESSAGE_TEXT = 'gestao_expedicoes_historico é append-only: UPDATE bloqueado';

CREATE TRIGGER `trg_gestao_expedicoes_historico_no_delete`
BEFORE DELETE ON `gestao_expedicoes_historico`
FOR EACH ROW
SIGNAL SQLSTATE '45000'
SET MESSAGE_TEXT = 'gestao_expedicoes_historico é append-only: DELETE bloqueado';
