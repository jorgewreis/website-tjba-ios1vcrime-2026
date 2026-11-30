<?php
declare(strict_types=1);

require_once __DIR__ . '/../helpers/IdGenerator.php';
require_once __DIR__ . '/../helpers/ParentRecordLock.php';
require_once __DIR__ . '/../helpers/UserInitialsHelper.php';
require_once __DIR__ . '/../helpers/CartorioAlocacaoTipo.php';

final class LimiteAlocadosException extends RuntimeException
{
}

final class GuiasAlocadosRepository
{
    private PDO $connection;
    private string $table;

    private const COLLATION = 'utf8mb4_unicode_ci';

    public const TIPO_RULE = CartorioAlocacaoTipo::RULE;
    public const TIPO_SPECIFIC = CartorioAlocacaoTipo::SPECIFIC;
    public const TIPO_ALL = CartorioAlocacaoTipo::ALL;

    private const MAX_ALOCADOS = 5;

    public function __construct(PDO $connection, string $table = 'guias_alocados')
    {
        $this->connection = $connection;
        $this->table = $table;
    }

    public static function iniciais(string $nome, string $sobrenome): string
    {
        return UserInitialsHelper::fromNomeSobrenome($nome, $sobrenome);
    }

    public function addAlocado(string $guiaId, string $usuarioId, string $tipo = self::TIPO_SPECIFIC): string
    {
        $guiaId = trim($guiaId);
        $usuarioId = trim($usuarioId);
        if ($guiaId === '' || $usuarioId === '') {
            throw new InvalidArgumentException('guia_id e usuario_id são obrigatórios.');
        }

        return ParentRecordLock::run($this->connection, 'guias', $guiaId, function () use ($guiaId, $usuarioId, $tipo): string {
            $existing = $this->connection->prepare(sprintf(
                'SELECT `id` FROM `%s` WHERE `guia_id` = :guia_id AND `usuario_id` = :usuario_id LIMIT 1',
                $this->table
            ));
            $existing->execute([':guia_id' => $guiaId, ':usuario_id' => $usuarioId]);
            $row = $existing->fetch(PDO::FETCH_ASSOC);
            if ($row !== false) return (string) $row['id'];

            $count = $this->connection->prepare(sprintf('SELECT COUNT(*) FROM `%s` WHERE `guia_id` = :guia_id', $this->table));
            $count->execute([':guia_id' => $guiaId]);
            if ((int) $count->fetchColumn() >= self::MAX_ALOCADOS) {
                throw new LimiteAlocadosException('Limite de alocados por guia atingido (' . self::MAX_ALOCADOS . ').');
            }

            $id = IdGenerator::generateUniquePrefixedId($this->connection, $this->table, 'id', 'GUA', 30);
            $tipoVal = CartorioAlocacaoTipo::normalizar($tipo, [self::TIPO_RULE, self::TIPO_ALL, self::TIPO_SPECIFIC], self::TIPO_SPECIFIC);
            $sql = sprintf(
                'INSERT INTO `%s` (`id`, `guia_id`, `usuario_id`, `tipo`, `created_at`) VALUES (:id, :guia_id, :usuario_id, :tipo, NOW())',
                $this->table
            );
            $stmt = $this->connection->prepare($sql);
            $stmt->execute([':id' => $id, ':guia_id' => $guiaId, ':usuario_id' => $usuarioId, ':tipo' => $tipoVal]);
            return $id;
        });
    }

    public function findByGuiaId(string $guiaId): array
    {
        $guiaId = trim($guiaId);
        if ($guiaId === '') {
            return [];
        }

        $coll = self::COLLATION;
        $sql = sprintf(
            'SELECT a.`id`, a.`guia_id`, a.`usuario_id`, a.`tipo`, a.`created_at`, u.`nome`, u.`sobrenome` FROM `%s` a LEFT JOIN `usuarios` u ON u.`id_usuario` COLLATE %s = a.`usuario_id` COLLATE %s WHERE a.`guia_id` = :guia_id ORDER BY a.`created_at` ASC',
            $this->table,
            $coll,
            $coll
        );
        $stmt = $this->connection->prepare($sql);
        $stmt->bindValue(':guia_id', $guiaId);
        $stmt->execute();

        $rows = [];
        while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            $nome = trim((string) ($row['nome'] ?? ''));
            $sobrenome = trim((string) ($row['sobrenome'] ?? ''));
            $row['iniciais'] = self::iniciais($nome, $sobrenome);
            $row['nome_completo'] = $sobrenome !== '' ? $nome . ' ' . $sobrenome : $nome;
            $row['usuario_id'] = $row['usuario_id'] ?? '';
            $rows[] = $row;
        }
        return $rows;
    }

    /** @return list<array{usuario_id:string,tipo:string}> */
    public function findResponsibilityAssignments(string $guiaId): array
    {
        $guiaId = trim($guiaId);
        if ($guiaId === '') {
            return [];
        }

        $statement = $this->connection->prepare(sprintf(
            'SELECT `usuario_id`, `tipo` FROM `%s` WHERE `guia_id` = :guia_id ORDER BY `created_at` ASC',
            $this->table
        ));
        $statement->execute([':guia_id' => $guiaId]);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        return $rows === false ? [] : $rows;
    }

    public function deleteByIdForActor(string $id, string $actorId, bool $isManager): bool
    {
        $id = trim($id);
        $actorId = trim($actorId);
        if ($id === '' || $actorId === '') {
            return false;
        }
        // A autorização e a exclusão avaliam a mesma versão da linha.
        $predicate = $isManager
            ? "`tipo` IN ('rule', 'all', 'specific')"
            : "`tipo` = 'specific' AND `usuario_id` = :actor";
        $stmt = $this->connection->prepare(
            sprintf('DELETE FROM `%s` WHERE `id` = :id AND (%s)', $this->table, $predicate)
        );
        $stmt->bindValue(':id', $id);
        if (!$isManager) {
            $stmt->bindValue(':actor', $actorId);
        }
        $stmt->execute();
        return $stmt->rowCount() > 0;
    }

    public function deleteByGuiaId(string $guiaId): void
    {
        $guiaId = trim($guiaId);
        if ($guiaId === '') {
            return;
        }
        $stmt = $this->connection->prepare(
            sprintf('DELETE FROM `%s` WHERE `guia_id` = :guia_id', $this->table)
        );
        $stmt->bindValue(':guia_id', $guiaId);
        $stmt->execute();
    }
    public function deleteRuleAlocadosByParentId(string $parentId): void
    {
        $parentId = trim($parentId);
        if ($parentId === '') {
            return;
        }
        $stmt = $this->connection->prepare(sprintf(
            'DELETE FROM `%s` WHERE `guia_id` = :parent_id AND `tipo` = :tipo',
            $this->table
        ));
        $stmt->execute([':parent_id' => $parentId, ':tipo' => self::TIPO_RULE]);
    }
}
