<?php
declare(strict_types=1);

require_once __DIR__ . '/../repositories/OficiosCartorioRepository.php';
require_once __DIR__ . '/../repositories/OficiosCartorioSubtarefasRepository.php';
require_once __DIR__ . '/../repositories/OficiosCartorioAlocadosRepository.php';
require_once __DIR__ . '/../repositories/AlocacoesRegrasRepository.php';
require_once __DIR__ . '/../repositories/OficiosCartorioFluxosRepository.php';
require_once __DIR__ . '/../repositories/ProcessosRepository.php';
require_once __DIR__ . '/../repositories/ClassesRepository.php';
require_once __DIR__ . '/../helpers/IdGenerator.php';
require_once __DIR__ . '/../helpers/TextFormatter.php';
require_once __DIR__ . '/../helpers/CnjValidator.php';
require_once __DIR__ . '/../helpers/AlocacaoTarefasPerfisHelper.php';
require_once __DIR__ . '/../helpers/OficiosCartorioTipos.php';
require_once __DIR__ . '/../helpers/TaskMovementEventRecorder.php';

final class OficiosCartorioService
{
    private PDO $connection;
    private OficiosCartorioRepository $repository;
    private OficiosCartorioSubtarefasRepository $subtarefasRepository;
    private OficiosCartorioAlocadosRepository $alocadosRepository;
    private AlocacoesRegrasRepository $alocacoesRegrasRepository;
    private OficiosCartorioFluxosRepository $fluxosRepository;
    private ProcessosRepository $processosRepository;
    private ClassesRepository $classesRepository;
    private TaskMovementEventRecorder $movementEvents;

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
        $this->fluxosRepository = new OficiosCartorioFluxosRepository($connection);
        $this->processosRepository = new ProcessosRepository($connection);
        $this->classesRepository = new ClassesRepository($connection);
        $this->movementEvents = new TaskMovementEventRecorder();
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
        if ($this->connection->inTransaction()) throw new LogicException('Alteração de responsável exige transação própria.');
        $this->connection->beginTransaction();
        try {
            $read = $this->connection->prepare('SELECT a.`oficio_id`,a.`usuario_id`,a.`tipo`,o.`processo_id`,o.`criado_por` FROM `cartorio_oficios_alocados` a JOIN `oficios_cartorio` o ON o.`id`=a.`oficio_id` WHERE a.`id`=:id LIMIT 1 FOR UPDATE');
            $read->execute([':id' => $alocadoId]);
            $row = $read->fetch(PDO::FETCH_ASSOC);
            if (!$row) { $this->connection->commit(); return false; }
            $oficioId = trim((string) ($row['oficio_id'] ?? ''));
            $allocationType = trim((string) ($row['tipo'] ?? ''));
            $allocationSource = match ($allocationType) {
                OficiosCartorioAlocadosRepository::TIPO_RULE => 'rule',
                OficiosCartorioAlocadosRepository::TIPO_ALL => 'automatic',
                default => trim((string) ($row['usuario_id'] ?? '')) !== ''
                    && trim((string) ($row['usuario_id'] ?? '')) === trim((string) ($row['criado_por'] ?? '')) ? 'automatic' : 'manual',
            };
            $allocationRule = null;
            if ($allocationSource === 'rule') {
                $stages = $this->subtarefasRepository->findByOficioId($oficioId);
                $activeType = '';
                foreach ($stages as $stage) if (trim((string) ($stage['status'] ?? '')) === 'em_andamento') { $activeType = trim((string) ($stage['tipo'] ?? '')); break; }
                $allocationRule = $activeType === OficiosCartorioSubtarefasRepository::TIPO_JUNTAR
                    ? 'ALLOCATE-CARTORIOOFICIOS-JUNTADA' : self::REGRA_ALOCAR_OFICIOS;
            }
            if (!$this->alocadosRepository->deleteByIdForActor($alocadoId, $requestUserId, $isGestao)) { $this->connection->commit(); return false; }
            $remaining = $this->responsibleUserId($oficioId);
            $this->recordTaskMovement($oficioId, null, 'assigned', 'alocacao', 'assigned', $remaining !== null ? 'assigned' : 'unassigned', $requestUserId, $remaining, isset($row['processo_id']) ? (string) $row['processo_id'] : null, 'unassign:' . $alocadoId, $allocationSource, $allocationRule, trim((string) ($row['usuario_id'] ?? '')) ?: null);
            $this->connection->commit();
            return true;
        } catch (Throwable $exception) {
            if ($this->connection->inTransaction()) $this->connection->rollBack();
            throw $exception;
        }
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

