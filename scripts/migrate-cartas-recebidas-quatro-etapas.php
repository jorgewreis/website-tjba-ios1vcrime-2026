<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

/**
 * REI-545: o fluxo de quatro etapas das cartas recebidas grava textos que o
 * esquema anterior pode não aceitar (coluna curta ou ENUM). A migração só altera
 * a coluna que não comporta os valores usados e preserva os dados existentes.
 */
function cartasRecebidasColunasDoFluxo(): array
{
    return [
        // tabela, coluna, tamanho final, valores gravados pelo fluxo
        ['cartas_recebidas', 'status', 64, [
            'aguardando cumprimento', 'aguardando devolução', 'aguardando juntada do termo de devolução',
            'aguardando baixa', 'concluída', 'cancelada',
        ]],
        ['cartas_recebidas_subtarefas', 'tipo', 32, ['cumprimento', 'devolucao', 'juntada_termo_devolucao', 'baixa']],
        ['cartas_recebidas_subtarefas', 'status', 32, ['pendente', 'em_andamento', 'concluida', 'cancelada']],
    ];
}

/** @return list<string> colunas alteradas */
function cartasRecebidasAjustarEsquema(PDO $pdo): array
{
    $consulta = $pdo->prepare(
        'SELECT DATA_TYPE, COLUMN_TYPE, CHARACTER_MAXIMUM_LENGTH, CHARACTER_SET_NAME, COLLATION_NAME,
                IS_NULLABLE, COLUMN_DEFAULT
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
    );
    $alteradas = [];

    foreach (cartasRecebidasColunasDoFluxo() as [$tabela, $coluna, $tamanho, $valores]) {
        $consulta->execute([$tabela, $coluna]);
        $meta = $consulta->fetch(PDO::FETCH_ASSOC);
        $consulta->closeCursor();
        if (!is_array($meta)) {
            throw new RuntimeException("Coluna ausente: {$tabela}.{$coluna}.");
        }
        fwrite(STDOUT, "Esquema atual: {$tabela}.{$coluna} {$meta['COLUMN_TYPE']}\n");

        $tipo = strtolower((string) $meta['DATA_TYPE']);
        $atual = (int) $meta['CHARACTER_MAXIMUM_LENGTH'];
        $maior = max(array_map(static fn (string $valor): int => mb_strlen($valor, 'UTF-8'), $valores));
        if ($tipo === 'enum') {
            preg_match_all("/'((?:[^']|'')*)'/", (string) $meta['COLUMN_TYPE'], $achados);
            $aceita = array_diff($valores, $achados[1]) === [];
        } elseif (in_array($tipo, ['varchar', 'char', 'tinytext', 'text', 'mediumtext', 'longtext'], true)) {
            $aceita = $atual >= $maior;
        } else {
            throw new RuntimeException("Tipo inesperado em {$tabela}.{$coluna}: {$tipo}.");
        }
        if ($aceita) {
            continue;
        }

        $sql = "ALTER TABLE `{$tabela}` MODIFY `{$coluna}` VARCHAR(" . max($tamanho, $atual) . ')';
        if (preg_match('/^[a-z0-9_]+$/i', (string) $meta['CHARACTER_SET_NAME']) === 1
            && preg_match('/^[a-z0-9_]+$/i', (string) $meta['COLLATION_NAME']) === 1) {
            $sql .= " CHARACTER SET {$meta['CHARACTER_SET_NAME']} COLLATE {$meta['COLLATION_NAME']}";
        }
        $sql .= $meta['IS_NULLABLE'] === 'YES' ? ' NULL' : ' NOT NULL';

        // MariaDB devolve o padrão já entre aspas; MySQL devolve o texto puro.
        $padrao = $meta['COLUMN_DEFAULT'];
        if ($padrao !== null && strtoupper((string) $padrao) !== 'NULL') {
            $padrao = (string) $padrao;
            if (strlen($padrao) >= 2 && $padrao[0] === "'" && substr($padrao, -1) === "'") {
                $padrao = str_replace("''", "'", substr($padrao, 1, -1));
            }
            $sql .= ' DEFAULT ' . $pdo->quote($padrao);
        }

        $pdo->exec($sql);
        $alteradas[] = "{$tabela}.{$coluna}";
    }

    return $alteradas;
}

$executed = isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__);
if ($executed) {
    require_once dirname(__DIR__) . '/app/helpers/Conection.php';
    $pdo = Conection::getInstance()->getConnection();
    $alteradas = cartasRecebidasAjustarEsquema($pdo);
    // Só estrutura, sem dados: permite conferir no log restrições CHECK que a migração não altera.
    foreach (['cartas_recebidas', 'cartas_recebidas_subtarefas'] as $tabela) {
        $definicao = (string) $pdo->query("SHOW CREATE TABLE `{$tabela}`")->fetch(PDO::FETCH_NUM)[1];
        foreach (preg_split('/\R/', $definicao) ?: [] as $linha) {
            if (stripos($linha, 'CHECK') !== false) {
                fwrite(STDOUT, "Restrição em {$tabela}: " . trim($linha) . "\n");
            }
        }
    }
    fwrite(STDOUT, 'Cartas recebidas, colunas ajustadas: ' . ($alteradas === [] ? 'nenhuma' : implode(', ', $alteradas)) . ".\n");
}
