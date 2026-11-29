-- Histórico confiável para o indicador de guias expedidas do Dashboard 2.
-- Não há backfill nem início antecipado de cobertura: o primeiro evento e seu
-- marco são gravados juntos pelo novo serviço dentro da transação de expedição.
CREATE TABLE IF NOT EXISTS guias_expedicao_historico (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    guia_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    subtarefa_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    usuario_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    ocorrido_em_utc DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    KEY idx_guias_expedicao_ocorrido (ocorrido_em_utc),
    KEY idx_guias_expedicao_usuario_ocorrido (usuario_id, ocorrido_em_utc),
    KEY idx_guias_expedicao_subtarefa (subtarefa_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Guarda o instante do primeiro evento transacionalmente capturado. Até esse
-- primeiro evento, a série permanece indisponível, não como uma sequência de zeros.
CREATE TABLE IF NOT EXISTS dashboard2_metric_coverage (
    metric_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    coverage_started_at_utc DATETIME(6) NOT NULL,
    PRIMARY KEY (metric_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
