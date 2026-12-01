-- Reversão REI-408 (somente banco descartável).
-- Remover regras/etapas dependentes antes (REI-410 / REI-407).

DROP TABLE IF EXISTS `gestao_expedicoes_tipos_tarefa`;
DROP TABLE IF EXISTS `gestao_expedicoes_categorias`;
