-- Permite excluir cadastros inativos sem apagar expedições e tarefas já materializadas.
-- Os nomes são congelados antes de as referências ficarem nulas.
--
-- Reexecutável: cada DDL só roda se o estado de destino ainda não existir
-- (MySQL não aceita ADD COLUMN/ADD CONSTRAINT IF NOT EXISTS; usa-se DDL preparado,
-- como em 20261127_add_processos_vara_nome.sql). Os UPDATEs de snapshot usam COALESCE
-- e não sobrescrevem valores já gravados.
-- Reversão: 20261202_422_gestao_expedicoes_exclusao_catalogos_inativos.down.sql
-- (somente banco descartável; ver aviso no próprio arquivo).
-- Aplicação em produção somente após backup restaurável confirmado.
--
-- gestao_expedicoes_regra_etapas: apenas destino_id e meio_id (anuláveis) passam a
-- ON DELETE SET NULL. verbo_id e tipo_tarefa_id são NOT NULL desde a 410 e o MySQL
-- recusa SET NULL nelas (erro 1830); permanecem RESTRICT, como antes desta migração.

SET @ge422_sql := IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'gestao_expedicoes' AND COLUMN_NAME = 'categoria_nome_snapshot'),
    'SELECT 1',
    'ALTER TABLE `gestao_expedicoes` ADD COLUMN `categoria_nome_snapshot` VARCHAR(160) NULL AFTER `categoria_id`'
);
PREPARE ge422_stmt FROM @ge422_sql;
EXECUTE ge422_stmt;
DEALLOCATE PREPARE ge422_stmt;
SET @ge422_sql := IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'gestao_expedicoes' AND COLUMN_NAME = 'regra_nome_snapshot'),
    'SELECT 1',
    'ALTER TABLE `gestao_expedicoes` ADD COLUMN `regra_nome_snapshot` VARCHAR(160) NULL AFTER `regra_id`'
);
PREPARE ge422_stmt FROM @ge422_sql;
EXECUTE ge422_stmt;
DEALLOCATE PREPARE ge422_stmt;
SET @ge422_sql := IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'gestao_expedicoes_tarefas' AND COLUMN_NAME = 'regra_nome_snapshot'),
    'SELECT 1',
    'ALTER TABLE `gestao_expedicoes_tarefas` ADD COLUMN `regra_nome_snapshot` VARCHAR(160) NULL AFTER `regra_id`'
);
PREPARE ge422_stmt FROM @ge422_sql;
EXECUTE ge422_stmt;
DEALLOCATE PREPARE ge422_stmt;
SET @ge422_sql := IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'gestao_expedicoes_tarefas' AND COLUMN_NAME = 'verbo_nome_snapshot'),
    'SELECT 1',
    'ALTER TABLE `gestao_expedicoes_tarefas` ADD COLUMN `verbo_nome_snapshot` VARCHAR(80) NULL AFTER `verbo_id`'
);
PREPARE ge422_stmt FROM @ge422_sql;
EXECUTE ge422_stmt;
DEALLOCATE PREPARE ge422_stmt;
SET @ge422_sql := IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'gestao_expedicoes_tarefas' AND COLUMN_NAME = 'tipo_tarefa_nome_snapshot'),
    'SELECT 1',
    'ALTER TABLE `gestao_expedicoes_tarefas` ADD COLUMN `tipo_tarefa_nome_snapshot` VARCHAR(160) NULL AFTER `tipo_tarefa_id`'
);
PREPARE ge422_stmt FROM @ge422_sql;
EXECUTE ge422_stmt;
DEALLOCATE PREPARE ge422_stmt;
SET @ge422_sql := IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'gestao_expedicoes_tarefas' AND COLUMN_NAME = 'destino_nome_snapshot'),
    'SELECT 1',
    'ALTER TABLE `gestao_expedicoes_tarefas` ADD COLUMN `destino_nome_snapshot` VARCHAR(160) NULL AFTER `destino_id`'
);
PREPARE ge422_stmt FROM @ge422_sql;
EXECUTE ge422_stmt;
DEALLOCATE PREPARE ge422_stmt;
SET @ge422_sql := IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'gestao_expedicoes_tarefas' AND COLUMN_NAME = 'meio_nome_snapshot'),
    'SELECT 1',
    'ALTER TABLE `gestao_expedicoes_tarefas` ADD COLUMN `meio_nome_snapshot` VARCHAR(160) NULL AFTER `meio_id`'
);
PREPARE ge422_stmt FROM @ge422_sql;
EXECUTE ge422_stmt;
DEALLOCATE PREPARE ge422_stmt;

