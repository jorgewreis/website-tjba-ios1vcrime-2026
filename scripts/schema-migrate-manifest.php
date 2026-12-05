<?php

declare(strict_types=1);

return [
    'deployed' => [
        'migrate-cejusc.php',
        'migrate-gabinete-reu-preso-controle-tipo.php',
        'migrate-dashboard-conclusoes.php',
        'migrate-cartas-recebidas-quatro-etapas.php',
        'migrate-oficios-cartorio-fluxos.php',
        'migrate-task-movements.php',
        'migrate-task-movement-allocation.php',
        'migrate-cartas-reinicio-historico.php',
        'migrate-processo-datajud-sync-queue.php',
        'migrate-gestao-expedicoes-quarentena.php',
    ],
    'guarded' => [
        'migrate-processo-djen-vinculo.php',
        'migrate-cartas-expedidas-prioridade.php',
        'migrate-process-responsible-sector.php',
        'migrate-cartas-expedidas-idempotency.php',
        'migrate-guias-idempotencia.php',
    ],
    'archived' => [
        'migrate-dashboard2-pessoas-autoria.php',
        'migrate-dashboard2-guias-historico.php',
        'migrate-dashboard2-editais-fila.php',
        'migrate-dashboard2-consultas.php',
        'migrate-cartorio-allocation-rules.php',
        'migrate-sala-audiencias-ata-identificador-arquivo.php',
        'migrate-usuarios-sexo.php',
        'migrate-partes-processos-partes.php',
        'migrate-guias-8-subtarefas.php',
        'migrate-partes-documentos.php',
        'migrate-grp-movimentacao-processo-id.php',
        'migrate-grp-movimentacao-replicar-por-reu.php',
        'migrate-editais-tipo-prazo.php',
        'migrate-editais-decurso-feriados.php',
        'migrate-editais-tables.php',
        'migrate-editais-data-publicacao.php',
        'migrate-editais-2-subtarefas.php',
        'migrate-cartas-recebidas-2-subtarefas.php',
        'migrate-cartas-expedidas-fluxo-2-etapas.php',
    ],
];
