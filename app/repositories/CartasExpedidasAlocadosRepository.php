<?php
declare(strict_types=1);

require_once __DIR__ . '/../helpers/IdGenerator.php';
require_once __DIR__ . '/../helpers/ParentRecordLock.php';
require_once __DIR__ . '/../helpers/UserInitialsHelper.php';
require_once __DIR__ . '/../helpers/CartorioAlocacaoTipo.php';

final class CartasExpedidasAlocadosRepository
{
    private PDO $connection;
    private string $table;

    /** Collation única para evitar "Illegal mix of collations" em JOIN com usuarios (ex.: common). */
    private const COLLATION = 'utf8mb4_unicode_ci';

    public function __construct(PDO $connection, string $table = 'cartas_expedidas_alocados')
    {
        $this->connection = $connection;
        $this->table = $table;
    }

    /**
     * Duas iniciais (ignora partículas como de/da/do — ver UserInitialsHelper).
     */
    public static function iniciais(string $nome, string $sobrenome): string
    {
        return UserInitialsHelper::fromNomeSobrenome($nome, $sobrenome);
    }

    /** Tipo: alocação por regra definida no banco (auto na criação). */
    public const TIPO_RULE = CartorioAlocacaoTipo::RULE;
    /** Tipo: alocação por alteração de subtarefas ou dados da tarefa principal. */
    public const TIPO_SPECIFIC = CartorioAlocacaoTipo::SPECIFIC;
    /** Tipo: alocação definida no cadastro como usuário principal da tarefa e subtarefas. */
    public const TIPO_ALL = CartorioAlocacaoTipo::ALL;

    /**
     * Adiciona um alocado à carta. Evita duplicata (mesmo usuario na mesma carta).
     * Limite de 5 por carta deve ser garantido pelo chamador.
     * @param string $tipo 'rule' | 'specific' | 'all'
     */
    public function addAlocado(string $cartaId, string $usuarioId, string $tipo = self::TIPO_SPECIFIC): string
    {
        $cartaId = trim($cartaId);
        $usuarioId = trim($usuarioId);
        if ($cartaId === '' || $usuarioId === '') {
            throw new InvalidArgumentException('carta_expedida_id e usuario_id são obrigatórios.');
        }

        return ParentRecordLock::run($this->connection, 'cartas_expedidas', $cartaId, function () use ($cartaId, $usuarioId, $tipo): string {
            $existing = $this->connection->prepare(sprintf(
                'SELECT `id` FROM `%s` WHERE `carta_expedida_id` = :carta_id AND `usuario_id` = :usuario_id LIMIT 1',
                $this->table
            ));
            $existing->execute([':carta_id' => $cartaId, ':usuario_id' => $usuarioId]);
            $row = $existing->fetch(PDO::FETCH_ASSOC);
            if ($row !== false) return (string) $row['id'];

            $id = IdGenerator::generateUniquePrefixedId($this->connection, $this->table, 'id', 'CEA', 30);
            $tipoVal = CartorioAlocacaoTipo::normalizar($tipo, [self::TIPO_RULE, self::TIPO_ALL, self::TIPO_SPECIFIC], self::TIPO_SPECIFIC);
            $sql = sprintf(
                'INSERT INTO `%s` (`id`, `carta_expedida_id`, `usuario_id`, `tipo`, `created_at`) VALUES (:id, :carta_expedida_id, :usuario_id, :tipo, NOW())',
                $this->table
            );
            $stmt = $this->connection->prepare($sql);
            $stmt->execute([':id' => $id, ':carta_expedida_id' => $cartaId, ':usuario_id' => $usuarioId, ':tipo' => $tipoVal]);
            return $id;
        });
    }