UPDATE `gestao_expedicoes` e
LEFT JOIN `gestao_expedicoes_categorias` c ON c.`id` = e.`categoria_id`
LEFT JOIN `gestao_expedicoes_regras_tarefas` r ON r.`id` = e.`regra_id`
SET e.`categoria_nome_snapshot` = COALESCE(e.`categoria_nome_snapshot`, c.`nome`),
    e.`regra_nome_snapshot` = COALESCE(e.`regra_nome_snapshot`, r.`nome`);

UPDATE `gestao_expedicoes_tarefas` t
LEFT JOIN `gestao_expedicoes_regras_tarefas` r ON r.`id` = t.`regra_id`
LEFT JOIN `gestao_expedicoes_verbos` v ON v.`id` = t.`verbo_id`
LEFT JOIN `gestao_expedicoes_tipos_tarefa` tt ON tt.`id` = t.`tipo_tarefa_id`
LEFT JOIN `gestao_expedicoes_destinos` d ON d.`id` = t.`destino_id`
LEFT JOIN `gestao_expedicoes_meios` m ON m.`id` = t.`meio_id`
SET t.`regra_nome_snapshot` = COALESCE(t.`regra_nome_snapshot`, r.`nome`),
    t.`verbo_nome_snapshot` = COALESCE(t.`verbo_nome_snapshot`, v.`nome`),
    t.`tipo_tarefa_nome_snapshot` = COALESCE(t.`tipo_tarefa_nome_snapshot`, tt.`nome`),
    t.`destino_nome_snapshot` = COALESCE(t.`destino_nome_snapshot`, d.`nome`),
    t.`meio_nome_snapshot` = COALESCE(t.`meio_nome_snapshot`, m.`nome`);

