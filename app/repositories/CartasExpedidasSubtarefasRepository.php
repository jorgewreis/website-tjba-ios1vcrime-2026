<?php
declare(strict_types=1);

require_once __DIR__ . '/../helpers/IdGenerator.php';
require_once __DIR__ . '/../helpers/CartasExpedidasEstadoFluxo.php';
require_once __DIR__ . '/../helpers/ParentRecordLock.php';

final class CartasExpedidasSubtarefasRepository
{
    private PDO $connection;
    private string $table;

    public const TIPO_CADASTRO = 'cadastro_expedicao';
    public const TIPO_ASSINATURA = 'aguardando_assinatura';
    public const TIPO_ENVIO = 'aguardando_envio';
    public const TIPO_JUNTADA_TERMO_ENVIO = 'juntada_termo_envio';
    public const TIPO_DEVOLUCAO = 'aguardando_devolucao';

    public const ORDEM_CADASTRO = 0;
    public const ORDEM_ASSINATURA = 1;
    public const ORDEM_ENVIO = 2;
    public const ORDEM_JUNTADA_TERMO_ENVIO = 3;
    public const ORDEM_DEVOLUCAO = 4;

    public const ORDENS_ATIVAS = [self::ORDEM_CADASTRO, self::ORDEM_ASSINATURA, self::ORDEM_ENVIO, self::ORDEM_JUNTADA_TERMO_ENVIO, self::ORDEM_DEVOLUCAO];

    private const ORDEM_POR_TIPO = [
        self::TIPO_CADASTRO => self::ORDEM_CADASTRO,
        self::TIPO_ASSINATURA => self::ORDEM_ASSINATURA,
        self::TIPO_ENVIO => self::ORDEM_ENVIO,
        self::TIPO_JUNTADA_TERMO_ENVIO => self::ORDEM_JUNTADA_TERMO_ENVIO,
        self::TIPO_DEVOLUCAO => self::ORDEM_DEVOLUCAO,
    ];

    private const PROXIMA_ORDEM = [
        self::ORDEM_CADASTRO => self::ORDEM_ASSINATURA,
        self::ORDEM_ASSINATURA => self::ORDEM_ENVIO,
        self::ORDEM_ENVIO => self::ORDEM_JUNTADA_TERMO_ENVIO,
        self::ORDEM_JUNTADA_TERMO_ENVIO => self::ORDEM_DEVOLUCAO,
    ];

    private const STATUS_EM_ANDAMENTO = 'em_andamento';
    private const STATUS_PENDENTE = 'pendente';
    private const STATUS_CONCLUIDA = 'concluida';

