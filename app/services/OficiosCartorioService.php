<?php
declare(strict_types=1);

require_once __DIR__ . '/../repositories/OficiosCartorioRepository.php';
require_once __DIR__ . '/../repositories/OficiosCartorioSubtarefasRepository.php';
require_once __DIR__ . '/../repositories/OficiosCartorioAlocadosRepository.php';
require_once __DIR__ . '/../repositories/AlocacoesRegrasRepository.php';
require_once __DIR__ . '/../repositories/ProcessosRepository.php';
require_once __DIR__ . '/../repositories/ClassesRepository.php';
require_once __DIR__ . '/../helpers/IdGenerator.php';
require_once __DIR__ . '/../helpers/TextFormatter.php';
require_once __DIR__ . '/../helpers/CnjValidator.php';
require_once __DIR__ . '/../helpers/AlocacaoTarefasPerfisHelper.php';

final class OficiosCartorioService
{
    private PDO $connection;
    private OficiosCartorioRepository $repository;
    private OficiosCartorioSubtarefasRepository $subtarefasRepository;
    private OficiosCartorioAlocadosRepository $alocadosRepository;
    private AlocacoesRegrasRepository $alocacoesRegrasRepository;
    private ProcessosRepository $processosRepository;
    private ClassesRepository $classesRepository;

    private const MEIOS_VALIDOS = ['email', 'malote_digital', 'pessoalmente'];
    private const REGRA_ALOCAR_OFICIOS = 'ALLOCATE-CARTORIOOFICIOS';

    /** Valores do optgroup "Administrativos" em cartorio-oficios-list (processo opcional). */
    private const TIPOS_OFICIO_ADMINISTRATIVOS = [
        'Ofício Solicitando Férias',
        'Ofício Solicitando Licença Prêmio',
        'Ofício Solicitando Reembolso',
        'Ofício Solicitando Afastamento',
        'Ofício Diversos',
    ];

    /** Exibido em `numero_processo` quando não há vínculo com processo judicial. */
    private const NUMERO_PROCESSO_SEM_VINCULO = '—';

    /** Ordem de exibição dos tipos de alocação. */
    private const TIPO_ORDER = ['rule' => 0, 'all' => 1, 'specific' => 2];

    public function __construct(PDO $connection)
    {
        $this->connection = $connection;
        $this->repository = new OficiosCartorioRepository($connection);
        $this->subtarefasRepository = new OficiosCartorioSubtarefasRepository($connection);
        $this->alocadosRepository = new OficiosCartorioAlocadosRepository($connection);
        $this->alocacoesRegrasRepository = new AlocacoesRegrasRepository($connection);
        $this->processosRepository = new ProcessosRepository($connection);
        $this->classesRepository = new ClassesRepository($connection);
    }

    private function normalizeTipoAlocado(string $tipo): string
    {
        return in_array($tipo, ['rule', 'all', 'specific'], true) ? $tipo : 'specific';
    }

    public function removeAlocado(string $alocadoId, string $requestUserId, bool $isGestao): bool
    {
        $alocadoId     = trim($alocadoId);
        $requestUserId = trim($requestUserId);
        if ($alocadoId === '' || $requestUserId === '') {
            return false;
        }
        return $this->alocadosRepository->deleteByIdForActor($alocadoId, $requestUserId, $isGestao);
    }

    public function listOficios(array $filters, int $limit, int $offset): array
    {
        $rows = $this->repository->fetchList($filters, $limit, $offset);
        foreach ($rows as $i => $row) {
            $id = (string) ($row['IdOficio'] ?? '');
            if ($id !== '') {
                $allSt = $this->subtarefasRepository->findByOficioId($id);
                $rows[$i]['SubtarefasAll'] = $allSt;
                $rows[$i]['Subtarefas'] = $this->filterSubtarefasAbertas($allSt);
                $alocadosRaw = $this->alocadosRepository->findByOficioId($id);
                $alocados = [];
                $max = 5;
                foreach (array_slice($alocadosRaw, 0, $max) as $a) {
                    $tipo = $this->normalizeTipoAlocado((string) ($a['tipo'] ?? ''));
                    $alocados[] = [
                        'alocado_id'    => $a['id'] ?? '',
                        'iniciais'      => $a['iniciais'] ?? '—',
                        'nome_completo' => $a['nome_completo'] ?? '',
                        'usuario_id'    => $a['usuario_id'] ?? '',
                        'tipo'          => $tipo,
                    ];
                }
                usort($alocados, static function (array $a, array $b): int {
                    return (self::TIPO_ORDER[$a['tipo']] ?? 9) <=> (self::TIPO_ORDER[$b['tipo']] ?? 9);
                });
                $rows[$i]['Alocados'] = $alocados;
            } else {
                $rows[$i]['Subtarefas'] = [];
                $rows[$i]['SubtarefasAll'] = [];
                $rows[$i]['Alocados'] = [];
            }
        }
        return [
            'rows' => $rows,
            'total' => $this->repository->count($filters),
        ];
    }

