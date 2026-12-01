<?php
declare(strict_types=1);

require_once __DIR__ . '/../helpers/IdGenerator.php';
require_once __DIR__ . '/../repositories/GestaoExpedicoesCatalogosRepository.php';

final class GestaoExpedicoesCatalogosService
{
    private const TABELA_VERBOS = 'gestao_expedicoes_verbos';
    private const MAX_NOME_VERBO = 80;

    private GestaoExpedicoesCatalogosRepository $repository;

    public function __construct(private PDO $connection)
    {
        $this->repository = new GestaoExpedicoesCatalogosRepository($connection);
    }

    /** @return list<array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}> */
    public function listarVerbos(): array
    {
        return $this->repository->listarVerbos();
    }

    /**
     * Tipos de expedição são as categorias administrativas do catálogo.
     *
     * @return list<array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}>
     */
    public function listarTiposExpedicaoAtivos(): array
    {
        return $this->repository->listarCategoriasAtivas();
    }

    /** @return list<array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}> */
    public function listarTiposTarefaAtivos(): array
    {
        return $this->repository->listarTiposTarefaAtivos();
    }

    /**
     * Retorna somente valores de catálogo selecionáveis. "Outro" é tratado
     * pelo formulário como valor específico, sem persistência nestas tabelas.
     *
     * @return array{
     *   tipos_expedicao:list<array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}>,
     *   tipos_tarefa:list<array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}>,
     *   destinos:list<array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}>,
     *   meios:list<array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}>
     * }
     */
    public function listarCatalogosAtivos(): array
    {
        return [
            'tipos_expedicao' => $this->listarTiposExpedicaoAtivos(),
            'tipos_tarefa' => $this->listarTiposTarefaAtivos(),
            'destinos' => $this->repository->listarDestinosAtivos(),
            'meios' => $this->repository->listarMeiosAtivos(),
        ];
    }

    /** @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed} */
    public function criarVerbo(string $nome): array
    {
        $nome = $this->normalizarNomeVerbo($nome);

        return $this->emTransacao(function () use ($nome): array {
            if ($this->repository->encontrarVerboPorNome($nome) !== null) {
                throw new InvalidArgumentException('Já existe um verbo com este nome.');
            }
            $id = IdGenerator::generateUniquePrefixedId(
                $this->connection,
                self::TABELA_VERBOS,
                'id',
                'EGV'
            );

            try {
                return $this->repository->criarVerbo($id, $nome);
            } catch (PDOException $exception) {
                if ($this->isViolacaoUnicidade($exception)) {
                    throw new InvalidArgumentException('Já existe um verbo com este nome.', 0, $exception);
                }
                throw $exception;
            }
        });
    }

    /** @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed} */
    public function atualizarVerbo(string $id, string $nome, string $atorId): array
    {
        $id = trim($id);
        if (preg_match('/^EGV-[A-Z0-9]{26}$/', $id) !== 1) {
            throw new InvalidArgumentException('Identificador de verbo inválido.');
        }
        $nome = $this->normalizarNomeVerbo($nome);
        $atorId = trim($atorId);
        if ($atorId === '') {
            throw new InvalidArgumentException('Usuário autenticado necessário para alterar o verbo.');
        }

        return $this->emTransacao(function () use ($id, $nome, $atorId): array {
            $anterior = $this->repository->encontrarVerboPorId($id);
            if ($anterior === null) {
                throw new InvalidArgumentException('Verbo não encontrado.');
            }
            $existente = $this->repository->encontrarVerboPorNome($nome);
            if ($existente !== null && (string) $existente['id'] !== $id) {
                throw new InvalidArgumentException('Já existe um verbo com este nome.');
            }
            if ((string) $anterior['nome'] === $nome) {
                return $anterior;
            }

            try {
                $this->repository->atualizarNomeVerbo($id, $nome);
            } catch (PDOException $exception) {
                if ($this->isViolacaoUnicidade($exception)) {
                    throw new InvalidArgumentException('Já existe um verbo com este nome.', 0, $exception);
                }
                throw $exception;
            }
            $atual = $this->repository->encontrarVerboPorId($id)
                ?? throw new RuntimeException('Verbo atualizado não encontrado.');
            $this->repository->registrarHistorico(
                IdGenerator::generateUniquePrefixedId(
                    $this->connection,
                    'gestao_expedicoes_historico',
                    'id',
                    'GEH'
                ),
                $atorId,
                $id,
                'verbo_atualizado',
                json_encode(['nome' => (string) $anterior['nome']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                json_encode(['nome' => (string) $atual['nome']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
            );

            return $atual;
        });
    }

    private function normalizarNomeVerbo(string $nome): string
    {
        $nome = preg_replace('/\s+/u', ' ', trim($nome)) ?? '';
        if ($nome === '' || preg_match('//u', $nome) !== 1) {
            throw new InvalidArgumentException('Informe o nome do verbo.');
        }
        if (mb_strlen($nome, 'UTF-8') > self::MAX_NOME_VERBO) {
            throw new InvalidArgumentException('O nome do verbo deve ter no máximo ' . self::MAX_NOME_VERBO . ' caracteres.');
        }

        return $nome;
    }

    private function isViolacaoUnicidade(PDOException $exception): bool
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());

        return $sqlState === '23000' || str_contains(strtolower($exception->getMessage()), 'unique');
    }

    private function emTransacao(callable $operation): mixed
    {
        $ownsTransaction = !$this->connection->inTransaction();
        $savepoint = $ownsTransaction ? null : 'gestao_expedicoes_catalogos_' . bin2hex(random_bytes(8));
        if ($ownsTransaction) {
            if (!$this->connection->beginTransaction()) {
                throw new RuntimeException('Não foi possível iniciar a transação do catálogo.');
            }
        } else {
            $this->connection->exec('SAVEPOINT ' . $savepoint);
        }

        try {
            $result = $operation();
            if ($ownsTransaction) {
                if (!$this->connection->commit()) {
                    throw new RuntimeException('Não foi possível confirmar a transação do catálogo.');
                }
            } else {
                $this->connection->exec('RELEASE SAVEPOINT ' . $savepoint);
            }

            return $result;
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->connection->inTransaction()) {
                $this->connection->rollBack();
            } elseif (!$ownsTransaction && $this->connection->inTransaction()) {
                $this->connection->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                $this->connection->exec('RELEASE SAVEPOINT ' . $savepoint);
            }
            throw $exception;
        }
    }
}
