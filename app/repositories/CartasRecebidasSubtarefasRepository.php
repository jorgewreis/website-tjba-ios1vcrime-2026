<?php
declare(strict_types=1);

require_once __DIR__ . '/../helpers/IdGenerator.php';
require_once __DIR__ . '/../helpers/ParentRecordLock.php';

final class CartasRecebidasSubtarefasRepository
{
    private PDO $connection;
    private string $table;

    public const TIPO_CUMPRIMENTO = 'cumprimento';
    public const TIPO_DEVOLUCAO = 'devolucao';
    public const TIPO_JUNTADA_TERMO_DEVOLUCAO = 'juntada_termo_devolucao';
    public const TIPO_BAIXA = 'baixa';

    public const ORDEM_CUMPRIMENTO = 1;
    public const ORDEM_DEVOLUCAO = 2;
    public const ORDEM_JUNTADA_TERMO_DEVOLUCAO = 3;
    public const ORDEM_BAIXA = 4;

    public const ORDENS_ATIVAS = [self::ORDEM_CUMPRIMENTO, self::ORDEM_DEVOLUCAO, self::ORDEM_JUNTADA_TERMO_DEVOLUCAO, self::ORDEM_BAIXA];

    private const ORDEM_POR_TIPO = [
        self::TIPO_CUMPRIMENTO => self::ORDEM_CUMPRIMENTO,
        self::TIPO_DEVOLUCAO => self::ORDEM_DEVOLUCAO,
        self::TIPO_JUNTADA_TERMO_DEVOLUCAO => self::ORDEM_JUNTADA_TERMO_DEVOLUCAO,
        self::TIPO_BAIXA => self::ORDEM_BAIXA,
    ];

    private const PROXIMA_ORDEM = [
        self::ORDEM_CUMPRIMENTO => self::ORDEM_DEVOLUCAO,
        self::ORDEM_DEVOLUCAO => self::ORDEM_JUNTADA_TERMO_DEVOLUCAO,
        self::ORDEM_JUNTADA_TERMO_DEVOLUCAO => self::ORDEM_BAIXA,
    ];

    private const STATUS_EM_ANDAMENTO = 'em_andamento';
    private const STATUS_PENDENTE = 'pendente';
    private const STATUS_CONCLUIDA = 'concluida';
    public const STATUS_CANCELADA = 'cancelada';

    public function __construct(PDO $connection, string $table = 'cartas_recebidas_subtarefas')
    {
        $this->connection = $connection;
        $this->table = $table;
    }

    public static function isOrdemAtiva(int $ordem): bool
    {
        return in_array($ordem, self::ORDENS_ATIVAS, true);
    }

    public static function isTipoAtivo(string $tipo): bool
    {
        $tipo = trim($tipo);

        return isset(self::ORDEM_POR_TIPO[$tipo]);
    }

    public function create(string $cartaId, string $tipo, int $ordem, string $status = 'pendente', ?string $dadosJson = null): string
    {
        $cartaId = trim($cartaId);
        $tipo = trim($tipo);
        if ($cartaId === '' || $tipo === '' || !self::isOrdemAtiva($ordem)) {
            throw new InvalidArgumentException('carta_recebida_id, tipo e ordem ativa (1 a 4) são obrigatórios.');
        }
        if (!isset(self::ORDEM_POR_TIPO[$tipo]) || self::ORDEM_POR_TIPO[$tipo] !== $ordem) {
            throw new InvalidArgumentException('Tipo e ordem inválidos.');
        }

        return ParentRecordLock::run($this->connection, 'cartas_recebidas', $cartaId, function () use ($cartaId, $tipo, $ordem, $status, $dadosJson): string {
            $id = IdGenerator::generateUniquePrefixedId($this->connection, $this->table, 'id', 'CRS', 30);
            $sql = sprintf(
                'INSERT INTO `%s` (`id`, `carta_recebida_id`, `tipo`, `ordem`, `status`, `dados_especificos`, `created_at`, `updated_at`) VALUES (:id, :carta_recebida_id, :tipo, :ordem, :status, :dados_especificos, NOW(), NOW())',
                $this->table
            );
            $statement = $this->connection->prepare($sql);
            $statement->bindValue(':id', $id);
            $statement->bindValue(':carta_recebida_id', $cartaId);
            $statement->bindValue(':tipo', $tipo);
            $statement->bindValue(':ordem', $ordem, PDO::PARAM_INT);
            $statement->bindValue(':status', $status);
            $statement->bindValue(':dados_especificos', $dadosJson);
            $statement->execute();
            return $id;
        });
    }