    public function create(array $payload, ?string $actorId = null): string
    {
        $actorId = trim((string) ($actorId ?? $payload['criado_por'] ?? ''));
        if ($actorId === '') throw new InvalidArgumentException('Usuário autenticado necessário para cadastrar o ofício.');
        $payload['criado_por'] = $actorId;
        return $this->createWithNumber($payload)['id'];
    }

    /** @return array{id: string, numero_oficio: string} */
    public function createWithNumber(array $payload): array
    {
        $actorId = trim((string) ($payload['criado_por'] ?? ''));
        if ($actorId === '') throw new InvalidArgumentException('Usuário autenticado necessário para cadastrar o ofício.');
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
            $regra = null;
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

            $this->recordTaskMovement($id, null, 'created', 'cadastro', null, $forma === 'ccm' ? 'finalizada' : 'pendente', $actorId, $this->responsibleUserId($id), $processoOrigemId);
            if ($forma === 'ccm') {
                $this->recordTaskMovement($id, null, 'stage_started', 'emissao', null, 'em_andamento', $actorId, $this->responsibleUserId($id), $processoOrigemId);
                $this->recordTaskMovement($id, null, 'stage_completed', 'emissao', 'em_andamento', 'finalizada', $actorId, $this->responsibleUserId($id), $processoOrigemId);
            }
            $responsavelId = $this->responsibleUserId($id);
            foreach ($this->alocadosRepository->findByOficioId($id) as $allocation) {
                $assignedUserId = trim((string) ($allocation['usuario_id'] ?? ''));
                $allocationType = trim((string) ($allocation['tipo'] ?? ''));
                if ($assignedUserId === '') continue;
                $allocationSource = match ($allocationType) {
                    OficiosCartorioAlocadosRepository::TIPO_RULE => 'rule',
                    default => $assignedUserId === $actorId ? 'automatic' : 'manual',
                };
                $allocationRule = $allocationSource === 'rule' ? self::REGRA_ALOCAR_OFICIOS : null;
                $this->recordTaskMovement($id, null, 'assigned', 'alocacao', null, 'assigned', $actorId, $assignedUserId, $processoOrigemId, 'create-alloc:' . $assignedUserId . ':' . $allocationType, $allocationSource, $allocationRule);
            }
            if ($forma === 'cartorio') {
                $firstStage = $this->subtarefasRepository->findByOficioIdEOrdem($id, 1);
                if ($firstStage !== null) $this->recordTaskMovement($id, (string) ($firstStage['id'] ?? ''), 'stage_started', (string) ($firstStage['tipo'] ?? 'envio'), null, (string) ($firstStage['status'] ?? 'em_andamento'), $actorId, $responsavelId, $processoOrigemId);
            }

            $this->connection->commit();
            return ['id' => $id, 'numero_oficio' => $seq . '/' . $ano];
        } catch (\Throwable $e) {
            $this->connection->rollBack();
            throw $e;
        }
    }

    /** Criação da tela paralela: CCM é padrão; somente tipos configurados passam pelo Cartório. */
    public function createForConfiguredType(array $payload): array
    {
        $tipo = trim((string) ($payload['tipo_oficio'] ?? ''));
        if (!in_array($tipo, OficiosCartorioTipos::lista(), true)) {
            throw new InvalidArgumentException('Selecione um tipo de ofício válido.');
        }
        $payload['forma_cumprimento'] = $this->fluxosRepository->fluxoPara($tipo);
        if ($payload['forma_cumprimento'] !== 'cartorio') {
            $payload['meio_envio'] = null;
        }
        return $this->createWithNumber($payload);
    }

    /** Atualização restrita a ofícios pendentes, antes da conclusão de qualquer etapa. */
    public function updatePendingForConfiguredType(string $id, array $payload, ?string $actorId): void
    {
        $id = trim($id);
        $tipoRaw = trim((string) ($payload['tipo_oficio'] ?? ''));
        $numeroProcesso = trim((string) ($payload['numero_processo'] ?? ''));
        $meioEnvio = trim((string) ($payload['meio_envio'] ?? ''));
        if ($id === '' || !in_array($tipoRaw, OficiosCartorioTipos::lista(), true)) {
            throw new InvalidArgumentException('Ofício ou tipo de ofício inválido.');
        }
        $this->executarAtomico(function () use ($id, $tipoRaw, $numeroProcesso, $meioEnvio, $actorId): void {
            $oficio = $this->repository->findByIdForUpdate($id);
            if ($oficio === null) {
                throw new InvalidArgumentException('Ofício não encontrado.');
            }
            $tarefasExistentes = $this->subtarefasRepository->findByOficioId($id);
            $ccmSemEtapas = ($oficio['status'] ?? '') === 'finalizada'
                && ($oficio['forma_cumprimento'] ?? '') === 'ccm'
                && $tarefasExistentes === [];
            if (($oficio['status'] ?? '') !== 'pendente' && !$ccmSemEtapas) {
                throw new InvalidArgumentException('Somente ofícios sem etapas concluídas podem ser editados.');
            }
            foreach ($tarefasExistentes as $task) {
                if (($task['status'] ?? '') === 'concluida') {
                    throw new InvalidArgumentException('O ofício não pode ser alterado após a conclusão de uma etapa.');
                }
            }

            // A configuração define novos fluxos; editar um registro antigo sem trocar o tipo
            // conserva sua forma já persistida para manter compatibilidade entre as duas telas.
            $mesmoTipo = trim((string) ($oficio['tipo_oficio'] ?? '')) === $tipoRaw;
            $forma = $mesmoTipo
                ? (string) ($oficio['forma_cumprimento'] ?? 'ccm')
                : $this->fluxosRepository->fluxoPara($tipoRaw);
            $fluxoMudou = $forma !== (string) ($oficio['forma_cumprimento'] ?? 'ccm');
            $meioEnvio = $meioEnvio !== '' ? $meioEnvio : (string) ($oficio['meio_envio'] ?? '');
            if ($forma === 'cartorio' && !in_array($meioEnvio, self::MEIOS_VALIDOS, true)) {
                throw new InvalidArgumentException('Selecione o meio de envio do ofício.');
            }
            if ($forma !== 'cartorio') {
                $meioEnvio = '';
            }
            $administrativo = in_array($tipoRaw, self::TIPOS_OFICIO_ADMINISTRATIVOS, true);
            if (!$administrativo && $numeroProcesso === '') {
                throw new InvalidArgumentException('O número do processo é obrigatório para este tipo de ofício.');
            }

            $processoId = null;
            $numeroFormatado = self::NUMERO_PROCESSO_SEM_VINCULO;
            if ($numeroProcesso !== '') {
                if (!CnjValidator::isFormatted($numeroProcesso) || !CnjValidator::isValid($numeroProcesso)) {
                    throw new InvalidArgumentException('Número do processo inválido. Informe um CNJ completo.');
                }
                $digits = preg_replace('/\D+/', '', $numeroProcesso) ?? '';
                $numeroFormatado = $this->formatarCNJ($digits);
                $processoId = $this->processosRepository->ensureProcess($numeroFormatado, null, null, null);
            } elseif (!in_array($tipoRaw, self::TIPOS_OFICIO_ADMINISTRATIVOS, true)) {
                throw new InvalidArgumentException('O número do processo é obrigatório para este tipo de ofício.');
            }

            $novoStatus = $forma === 'cartorio' ? 'pendente' : 'finalizada';
            $this->repository->updateEditableFields($id, [
                'processo_id' => $processoId,
                'numero_processo' => $numeroFormatado,
                'tipo_oficio' => TextFormatter::formatProperName($tipoRaw, 255),
                'forma_cumprimento' => $forma,
                'meio_envio' => $forma === 'cartorio' ? $meioEnvio : null,
                'status' => $novoStatus,
                'atualizado_por' => $actorId,
            ]);

            if ($fluxoMudou) {
                $this->subtarefasRepository->deleteByOficioId($id);
                if ($forma === 'cartorio') {
                    $this->subtarefasRepository->create($id, OficiosCartorioSubtarefasRepository::TIPO_ENVIAR, 1, 'em_andamento');
                    $this->subtarefasRepository->create($id, OficiosCartorioSubtarefasRepository::TIPO_JUNTAR, 2, 'pendente');
                }
            }
        });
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
            $actorId = trim((string) ($atualizadoPor ?? ''));
            if ($actorId === '') throw new InvalidArgumentException('Usuário autenticado necessário para concluir o ofício.');
            if ($ordem === 2) {
                $s1 = $this->subtarefasRepository->findByOficioIdEOrdem($oficioId, 1);
                if ($s1 === null || (string) ($s1['status'] ?? '') !== 'concluida') {
                    throw new InvalidArgumentException('Conclua a subtarefa anterior antes desta.');
                }
            }

            $this->subtarefasRepository->marcarConcluida($subtarefaId);
            $this->recordTaskMovement($oficioId, $subtarefaId, 'stage_completed', (string) ($st['tipo'] ?? ''), (string) ($st['status'] ?? ''), 'concluida', $actorId, $this->responsibleUserId($oficioId), isset($oficio['processo_id']) ? (string) $oficio['processo_id'] : null);
            if ($ordem === 1) {
                $s2 = $this->subtarefasRepository->findByOficioIdEOrdem($oficioId, 2);
                if ($s2 !== null) {
                    $statusAnteriorEtapa = strtolower(trim((string) ($s2['status'] ?? '')));
                    $this->subtarefasRepository->atualizarStatus((string) $s2['id'], 'em_andamento');
                    $this->applyRuleAllocation('ALLOCATE-CARTORIOOFICIOS-JUNTADA', $oficioId, $actorId, isset($oficio['processo_id']) ? (string) $oficio['processo_id'] : null);
                    if ($statusAnteriorEtapa !== 'em_andamento') $this->recordTaskMovement($oficioId, (string) $s2['id'], 'stage_started', (string) ($s2['tipo'] ?? 'juntada'), $statusAnteriorEtapa, 'em_andamento', $actorId, $this->responsibleUserId($oficioId), isset($oficio['processo_id']) ? (string) $oficio['processo_id'] : null);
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
        $atualizadoPor = trim((string) $atualizadoPor);
        if ($atualizadoPor === '') throw new InvalidArgumentException('Usuário autenticado necessário para cancelar o ofício.');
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

            $this->recordTaskMovement($id, null, 'cancelled', 'cadastro', (string) ($row['status'] ?? ''), 'cancelada', $atualizadoPor, $this->responsibleUserId($id), isset($row['processo_id']) ? (string) $row['processo_id'] : null);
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
    public function delete(string $id, ?string $actorId = null): array
    {
        $id = trim($id);
        if ($id === '') {
            throw new InvalidArgumentException('Identificador obrigatório.');
        }
        $actorId = trim((string) $actorId);
        if ($actorId === '') throw new InvalidArgumentException('Usuário autenticado necessário para excluir o ofício.');
        return $this->executarAtomico(function () use ($id, $actorId): array {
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

            $this->recordTaskMovement($id, null, 'deleted', 'cadastro', (string) ($row['status'] ?? ''), null, $actorId, $this->responsibleUserId($id), isset($row['processo_id']) ? (string) $row['processo_id'] : null);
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

    private function responsibleUserId(string $oficioId): ?string
    {
        foreach ($this->alocadosRepository->findByOficioId($oficioId) as $alocado) {
            $id = trim((string) ($alocado['usuario_id'] ?? ''));
            if ($id !== '') return $id;
        }
        return null;
    }

    private function recordTaskMovement(string $entityId, ?string $subtaskId, string $event, ?string $stage, ?string $from, ?string $to, ?string $actorId, ?string $responsibleId, ?string $processId, ?string $operationToken = null, ?string $allocationSource = null, ?string $allocationRule = null, ?string $previousResponsibleId = null): void
    {
        $occurredAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\\TH:i:s.u\\Z');
        $key = hash('sha256', implode('|', ['oficio_cartorio', $entityId, $subtaskId ?? '', $event, $stage ?? '', $from ?? '', $to ?? '', $actorId ?? '', $occurredAt]));
        $this->movementEvents->record($this->connection, [
            'entity_type' => 'oficio_cartorio', 'entity_id' => $entityId, 'subtask_id' => $subtaskId,
            'event' => $event, 'stage' => $stage, 'from' => $from, 'to' => $to,
            'user_id' => trim((string) $actorId), 'responsible_user_id' => $responsibleId,
            'previous_responsible_user_id' => $previousResponsibleId, 'allocation_source' => $allocationSource, 'allocation_rule' => $allocationRule,
            'process_id' => $processId, 'occurred_at_utc' => $occurredAt, 'idempotency_key' => $key,
        ]);
    }

    private function applyRuleAllocation(string $ruleCode, string $oficioId, ?string $actorId, ?string $processId): void
    {
        require_once __DIR__ . '/CartorioAlocacaoRegrasService.php';
        $previous = null;
        foreach ($this->alocadosRepository->findByOficioId($oficioId) as $allocation) {
            if (trim((string) ($allocation['tipo'] ?? '')) === OficiosCartorioAlocadosRepository::TIPO_RULE) { $previous = trim((string) ($allocation['usuario_id'] ?? '')) ?: null; break; }
        }
        $next = null;
        $assigned = (new CartorioAlocacaoRegrasService($this->connection))->assignToTask($ruleCode, function (string $userId) use ($oficioId, &$next): void {
            $this->alocadosRepository->deleteRuleAlocadosByParentId($oficioId);
            $next = $userId;
            $this->alocadosRepository->addAlocado($oficioId, $userId, OficiosCartorioAlocadosRepository::TIPO_RULE);
        });
        $actorId = trim((string) ($actorId ?? $_SESSION['id_usuario'] ?? ''));
        if ($assigned && $next !== null && $next !== $previous) {
            $this->recordTaskMovement($oficioId, null, 'assigned', 'alocacao', $previous !== null ? 'assigned' : null, 'assigned', $actorId, $next, $processId, 'rule:' . $ruleCode . ':' . bin2hex(random_bytes(8)), 'rule', $ruleCode, $previous);
        } elseif (!$assigned && $previous !== null) {
            $this->alocadosRepository->deleteRuleAlocadosByParentId($oficioId);
            $this->recordTaskMovement($oficioId, null, 'assigned', 'alocacao', 'assigned', 'unassigned', $actorId, null, $processId, 'rule-clear:' . $ruleCode . ':' . bin2hex(random_bytes(8)), 'rule', $ruleCode, $previous);
        }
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
}