    public function __construct(PDO $connection, string $table = 'cartas_expedidas_subtarefas')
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
            throw new InvalidArgumentException('carta_expedida_id, tipo e ordem ativa (0 a 4) são obrigatórios.');
        }
        $legacyOrder = ($tipo === self::TIPO_ENVIO && $ordem === 1)
            || ($tipo === self::TIPO_JUNTADA_TERMO_ENVIO && $ordem === 2)
            || ($tipo === self::TIPO_DEVOLUCAO && in_array($ordem, [2, 3], true));
        if (!isset(self::ORDEM_POR_TIPO[$tipo]) || (self::ORDEM_POR_TIPO[$tipo] !== $ordem && !$legacyOrder)) {
            throw new InvalidArgumentException('Tipo e ordem inválidos.');
        }

        return ParentRecordLock::run($this->connection, 'cartas_expedidas', $cartaId, function () use ($cartaId, $tipo, $ordem, $status, $dadosJson): string {
            $id = IdGenerator::generateUniquePrefixedId($this->connection, $this->table, 'id', 'CES', 30);
            $sql = sprintf(
                'INSERT INTO `%s` (`id`, `carta_expedida_id`, `tipo`, `ordem`, `status`, `dados_especificos`, `created_at`, `updated_at`) VALUES (:id, :carta_expedida_id, :tipo, :ordem, :status, :dados_especificos, NOW(), NOW())',
                $this->table
            );
            $statement = $this->connection->prepare($sql);
            $statement->bindValue(':id', $id);
            $statement->bindValue(':carta_expedida_id', $cartaId);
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
                'SELECT `id`, `carta_expedida_id`, `tipo`, `ordem`, `status`, `dados_especificos`, `created_at`, `updated_at` FROM `%s` WHERE `carta_expedida_id` = :carta_id ORDER BY `ordem` ASC',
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

    /**
     * Remove todas as subtarefas da carta (usado ao excluir a tarefa principal).
     */
    public function deleteByCartaId(string $cartaId): void
    {
        $cartaId = trim($cartaId);
        if ($cartaId === '') {
            return;
        }
        $statement = $this->connection->prepare(
            sprintf('DELETE FROM `%s` WHERE `carta_expedida_id` = :carta_id', $this->table)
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
                'SELECT `id`, `carta_expedida_id`, `tipo`, `ordem`, `status`, `dados_especificos`, `created_at`, `updated_at`
                 FROM `%s`
                 WHERE `carta_expedida_id` = :carta_id AND `ordem` = :ordem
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
     * Subtarefa em que o usuário deve agir agora: envio enquanto não concluída; depois devolução.
     *
     * @param list<array<string, mixed>> $rows
     */
    public static function resolverSubtarefaAtivaPorLista(array $rows): ?array
    {
        return CartasExpedidasEstadoFluxo::classificar($rows)['subtarefa'];
    }

    /**
     * Retorna a subtarefa ativa para ação na listagem (no máximo uma por carta).
     */
    public function findPendenteOuEmAndamentoByCartaId(string $cartaId): array
    {
        $ativa = self::resolverSubtarefaAtivaPorLista($this->findByCartaId($cartaId));

        return $ativa !== null ? [$ativa] : [];
    }

    /**
     * Status da tarefa principal coerente com as subtarefas (envio → em_andamento; devolução → aguardando cumprimento).
     */
    public function inferirStatusTarefaPrincipal(string $cartaId): ?string
    {
        $ativa = self::resolverSubtarefaAtivaPorLista($this->findByCartaId($cartaId));
        if ($ativa === null) {
            return null;
        }

        $tipo = trim((string) ($ativa['tipo'] ?? ''));
        if (in_array($tipo, [self::TIPO_CADASTRO, self::TIPO_ASSINATURA, self::TIPO_ENVIO], true)) {
            return 'em_andamento';
        }
        if ($tipo === self::TIPO_JUNTADA_TERMO_ENVIO) {
            return 'aguardando juntada do termo de envio';
        }
        if ($tipo === self::TIPO_DEVOLUCAO) {
            return 'aguardando cumprimento';
        }

        return null;
    }

    /**
     * Garante as três subtarefas do fluxo em cartas abertas.
     */
    public function garantirSubtarefasFluxo(string $cartaId, string $statusCarta): void
    {
        $cartaId = trim($cartaId);
        if ($cartaId === '') {
            return;
        }

        $statusNorm = mb_strtolower(trim($statusCarta), 'UTF-8');
        if (in_array($statusNorm, ['concluída', 'concluida', 'finalizada', 'cancelada'], true)) {
            return;
        }

        $porTipo = [];
        foreach ($this->findByCartaId($cartaId) as $row) {
            $tipo = trim((string) ($row['tipo'] ?? ''));
            if ($tipo !== '') {
                $porTipo[$tipo] = $row;
            }
        }

        // Reconhece o fluxo legado (envio 1, devolução 2). A conclusão do
        // envio criará o novo termo, sem duplicar a ordem 2 antes disso.
        $legacyReturnAtOrderTwo = isset($porTipo[self::TIPO_DEVOLUCAO])
            && (int) ($porTipo[self::TIPO_DEVOLUCAO]['ordem'] ?? 0) === 2
            && !isset($porTipo[self::TIPO_JUNTADA_TERMO_ENVIO]);

        if (!isset($porTipo[self::TIPO_ENVIO])) {
            $this->create(
                $cartaId,
                self::TIPO_ENVIO,
                self::ORDEM_ENVIO,
                self::STATUS_EM_ANDAMENTO,
                null
            );
        }

        if (!isset($porTipo[self::TIPO_JUNTADA_TERMO_ENVIO]) && !$legacyReturnAtOrderTwo) {
            $this->create($cartaId, self::TIPO_JUNTADA_TERMO_ENVIO, self::ORDEM_JUNTADA_TERMO_ENVIO, self::STATUS_PENDENTE, null);
        }

        if (!isset($porTipo[self::TIPO_DEVOLUCAO])) {
            $this->create(
                $cartaId,
                self::TIPO_DEVOLUCAO,
                self::ORDEM_DEVOLUCAO,
                self::STATUS_PENDENTE,
                null
            );
        }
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
        if (!in_array($status, [self::STATUS_PENDENTE, self::STATUS_EM_ANDAMENTO, self::STATUS_CONCLUIDA], true)) {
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
                'SELECT `id`, `carta_expedida_id`, `tipo`, `ordem`, `status`, `dados_especificos`, `created_at`, `updated_at` FROM `%s` WHERE `id` = :id LIMIT 1',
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
        return self::PROXIMA_ORDEM[$ordemAtual] ?? null;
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

        throw new InvalidArgumentException('Ordem de subtarefa inválida.');
    }

    public function getOrdenMaximaPorCarta(string $cartaId): int
    {
        $all = $this->findByCartaId($cartaId);
        $max = 0;
        foreach ($all as $row) {
            $o = (int) ($row['ordem'] ?? 0);
            if ($o > $max) {
                $max = $o;
            }
        }
        return $max;
    }
}