    public function findByCartaId(string $cartaId): array
    {
        $cartaId = trim($cartaId);
        if ($cartaId === '') {
            return [];
        }

        $statement = $this->connection->prepare(
            sprintf(
                'SELECT `id`, `carta_recebida_id`, `tipo`, `ordem`, `status`, `dados_especificos`, `created_at`, `updated_at` FROM `%s` WHERE `carta_recebida_id` = :carta_id ORDER BY `ordem` ASC',
                $this->table
            )
        );
        $statement->bindValue(':carta_id', $cartaId);
        $statement->execute();

        $rows = [];
        while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    public function findByCartaIdForUpdate(string $cartaId): array
    {
        $cartaId = trim($cartaId);
        if ($cartaId === '') return [];
        if (!$this->connection->inTransaction()) {
            throw new LogicException('A leitura bloqueante das etapas exige uma transação ativa.');
        }

        $statement = $this->connection->prepare(sprintf(
            'SELECT `id`, `carta_recebida_id`, `tipo`, `ordem`, `status`, `dados_especificos`, `created_at`, `updated_at` FROM `%s` WHERE `carta_recebida_id` = :carta_id ORDER BY `ordem` ASC FOR UPDATE',
            $this->table
        ));
        $statement->bindValue(':carta_id', $cartaId);
        $statement->execute();

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Busca as subtarefas de várias cartas em uma única consulta para as filas.
     *
     * @param list<string> $cartaIds
     * @return array<string, list<array<string, mixed>>>
     */
    public function findByCartaIds(array $cartaIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map(
            static fn ($id): string => trim((string) $id),
            $cartaIds
        ), static fn (string $id): bool => $id !== '')));
        if ($ids === []) {
            return [];
        }

        $placeholders = [];
        $params = [];
        foreach ($ids as $index => $id) {
            $key = ':carta_' . $index;
            $placeholders[] = $key;
            $params[$key] = $id;
        }

        $sql = sprintf(
            'SELECT `id`, `carta_recebida_id`, `tipo`, `ordem`, `status`, `dados_especificos`, `created_at`, `updated_at` FROM `%s` WHERE `carta_recebida_id` IN (%s) ORDER BY `carta_recebida_id`, `ordem`, `updated_at` DESC',
            $this->table,
            implode(', ', $placeholders)
        );
        $statement = $this->connection->prepare($sql);
        foreach ($params as $key => $value) {
            $statement->bindValue($key, $value);
        }
        $statement->execute();