    public function getStatusCounts(array $filters): array
    {
        return $this->repository->countByStatus($filters);
    }

    /**
     * @return list<int>
     */
    public function listAnosComOficios(): array
    {
        return $this->repository->fetchDistinctAnos();
    }

    public function find(string $id): ?array
    {
        return $this->repository->findById($id);
    }

    public function create(array $payload): string
    {
        return $this->createWithNumber($payload)['id'];
    }

    /** @return array{id: string, numero_oficio: string} */
    public function createWithNumber(array $payload): array
    {
        $tipoOficioRaw = trim((string) ($payload['tipo_oficio'] ?? ''));
        if ($tipoOficioRaw === '') {
            throw new InvalidArgumentException('O tipo de ofício é obrigatório.');
        }
        $esAdministrativo = $this->isTipoOficioAdministrativo($tipoOficioRaw);

        $numeroProcesso = trim((string) ($payload['numero_processo'] ?? $payload['processo'] ?? ''));
        if (!$esAdministrativo && $numeroProcesso === '') {
            throw new InvalidArgumentException('O número do processo é obrigatório.');
        }

        $this->connection->beginTransaction();
        try {
            $processoOrigemId = null;
            $numeroFormatado = self::NUMERO_PROCESSO_SEM_VINCULO;
            $classeId = null;

            if ($numeroProcesso !== '') {
                $digits = preg_replace('/\D+/', '', $numeroProcesso);
                if (strlen($digits) !== 20) {
                    throw new InvalidArgumentException('Número do processo deve ter 20 dígitos (formato CNJ).');
                }
                if (!CnjValidator::isValid($digits)) {
                    throw new InvalidArgumentException('Número do processo inválido. Verifique o dígito verificador.');
                }
                $numeroFormatado = $this->formatarCNJ($digits);

                $classeCodigo = trim((string) ($payload['classe_codigo'] ?? ''));
                $classeDescricao = trim((string) ($payload['classe_descricao'] ?? $payload['classe'] ?? ''));
                if ($classeCodigo !== '') {
                    $classeNome = $classeDescricao !== '' ? TextFormatter::formatProperName($classeDescricao, 200) : $classeCodigo;
                    $classeId = $this->classesRepository->ensureClass($classeCodigo, $classeNome);
                }
                $processoOrigemId = $this->processosRepository->ensureProcess($numeroFormatado, $classeId, null, null);
            }

            $tipoOficio = TextFormatter::formatProperName($tipoOficioRaw, 255);

            $forma = trim((string) ($payload['forma_cumprimento'] ?? ''));
            if (!in_array($forma, ['ccm', 'cartorio'], true)) {
                throw new InvalidArgumentException('Informe a forma de cumprimento (CCM ou pelo Cartório).');
            }

            $meioEnvio = null;
            if ($forma === 'cartorio') {
                $meioEnvio = trim((string) ($payload['meio_envio'] ?? ''));
                if (!in_array($meioEnvio, self::MEIOS_VALIDOS, true)) {
                    throw new InvalidArgumentException('Selecione o meio de envio (e-mail, malote digital ou pessoalmente).');
                }
            }

            $ano = (int) date('Y');
            if (isset($payload['ano']) && is_numeric($payload['ano'])) {
                $ano = (int) $payload['ano'];
            }
            if ($ano < 2000 || $ano > 2100) {
                throw new InvalidArgumentException('Ano inválido.');
            }

            $criadoPor = trim((string) ($payload['criado_por'] ?? ''));
            $criadoPor = $criadoPor !== '' ? $criadoPor : null;

            $seq = $this->repository->nextSequencialForYear($ano);
            $id = IdGenerator::generateUniquePrefixedId(
                $this->connection,
                $this->repository->getTableName(),
                'id',
                'OFC',
                30
            );

            if ($forma === 'ccm') {
                $this->repository->insert([
                    'id' => $id,
                    'processo_id' => $processoOrigemId,
                    'numero_processo' => $numeroFormatado,
                    'ano' => $ano,
                    'numero_sequencial' => $seq,
                    'tipo_oficio' => $tipoOficio,
                    'forma_cumprimento' => 'ccm',
                    'meio_envio' => null,
                    'status' => 'finalizada',
                    'criado_por' => $criadoPor,
                    'atualizado_por' => $criadoPor,
                ]);
            } else {
                $this->repository->insert([
                    'id' => $id,
                    'processo_id' => $processoOrigemId,
                    'numero_processo' => $numeroFormatado,
                    'ano' => $ano,
                    'numero_sequencial' => $seq,
                    'tipo_oficio' => $tipoOficio,
                    'forma_cumprimento' => 'cartorio',
                    'meio_envio' => $meioEnvio,
                    'status' => 'pendente',
                    'criado_por' => $criadoPor,
                    'atualizado_por' => $criadoPor,
                ]);
                $this->subtarefasRepository->create($id, OficiosCartorioSubtarefasRepository::TIPO_ENVIAR, 1, 'em_andamento');
                $this->subtarefasRepository->create($id, OficiosCartorioSubtarefasRepository::TIPO_JUNTAR, 2, 'pendente');
            }

            // Ofícios: só alocação por regra (Cartório) e autoalocação do cadastrante quando aplicável; sem alocação direcionada por payload.
            // Perfis de chefia (CHEFIA, DIRETORA, MAGISTRADA) não são autoalocados (regra nem cadastro).
            if ($forma === 'cartorio') {
                $regra = $this->alocacoesRegrasRepository->findByRegra(self::REGRA_ALOCAR_OFICIOS);
                if ($regra !== null) {
                    $usuarioIdRegra = trim((string) ($regra['usuario_id'] ?? ''));
                    if ($usuarioIdRegra !== '' && $usuarioIdRegra !== $criadoPor
                        && !AlocacaoTarefasPerfisHelper::usuarioComPerfilChefiaSemAutoalocacao($usuarioIdRegra)) {
                        $this->alocadosRepository->addAlocado($id, $usuarioIdRegra, OficiosCartorioAlocadosRepository::TIPO_RULE);
                    }
                }
            }
            if ($criadoPor !== null && $criadoPor !== ''
                && !AlocacaoTarefasPerfisHelper::usuarioComPerfilChefiaSemAutoalocacao($criadoPor)) {
                $this->alocadosRepository->addAlocado($id, $criadoPor, OficiosCartorioAlocadosRepository::TIPO_SPECIFIC);
            }

            $this->connection->commit();
            return ['id' => $id, 'numero_oficio' => $seq . '/' . $ano];
        } catch (\Throwable $e) {
            $this->connection->rollBack();
            throw $e;
        }
    }