SET @ge422_sql := IF(NOT EXISTS(SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'gestao_expedicoes_tarefas' AND CONSTRAINT_NAME = 'fk_gestao_expedicoes_tarefas_expedicao_regra' AND CONSTRAINT_TYPE = 'FOREIGN KEY'),
    'SELECT 1',
    'ALTER TABLE `gestao_expedicoes_tarefas` DROP FOREIGN KEY `fk_gestao_expedicoes_tarefas_expedicao_regra`'
);
PREPARE ge422_stmt FROM @ge422_sql;
EXECUTE ge422_stmt;
DEALLOCATE PREPARE ge422_stmt;
SET @ge422_sql := IF(NOT EXISTS(SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'gestao_expedicoes_tarefas' AND CONSTRAINT_NAME = 'fk_gestao_expedicoes_tarefas_etapa_regra' AND CONSTRAINT_TYPE = 'FOREIGN KEY'),
    'SELECT 1',
    'ALTER TABLE `gestao_expedicoes_tarefas` DROP FOREIGN KEY `fk_gestao_expedicoes_tarefas_etapa_regra`'
);
PREPARE ge422_stmt FROM @ge422_sql;
EXECUTE ge422_stmt;
DEALLOCATE PREPARE ge422_stmt;
SET @ge422_sql := IF(NOT EXISTS(SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'gestao_expedicoes_tarefas' AND CONSTRAINT_NAME = 'fk_gestao_expedicoes_tarefas_verbo' AND DELETE_RULE <> 'SET NULL'),
    'SELECT 1',
    'ALTER TABLE `gestao_expedicoes_tarefas` DROP FOREIGN KEY `fk_gestao_expedicoes_tarefas_verbo`'
);
PREPARE ge422_stmt FROM @ge422_sql;
EXECUTE ge422_stmt;
DEALLOCATE PREPARE ge422_stmt;
SET @ge422_sql := IF(NOT EXISTS(SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'gestao_expedicoes_tarefas' AND CONSTRAINT_NAME = 'fk_gestao_expedicoes_tarefas_tipo' AND DELETE_RULE <> 'SET NULL'),
    'SELECT 1',
    'ALTER TABLE `gestao_expedicoes_tarefas` DROP FOREIGN KEY `fk_gestao_expedicoes_tarefas_tipo`'
);
PREPARE ge422_stmt FROM @ge422_sql;
EXECUTE ge422_stmt;
DEALLOCATE PREPARE ge422_stmt;
SET @ge422_sql := IF(NOT EXISTS(SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'gestao_expedicoes_tarefas' AND CONSTRAINT_NAME = 'fk_gestao_expedicoes_tarefas_destino' AND DELETE_RULE <> 'SET NULL'),
    'SELECT 1',
    'ALTER TABLE `gestao_expedicoes_tarefas` DROP FOREIGN KEY `fk_gestao_expedicoes_tarefas_destino`'
);
PREPARE ge422_stmt FROM @ge422_sql;
EXECUTE ge422_stmt;
DEALLOCATE PREPARE ge422_stmt;
SET @ge422_sql := IF(NOT EXISTS(SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'gestao_expedicoes_tarefas' AND CONSTRAINT_NAME = 'fk_gestao_expedicoes_tarefas_meio' AND DELETE_RULE <> 'SET NULL'),
    'SELECT 1',
    'ALTER TABLE `gestao_expedicoes_tarefas` DROP FOREIGN KEY `fk_gestao_expedicoes_tarefas_meio`'
);
PREPARE ge422_stmt FROM @ge422_sql;
EXECUTE ge422_stmt;
DEALLOCATE PREPARE ge422_stmt;
SET @ge422_sql := IF(NOT EXISTS(SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'gestao_expedicoes' AND CONSTRAINT_NAME = 'fk_gestao_expedicoes_categoria_regra' AND CONSTRAINT_TYPE = 'FOREIGN KEY'),
    'SELECT 1',
    'ALTER TABLE `gestao_expedicoes` DROP FOREIGN KEY `fk_gestao_expedicoes_categoria_regra`'
);
PREPARE ge422_stmt FROM @ge422_sql;
EXECUTE ge422_stmt;
DEALLOCATE PREPARE ge422_stmt;
SET @ge422_sql := IF(NOT EXISTS(SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'gestao_expedicoes_regras_tarefas' AND CONSTRAINT_NAME = 'fk_gestao_expedicoes_regras_tarefas_categoria' AND CONSTRAINT_TYPE = 'FOREIGN KEY'),
    'SELECT 1',
    'ALTER TABLE `gestao_expedicoes_regras_tarefas` DROP FOREIGN KEY `fk_gestao_expedicoes_regras_tarefas_categoria`'
);
PREPARE ge422_stmt FROM @ge422_sql;
EXECUTE ge422_stmt;
DEALLOCATE PREPARE ge422_stmt;

-- MODIFY ... NULL é naturalmente idempotente.
ALTER TABLE `gestao_expedicoes`
    MODIFY `categoria_id` CHAR(30) NULL,
    MODIFY `regra_id` CHAR(30) NULL;
ALTER TABLE `gestao_expedicoes_regras_tarefas`
    MODIFY `categoria_id` CHAR(30) NULL;
ALTER TABLE `gestao_expedicoes_tarefas`
    MODIFY `regra_id` CHAR(30) NULL COMMENT 'Variante aplicada no cadastro (snapshot)';

