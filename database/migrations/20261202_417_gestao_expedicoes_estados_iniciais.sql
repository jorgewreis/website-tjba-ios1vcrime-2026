-- Amplia o estado inicial das etapas da regra e o status materializado da tarefa.

ALTER TABLE `gestao_expedicoes_regra_etapas`
    MODIFY COLUMN `estado_inicial` ENUM(
        'planejada',
        'a_fazer',
        'em_andamento',
        'pendente',
        'concluida'
    ) NOT NULL DEFAULT 'pendente';

ALTER TABLE `gestao_expedicoes_tarefas`
    MODIFY COLUMN `status` ENUM(
        'bloqueada',
        'planejada',
        'a_fazer',
        'pendente',
        'em_andamento',
        'concluida',
        'cancelada'
    ) NOT NULL DEFAULT 'bloqueada';