    public function concluirSubtarefa(string $subtarefaId, ?string $atualizadoPor = null): array
    {
        $st = $this->subtarefasRepository->findById($subtarefaId);
        if ($st === null) {
            throw new InvalidArgumentException('Subtarefa não encontrada.');
        }
        $oficioId = trim((string) ($st['oficio_cartorio_id'] ?? ''));
        if ($oficioId === '') {
            throw new InvalidArgumentException('Ofício não identificado.');
        }

        // Lock the parent row first so completions of either child serialize per oficio.
        // Re-read all state only after acquiring this lock; this prevents a concurrent
        // order-1 completion from racing an order-2 finalization.
        $ownsTransaction = !$this->connection->inTransaction();
        $savepoint = 'rei90_concluir_subtarefa';
        if ($ownsTransaction) {
            $this->connection->beginTransaction();
        } else {
            $this->connection->exec('SAVEPOINT ' . $savepoint);
        }
        try {
            $lock = $this->connection->prepare('SELECT `id` FROM `oficios_cartorio` WHERE `id` = :id FOR UPDATE');
            $lock->bindValue(':id', $oficioId);
            $lock->execute();
            if ($lock->fetchColumn() === false) {
                throw new InvalidArgumentException('Ofício não encontrado.');
            }

            $readTask = $this->connection->prepare(
                'SELECT * FROM `oficios_cartorio_subtarefas` WHERE `id` = :id LIMIT 1 FOR UPDATE'
            );
            $readTask->bindValue(':id', $subtarefaId);
            $readTask->execute();
            $st = $readTask->fetch(PDO::FETCH_ASSOC);
            if ($st === false) {
                $st = null;
            }
            if ($st === null || trim((string) ($st['oficio_cartorio_id'] ?? '')) !== $oficioId) {
                throw new InvalidArgumentException('Subtarefa não encontrada.');
            }
            $oficio = $this->repository->findById($oficioId);
            if ($oficio === null) {
                throw new InvalidArgumentException('Ofício não encontrado.');
            }
            if (($oficio['status'] ?? '') === 'cancelada') {
                throw new InvalidArgumentException('Ofício cancelado.');
            }
            if (($oficio['status'] ?? '') === 'finalizada') {
                throw new InvalidArgumentException('Ofício já finalizado.');
            }
            $ordem = (int) ($st['ordem'] ?? 0);
            if (!in_array($ordem, [1, 2], true)) {
                throw new InvalidArgumentException('Ordem de subtarefa inválida.');
            }
            if ((string) ($st['status'] ?? '') === 'concluida') {
                throw new InvalidArgumentException('Esta subtarefa já foi concluída.');
            }
            if ($ordem === 2) {
                $s1 = $this->subtarefasRepository->findByOficioIdEOrdem($oficioId, 1);
                if ($s1 === null || (string) ($s1['status'] ?? '') !== 'concluida') {
                    throw new InvalidArgumentException('Conclua a subtarefa anterior antes desta.');
                }
            }

            $this->subtarefasRepository->marcarConcluida($subtarefaId);
            if ($ordem === 1) {
                $s2 = $this->subtarefasRepository->findByOficioIdEOrdem($oficioId, 2);
                if ($s2 !== null) {
                    $this->subtarefasRepository->atualizarStatus((string) $s2['id'], 'em_andamento');
                    $this->applyRuleAllocation('ALLOCATE-CARTORIOOFICIOS-JUNTADA', $oficioId);
                }
                $result = ['tarefa_principal_concluida' => false];
            } else {
                $this->repository->updateStatus($oficioId, 'finalizada', $atualizadoPor);
                $result = ['tarefa_principal_concluida' => true];
            }
            if ($ownsTransaction) {
                $this->connection->commit();
            } else {
                $this->connection->exec('RELEASE SAVEPOINT ' . $savepoint);
            }
            return $result;
        } catch (\Throwable $e) {
            if ($this->connection->inTransaction()) {
                if ($ownsTransaction) {
                    $this->connection->rollBack();
                } else {
                    $this->connection->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                    $this->connection->exec('RELEASE SAVEPOINT ' . $savepoint);
                }
            }
            throw $e;
        }
    }

