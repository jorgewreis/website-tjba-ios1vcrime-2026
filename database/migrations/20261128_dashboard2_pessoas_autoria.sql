-- Autoria explícita para novos registros globais de partes.
-- Não fazer backfill: os registros anteriores não comprovam o usuário criador.
CREATE TABLE IF NOT EXISTS dashboard2_metric_coverage (
    metric_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    coverage_started_at_utc DATETIME(6) NOT NULL,
    PRIMARY KEY (metric_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
