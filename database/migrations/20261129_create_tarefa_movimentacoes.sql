-- Trilha operacional append-only. Sem backfill: datas históricas mutáveis não são fatos.
-- Retenção aprovada: um ano contado a partir do evento em UTC.
CREATE TABLE IF NOT EXISTS tarefa_movimentacoes (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    entidade_tipo VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    entidade_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    subtarefa_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    evento VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    etapa VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    status_anterior VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin NULL,
    status_novo VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin NULL,
    usuario_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
    responsavel_usuario_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL,
    responsavel_anterior_usuario_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL,
    processo_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL,
    origem_alocacao VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL,
    regra_alocacao VARCHAR(120) CHARACTER SET ascii COLLATE ascii_bin NULL,
    ocorrido_em_utc DATETIME(6) NOT NULL,
    expires_at_utc DATETIME(6) NOT NULL,
    chave_idempotencia CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_tarefa_movimentacoes_idempotencia (chave_idempotencia),
    KEY idx_tarefa_movimentacoes_entidade (entidade_tipo, entidade_id, ocorrido_em_utc, id),
    KEY idx_tarefa_movimentacoes_evento_etapa (evento, etapa, ocorrido_em_utc),
    KEY idx_tarefa_movimentacoes_usuario (usuario_id, ocorrido_em_utc),
    KEY idx_tarefa_movimentacoes_responsavel (responsavel_usuario_id, ocorrido_em_utc),
    KEY idx_tarefa_movimentacoes_processo (processo_id, ocorrido_em_utc),
    KEY idx_tarefa_movimentacoes_expira (expires_at_utc, id),
    CONSTRAINT chk_tarefa_movimentacoes_entidade CHECK (entidade_tipo IN (
        'carta_expedida','carta_recebida','guia','oficio_cartorio','oficio_gabinete','edital','audiencia','monitoramento_eletronico','cejusc_registro'
    )),
    CONSTRAINT chk_tarefa_movimentacoes_evento CHECK (evento IN (
        'created','status_changed','stage_started','stage_completed','assigned','updated','cancelled','deleted'
    ))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS dashboard2_metric_coverage (
    metric_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    coverage_started_at_utc DATETIME(6) NOT NULL,
    PRIMARY KEY (metric_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
