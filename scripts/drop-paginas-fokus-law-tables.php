<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

/**
 * Elimina as tabelas das páginas que passaram ao Fokus Law: editais, cartas recebidas, ofícios e guias.
 * É definitivo. Só apaga com uma cópia de menos de 24 horas, íntegra e que contenha cada tabela.
 *
 * Uso: php scripts/drop-paginas-fokus-law-tables.php --apagar ID_DA_COPIA SHA256_DA_COPIA
 */

/** @return list<string> */
function paginasFokusLawTabelasEliminadas(): array
{
    return [
        'quarentena_cartas_recebidas_alocados',
        'quarentena_cartas_recebidas_subtarefas',
        'quarentena_cartas_recebidas',
        'quarentena_cartorio_oficios_alocados',
        'quarentena_editais_alocados',
        'quarentena_editais_subtarefas',
        'quarentena_editais',
        'quarentena_oficios_cartorio_fluxos',
        'quarentena_oficios_cartorio_subtarefas',
        'quarentena_oficios_cartorio',
        'quarentena_oficios_gabinete',
        'guia_criacao_idempotencia',
        'guias_expedicao_historico',
        'guias_alocados',
        'guias_subtarefas',
        'guias',
    ];
}

/** @return list<string> tabelas da lista que existem e estão na cópia; recusa se a cópia não servir. */
function paginasFokusLawConferirCopia(PDO $pdo, string $arquivo, string $sha256): array
{
    if (!is_file($arquivo) || !hash_equals($sha256, (string) hash_file('sha256', $arquivo))) {
        throw new RuntimeException('Cópia ausente ou diferente da informada. Nada foi apagado.');
    }
    if (time() - (int) filemtime($arquivo) > 86400) {
        throw new RuntimeException('A cópia tem mais de 24 horas. Nada foi apagado.');
    }
    $existe = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND TABLE_TYPE = 'BASE TABLE'");
    $tabelas = [];
    foreach (paginasFokusLawTabelasEliminadas() as $tabela) {
        $existe->execute([$tabela]);
        if ((int) $existe->fetchColumn() === 1) {
            $tabelas[] = $tabela;
        }
    }

    $naCopia = [];
    $dump = gzopen($arquivo, 'rb');
    if ($dump === false) {
        throw new RuntimeException('Cópia ilegível. Nada foi apagado.');
    }
    while (($linha = gzgets($dump)) !== false) {
        if (preg_match('/^CREATE TABLE (?:IF NOT EXISTS )?`([^`]+)`/', $linha, $achado) === 1) {
            $naCopia[$achado[1]] = true;
        }
    }
    gzclose($dump);
    $faltam = array_diff($tabelas, array_keys($naCopia));
    if ($faltam !== []) {
        throw new RuntimeException('A cópia não contém: ' . implode(', ', $faltam) . '. Nada foi apagado.');
    }

    return $tabelas;
}

/**
 * @param list<string> $tabelas
 * @return array<string, int> registros que cada tabela tinha
 */
function paginasFokusLawEliminar(PDO $pdo, array $tabelas): array
{
    if ($tabelas === []) {
        return [];
    }
    $marcas = implode(',', array_fill(0, count($tabelas), '?'));
    // Outra tabela que aponte para estas ficaria quebrada: recusar antes de apagar a primeira.
    $presas = $pdo->prepare("SELECT DISTINCT TABLE_NAME FROM information_schema.KEY_COLUMN_USAGE
        WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_SCHEMA = DATABASE()
          AND REFERENCED_TABLE_NAME IN ({$marcas}) AND TABLE_NAME NOT IN ({$marcas})");
    $presas->execute([...$tabelas, ...$tabelas]);
    $dependentes = $presas->fetchAll(PDO::FETCH_COLUMN);
    foreach ($pdo->query('SELECT TABLE_NAME, VIEW_DEFINITION FROM information_schema.VIEWS WHERE TABLE_SCHEMA = DATABASE()')->fetchAll(PDO::FETCH_NUM) as [$visao, $definicao]) {
        foreach ($tabelas as $tabela) {
            if (str_contains((string) $definicao, "`{$tabela}`")) {
                $dependentes[] = $visao;
            }
        }
    }
    if ($dependentes !== []) {
        throw new RuntimeException('Ainda dependem destas tabelas: ' . implode(', ', array_unique($dependentes)) . '. Nada foi apagado.');
    }

    $registros = [];
    foreach ($tabelas as $tabela) {
        $registros[$tabela] = (int) $pdo->query("SELECT COUNT(*) FROM `{$tabela}`")->fetchColumn();
    }
    $pdo->exec('DROP TABLE `' . implode('`, `', $tabelas) . '`');

    return $registros;
}

$executed = isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__);
if ($executed) {
    if (($argv[1] ?? '') !== '--apagar' || count($argv) !== 4
        || preg_match('/\Avara-[0-9]{8}T[0-9]{6}Z-[a-f0-9]{12}\z/', $argv[2]) !== 1
        || preg_match('/\A[a-f0-9]{64}\z/', $argv[3]) !== 1) {
        fwrite(STDERR, "Uso: php scripts/drop-paginas-fokus-law-tables.php --apagar ID_DA_COPIA SHA256_DA_COPIA\n");
        exit(2);
    }
    require_once (getenv('VARA_PROJECT_ROOT') ?: dirname(__DIR__)) . '/app/helpers/Conection.php';
    try {
        $pdo = Conection::getInstance()->getConnection();
        $copia = getenv('HOME') . '/.vara-db-backups/' . $argv[2] . '.sql.gz';
        foreach (paginasFokusLawEliminar($pdo, paginasFokusLawConferirCopia($pdo, $copia, $argv[3])) as $tabela => $total) {
            echo "Tabela eliminada: {$tabela} ({$total} registros)\n";
        }
        echo "Concluído.\n";
    } catch (PDOException) {
        fwrite(STDERR, "O banco recusou a operação.\n");
        exit(1);
    } catch (RuntimeException $falha) {
        fwrite(STDERR, $falha->getMessage() . "\n");
        exit(1);
    }
}
