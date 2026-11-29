-- Executar apenas após backup e restauração validados em ambiente isolado.
-- Conexão dedicada; não usar --force; falhar em schema inesperado.
SET @djen_timeout = @@SESSION.lock_wait_timeout;
SET SESSION lock_wait_timeout = 5;
SET @djen_lock_name = CONCAT('processo_djen_vinculo:', LEFT(SHA2(DATABASE(), 256), 36));
SET @djen_lock = GET_LOCK(@djen_lock_name, 5);
SET @djen_type = (SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='processos' AND COLUMN_NAME='classe_origem' LIMIT 1);
SET @djen_processos_ok = (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='processos' AND TABLE_TYPE='BASE TABLE' AND ENGINE='InnoDB');
SET @djen_existing = (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='processo_djen_vinculos');
SET @djen_existing_engine = (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='processo_djen_vinculos' AND TABLE_TYPE='BASE TABLE' AND ENGINE='InnoDB');
SET @djen_existing_columns = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='processo_djen_vinculos' AND IS_NULLABLE='NO' AND ((COLUMN_NAME='processo_id' AND COLUMN_TYPE='varchar(80)') OR (COLUMN_NAME='campo' AND COLUMN_TYPE='varchar(16)') OR (COLUMN_NAME='valor' AND COLUMN_TYPE='varchar(180)') OR (COLUMN_NAME='data_publicacao' AND COLUMN_TYPE='date') OR (COLUMN_NAME='usuario_id' AND COLUMN_TYPE='varchar(80)') OR (COLUMN_NAME='created_at' AND COLUMN_TYPE='datetime')));
SET @djen_sql = CASE
    WHEN COALESCE(@djen_lock,0) <> 1 THEN 'SELECT DJEN_LOCK_NOT_ACQUIRED'
    WHEN @djen_processos_ok <> 1 THEN 'SELECT DJEN_PROCESSOS_SCHEMA_INCOMPATIVEL'
    WHEN @djen_existing <> 0 AND (@djen_existing_engine <> 1 OR @djen_existing_columns <> 6) THEN 'SELECT DJEN_VINCULOS_SCHEMA_INCOMPATIVEL'
    WHEN @djen_type = 'enum(''manual'',''datajud'')' THEN 'ALTER TABLE processos MODIFY COLUMN classe_origem ENUM(''manual'',''datajud'',''djen'') NULL DEFAULT NULL, ALGORITHM=INSTANT'
    WHEN @djen_type = 'enum(''manual'',''datajud'',''djen'')' THEN 'DO 0'
    ELSE 'SELECT DJEN_CLASSE_ORIGEM_INCOMPATIVEL'
END;
PREPARE djen_step FROM @djen_sql;
EXECUTE djen_step;
DEALLOCATE PREPARE djen_step;
CREATE TABLE IF NOT EXISTS processo_djen_vinculos (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    processo_id VARCHAR(80) NOT NULL,
    campo VARCHAR(16) NOT NULL,
    valor VARCHAR(180) NOT NULL,
    data_publicacao DATE NOT NULL,
    usuario_id VARCHAR(80) NOT NULL,
    created_at DATETIME NOT NULL,
    INDEX processo_djen_vinculos_processo_idx (processo_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
SET @djen_schema_ok = (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='processo_djen_vinculos' AND TABLE_TYPE='BASE TABLE' AND ENGINE='InnoDB');
SET @djen_columns_ok = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='processo_djen_vinculos' AND IS_NULLABLE='NO' AND ((COLUMN_NAME='processo_id' AND COLUMN_TYPE='varchar(80)') OR (COLUMN_NAME='campo' AND COLUMN_TYPE='varchar(16)') OR (COLUMN_NAME='valor' AND COLUMN_TYPE='varchar(180)') OR (COLUMN_NAME='data_publicacao' AND COLUMN_TYPE='date') OR (COLUMN_NAME='usuario_id' AND COLUMN_TYPE='varchar(80)') OR (COLUMN_NAME='created_at' AND COLUMN_TYPE='datetime')));
SET @djen_released = RELEASE_LOCK(@djen_lock_name);
SET SESSION lock_wait_timeout = @djen_timeout;
SET @djen_sql = CASE WHEN @djen_released <> 1 THEN 'SELECT DJEN_LOCK_NOT_RELEASED'
    WHEN @djen_schema_ok <> 1 OR @djen_columns_ok <> 6 THEN 'SELECT DJEN_VINCULOS_SCHEMA_INCOMPATIVEL' ELSE 'DO 0' END;
PREPARE djen_step FROM @djen_sql;
EXECUTE djen_step;
DEALLOCATE PREPARE djen_step;
