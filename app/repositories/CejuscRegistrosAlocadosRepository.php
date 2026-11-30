<?php
declare(strict_types=1);

require_once __DIR__ . '/../helpers/IdGenerator.php';

final class CejuscRegistrosAlocadosRepository
{
    public function __construct(private PDO $connection)
    {
    }

    public function addAlocado(string $registroId, string $usuarioId, string $tipo = 'rule'): void
    {
        $registroId = trim($registroId);
        $usuarioId = trim($usuarioId);
        if ($registroId === '' || $usuarioId === '') {
            throw new InvalidArgumentException('Registro e servidor são obrigatórios para alocação.');
        }
        $id = IdGenerator::generateUniquePrefixedId($this->connection, 'cejusc_registros_alocados', 'id', 'CJA', 30);
        $stmt = $this->connection->prepare(
            'INSERT INTO `cejusc_registros_alocados` (`id`, `registro_id`, `usuario_id`, `tipo`, `created_at`) '
            . 'VALUES (:id, :registro, :usuario, :tipo, NOW()) ON DUPLICATE KEY UPDATE `tipo` = VALUES(`tipo`)'
        );
        $stmt->execute([':id' => $id, ':registro' => $registroId, ':usuario' => $usuarioId, ':tipo' => $tipo]);
    }

    /** @param list<string> $registroIds @return array<string,list<string>> */
    public function listNamesByRegistroIds(array $registroIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('trim', $registroIds), static fn (string $id): bool => $id !== '')));
        if ($ids === []) {
            return [];
        }
        $placeholders = [];
        $params = [];
        foreach ($ids as $index => $id) {
            $key = ':registro_' . $index;
            $placeholders[] = $key;
            $params[$key] = $id;
        }
        $stmt = $this->connection->prepare(
            'SELECT a.`registro_id`, u.`nome`, u.`sobrenome` FROM `cejusc_registros_alocados` a '
            . 'INNER JOIN `usuarios` u ON u.`id_usuario` = a.`usuario_id` '
            . 'WHERE a.`registro_id` IN (' . implode(',', $placeholders) . ') ORDER BY u.`nome`, u.`sobrenome`'
        );
        $stmt->execute($params);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $name = trim(trim((string) ($row['nome'] ?? '')) . ' ' . trim((string) ($row['sobrenome'] ?? '')));
            if ($name !== '') {
                $out[(string) $row['registro_id']][] = $name;
            }
        }
        return $out;
    }
}
