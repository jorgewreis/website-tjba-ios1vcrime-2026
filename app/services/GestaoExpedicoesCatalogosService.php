<?php
declare(strict_types=1);

require_once __DIR__ . '/../helpers/IdGenerator.php';
require_once __DIR__ . '/../repositories/GestaoExpedicoesCatalogosRepository.php';
require_once __DIR__ . '/../access/ProfileNormalizer.php';

final class GestaoExpedicoesCatalogosForbidden extends RuntimeException
{
}

final class GestaoExpedicoesCatalogosService
{
    private const TABELA_VERBOS = 'gestao_expedicoes_verbos';
    private const TABELA_TIPOS_TAREFA = 'gestao_expedicoes_tipos_tarefa';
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
    public function listarTiposTarefa(): array
    {
        return $this->repository->listarTiposTarefa();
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
    public function criarVerbo(string $nome, string $atorId, array $effectiveProfiles): array
    {
        $nome = $this->normalizarNomeVerbo($nome);
        $atorId = $this->autorizarMutacao($atorId, $effectiveProfiles);

        return $this->emTransacao(function () use ($nome, $atorId): array {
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
                $verbo = $this->repository->criarVerbo($id, $nome);
                $this->registrarAuditoriaCatalogo(
                    $atorId,
                    $id,
                    'verbo_criado',
                    null,
                    ['nome' => $verbo['nome'], 'ativo' => (int) $verbo['ativo']]
                );

                return $verbo;
            } catch (PDOException $exception) {
                if ($this->isViolacaoUnicidade($exception)) {
                    throw new InvalidArgumentException('Já existe um verbo com este nome.', 0, $exception);
                }
                throw $exception;
            }
        });
    }

