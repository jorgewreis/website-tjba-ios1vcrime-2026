<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

/**
 * Editais, Cartas Recebidas e Ofícios (Cartório e Gabinete) passaram ao Fokus Law (decisão do Jorge, 26/12/2026).
 * As tabelas saem de uso, renomeadas com os dados intactos. A eliminação é outra mudança, com cópia conferida antes.
 * Reversão: php scripts/migrate-paginas-fokus-law-quarentena.php --reverter
 */
const PAGINAS_FOKUS_LAW_QUARENTENA_PREFIXO = 'quarentena_';

/** @return list<string> */
function paginasFokusLawQuarentenaTabelas(): array
{
    return [
        'cartas_recebidas',
        'cartas_recebidas_alocados',
        'cartas_recebidas_subtarefas',
        'cartorio_oficios_alocados',
        'editais',
        'editais_alocados',
        'editais_subtarefas',
        'oficios_cartorio',
        'oficios_cartorio_fluxos',
        'oficios_cartorio_subtarefas',
        'oficios_gabinete',
    ];
}

/**
 * Renomeia em um único RENAME TABLE. Tabela ausente é ignorada; se a origem e o
 * destino existirem, nada é alterado.
 *
 * @return int quantidade de tabelas renomeadas
 */
function paginasFokusLawQuarentena(PDO $pdo, bool $reverter = false): int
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
    foreach (paginasFokusLawQuarentenaTabelas() as $tabela) {
        $quarentena = PAGINAS_FOKUS_LAW_QUARENTENA_PREFIXO . $tabela;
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
        fwrite(STDERR, "Uso: php scripts/migrate-paginas-fokus-law-quarentena.php [--reverter]\n");
        exit(2);
    }
    require_once dirname(__DIR__) . '/app/helpers/Conection.php';
    $total = paginasFokusLawQuarentena(Conection::getInstance()->getConnection(), $argumentos !== []);
    fwrite(STDOUT, "Quarentena de Editais, Cartas Recebidas e Ofícios: {$total} tabela(s) renomeada(s).\n");
}
