-- Reversão REI-411 (somente banco descartável).
-- Falha se etapas ainda referenciam verbos (FK RESTRICT).

DROP TABLE IF EXISTS `gestao_expedicoes_verbos`;