        $result = [];
        while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            $cartaId = trim((string) ($row['carta_recebida_id'] ?? ''));
            if ($cartaId !== '') {
                $result[$cartaId][] = $row;
            }
        }

        return $result;
    }

    public function deleteByCartaId(string $cartaId): void
    {
        $cartaId = trim($cartaId);
        if ($cartaId === '') {
            return;
        }
        $statement = $this->connection->prepare(
            sprintf('DELETE FROM `%s` WHERE `carta_recebida_id` = :carta_id', $this->table)
        );
        $statement->bindValue(':carta_id', $cartaId);
        $statement->execute();
    }

    public function findByCartaIdEOrdem(string $cartaId, int $ordem): ?array
    {
        $cartaId = trim($cartaId);
        if ($cartaId === '' || !self::isOrdemAtiva($ordem)) {
            return null;
        }

        $statement = $this->connection->prepare(
            sprintf(
                'SELECT `id`, `carta_recebida_id`, `tipo`, `ordem`, `status`, `dados_especificos`, `created_at`, `updated_at`
                 FROM `%s`
                 WHERE `carta_recebida_id` = :carta_id AND `ordem` = :ordem
                 ORDER BY `updated_at` DESC
                 LIMIT 1',
                $this->table
            )
        );
        $statement->bindValue(':carta_id', $cartaId);
        $statement->bindValue(':ordem', $ordem, PDO::PARAM_INT);
        $statement->execute();

        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /**
     * Retorna subtarefas ativas para a listagem (em_andamento ou primeira pendente).
     *
     * @return list<array<string, mixed>>
     */
    public function findPendenteOuEmAndamentoByCartaId(string $cartaId): array
    {
        $all = $this->findByCartaId($cartaId);
        $primeiraPendente = null;

        foreach ($all as $row) {
            $ordem = (int) ($row['ordem'] ?? 0);
            if (!self::isOrdemAtiva($ordem)) {
                continue;
            }
            $status = self::normalizarStatus((string) ($row['status'] ?? ''));
            if (self::isStatusTerminal($status)) {
                continue;
            }
            if ($status === self::STATUS_EM_ANDAMENTO) {
                return [$row];
            }
            if ($status === self::STATUS_PENDENTE && $primeiraPendente === null) {
                $primeiraPendente = $row;
            }
        }

        return $primeiraPendente !== null ? [$primeiraPendente] : [];
    }

    private static function normalizarStatus(string $status): string
    {
        $status = strtolower(trim($status));
        if ($status === 'concluída') {
            return self::STATUS_CONCLUIDA;
        }

        return $status;
    }

    private static function isStatusTerminal(string $status): bool
    {
        return $status === self::STATUS_CONCLUIDA || $status === self::STATUS_CANCELADA;
    }

    public function marcarConcluida(string $id): void
    {
        $this->marcarConcluidaComDados($id, null);
    }

    public function marcarConcluidaComDados(string $id, ?string $dadosJson): void
    {
        $id = trim($id);
        if ($id === '') {
            throw new InvalidArgumentException('ID da subtarefa é obrigatório.');
        }

        if ($dadosJson !== null && $dadosJson !== '') {
            $statement = $this->connection->prepare(
                sprintf(
                    'UPDATE `%s` SET `status` = :status, `dados_especificos` = :dados, `updated_at` = NOW() WHERE `id` = :id LIMIT 1',
                    $this->table
                )
            );
            $statement->bindValue(':status', self::STATUS_CONCLUIDA);
            $statement->bindValue(':dados', $dadosJson);
            $statement->bindValue(':id', $id);
        } else {
            $statement = $this->connection->prepare(
                sprintf(
                    'UPDATE `%s` SET `status` = :status, `updated_at` = NOW() WHERE `id` = :id LIMIT 1',
                    $this->table
                )
            );
            $statement->bindValue(':status', self::STATUS_CONCLUIDA);
            $statement->bindValue(':id', $id);
        }

        $statement->execute();
    }

    public function atualizarStatus(string $id, string $status): void
    {
        $id = trim($id);
        $status = trim($status);
        if ($id === '') {
            throw new InvalidArgumentException('ID da subtarefa é obrigatório.');
        }
        if (!in_array($status, [self::STATUS_PENDENTE, self::STATUS_EM_ANDAMENTO, self::STATUS_CONCLUIDA, self::STATUS_CANCELADA], true)) {
            throw new InvalidArgumentException('Status de subtarefa inválido.');
        }

        $statement = $this->connection->prepare(
            sprintf(
                'UPDATE `%s` SET `status` = :status, `updated_at` = NOW() WHERE `id` = :id LIMIT 1',
                $this->table
            )
        );
        $statement->bindValue(':status', $status);
        $statement->bindValue(':id', $id);
        $statement->execute();
    }

    public function findById(string $id): ?array
    {
        $id = trim($id);
        if ($id === '') {
            return null;
        }

        $statement = $this->connection->prepare(
            sprintf(
                'SELECT `id`, `carta_recebida_id`, `tipo`, `ordem`, `status`, `dados_especificos`, `created_at`, `updated_at` FROM `%s` WHERE `id` = :id LIMIT 1',
                $this->table
            )
        );
        $statement->bindValue(':id', $id);
        $statement->execute();

        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function obterProximaOrdem(int $ordemAtual): ?int
    {
        if (isset(self::PROXIMA_ORDEM[$ordemAtual])) {
            return self::PROXIMA_ORDEM[$ordemAtual];
        }

        foreach (self::ORDENS_ATIVAS as $ordemAtiva) {
            if ($ordemAtiva > $ordemAtual) {
                return $ordemAtiva;
            }
        }

        return null;
    }

    public function obterProximoTipo(int $ordemAtual): ?string
    {
        $proximaOrdem = $this->obterProximaOrdem($ordemAtual);
        if ($proximaOrdem === null) {
            return null;
        }

        return self::tipoPorOrdem($proximaOrdem);
    }

    public static function tipoPorOrdem(int $ordem): string
    {
        foreach (self::ORDEM_POR_TIPO as $tipo => $ordemTipo) {
            if ($ordemTipo === $ordem) {
                return $tipo;
            }
        }

        throw new InvalidArgumentException('Ordem de subtarefa ativa inválida.');
    }
}
