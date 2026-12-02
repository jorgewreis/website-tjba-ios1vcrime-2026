-- Etapa inicial configurável da tarefa pai / expedição na regra de tarefas.
-- Regras já existentes recebem DEFAULT 'em_andamento' para preservação de comportamento.

ALTER TABLE `gestao_expedicoes_regras_tarefas`
    ADD COLUMN `estado_inicial_tarefa_principal` ENUM(
        'planejada',
        'a_fazer',
        'em_andamento',
        'pendente',
        'concluida'
    ) NOT NULL DEFAULT 'em_andamento'
        COMMENT 'Etapa inicial da tarefa pai / expedição ao materializar a regra'
        AFTER `titulo_tarefa_principal`;

ALTER TABLE `gestao_expedicoes`
    MODIFY COLUMN `situacao` ENUM(
        'planejada',
        'a_fazer',
        'em_andamento',
        'pendente',
        'concluida',
        'cancelada'
    ) NOT NULL DEFAULT 'em_andamento';
