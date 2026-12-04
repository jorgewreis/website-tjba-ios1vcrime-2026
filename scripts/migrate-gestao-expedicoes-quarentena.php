<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

/**
 * REI-544: coloca em quarentena as tabelas da Gestão de Expedições, renomeando-as.
 * A eliminação só ocorre após 30 dias sem incidentes, em mudança própria.
 * Reversão: php scripts/migrate-gestao-expedicoes-quarentena.php --reverter
 */
const GESTAO_EXPEDICOES_QUARENTENA_PREFIXO = 'quarentena_';

/** @return list<string> */
function gestaoExpedicoesQuarentenaTabelas(): array
{
    return [
        'gestao_expedicoes',
        'gestao_expedicoes_categorias',
        'gestao_expedicoes_destinos',
        'gestao_expedicoes_historico',
        'gestao_expedicoes_meios',
        'gestao_expedicoes_regra_etapas',
        'gestao_expedicoes_regras_tarefas',
        'gestao_expedicoes_tarefas',
        'gestao_expedicoes_tipos_tarefa',
        'gestao_expedicoes_tipos_tarefa_categorias',
        'gestao_expedicoes_verbos',
    ];
}

/**
 * Renomeia em um único RENAME TABLE. Tabela ausente é ignorada; se a origem e o
 * destino existirem, nada é alterado.
 *
 * @return int quantidade de tabelas renomeadas
 */
function gestaoExpedicoesQuarentena(PDO $pdo, bool $reverter = false): int
{
    $existe = $pdo->prepare(
        'SELECT 1 FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1'
    );
    $tem = static function (string $tabela) use ($existe): bool {
        $existe->execute([$tabela]);
        $achou = $existe->fetchColumn() !== false;
        $existe->closeCursor();

        return $achou;
    };

    $trocas = [];
    foreach (gestaoExpedicoesQuarentenaTabelas() as $tabela) {
        $quarentena = GESTAO_EXPEDICOES_QUARENTENA_PREFIXO . $tabela;
        [$origem, $destino] = $reverter ? [$quarentena, $tabela] : [$tabela, $quarentena];
        if (!$tem($origem)) {
            continue;
        }
        if ($tem($destino)) {
            throw new RuntimeException("Origem e destino existem: {$origem} e {$destino}.");
        }
        $trocas[] = "`{$origem}` TO `{$destino}`";
    }

    if ($trocas !== []) {
        $pdo->exec('RENAME TABLE ' . implode(', ', $trocas));
    }

    return count($trocas);
}

$executed = isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__);
if ($executed) {
    $argumentos = array_slice($argv, 1);
    if ($argumentos !== [] && $argumentos !== ['--reverter']) {
        fwrite(STDERR, "Uso: php scripts/migrate-gestao-expedicoes-quarentena.php [--reverter]\n");
        exit(2);
    }
    require_once dirname(__DIR__) . '/app/helpers/Conection.php';
    $total = gestaoExpedicoesQuarentena(Conection::getInstance()->getConnection(), $argumentos !== []);
    fwrite(STDOUT, "Quarentena da Gestão de Expedições: {$total} tabela(s) renomeada(s).\n");
}
