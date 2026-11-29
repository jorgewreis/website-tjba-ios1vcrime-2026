-- Aplicar somente por scripts/migrate-dashboard2-editais-fila.php.
-- Sem backfill: estados anteriores não comprovam a entrada na fila.
ALTER TABLE editais_subtarefas ADD COLUMN dashboard2_fila_entrada_utc DATETIME NULL, ALGORITHM=INSTANT;
