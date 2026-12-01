-- Reversão REI-415 (somente banco descartável).

DROP TRIGGER IF EXISTS `trg_gestao_expedicoes_historico_no_update`;
DROP TRIGGER IF EXISTS `trg_gestao_expedicoes_historico_no_delete`;
DROP TABLE IF EXISTS `gestao_expedicoes_historico`;