    /** @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed} */
    public function atualizarVerbo(string $id, string $nome, string $atorId, array $effectiveProfiles): array
    {
        $id = trim($id);
        if (preg_match('/^EGV-[A-Z0-9]{26}$/', $id) !== 1) {
            throw new InvalidArgumentException('Identificador de verbo inválido.');
        }
        $nome = $this->normalizarNomeVerbo($nome);
        $atorId = $this->autorizarMutacao($atorId, $effectiveProfiles);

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
            $this->registrarAuditoriaCatalogo(
                $atorId,
                $id,
                'verbo_atualizado',
                ['nome' => (string) $anterior['nome']],
                ['nome' => (string) $atual['nome']]
            );

            return $atual;
        });
    }

    /** @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed} */
    public function desativarVerbo(string $id, string $atorId, array $effectiveProfiles): array
    {
        $id = $this->validarIdCatalogo($id, 'EGV', 'verbo');
        $atorId = $this->autorizarMutacao($atorId, $effectiveProfiles);

        return $this->emTransacao(function () use ($id, $atorId): array {
            $anterior = $this->repository->encontrarVerboPorId($id);
            if ($anterior === null) {
                throw new InvalidArgumentException('Verbo não encontrado.');
            }
            if ((int) $anterior['ativo'] === 0) {
                return $anterior;
            }
            $this->repository->desativarVerbo($id);
            $atual = $this->repository->encontrarVerboPorId($id)
                ?? throw new RuntimeException('Verbo desativado não encontrado.');
            $this->registrarAuditoriaCatalogo(
                $atorId,
                $id,
                'verbo_desativado',
                ['ativo' => 1],
                ['ativo' => 0]
            );

            return $atual;
        });
    }

    /** @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed} */
    public function criarTipoTarefa(string $nome, string $atorId, array $effectiveProfiles): array
    {
        $nome = $this->normalizarNomeTipo($nome);
        $atorId = $this->autorizarMutacao($atorId, $effectiveProfiles);

        return $this->emTransacao(function () use ($nome, $atorId): array {
            if ($this->repository->encontrarTipoTarefaPorNome($nome) !== null) {
                throw new InvalidArgumentException('Já existe um tipo com este nome.');
            }
            $id = IdGenerator::generateUniquePrefixedId(
                $this->connection,
                self::TABELA_TIPOS_TAREFA,
                'id',
                'ETP'
            );
            try {
                $tipo = $this->repository->criarTipoTarefa($id, $nome);
                $this->registrarAuditoriaCatalogo(
                    $atorId,
                    $id,
                    'tipo_criado',
                    null,
                    ['nome' => $tipo['nome'], 'ativo' => (int) $tipo['ativo']]
                );

                return $tipo;
            } catch (PDOException $exception) {
                if ($this->isViolacaoUnicidade($exception)) {
                    throw new InvalidArgumentException('Já existe um tipo com este nome.', 0, $exception);
                }
                throw $exception;
            }
        });
    }

    /** @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed} */
    public function atualizarTipoTarefa(string $id, string $nome, string $atorId, array $effectiveProfiles): array
    {
        $id = $this->validarIdCatalogo($id, 'ETP', 'tipo');
        $nome = $this->normalizarNomeTipo($nome);
        $atorId = $this->autorizarMutacao($atorId, $effectiveProfiles);

        return $this->emTransacao(function () use ($id, $nome, $atorId): array {
            $anterior = $this->repository->encontrarTipoTarefaPorId($id);
            if ($anterior === null) {
                throw new InvalidArgumentException('Tipo não encontrado.');
            }
            $existente = $this->repository->encontrarTipoTarefaPorNome($nome);
            if ($existente !== null && (string) $existente['id'] !== $id) {
                throw new InvalidArgumentException('Já existe um tipo com este nome.');
            }
            if ((string) $anterior['nome'] === $nome) {
                return $anterior;
            }
            try {
                $this->repository->atualizarNomeTipoTarefa($id, $nome);
            } catch (PDOException $exception) {
                if ($this->isViolacaoUnicidade($exception)) {
                    throw new InvalidArgumentException('Já existe um tipo com este nome.', 0, $exception);
                }
                throw $exception;
            }
            $atual = $this->repository->encontrarTipoTarefaPorId($id)
                ?? throw new RuntimeException('Tipo atualizado não encontrado.');
            $this->registrarAuditoriaCatalogo(
                $atorId,
                $id,
                'tipo_atualizado',
                ['nome' => (string) $anterior['nome']],
                ['nome' => (string) $atual['nome']]
            );

            return $atual;
        });
    }

    /** @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed} */
    public function desativarTipoTarefa(string $id, string $atorId, array $effectiveProfiles): array
    {
        $id = $this->validarIdCatalogo($id, 'ETP', 'tipo');
        $atorId = $this->autorizarMutacao($atorId, $effectiveProfiles);

        return $this->emTransacao(function () use ($id, $atorId): array {
            $anterior = $this->repository->encontrarTipoTarefaPorId($id);
            if ($anterior === null) {
                throw new InvalidArgumentException('Tipo não encontrado.');
            }
            if ((int) $anterior['ativo'] === 0) {
                return $anterior;
            }
            $this->repository->desativarTipoTarefa($id);
            $atual = $this->repository->encontrarTipoTarefaPorId($id)
                ?? throw new RuntimeException('Tipo desativado não encontrado.');
            $this->registrarAuditoriaCatalogo(
                $atorId,
                $id,
                'tipo_desativado',
                ['ativo' => 1],
                ['ativo' => 0]
            );

            return $atual;
        });
    }

    private function normalizarNomeVerbo(string $nome): string
    {
        return $this->normalizarNome($nome, self::MAX_NOME_VERBO, 'verbo');
    }

    private function normalizarNomeTipo(string $nome): string
    {
        return $this->normalizarNome($nome, 160, 'tipo');
    }

    private function normalizarNome(string $nome, int $limite, string $entidade): string
    {
        $nome = preg_replace('/\s+/u', ' ', trim($nome)) ?? '';
        if ($nome === '' || preg_match('//u', $nome) !== 1) {
            throw new InvalidArgumentException('Informe o nome do ' . $entidade . '.');
        }
        if (mb_strlen($nome, 'UTF-8') > $limite) {
            throw new InvalidArgumentException('O nome do ' . $entidade . ' deve ter no máximo ' . $limite . ' caracteres.');
        }

        return $nome;
    }

    /** @param list<string> $effectiveProfiles */
    private function autorizarMutacao(string $atorId, array $effectiveProfiles): string
    {
        $atorId = trim($atorId);
        if ($atorId === '') {
            throw new InvalidArgumentException('Usuário autenticado necessário para alterar o catálogo.');
        }
        if (!ProfileNormalizer::isElevated(ProfileNormalizer::normalize($effectiveProfiles))) {
            throw new GestaoExpedicoesCatalogosForbidden('Acesso negado: somente ADMIN ou CHEFIA pode alterar catálogos.');
        }

        return $atorId;
    }

    private function validarIdCatalogo(string $id, string $prefixo, string $entidade): string
    {
        $id = trim($id);
        if (preg_match('/^' . preg_quote($prefixo, '/') . '-[A-Z0-9]{26}$/', $id) !== 1) {
            throw new InvalidArgumentException('Identificador de ' . $entidade . ' inválido.');
        }

        return $id;
    }

    /** @param array<string, scalar>|null $camposAnteriores @param array<string, scalar>|null $camposNovos */
    private function registrarAuditoriaCatalogo(
        string $atorId,
        string $entidadeId,
        string $evento,
        ?array $camposAnteriores,
        ?array $camposNovos
    ): void {
        $this->repository->registrarHistorico(
            IdGenerator::generateUniquePrefixedId(
                $this->connection,
                'gestao_expedicoes_historico',
                'id',
                'GEH'
            ),
            $atorId,
            $entidadeId,
            $evento,
            $camposAnteriores === null ? null : json_encode($camposAnteriores, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            $camposNovos === null ? null : json_encode($camposNovos, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
        );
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
