-- REI-416: índices de consulta que não duplicam os já criados nas migrações
-- de tabela (413/414/415). FKs e constraints compostas permanecem nas
-- migrações de cada entidade.

-- Lista geral de expedições por situação e data de início.
-- (idx_gestao_expedicoes_situacao_iniciada já existe em REI-413; reforço por created_at)
ALTER TABLE `gestao_expedicoes`
    ADD KEY `idx_gestao_expedicoes_situacao_created` (`situacao`, `created_at`);

-- Busca/listagem por processo + situação (filtro operacional frequente).
ALTER TABLE `gestao_expedicoes`
    ADD KEY `idx_gestao_expedicoes_processo_situacao` (`processo_id`, `situacao`);

-- Tarefas: filtro por área e vencimento (fila operacional).
-- O índice composto por status/area/prioridade/vencimento já existe em REI-414;
-- acrescenta variante focada em área + vencimento para ordenação da fila.
ALTER TABLE `gestao_expedicoes_tarefas`
    ADD KEY `idx_gestao_expedicoes_tarefas_area_vencimento` (`area`, `vencimento_em`);

-- Histórico: leitura cronológica global (auditoria).
ALTER TABLE `gestao_expedicoes_historico`
    ADD KEY `idx_gestao_expedicoes_historico_ocorrido` (`ocorrido_em`);