SET @ge422_sql := IF(EXISTS(SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'gestao_expedicoes' AND CONSTRAINT_NAME = 'fk_gestao_expedicoes_categoria' AND CONSTRAINT_TYPE = 'FOREIGN KEY'),
    'SELECT 1',
    'ALTER TABLE `gestao_expedicoes` ADD CONSTRAINT `fk_gestao_expedicoes_categoria` FOREIGN KEY (`categoria_id`) REFERENCES `gestao_expedicoes_categorias` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT'
);
PREPARE ge422_stmt FROM @ge422_sql;
EXECUTE ge422_stmt;
DEALLOCATE PREPARE ge422_stmt;
SET @ge422_sql := IF(EXISTS(SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'gestao_expedicoes' AND CONSTRAINT_NAME = 'fk_gestao_expedicoes_regra' AND CONSTRAINT_TYPE = 'FOREIGN KEY'),
    'SELECT 1',
    'ALTER TABLE `gestao_expedicoes` ADD CONSTRAINT `fk_gestao_expedicoes_regra` FOREIGN KEY (`regra_id`) REFERENCES `gestao_expedicoes_regras_tarefas` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT'
);
PREPARE ge422_stmt FROM @ge422_sql;
EXECUTE ge422_stmt;
DEALLOCATE PREPARE ge422_stmt;
SET @ge422_sql := IF(EXISTS(SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'gestao_expedicoes_regras_tarefas' AND CONSTRAINT_NAME = 'fk_gestao_expedicoes_regras_tarefas_categoria' AND CONSTRAINT_TYPE = 'FOREIGN KEY'),
    'SELECT 1',
    'ALTER TABLE `gestao_expedicoes_regras_tarefas` ADD CONSTRAINT `fk_gestao_expedicoes_regras_tarefas_categoria` FOREIGN KEY (`categoria_id`) REFERENCES `gestao_expedicoes_categorias` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT'
);
PREPARE ge422_stmt FROM @ge422_sql;
EXECUTE ge422_stmt;
DEALLOCATE PREPARE ge422_stmt;
SET @ge422_sql := IF(EXISTS(SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'gestao_expedicoes_tarefas' AND CONSTRAINT_NAME = 'fk_gestao_expedicoes_tarefas_expedicao' AND CONSTRAINT_TYPE = 'FOREIGN KEY'),
    'SELECT 1',
    'ALTER TABLE `gestao_expedicoes_tarefas` ADD CONSTRAINT `fk_gestao_expedicoes_tarefas_expedicao` FOREIGN KEY (`expedicao_id`) REFERENCES `gestao_expedicoes` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT'
);
PREPARE ge422_stmt FROM @ge422_sql;
EXECUTE ge422_stmt;
DEALLOCATE PREPARE ge422_stmt;
SET @ge422_sql := IF(EXISTS(SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'gestao_expedicoes_tarefas' AND CONSTRAINT_NAME = 'fk_gestao_expedicoes_tarefas_etapa' AND CONSTRAINT_TYPE = 'FOREIGN KEY'),
    'SELECT 1',
    'ALTER TABLE `gestao_expedicoes_tarefas` ADD CONSTRAINT `fk_gestao_expedicoes_tarefas_etapa` FOREIGN KEY (`etapa_id`) REFERENCES `gestao_expedicoes_regra_etapas` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT'
);
PREPARE ge422_stmt FROM @ge422_sql;
EXECUTE ge422_stmt;
DEALLOCATE PREPARE ge422_stmt;
SET @ge422_sql := IF(EXISTS(SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'gestao_expedicoes_tarefas' AND CONSTRAINT_NAME = 'fk_gestao_expedicoes_tarefas_regra' AND CONSTRAINT_TYPE = 'FOREIGN KEY'),
    'SELECT 1',
    'ALTER TABLE `gestao_expedicoes_tarefas` ADD CONSTRAINT `fk_gestao_expedicoes_tarefas_regra` FOREIGN KEY (`regra_id`) REFERENCES `gestao_expedicoes_regras_tarefas` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT'
);
PREPARE ge422_stmt FROM @ge422_sql;
EXECUTE ge422_stmt;
DEALLOCATE PREPARE ge422_stmt;
SET @ge422_sql := IF(EXISTS(SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'gestao_expedicoes_tarefas' AND CONSTRAINT_NAME = 'fk_gestao_expedicoes_tarefas_verbo' AND CONSTRAINT_TYPE = 'FOREIGN KEY'),
    'SELECT 1',
    'ALTER TABLE `gestao_expedicoes_tarefas` ADD CONSTRAINT `fk_gestao_expedicoes_tarefas_verbo` FOREIGN KEY (`verbo_id`) REFERENCES `gestao_expedicoes_verbos` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT'
);
PREPARE ge422_stmt FROM @ge422_sql;
EXECUTE ge422_stmt;
DEALLOCATE PREPARE ge422_stmt;
SET @ge422_sql := IF(EXISTS(SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'gestao_expedicoes_tarefas' AND CONSTRAINT_NAME = 'fk_gestao_expedicoes_tarefas_tipo' AND CONSTRAINT_TYPE = 'FOREIGN KEY'),
    'SELECT 1',
    'ALTER TABLE `gestao_expedicoes_tarefas` ADD CONSTRAINT `fk_gestao_expedicoes_tarefas_tipo` FOREIGN KEY (`tipo_tarefa_id`) REFERENCES `gestao_expedicoes_tipos_tarefa` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT'
);
PREPARE ge422_stmt FROM @ge422_sql;
EXECUTE ge422_stmt;
DEALLOCATE PREPARE ge422_stmt;
SET @ge422_sql := IF(EXISTS(SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'gestao_expedicoes_tarefas' AND CONSTRAINT_NAME = 'fk_gestao_expedicoes_tarefas_destino' AND CONSTRAINT_TYPE = 'FOREIGN KEY'),
    'SELECT 1',
    'ALTER TABLE `gestao_expedicoes_tarefas` ADD CONSTRAINT `fk_gestao_expedicoes_tarefas_destino` FOREIGN KEY (`destino_id`) REFERENCES `gestao_expedicoes_destinos` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT'
);
PREPARE ge422_stmt FROM @ge422_sql;
EXECUTE ge422_stmt;
DEALLOCATE PREPARE ge422_stmt;
SET @ge422_sql := IF(EXISTS(SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'gestao_expedicoes_tarefas' AND CONSTRAINT_NAME = 'fk_gestao_expedicoes_tarefas_meio' AND CONSTRAINT_TYPE = 'FOREIGN KEY'),
    'SELECT 1',
    'ALTER TABLE `gestao_expedicoes_tarefas` ADD CONSTRAINT `fk_gestao_expedicoes_tarefas_meio` FOREIGN KEY (`meio_id`) REFERENCES `gestao_expedicoes_meios` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT'
);
PREPARE ge422_stmt FROM @ge422_sql;
EXECUTE ge422_stmt;
DEALLOCATE PREPARE ge422_stmt;