    /**
     * Retorna os alocados da carta com nome e sobrenome (JOIN usuarios) e iniciais.
     * Ordenado por created_at. Máximo 5 na aplicação ao exibir.
     */
    public function findByCartaId(string $cartaId): array
    {
        $cartaId = trim($cartaId);
        if ($cartaId === '') {
            return [];
        }

        $coll = self::COLLATION;
        $sql = sprintf(
            'SELECT a.`id`, a.`carta_expedida_id`, a.`usuario_id`, a.`tipo`, a.`created_at`, u.`nome`, u.`sobrenome` FROM `%s` a LEFT JOIN `usuarios` u ON u.`id_usuario` COLLATE %s = a.`usuario_id` COLLATE %s WHERE a.`carta_expedida_id` = :carta_id ORDER BY a.`created_at` ASC',
            $this->table,
            $coll,
            $coll
        );
        $stmt = $this->connection->prepare($sql);
        $stmt->bindValue(':carta_id', $cartaId);
        $stmt->execute();

        $rows = [];
        while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            $nome = trim((string) ($row['nome'] ?? ''));
            $sobrenome = trim((string) ($row['sobrenome'] ?? ''));
            $row['iniciais'] = self::iniciais($nome, $sobrenome);
            $row['nome_completo'] = $sobrenome !== '' ? $nome . ' ' . $sobrenome : $nome;
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * Retorna os alocados de várias cartas sem consulta por linha.
     * @param list<string> $cartaIds
     * @return array<string, list<array<string, mixed>>>
     */
    public function findByCartaIds(array $cartaIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map(
            static fn ($id): string => trim((string) $id),
            $cartaIds
        ), static fn (string $id): bool => $id !== '')));
        if ($ids === []) return [];

        $marks = [];
        $params = [];
        foreach ($ids as $index => $id) {
            $mark = ':carta_' . $index;
            $marks[] = $mark;
            $params[$mark] = $id;
        }
        $stmt = $this->connection->prepare(sprintf(
            'SELECT `id`, `carta_expedida_id`, `usuario_id`, `tipo`, `created_at` FROM `%s` WHERE `carta_expedida_id` IN (%s) ORDER BY `created_at` ASC, `id` ASC',
            $this->table,
            implode(', ', $marks)
        ));
        $stmt->execute($params);
        $byCarta = [];
        $userIds = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $cartaId = trim((string) ($row['carta_expedida_id'] ?? ''));
            $userId = trim((string) ($row['usuario_id'] ?? ''));
            if ($cartaId === '' || $userId === '') continue;
            $row['usuario_id'] = $userId;
            $byCarta[$cartaId][] = $row;
            $userIds[$userId] = true;
        }
        if ($userIds === []) return $byCarta;

        $userMarks = [];
        $userParams = [];
        foreach (array_keys($userIds) as $index => $userId) {
            $mark = ':usuario_' . $index;
            $userMarks[] = $mark;
            $userParams[$mark] = $userId;
        }
        $users = $this->connection->prepare(
            'SELECT `id_usuario`, `nome`, `sobrenome` FROM `usuarios` WHERE `id_usuario` IN (' . implode(', ', $userMarks) . ')'
        );
        $users->execute($userParams);
        $names = [];
        foreach ($users->fetchAll(PDO::FETCH_ASSOC) as $user) {
            $id = trim((string) ($user['id_usuario'] ?? ''));
            if ($id === '') continue;
            $nome = trim((string) ($user['nome'] ?? ''));
            $sobrenome = trim((string) ($user['sobrenome'] ?? ''));
            $names[$id] = [
                'nome' => $nome,
                'sobrenome' => $sobrenome,
                'nome_completo' => trim($nome . ' ' . $sobrenome),
                'iniciais' => self::iniciais($nome, $sobrenome),
            ];
        }
        foreach ($byCarta as $cartaId => $rows) {
            foreach ($rows as $index => $row) {
                $byCarta[$cartaId][$index] += $names[(string) $row['usuario_id']] ?? [
                    'nome' => '', 'sobrenome' => '', 'nome_completo' => '', 'iniciais' => '',
                ];
            }
        }
        return $byCarta;
    }

    /**
     * Remove todos os alocados da carta (usado ao excluir a tarefa principal).
     */
    public function deleteById(string $id): bool
    {
        $id = trim($id);
        if ($id === '') {
            return false;
        }
        $stmt = $this->connection->prepare(
            sprintf('DELETE FROM `%s` WHERE `id` = :id', $this->table)
        );
        $stmt->bindValue(':id', $id);
        $stmt->execute();

        return $stmt->rowCount() > 0;
    }

    public function deleteByCartaId(string $cartaId): void
    {
        $cartaId = trim($cartaId);
        if ($cartaId === '') {
            return;
        }
        $stmt = $this->connection->prepare(
            sprintf('DELETE FROM `%s` WHERE `carta_expedida_id` = :carta_id', $this->table)
        );
        $stmt->bindValue(':carta_id', $cartaId);
        $stmt->execute();
    }
    public function deleteRuleAlocadosByParentId(string $parentId): void
    {
        $parentId = trim($parentId);
        if ($parentId === '') {
            return;
        }
        $stmt = $this->connection->prepare(sprintf(
            'DELETE FROM `%s` WHERE `carta_expedida_id` = :parent_id AND `tipo` = :tipo',
            $this->table
        ));
        $stmt->execute([':parent_id' => $parentId, ':tipo' => self::TIPO_RULE]);
    }
}
