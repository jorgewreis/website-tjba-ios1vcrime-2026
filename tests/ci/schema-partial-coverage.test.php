<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
$schema = (string) file_get_contents($root . '/database/schema.sql');
if (!str_contains($schema, 'ARQUIVO AUXILIAR E PARCIAL')) {
    fwrite(STDERR, "O schema auxiliar deixou de se declarar parcial.\n");
    exit(1);
}

$tables = [
    'oficios_cartorio_fluxos',
    'processo_djen_vinculos',
    'tarefa_movimentacoes',
    'dashboard2_metric_coverage',
    'dashboard2_consultas_eventos',
    'alocacoes_regras',
    'cartorio_alocacoes_regras_historico',
    'cejusc_registros_alocados',
    'guias_expedicao_historico',
    'cartas_reinicio_historico',
    'cejusc_registros',
    'guia_criacao_idempotencia',
    'processo_datajud_sync_queue',
    'gestao_expedicoes_verbos',
    'gestao_expedicoes_categorias',
    'gestao_expedicoes_tipos_tarefa',
    'gestao_expedicoes_destinos',
    'gestao_expedicoes_meios',
    'gestao_expedicoes_regras_tarefas',
    'gestao_expedicoes_regra_etapas',
    'gestao_expedicoes',
    'gestao_expedicoes_tarefas',
    'gestao_expedicoes_historico',
];
foreach ($tables as $table) {
    $pattern = '/CREATE TABLE IF NOT EXISTS `?' . preg_quote($table, '/') . '`?\s*\(/i';
    if (preg_match_all($pattern, $schema) !== 1) {
        fwrite(STDERR, "A tabela {$table} precisa aparecer uma vez no schema auxiliar.\n");
        exit(1);
    }
}

foreach ([
    'scripts/migrate-process-responsible-sector.php',
    'id_setor_responsavel',
    'idx_processos_id_setor_responsavel',
    'fk_processos_setor_responsavel',
] as $marker) {
    if (!str_contains($schema, $marker)) {
        fwrite(STDERR, "O schema auxiliar não registra {$marker}.\n");
        exit(1);
    }
}
foreach (preg_split('/\R/', $schema) ?: [] as $line) {
    $code = ltrim($line);
    if ($code === '' || str_starts_with($code, '--')) {
        continue;
    }
    if (str_contains($code, 'id_setor_responsavel')) {
        fwrite(STDERR, "A coluna id_setor_responsavel não pode virar SQL executável neste arquivo parcial.\n");
        exit(1);
    }
}

fwrite(STDOUT, "PASS schema auxiliar com as tabelas das migrações\n");
