-- Quatro etapas sem alterar nem retropreencher registros históricos.
-- Pré-requisitos: tabelas de cartas, alocações e tarefa_movimentacoes existentes;
-- tipo deve aceitar 'cadastro_expedicao' e ordem deve aceitar 0.
-- O índice apoia a leitura das etapas por carta. A regra de cadastro é
-- configurada separadamente no catálogo; não se atribui usuário por migração.
SET @cartas_stage_index_exists = (
    SELECT COUNT(*) FROM information_schema.statistics
    WHERE table_schema = DATABASE() AND table_name = 'cartas_expedidas_subtarefas'
      AND index_name = 'idx_cartas_expedidas_etapas_fluxo'
);
SET @cartas_stage_index_sql = IF(@cartas_stage_index_exists = 0,
    'ALTER TABLE cartas_expedidas_subtarefas ADD INDEX idx_cartas_expedidas_etapas_fluxo (carta_expedida_id, tipo, ordem)',
    'SELECT 1');
PREPARE cartas_stage_index_stmt FROM @cartas_stage_index_sql;
EXECUTE cartas_stage_index_stmt;
DEALLOCATE PREPARE cartas_stage_index_stmt;

-- Rollback: NÃO remova nem reordene etapas ou movimentações reais. Uma versão
-- anterior não reconhece cadastro_expedicao: interrompa escritas e só reverta
-- código após migração compatível de leitura ou tratamento explícito das cartas
-- novas. Depois de verificada a recuperação, remova apenas este índice se desejado.