-- MySQL 8 recusa DROP e ADD do mesmo nome de FK no mesmo ALTER (erro 1826): dois passos.
SET @ge422_sql := IF(NOT EXISTS(SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'gestao_expedicoes_regra_etapas' AND CONSTRAINT_NAME = 'fk_gestao_expedicoes_regra_etapas_destino' AND DELETE_RULE <> 'SET NULL'),
    'SELECT 1',
    'ALTER TABLE `gestao_expedicoes_regra_etapas` DROP FOREIGN KEY `fk_gestao_expedicoes_regra_etapas_destino`'
);
PREPARE ge422_stmt FROM @ge422_sql;
EXECUTE ge422_stmt;
DEALLOCATE PREPARE ge422_stmt;
SET @ge422_sql := IF(EXISTS(SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'gestao_expedicoes_regra_etapas' AND CONSTRAINT_NAME = 'fk_gestao_expedicoes_regra_etapas_destino' AND CONSTRAINT_TYPE = 'FOREIGN KEY'),
    'SELECT 1',
    'ALTER TABLE `gestao_expedicoes_regra_etapas` ADD CONSTRAINT `fk_gestao_expedicoes_regra_etapas_destino` FOREIGN KEY (`destino_id`) REFERENCES `gestao_expedicoes_destinos` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT'
);
PREPARE ge422_stmt FROM @ge422_sql;
EXECUTE ge422_stmt;
DEALLOCATE PREPARE ge422_stmt;
SET @ge422_sql := IF(NOT EXISTS(SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'gestao_expedicoes_regra_etapas' AND CONSTRAINT_NAME = 'fk_gestao_expedicoes_regra_etapas_meio' AND DELETE_RULE <> 'SET NULL'),
    'SELECT 1',
    'ALTER TABLE `gestao_expedicoes_regra_etapas` DROP FOREIGN KEY `fk_gestao_expedicoes_regra_etapas_meio`'
);
PREPARE ge422_stmt FROM @ge422_sql;
EXECUTE ge422_stmt;
DEALLOCATE PREPARE ge422_stmt;
SET @ge422_sql := IF(EXISTS(SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'gestao_expedicoes_regra_etapas' AND CONSTRAINT_NAME = 'fk_gestao_expedicoes_regra_etapas_meio' AND CONSTRAINT_TYPE = 'FOREIGN KEY'),
    'SELECT 1',
    'ALTER TABLE `gestao_expedicoes_regra_etapas` ADD CONSTRAINT `fk_gestao_expedicoes_regra_etapas_meio` FOREIGN KEY (`meio_id`) REFERENCES `gestao_expedicoes_meios` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT'
);
PREPARE ge422_stmt FROM @ge422_sql;
EXECUTE ge422_stmt;
DEALLOCATE PREPARE ge422_stmt;