    public function cancel(string $id, ?string $atualizadoPor = null): bool
    {
        $id = trim($id);
        if ($id === '') {
            throw new InvalidArgumentException('Identificador obrigatório.');
        }
        return $this->executarAtomico(function () use ($id, $atualizadoPor): bool {
            $row = $this->repository->findByIdForUpdate($id);
            if ($row === null) {
                throw new InvalidArgumentException('Ofício não encontrado.');
            }
            if (($row['status'] ?? '') === 'cancelada') {
                return true;
            }

            require_once __DIR__ . '/../helpers/OficioRegistroMetadataHelper.php';
            if (!OficioRegistroMetadataHelper::podeCancelarCartorio([
                'Status' => (string) ($row['status'] ?? ''),
            ])) {
                throw new InvalidArgumentException(
                    'Não é possível cancelar este ofício. Ofícios finalizados ou já cancelados não podem ser cancelados.'
                );
            }

            $this->subtarefasRepository->deleteByOficioId($id);
            if (!$this->repository->updateStatus($id, 'cancelada', $atualizadoPor)) {
                throw new RuntimeException('Falha ao cancelar o ofício bloqueado.');
            }
            return true;
        });
    }

    /**
     * Exclusão física apenas se for o último número sequencial do ano.
     */
    public function delete(string $id): array
    {
        $id = trim($id);
        if ($id === '') {
            throw new InvalidArgumentException('Identificador obrigatório.');
        }
        return $this->executarAtomico(function () use ($id): array {
            $row = $this->repository->findByIdForUpdate($id);
            if ($row === null) {
                throw new InvalidArgumentException('Ofício não encontrado.');
            }
            $ano = (int) ($row['ano'] ?? 0);
            $seq = (int) ($row['numero_sequencial'] ?? 0);
            $max = $this->repository->getMaxSequencialForYearForUpdate($ano);
            if ($seq !== $max || $max === 0) {
                throw new InvalidArgumentException('Só é possível excluir o último ofício criado no ano (maior número sequencial).');
            }

            $this->subtarefasRepository->deleteByOficioId($id);
            $this->alocadosRepository->deleteByOficioId($id);
            if (!$this->repository->delete($id)) {
                throw new RuntimeException('Falha ao excluir o ofício bloqueado.');
            }
            return [
                'deleted' => true,
                'message' => 'Ofício excluído com sucesso.',
            ];
        });
    }

