-- Contagem prospectiva de consultas e buscas; não armazena identificadores ou filtros pesquisados.
CREATE TABLE IF NOT EXISTS dashboard2_consultas_eventos (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    evento_chave CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    usuario_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    tipo VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    evento_origem VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NULL,
    ocorrido_em_utc DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_dashboard2_consultas_evento (evento_chave),
    KEY idx_dashboard2_consultas_usuario_data (usuario_id, ocorrido_em_utc)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
