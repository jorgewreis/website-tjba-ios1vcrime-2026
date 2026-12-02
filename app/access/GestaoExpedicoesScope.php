<?php
declare(strict_types=1);

require_once __DIR__ . '/../helpers/ProcessResponsibleSectorDefault.php';

/** Escopo de leitura da lista, equivalente à política por setor do processo. */
final class GestaoExpedicoesScope
{
    /** @return array{sql:string,params:array<string,string>} */
    public static function processPredicate(PDO $connection, string $userId): array
    {
        $statement = $connection->prepare(
            'SELECT us.`setor` FROM `usuario_setor` us
             INNER JOIN `setores` setor ON setor.`id_setor` = us.`setor` AND setor.`ativo` = 1
             WHERE us.`usuario` = :usuario'
        );
        $statement->execute([':usuario' => trim($userId)]);
        $sectorIds = array_values(array_unique(array_filter(array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN)))));
        $default = ProcessResponsibleSectorDefault::resolve($connection);
        $allowsDefault = $default !== null && in_array((string) $default['id_setor'], $sectorIds, true);

        if ($sectorIds === [] && !$allowsDefault) {
            return ['sql' => '0 = 1', 'params' => []];
        }

        $params = [];
        $conditions = [];
        if ($sectorIds !== []) {
            $placeholders = [];
            foreach ($sectorIds as $index => $sectorId) {
                $placeholder = ':ge_sector_' . $index;
                $placeholders[] = $placeholder;
                $params[$placeholder] = $sectorId;
            }
            $conditions[] = 'p.`id_setor_responsavel` IN (' . implode(', ', $placeholders) . ')';
        }
        if ($allowsDefault) {
            $conditions[] = '(p.`id_setor_responsavel` IS NULL OR TRIM(p.`id_setor_responsavel`) = \'\')';
        }

        return [
            'sql' => '((' . implode(' OR ', $conditions) . ') AND COALESCE(p.`sigiloso`, 1) = 0)',
            'params' => $params,
        ];
    }
}