    /** Executa a alteração em transação própria ou em savepoint sem encerrar a externa. */
    private function executarAtomico(callable $operacao): mixed
    {
        $propria = !$this->connection->inTransaction();
        $savepoint = $propria ? null : 'oficio_' . bin2hex(random_bytes(8));

        if ($propria) {
            $this->connection->beginTransaction();
        } else {
            $this->connection->exec('SAVEPOINT ' . $savepoint);
        }

        try {
            $resultado = $operacao();
            if ($propria) {
                $this->connection->commit();
            } else {
                $this->connection->exec('RELEASE SAVEPOINT ' . $savepoint);
            }
            return $resultado;
        } catch (Throwable $exception) {
            if ($this->connection->inTransaction()) {
                if ($propria) {
                    $this->connection->rollBack();
                } else {
                    $this->connection->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                    $this->connection->exec('RELEASE SAVEPOINT ' . $savepoint);
                }
            }
            throw $exception;
        }
    }

    private function isTipoOficioAdministrativo(string $tipoOficioRaw): bool
    {
        return in_array($tipoOficioRaw, self::TIPOS_OFICIO_ADMINISTRATIVOS, true);
    }

    private function formatarCNJ(string $digits): string
    {
        if (strlen($digits) !== 20) {
            return $digits;
        }
        return sprintf(
            '%s-%s.%s.%s.%s.%s',
            substr($digits, 0, 7),
            substr($digits, 7, 2),
            substr($digits, 9, 4),
            substr($digits, 13, 1),
            substr($digits, 14, 2),
            substr($digits, 16, 4)
        );
    }

    /** @param list<array<string,mixed>> $all */
    private function filterSubtarefasAbertas(array $all): array
    {
        $primeiraPendente = null;
        foreach ($all as $s) {
            $st = (string) ($s['status'] ?? '');
            if ($st === 'em_andamento') {
                return [$s];
            }
            if ($st === 'pendente' && $primeiraPendente === null) {
                $primeiraPendente = $s;
            }
        }

        if ($primeiraPendente !== null) {
            return [$primeiraPendente];
        }

        return [];
    }
    private function applyRuleAllocation(string $ruleCode, string $oficioId): void
    {
        require_once __DIR__ . '/CartorioAlocacaoRegrasService.php';
        (new CartorioAlocacaoRegrasService($this->connection))->assignToTask($ruleCode, function (string $userId) use ($oficioId): void {
            $this->alocadosRepository->deleteRuleAlocadosByParentId($oficioId);
            $this->alocadosRepository->addAlocado($oficioId, $userId, OficiosCartorioAlocadosRepository::TIPO_RULE);
        });
    }
}
