<?php
declare(strict_types=1);

require_once __DIR__ . '/../helpers/CartasExpedidasPrioridade.php';

require_once __DIR__ . '/../repositories/CartasExpedidasRepository.php';
require_once __DIR__ . '/../repositories/CartasExpedidasSubtarefasRepository.php';
require_once __DIR__ . '/../repositories/ProcessosRepository.php';
require_once __DIR__ . '/../repositories/ClassesRepository.php';
require_once __DIR__ . '/../repositories/TribunaisRepository.php';
require_once __DIR__ . '/../repositories/ComarcasRepository.php';
require_once __DIR__ . '/../repositories/VarasRepository.php';
require_once __DIR__ . '/../repositories/CartasExpedidasAlocadosRepository.php';
require_once __DIR__ . '/../helpers/TaskMovementEventRecorder.php';
require_once __DIR__ . '/../helpers/IdGenerator.php';
require_once __DIR__ . '/../helpers/TextFormatter.php';
require_once __DIR__ . '/../helpers/CartorioSubtarefaUsuarioSessao.php';
require_once __DIR__ . '/../helpers/CentralMandadosCcm.php';
require_once __DIR__ . '/../helpers/IdempotencySchemaUnavailableException.php';
require_once __DIR__ . '/../helpers/CartasExpedidasConclusionTransaction.php';
require_once __DIR__ . '/../helpers/CartasExpedidasEstadoFluxo.php';

final class CartasExpedidasService
{
    private PDO $connection;
    private CartasExpedidasRepository $repository;
    private CartasExpedidasSubtarefasRepository $subtarefasRepository;
    private ProcessosRepository $processosRepository;
    private ClassesRepository $classesRepository;
    private TribunaisRepository $tribunaisRepository;
    private ComarcasRepository $comarcasRepository;
    private VarasRepository $varasRepository;
    private CartasExpedidasAlocadosRepository $alocadosRepository;
    private TaskMovementEventRecorder $eventRecorder;


    public function __construct(PDO $connection)
    {
        $this->connection = $connection;
        $this->repository = new CartasExpedidasRepository($connection);
        $this->subtarefasRepository = new CartasExpedidasSubtarefasRepository($connection);
        $this->processosRepository = new ProcessosRepository($connection);
        $this->classesRepository = new ClassesRepository($connection);
        $this->tribunaisRepository = new TribunaisRepository($connection);
        $this->comarcasRepository = new ComarcasRepository($connection);
        $this->varasRepository = new VarasRepository($connection);
        $this->alocadosRepository = new CartasExpedidasAlocadosRepository($connection);
        $this->eventRecorder = new TaskMovementEventRecorder();
    }

    public function listCartas(array $filters, ?int $limit, int $offset): array
    {
        $rows = $this->repository->fetchList($filters, $limit, $offset);
        $alocadosPorCarta = [];
        try {
            $alocadosPorCarta = $this->alocadosRepository->findByCartaIds(array_column($rows, 'IdCarta'));
        } catch (Throwable $error) {
            error_log('CartasExpedidasService: alocados indisponíveis na listagem.');
        }
        foreach ($rows as $i => $row) {
            $idCarta = (string) ($row['IdCarta'] ?? '');
            if ($idCarta !== '') {
                $rows[$i]['Alocados'] = $alocadosPorCarta[$idCarta] ?? [];
                $all = $this->subtarefasRepository->findByCartaId($idCarta);
                $flow = CartasExpedidasEstadoFluxo::classificar($all, (string) ($row['Status'] ?? ''));
                $rows[$i]['Subtarefas'] = $flow['subtarefa'] !== null ? [$flow['subtarefa']] : [];
                $rows[$i]['SubtarefasAll'] = $all;
                $rows[$i]['EtapaEfetiva'] = $flow['etapa'];
                $rows[$i]['DiagnosticoFluxo'] = $flow['diagnostico'];
                $rows[$i]['FluxoInconsistente'] = $flow['etapa'] === 'indeterminada';
                $rows[$i]['FluxoDiagnostico'] = $flow['diagnostico'];
            } else {
                $rows[$i]['Subtarefas'] = [];
                $rows[$i]['SubtarefasAll'] = [];
            }
        }
        return [
            'rows' => $rows,
            'total' => $limit === null ? count($rows) : $this->repository->count($filters),
        ];
    }

    public function getStatusCounts(array $filters): array
    {
        return $this->repository->countByStatus($filters);
    }

    public function getClasseCounts(array $filters): array
    {
        return $this->repository->countByClasse($filters);
    }

    public function getFinalidadeCounts(array $filters): array
    {
        return $this->repository->countByFinalidade($filters);
    }

    private static function sigiloParaCriacao(array $payload): ?bool
    {
        return !empty($payload['nivel_sigilo']) ? true : null;
    }

    public function create(array $payload, ?string $actorId = null): string
    {
        $actorId = trim((string) ($actorId ?? ($_SESSION['id_usuario'] ?? '')));
        if (array_key_exists('prioridade_tarefa', $payload)) CartasExpedidasPrioridade::validar($payload['prioridade_tarefa']);
        $processo = trim((string) ($payload['processo'] ?? $payload['numero_processo'] ?? ''));
        if ($processo === '') {
            throw new InvalidArgumentException('O número do processo é obrigatório.');
        }

        $digits = $this->onlyDigits($processo);
        if (strlen($digits) !== 20) {
            throw new InvalidArgumentException('O número do processo está incompleto ou inválido (20 dígitos).');
        }

        $numeroFormatado = $this->formatarCNJ($digits);

        $ufDestino = strtoupper(trim((string) ($payload['estado'] ?? $payload['uf'] ?? '')));
        if (strlen($ufDestino) !== 2) {
            throw new InvalidArgumentException('O estado (UF) de destino é obrigatório (2 caracteres).');
        }

        $cidadeDestino = trim((string) ($payload['cidade'] ?? ''));
        if ($cidadeDestino === '') {
            throw new InvalidArgumentException('A cidade de destino é obrigatória.');
        }
        $cidadeDestino = TextFormatter::formatProperName($cidadeDestino, 120);

        if (CentralMandadosCcm::contains($cidadeDestino, $ufDestino)
            && ($payload['confirmacao_ccm'] ?? null) !== true) {
            throw new InvalidArgumentException(CentralMandadosCcm::MESSAGE);
        }
        $cidadeDestinoNormalizada = $this->normalizeNomeCidade($cidadeDestino);
        if ($cidadeDestinoNormalizada === 'ilheus') {
            throw new InvalidArgumentException('O cadastro de carta expedida não é permitido para a cidade de Ilhéus (comarca de origem).');
        }

        $idempotencyKey = strtolower(trim((string) ($payload['idempotency_key'] ?? '')));
        $usuarioCadastroId = trim((string) ($payload['usuario_cadastro_id'] ?? ''));
        $payloadHash = null;
        if ($idempotencyKey !== '') {
            if (preg_match('/^[a-f0-9]{64}$/D', $idempotencyKey) !== 1 || $usuarioCadastroId === '') {
                throw new InvalidArgumentException('Chave de envio inválida. Atualize a página e tente novamente.');
            }
            try {
                $this->repository->assertIdempotencyColumnsAvailable();
            } catch (Throwable $exception) {
                throw new IdempotencySchemaUnavailableException('O envio seguro está temporariamente indisponível.', 0, $exception);
            }
            $payloadHash = self::hashCreatePayload($payload, $digits, $usuarioCadastroId);
            $existing = $this->repository->findByIdempotencyKey($usuarioCadastroId, $idempotencyKey);
            if ($existing !== null) {
                return self::resolveIdempotentResult($existing, $payloadHash);
            }
        }

        $classeCodigo = trim((string) ($payload['classe_codigo'] ?? ''));
        $classeNome = trim((string) ($payload['classe_descricao'] ?? $payload['classe'] ?? ''));
        // O sigilo calculado inicializa apenas processos novos.
        $sigiloso = self::sigiloParaCriacao($payload);

        $classeInformada = $classeCodigo !== '' || $classeNome !== '';
        $classeNaoInformada = !$classeInformada
            || $this->normalizeClasseLabel($classeNome) === 'classe nao informada'
            || $this->normalizeClasseLabel($classeCodigo) === 'classe nao informada';

        // Sem classe, um processo novo é inicializado como sigiloso.
        if ($classeNaoInformada) {
            $sigiloso = true;
        }

        try {
            return $this->withAtomicCreate(function () use (
            $payload,
            $classeNaoInformada,
            $classeCodigo,
            $classeNome,
            $sigiloso,
            $numeroFormatado,
            $ufDestino,
            $cidadeDestino,
            $idempotencyKey,
            $payloadHash,
            $actorId
        ): string {

        $tribunalSigla = 'TJBA';
        $ufOrigem = 'BA';
        $comarcaOrigemNome = 'Ilhéus';
        $varaOrigemNome = 'Primeira Vara Crime da Comarca de Ilhéus';

        $tribunalId = $this->tribunaisRepository->ensureTribunal($tribunalSigla, 'Tribunal de Justiça da Bahia');
        $comarcaOrigemId = $this->comarcasRepository->ensureComarca($tribunalId, $ufOrigem, $comarcaOrigemNome);
        $varaOrigemId = $this->varasRepository->ensureVara($comarcaOrigemId, $varaOrigemNome, null);

        $classeId = null;
        if (!$classeNaoInformada && $classeCodigo !== '') {
            $classeId = $this->classesRepository->ensureClass((string) $classeCodigo, $classeNome !== '' ? TextFormatter::formatProperName((string) $classeNome, 200) : (string) $classeCodigo);
        }
        $processoOrigemId = $this->processosRepository->ensureProcess($numeroFormatado, $classeId, null, $sigiloso, true);

        $tribunalDestinoSigla = 'TJ' . $ufDestino;
        $tribunalDestinoId = $this->tribunaisRepository->ensureTribunal($tribunalDestinoSigla, 'Tribunal de Justiça do Estado');
        $comarcaDestino = $this->comarcasRepository->findByTribunalUfNome($tribunalDestinoId, $ufDestino, $cidadeDestino);
        if ($comarcaDestino !== null) {
            $comarcaDestinoId = (string) $comarcaDestino['id'];
        } else {
            $comarcaDestinoId = $this->comarcasRepository->ensureComarca($tribunalDestinoId, $ufDestino, $cidadeDestino);
        }

        $finalidade = trim((string) ($payload['finalidade'] ?? ''));
        if ($finalidade === '') {
            throw new InvalidArgumentException('A finalidade é obrigatória.');
        }
        $prazoDias = (int) $this->sanitizePrazo((string) ($payload['prazo'] ?? $payload['prazo_dias'] ?? '30'));
        $idCarta = IdGenerator::generateUniquePrefixedId(
            $this->connection,
            $this->repository->getTableName(),
            'id',
            'CPE',
            30
        );

        $row = [
            'id' => $idCarta,
            'processo_origem_id' => $processoOrigemId,
            'numero_processo_origem' => $numeroFormatado,
            'finalidade' => $finalidade,
            'prazo_dias' => $prazoDias,
            'comarca_destino_id' => $comarcaDestinoId,
            'cidade_destino' => $cidadeDestino,
            'uf_destino' => $ufDestino,
            'numero_processo_destino' => null,
            'vara_destino_id' => null,
            'vara_destino_nome' => null,
            'status' => 'em_andamento',
            'observacoes' => trim((string) ($payload['observacoes'] ?? '')),
        ];

        $usuarioCadastroId = trim((string) ($payload['usuario_cadastro_id'] ?? ''));
        if ($usuarioCadastroId !== '') {
            $row['criado_por'] = $usuarioCadastroId;
        }
        if ($idempotencyKey !== '') {
            $row['idempotency_key'] = $idempotencyKey;
            $row['idempotency_payload_hash'] = $payloadHash;
        }

        if (array_key_exists('prioridade_tarefa', $payload)) $row['prioridade_tarefa'] = $payload['prioridade_tarefa'];
        $this->repository->insert($row);

        $this->subtarefasRepository->create(
            $idCarta,
            CartasExpedidasSubtarefasRepository::TIPO_CADASTRO,
            CartasExpedidasSubtarefasRepository::ORDEM_CADASTRO,
            'em_andamento',
            null
        );
        $this->subtarefasRepository->create(
            $idCarta,
            CartasExpedidasSubtarefasRepository::TIPO_ASSINATURA,
            CartasExpedidasSubtarefasRepository::ORDEM_ASSINATURA,
            'pendente',
            null
        );
        $this->subtarefasRepository->create(
            $idCarta,
            CartasExpedidasSubtarefasRepository::TIPO_ENVIO,
            CartasExpedidasSubtarefasRepository::ORDEM_ENVIO,
            'pendente',
            null
        );
        $this->subtarefasRepository->create(
            $idCarta,
            CartasExpedidasSubtarefasRepository::TIPO_JUNTADA_TERMO_ENVIO,
            CartasExpedidasSubtarefasRepository::ORDEM_JUNTADA_TERMO_ENVIO,
            'pendente',
            null
        );
        $this->subtarefasRepository->create(
            $idCarta,
            CartasExpedidasSubtarefasRepository::TIPO_DEVOLUCAO,
            CartasExpedidasSubtarefasRepository::ORDEM_DEVOLUCAO,
            'pendente',
            null
        );

        $this->applyRuleAllocation('ALLOCATE-CARTAS-EXPEDIDAS-CADASTRO', $idCarta, (string) $actorId, $processoOrigemId !== null ? (string) $processoOrigemId : null, CartasExpedidasSubtarefasRepository::TIPO_CADASTRO);
        $this->recordTaskMovement(
            'created', $idCarta, null, 'cadastro', null, 'em_andamento',
            trim((string) $actorId), $this->responsibleForOutgoingLetter($idCarta), (string) $processoOrigemId,
            'create:' . ($idempotencyKey !== '' ? $idempotencyKey : $idCarta)
        );
        $initialStage = $this->subtarefasRepository->findByCartaId($idCarta)[0] ?? null;
        if ($initialStage !== null) {
            $this->recordTaskMovement(
                'stage_started', $idCarta, (string) $initialStage['id'], (string) $initialStage['tipo'],
                null, (string) $initialStage['status'], trim((string) $actorId), $this->responsibleForOutgoingLetter($idCarta),
                (string) $processoOrigemId, 'stage-start:' . $idCarta . ':' . (string) $initialStage['id']
            );
        }

        return $idCarta;
        });
        } catch (PDOException $exception) {
            if ($idempotencyKey === '' || !self::isUniqueConstraintViolation($exception)) {
                throw $exception;
            }
            // Uma requisição concorrente pode ter confirmado a mesma chave
            // enquanto esta transação era revertida. FOR UPDATE faz leitura
            // atual mesmo se o chamador já estiver numa transação RR.
            $existing = $this->repository->findByIdempotencyKey($usuarioCadastroId, $idempotencyKey, true);
            if ($existing === null) {
                throw $exception;
            }
            return self::resolveIdempotentResult($existing, (string) $payloadHash);
        }
    }

    private static function hashCreatePayload(array $payload, string $processDigits, string $userId): string
    {
        $canonical = [
            'version' => 1,
            'user_id' => $userId,
            'process_digits' => $processDigits,
            'finalidade' => trim((string) ($payload['finalidade'] ?? '')),
            'prazo' => (int) preg_replace('/\D+/', '', (string) ($payload['prazo'] ?? $payload['prazo_dias'] ?? '30')),
            'uf' => strtoupper(trim((string) ($payload['estado'] ?? $payload['uf'] ?? ''))),
            'cidade' => TextFormatter::formatProperName((string) ($payload['cidade'] ?? ''), 120),
            'classe_codigo' => trim((string) ($payload['classe_codigo'] ?? '')),
            'classe_descricao' => trim((string) ($payload['classe_descricao'] ?? $payload['classe'] ?? '')),
            'observacoes' => trim((string) ($payload['observacoes'] ?? '')),
            'sigilo_solicitado' => !empty($payload['nivel_sigilo']) ? 1 : 0,
        ];
        // Os pedidos antigos sem campo conservam exatamente o hash anterior.
        if (array_key_exists('prioridade_tarefa', $payload)) $canonical['prioridade_tarefa'] = $payload['prioridade_tarefa'];
        return hash('sha256', json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /** @param array{id:string,idempotency_payload_hash:?string} $existing */
    private static function resolveIdempotentResult(array $existing, string $payloadHash): string
    {
        $storedHash = trim((string) ($existing['idempotency_payload_hash'] ?? ''));
        if ($storedHash === '' || !hash_equals($storedHash, $payloadHash)) {
            throw new DomainException('Esta chave de envio já foi usada com outros dados. Atualize a página antes de tentar novamente.');
        }
        return (string) $existing['id'];
    }

    private static function isUniqueConstraintViolation(PDOException $exception): bool
    {
        $driverCode = $exception->errorInfo[1] ?? null;
        return $exception->getCode() === '23000' && (int) $driverCode === 1062;
    }

    private function withAtomicCreate(callable $operation): string
    {
        $ownsTransaction = !$this->connection->inTransaction();
        $savepoint = 'cartas_expedidas_create_' . bin2hex(random_bytes(8));
        if ($ownsTransaction) {
            $this->connection->beginTransaction();
        } else {
            $this->connection->exec('SAVEPOINT ' . $savepoint);
        }

        try {
            CartasExpedidasConclusionTransaction::requireInnoDb($this->connection);
            $id = $operation();
            if ($ownsTransaction) {
                $this->connection->commit();
            } else {
                $this->connection->exec('RELEASE SAVEPOINT ' . $savepoint);
            }
            return $id;
        } catch (Throwable $exception) {
            try {
                if ($ownsTransaction && $this->connection->inTransaction()) {
                    $this->connection->rollBack();
                } elseif (!$ownsTransaction && $this->connection->inTransaction()) {
                    $this->connection->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                    $this->connection->exec('RELEASE SAVEPOINT ' . $savepoint);
                }
            } catch (Throwable $rollbackException) {
                throw new RuntimeException('Falha ao reverter a criação da carta expedida.', 0, $rollbackException);
            }
            throw $exception;
        }
    }

    /** Owns its commit: callers must not wrap this HTTP operation in another transaction. */
    public function concluirSubtarefa(string $subtarefaId, ?string $dadosJson = null, ?string $actorId = null): array
    {
        $actorId = trim((string) ($actorId ?? $_SESSION['id_usuario'] ?? ''));
        return $this->withAtomicConclusion(function () use ($subtarefaId, $dadosJson, $actorId): array {
            // Locator only. All decisions below use current locking reads.
            $locator = $this->checkedStatement('SELECT carta_expedida_id FROM cartas_expedidas_subtarefas WHERE id = :id', [':id' => $subtarefaId]);
            $cartaId = $locator->fetchColumn();
            $locator->closeCursor();
            if (!$cartaId) throw new InvalidArgumentException('Subtarefa não encontrada.');
            $parent = $this->checkedStatement('SELECT * FROM cartas_expedidas WHERE id = :id FOR UPDATE', [':id' => $cartaId]);
            $carta = $parent->fetch(PDO::FETCH_ASSOC);
            $parent->closeCursor();
            if (!$carta) throw new InvalidArgumentException('Carta não encontrada.');
            $tasks = $this->checkedStatement('SELECT * FROM cartas_expedidas_subtarefas WHERE carta_expedida_id = :id ORDER BY ordem, id FOR UPDATE', [':id' => $cartaId]);
            $rows = $tasks->fetchAll(PDO::FETCH_ASSOC);
            $tasks->closeCursor();
            $hasNewTermStage = false;
            $hasSignatureStage = false;
            $hasCadastroStage = false;
            foreach ($rows as $row) {
                $type = trim((string) ($row['tipo'] ?? ''));
                if ($type === CartasExpedidasSubtarefasRepository::TIPO_JUNTADA_TERMO_ENVIO) $hasNewTermStage = true;
                if ($type === CartasExpedidasSubtarefasRepository::TIPO_ASSINATURA) $hasSignatureStage = true;
                if ($type === CartasExpedidasSubtarefasRepository::TIPO_CADASTRO) $hasCadastroStage = true;
            }
            // Cartas abertas no fluxo anterior já têm Cadastro/Envio/Termo/Devolução.
            // Ao concluir o Cadastro, abre-se a nova assinatura e as etapas futuras
            // são deslocadas uma posição, mantendo os IDs e os dados existentes.
            $legacyCadastroFlow = $hasCadastroStage && !$hasSignatureStage;
            $byOrder = [];
            $target = null;
            $legacyReturnId = null;
            foreach ($rows as $row) {
                $row['tipo'] = mb_strtolower(trim((string) $row['tipo']), 'UTF-8');
                if (!CartasExpedidasSubtarefasRepository::isTipoAtivo($row['tipo'])) continue;
                $row['status'] = str_replace('concluída', 'concluida', mb_strtolower(trim((string) $row['status']), 'UTF-8'));
                $order = (int) $row['ordem'];
                // Fluxo legado de duas etapas: preserva a devolução existente sem inventar um termo já concluído.
                if (!$hasNewTermStage && $row['tipo'] === CartasExpedidasSubtarefasRepository::TIPO_DEVOLUCAO && $order === 2) {
                    $legacyReturnId = (string) $row['id'];
                    $row['ordem'] = 3;
                    $order = 3;
                }
                $legacyNoCadastro = !$hasCadastroStage && !$hasSignatureStage;
                $expectedType = $legacyCadastroFlow
                    ? ([0 => CartasExpedidasSubtarefasRepository::TIPO_CADASTRO, 1 => CartasExpedidasSubtarefasRepository::TIPO_ENVIO, 2 => CartasExpedidasSubtarefasRepository::TIPO_JUNTADA_TERMO_ENVIO, 3 => CartasExpedidasSubtarefasRepository::TIPO_DEVOLUCAO][$order] ?? null)
                    : ($legacyNoCadastro
                        ? ([1 => CartasExpedidasSubtarefasRepository::TIPO_ENVIO, 2 => CartasExpedidasSubtarefasRepository::TIPO_JUNTADA_TERMO_ENVIO, 3 => CartasExpedidasSubtarefasRepository::TIPO_DEVOLUCAO, 4 => CartasExpedidasSubtarefasRepository::TIPO_DEVOLUCAO][$order] ?? null)
                        : CartasExpedidasSubtarefasRepository::tipoPorOrdem($order));
                if (!CartasExpedidasSubtarefasRepository::isOrdemAtiva($order)
                    || $expectedType !== $row['tipo']
                    || isset($byOrder[$order])
                    || !in_array($row['status'], ['pendente', 'em_andamento', 'concluida'], true)) {
                    throw new InvalidArgumentException('Fluxo de subtarefas inconsistente; revise a carta.');
                }
                $byOrder[$order] = $row;
                if ($row['id'] === $subtarefaId) $target = $row;
            }
            if (!$target || !isset($byOrder[$hasSignatureStage ? CartasExpedidasSubtarefasRepository::ORDEM_ENVIO : 1]) && !$legacyCadastroFlow) throw new InvalidArgumentException('Subtarefa de envio ausente ou subtarefa indisponível.');
            $carta['status'] = mb_strtolower(trim((string) $carta['status']), 'UTF-8');
            $terminal = in_array($carta['status'], ['concluída', 'concluida', 'finalizada'], true);
            if ($target['status'] === 'concluida') {
                return ['tarefa_principal_concluida' => $terminal, 'repeticao' => true];
            }
            if ($terminal || $carta['status'] === 'cancelada') throw new InvalidArgumentException('Carta indisponível para conclusão.');
            if ($target['status'] !== 'em_andamento') throw new InvalidArgumentException('Somente a etapa em andamento pode ser concluída.');
            $order = (int) $target['ordem'];
            $sendOrder = $hasSignatureStage ? CartasExpedidasSubtarefasRepository::ORDEM_ENVIO : 1;
            $termOrder = $hasSignatureStage ? CartasExpedidasSubtarefasRepository::ORDEM_JUNTADA_TERMO_ENVIO : 2;
            $returnOrder = $hasSignatureStage ? CartasExpedidasSubtarefasRepository::ORDEM_DEVOLUCAO : (($hasNewTermStage || $legacyReturnId !== null) ? 3 : 2);
            if ($order > 0 && isset($byOrder[0]) && $byOrder[0]['status'] !== 'concluida') throw new InvalidArgumentException('Conclua o cadastro/expedição antes de avançar a carta.');
            if ($hasSignatureStage && $order > $sendOrder && $byOrder[1]['status'] !== 'concluida') throw new InvalidArgumentException('Conclua a assinatura antes de avançar a carta.');
            if ($order > $sendOrder && $byOrder[$sendOrder]['status'] !== 'concluida') throw new InvalidArgumentException('Conclua o envio antes de avançar a carta.');
            if ($order === $returnOrder && $hasNewTermStage && (!isset($byOrder[$termOrder]) || $byOrder[$termOrder]['status'] !== 'concluida')) throw new InvalidArgumentException('Conclua a juntada do termo de envio antes da juntada/devolução.');
            if ($order === $sendOrder && isset($byOrder[$returnOrder]) && $byOrder[$returnOrder]['status'] === 'concluida') throw new InvalidArgumentException('Juntada/devolução concluída antes do envio; revise a carta.');
            if ($legacyCadastroFlow && $order === 0) {
                foreach ([3, 2, 1] as $oldOrder) {
                    if (isset($byOrder[$oldOrder])) {
                        $this->checkedStatement('UPDATE cartas_expedidas_subtarefas SET ordem = :new_order WHERE id = :id', [':new_order' => $oldOrder + 1, ':id' => $byOrder[$oldOrder]['id']]);
                    }
                }
                $newStageId = 'CES-' . strtoupper(bin2hex(random_bytes(13)));
                $this->checkedStatement('INSERT INTO cartas_expedidas_subtarefas (id,carta_expedida_id,tipo,ordem,status,created_at,updated_at) VALUES (:id,:carta,:tipo,1,:status,NOW(),NOW())', [':id' => $newStageId, ':carta' => $cartaId, ':tipo' => CartasExpedidasSubtarefasRepository::TIPO_ASSINATURA, ':status' => 'pendente']);
                $hasSignatureStage = true;
                $sendOrder = CartasExpedidasSubtarefasRepository::ORDEM_ENVIO;
                $termOrder = CartasExpedidasSubtarefasRepository::ORDEM_JUNTADA_TERMO_ENVIO;
                $returnOrder = CartasExpedidasSubtarefasRepository::ORDEM_DEVOLUCAO;
                $byOrder = [0 => $byOrder[0], 1 => ['id'=>$newStageId,'tipo'=>CartasExpedidasSubtarefasRepository::TIPO_ASSINATURA,'ordem'=>1,'status'=>'pendente']];
                foreach ($rows as $existing) {
                    $type = mb_strtolower(trim((string) ($existing['tipo'] ?? '')), 'UTF-8');
                    $newOrder = match ($type) {
                        CartasExpedidasSubtarefasRepository::TIPO_ENVIO => 2,
                        CartasExpedidasSubtarefasRepository::TIPO_JUNTADA_TERMO_ENVIO => 3,
                        CartasExpedidasSubtarefasRepository::TIPO_DEVOLUCAO => 4,
                        default => null,
                    };
                    if ($newOrder !== null) $byOrder[$newOrder] = ['id'=>(string)$existing['id'],'tipo'=>$type,'ordem'=>$newOrder,'status'=>(string)$existing['status']];
                }
            }
            if ($order === 1 && $legacyReturnId !== null) {
                $normalizedReturn = $this->checkedStatement(
                    'UPDATE cartas_expedidas_subtarefas SET ordem = 3 WHERE id = :id AND ordem = 2 AND tipo = :tipo',
                    [':id' => $legacyReturnId, ':tipo' => CartasExpedidasSubtarefasRepository::TIPO_DEVOLUCAO]
                );
                if ($normalizedReturn->rowCount() !== 1) throw new RuntimeException('Não foi possível normalizar a ordem legada da juntada/devolução.');
            }
            $data = CartorioSubtarefaUsuarioSessao::mergeDadosEspecificosComSessao($this->connection, $dadosJson);
            $sql = 'UPDATE cartas_expedidas_subtarefas SET status = :status, updated_at = NOW()';
            $params = [':status' => 'concluida', ':id' => $subtarefaId];
            if ($data !== null) { $sql .= ', dados_especificos = :dados'; $params[':dados'] = $data; }
            $this->checkedStatement($sql . ' WHERE id = :id', $params);
            $this->recordTaskMovement(
                'stage_completed', (string) $cartaId, (string) $subtarefaId,
                (string) $target['tipo'], (string) $target['status'], 'concluida',
                trim((string) $actorId), $this->responsibleForOutgoingLetter((string) $cartaId),
                isset($carta['processo_origem_id']) ? (string) $carta['processo_origem_id'] : null,
                'stage:' . (string) ($target['updated_at'] ?? $subtarefaId)
            );
            if ($order === $sendOrder && !$hasNewTermStage) {
                $newStageId = 'CES-' . strtoupper(bin2hex(random_bytes(13)));
                $this->checkedStatement('INSERT INTO cartas_expedidas_subtarefas (id,carta_expedida_id,tipo,ordem,status,created_at,updated_at) VALUES (:id,:carta,:tipo,:ordem,:status,NOW(),NOW())', [
                    ':id' => $newStageId, ':carta' => $cartaId,
                    ':ordem' => $termOrder,
                    ':tipo' => CartasExpedidasSubtarefasRepository::TIPO_JUNTADA_TERMO_ENVIO, ':status' => 'pendente',
                ]);
                $byOrder[$termOrder] = ['id' => $newStageId, 'tipo' => CartasExpedidasSubtarefasRepository::TIPO_JUNTADA_TERMO_ENVIO, 'ordem' => $termOrder, 'status' => 'pendente'];
            }
            if ($order < $returnOrder) {
                $nextOrder = $order + 1;
                if (!isset($byOrder[$nextOrder])) {
                    $newStageId = 'CES-' . strtoupper(bin2hex(random_bytes(13)));
                    $nextType = CartasExpedidasSubtarefasRepository::tipoPorOrdem($nextOrder);
                    $this->checkedStatement('INSERT INTO cartas_expedidas_subtarefas (id,carta_expedida_id,tipo,ordem,status,created_at,updated_at) VALUES (:id,:carta,:tipo,:ordem,:status,NOW(),NOW())', [
                        ':id' => $newStageId, ':carta' => $cartaId, ':tipo' => $nextType, ':ordem' => $nextOrder, ':status' => 'pendente',
                    ]);
                    $byOrder[$nextOrder] = ['id' => $newStageId, 'tipo' => $nextType, 'ordem' => $nextOrder, 'status' => 'pendente'];
                }
                $next = $byOrder[$nextOrder];
                if ($next['tipo'] === CartasExpedidasSubtarefasRepository::TIPO_ENVIO) {
                    $this->applyRuleAllocation('ALLOCATE-CARTAS-EXPEDIDAS-ENVIO', (string) $cartaId, trim((string) $actorId), isset($carta['processo_origem_id']) ? (string) $carta['processo_origem_id'] : null, CartasExpedidasSubtarefasRepository::TIPO_ENVIO);
                }
                if ($next['tipo'] === CartasExpedidasSubtarefasRepository::TIPO_DEVOLUCAO) {
                    $this->applyRuleAllocation('ALLOCATE-CARTAS-EXPEDIDAS-DEVOLUCAO', (string) $cartaId, trim((string) $actorId), isset($carta['processo_origem_id']) ? (string) $carta['processo_origem_id'] : null, CartasExpedidasSubtarefasRepository::TIPO_DEVOLUCAO);
                }
                if ($next['status'] !== 'em_andamento') {
                    $this->checkedStatement('UPDATE cartas_expedidas_subtarefas SET status=:status,updated_at=NOW() WHERE id=:id', [':status' => 'em_andamento', ':id' => $next['id']]);
                    $this->recordTaskMovement('stage_started', (string) $cartaId, (string) $next['id'], (string) $next['tipo'], (string) $next['status'], 'em_andamento', trim((string) $actorId), $this->responsibleForOutgoingLetter((string) $cartaId), isset($carta['processo_origem_id']) ? (string) $carta['processo_origem_id'] : null, 'stage-start:' . (string) $next['id'] . ':' . (string) ($next['updated_at'] ?? $subtarefaId));
                }
            }
            $newParentStatus = match (true) {
                $order === 0 || ($hasSignatureStage && $order === 1) => 'em_andamento',
                $order === $sendOrder => 'aguardando juntada do termo de envio',
                $order === $termOrder => 'aguardando cumprimento',
                default => 'concluída',
            };
            $this->checkedStatement('UPDATE cartas_expedidas SET status = :status, updated_at = NOW() WHERE id = :id', [':status' => $newParentStatus, ':id' => $cartaId]);
            if ((string) $carta['status'] !== $newParentStatus) {
                $this->recordTaskMovement('status_changed', (string) $cartaId, null, 'cadastro', (string) $carta['status'], $newParentStatus, trim((string) $actorId), $this->responsibleForOutgoingLetter((string) $cartaId), isset($carta['processo_origem_id']) ? (string) $carta['processo_origem_id'] : null, 'parent-status:' . (string) ($carta['updated_at'] ?? $cartaId));
            }
            $userId = trim((string) ($_SESSION['id_usuario'] ?? ''));
            if ($userId !== '') {
                $this->checkedStatement('INSERT INTO dashboard_conclusoes (id,usuario_id,modulo,area,referencia_interna,concluido_em) VALUES (UUID(),:usuario,:modulo,:area,:referencia,NOW())', [
                    ':usuario' => $userId, ':modulo' => 'cartas_expedidas', ':area' => 'CARTORIO', ':referencia' => $subtarefaId,
                ]);
            }
            $result = ['tarefa_principal_concluida' => $order === $returnOrder, 'repeticao' => false];
            if ($order === $returnOrder) $result['tarefa_principal_mensagem'] = 'Tarefa principal concluída automaticamente: carta expedida do processo ' . ($carta['numero_processo_origem'] ?? 'não informado') . '.';
            return $result;
        });
    }

    private function checkedStatement(string $sql, array $params): PDOStatement
    {
        $statement = $this->connection->prepare($sql);
        if ($statement === false || !$statement->execute($params)) throw new RuntimeException('Operação da carta expedida não confirmada.');
        return $statement;
    }

    private function recordTaskMovement(string $event, string $entityId, ?string $subtaskId, ?string $stage, ?string $from, ?string $to, string $actorId, ?string $responsibleId, ?string $processId, ?string $operationToken = null, ?string $allocationSource = null, ?string $allocationRule = null, ?string $previousResponsibleId = null): void
    {
        if ($actorId === '') throw new InvalidArgumentException('Usuário autenticado necessário para registrar a movimentação.');
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $occurredAt = $now->format('Y-m-d\TH:i:s.u\Z');
        $this->eventRecorder->record($this->connection, [
            'entity_type' => 'carta_expedida', 'entity_id' => $entityId, 'subtask_id' => $subtaskId,
            'event' => $event, 'stage' => $stage, 'from' => $from, 'to' => $to,
            'user_id' => $actorId, 'responsible_user_id' => $responsibleId, 'process_id' => $processId,
            'previous_responsible_user_id' => $previousResponsibleId, 'allocation_source' => $allocationSource, 'allocation_rule' => $allocationRule,
            'occurred_at_utc' => $occurredAt,
            'idempotency_key' => hash('sha256', implode('|', ['carta_expedida', $entityId, $subtaskId ?? '', $event, $stage ?? '', $from ?? '', $to ?? '', $operationToken ?? $occurredAt])),
        ]);
    }

    private function responsibleForOutgoingLetter(string $entityId): ?string
    {
        $others = [];
        foreach ($this->alocadosRepository->findByCartaId($entityId) as $allocation) {
            $userId = trim((string) ($allocation['usuario_id'] ?? ''));
            if ($userId === '') continue;
            if (($allocation['tipo'] ?? null) === CartasExpedidasAlocadosRepository::TIPO_RULE) return $userId;
            $others[$userId] = true;
        }
        return count($others) === 1 ? (string) array_key_first($others) : null;
    }

    private function applyRuleAllocation(string $ruleCode, string $cartaId, string $actorId, ?string $processId, string $stage): void
    {
        require_once __DIR__ . '/CartorioAlocacaoRegrasService.php';
        // A alocação por regra pertence à etapa que acabou de iniciar. Não deixe
        // o responsável da etapa anterior aparecer como responsável da próxima
        // quando a nova etapa ainda não tiver regra configurada.
        $previousRuleOwner = null;
        foreach ($this->alocadosRepository->findByCartaId($cartaId) as $allocation) {
            if (trim((string) ($allocation['tipo'] ?? '')) === CartasExpedidasAlocadosRepository::TIPO_RULE) { $previousRuleOwner = trim((string) ($allocation['usuario_id'] ?? '')) ?: null; break; }
        }
        $this->alocadosRepository->deleteRuleAlocadosByParentId($cartaId);
        $nextRuleOwner = null;
        $assigned = (new CartorioAlocacaoRegrasService($this->connection))->assignToTask($ruleCode, function (string $userId) use ($cartaId, &$nextRuleOwner): void {
            $nextRuleOwner = $userId;
            $this->alocadosRepository->addAlocado($cartaId, $userId, CartasExpedidasAlocadosRepository::TIPO_RULE);
        });
        if ($assigned && $nextRuleOwner !== null) {
            $this->recordTaskMovement('assigned', $cartaId, null, $stage, $previousRuleOwner !== null ? 'assigned' : null, 'assigned', $actorId, $nextRuleOwner, $processId, 'rule:' . $ruleCode . ':' . bin2hex(random_bytes(8)), 'rule', $ruleCode, $previousRuleOwner);
        } elseif (!$assigned && $previousRuleOwner !== null) {
            $this->recordTaskMovement('assigned', $cartaId, null, $stage, 'assigned', 'unassigned', $actorId, null, $processId, 'rule-clear:' . $ruleCode . ':' . bin2hex(random_bytes(8)), 'rule', $ruleCode, $previousRuleOwner);
        }
    }

    private function withAtomicConclusion(callable $operation): array
    {
        CartasExpedidasConclusionTransaction::assertUsable($this->connection);
        if ($this->connection->inTransaction()) throw new RuntimeException('Conclusão requer conexão sem transação anterior.');
        try {
            if (!$this->connection->beginTransaction()) throw new RuntimeException('Não foi possível iniciar a transação.');
        } catch (Throwable $exception) {
            CartasExpedidasConclusionTransaction::markUnsafe($this->connection);
            throw $exception;
        }
        try {
            CartasExpedidasConclusionTransaction::requireInnoDb($this->connection);
            $result = $operation();
            try {
                if (!$this->connection->commit()) throw new RuntimeException('Commit da conclusão não confirmado.');
            } catch (Throwable $exception) {
                CartasExpedidasConclusionTransaction::markUnsafe($this->connection);
                throw $exception;
            }
            return $result;
        } catch (Throwable $exception) {
            try {
                if (!$this->connection->inTransaction() || !$this->connection->rollBack()) {
                    CartasExpedidasConclusionTransaction::markUnsafe($this->connection);
                }
            } catch (Throwable $rollbackFailure) {
                CartasExpedidasConclusionTransaction::markUnsafe($this->connection);
                error_log('CartasExpedidasService: rollback não confirmado.');
            }
            throw $exception;
        }
    }

    private function normalizeTribunalSigla(string $sigla): string
    {
        $s = strtoupper(preg_replace('/\s+/', '', $sigla));
        return $s !== '' ? $s : 'TJBA';
    }

    private function tribunalSiglaToUf(string $sigla): string
    {
        if (preg_match('/^(TJ|TRF)([A-Z]{2})$/', $sigla, $m)) {
            return $m[2];
        }
        if (strlen($sigla) >= 2) {
            return substr($sigla, -2);
        }
        return 'BA';
    }

    private function parseDate($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_numeric($value)) {
            $ts = (int) $value;
            if ($ts > 1e12) {
                $ts = (int) floor($ts / 1000);
            }
            if ($ts > 2147483647 || $ts < -2147483648) {
                return null;
            }
            $date = date('Y-m-d', $ts);
            return $date !== false && $this->isValidDateYear($date) ? $date : null;
        }
        $ts = strtotime((string) $value);
        if ($ts === false) {
            return null;
        }
        $date = date('Y-m-d', $ts);
        return $date !== false && $this->isValidDateYear($date) ? $date : null;
    }

    private function isValidDateYear(string $ymd): bool
    {
        $y = (int) substr($ymd, 0, 4);
        return $y >= 1900 && $y <= 2100;
    }

    private function normalizeNomeCidade(string $nome): string
    {
        $n = trim($nome);
        $n = mb_strtolower($n, 'UTF-8');
        $n = preg_replace('/[àáâãäå]/u', 'a', $n);
        $n = preg_replace('/[èéêë]/u', 'e', $n);
        $n = preg_replace('/[ìíîï]/u', 'i', $n);
        $n = preg_replace('/[òóôõö]/u', 'o', $n);
        $n = preg_replace('/[ùúûü]/u', 'u', $n);
        $n = preg_replace('/[ç]/u', 'c', $n);
        return $n;
    }

    private function normalizeClasseLabel(string $valor): string
    {
        return $this->normalizeNomeCidade($valor);
    }

    private function sanitizePrazo(string $valor): string
    {
        $digits = preg_replace('/\D+/', '', $valor);
        if ($digits === '') {
            return '30';
        }
        return substr($digits, 0, 3);
    }

    private function onlyDigits(string $value): string
    {
        return preg_replace('/\D+/', '', $value);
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

    public function update(string $id, array $payload, ?string $actorId = null): bool
    {
        if (trim($id) === '') {
            throw new InvalidArgumentException('O identificador informado é inválido.');
        }

        if (array_key_exists('prioridade_tarefa', $payload)) CartasExpedidasPrioridade::validar($payload['prioridade_tarefa']);
        if (!array_key_exists('status', $payload)) return $this->repository->update($id, $payload);
        $actorId = trim((string) $actorId);
        if ($actorId === '') throw new InvalidArgumentException('Usuário autenticado necessário para alterar o status da carta.');
        if ($this->connection->inTransaction()) throw new RuntimeException('Alteração de status requer transação própria.');
        $this->connection->beginTransaction();
        try {
            $query = $this->connection->prepare('SELECT `processo_origem_id`,`status`,`updated_at` FROM `cartas_expedidas` WHERE `id`=:id FOR UPDATE');
            $query->execute([':id' => trim($id)]);
            $current = $query->fetch(PDO::FETCH_ASSOC);
            if (!$current) throw new InvalidArgumentException('Carta expedida não encontrada.');
            $before = (string) ($current['status'] ?? '');
            $after = (string) $payload['status'];
            $updated = $this->repository->update($id, $payload);
            if (!$updated) throw new RuntimeException('Não foi possível atualizar a carta expedida.');
            if ($before !== $after) {
                $eventType = mb_strtolower(trim($after), 'UTF-8') === 'cancelada' ? 'cancelled' : 'status_changed';
                $this->recordTaskMovement($eventType, $id, null, 'cadastro', $before, $after, $actorId, $this->responsibleForOutgoingLetter($id), isset($current['processo_origem_id']) ? (string) $current['processo_origem_id'] : null, 'update-status:' . (string) ($current['updated_at'] ?? $id));
            }
            $this->connection->commit();
            return true;
        } catch (Throwable $exception) {
            if ($this->connection->inTransaction()) $this->connection->rollBack();
            throw $exception;
        }
    }

    /**
     * Altera apenas o status da tarefa principal para "cancelada". Não exclui tarefa nem subtarefas.
     */
    public function cancel(string $id, ?string $actorId = null): bool
    {
        if (trim($id) === '') {
            throw new InvalidArgumentException('O identificador informado é inválido.');
        }
        $actorId = trim((string) $actorId);
        if ($actorId === '') throw new InvalidArgumentException('Usuário autenticado necessário para cancelar a carta.');
        if ($this->connection->inTransaction()) throw new RuntimeException('Cancelamento requer transação própria.');
        $this->connection->beginTransaction();
        try {
            $query = $this->connection->prepare('SELECT `id`,`processo_origem_id`,`status`,`updated_at` FROM `cartas_expedidas` WHERE `id`=:id FOR UPDATE');
            $query->execute([':id' => trim($id)]);
            $row = $query->fetch(PDO::FETCH_ASSOC);
            if (!$row) throw new InvalidArgumentException('Carta expedida não encontrada.');
            $before = (string) ($row['status'] ?? '');
            if ($before === 'cancelada') {
                $this->connection->commit();
                return true;
            }
            if (!$this->repository->update($id, ['status' => 'cancelada'])) throw new RuntimeException('Não foi possível cancelar a carta expedida.');
            $this->recordTaskMovement('cancelled', $id, null, 'cadastro', $before, 'cancelada', $actorId, $this->responsibleForOutgoingLetter($id), isset($row['processo_origem_id']) ? (string) $row['processo_origem_id'] : null, 'cancel:' . (string) ($row['updated_at'] ?? $id));
            $this->connection->commit();
            return true;
        } catch (Throwable $exception) {
            if ($this->connection->inTransaction()) $this->connection->rollBack();
            throw $exception;
        }
    }

    public function delete(string $id, ?string $actorId = null): array
    {
        if (trim($id) === '') {
            throw new InvalidArgumentException('O identificador informado é inválido.');
        }

        if ($this->connection->inTransaction()) {
            throw new RuntimeException('Exclusão requer conexão sem transação anterior.');
        }
        $actorId = trim((string) ($actorId ?? ($_SESSION['id_usuario'] ?? '')));
        if ($actorId === '') throw new InvalidArgumentException('Usuário autenticado necessário para excluir a carta.');
        $this->connection->beginTransaction();
        try {
            $lock = $this->connection->prepare('SELECT `id`,`processo_origem_id`,`status`,`updated_at` FROM `cartas_expedidas` WHERE `id` = :id FOR UPDATE');
            $lock->execute([':id' => $id]);
            $row = $lock->fetch(PDO::FETCH_ASSOC);
            $exists = $row !== false;
            $lock->closeCursor();
            $messages = [];
            if ($exists) {
                $this->recordTaskMovement('deleted', $id, null, 'cadastro', (string) ($row['status'] ?? ''), null, $actorId, $this->responsibleForOutgoingLetter($id), isset($row['processo_origem_id']) ? (string) $row['processo_origem_id'] : null, 'delete:' . (string) ($row['updated_at'] ?? $id));
                require_once __DIR__ . '/CartasReinicioService.php';
                CartasReinicioService::excluirHistorico($this->connection, 'expedidas', $id);
                foreach ($this->subtarefasRepository->findByCartaId($id) as $subtask) {
                    $type = trim((string) ($subtask['tipo'] ?? 'subtarefa'));
                    if ($type !== '') $messages[] = 'Subtarefa excluída: ' . str_replace('_', ' ', $type) . '.';
                }
                $this->subtarefasRepository->deleteByCartaId($id);
                $this->alocadosRepository->deleteByCartaId($id);
                if (!$this->repository->delete($id)) {
                    throw new RuntimeException('Não foi possível excluir a carta expedida bloqueada.');
                }
            }
            $this->connection->commit();
            return [
                'deleted' => $exists,
                'subtarefas_toasts' => $messages,
                'tarefa_toast' => 'Tarefa principal excluída com sucesso.',
                'subtarefas_orfas_removidas' => 0,
            ];
        } catch (Throwable $exception) {
            if ($this->connection->inTransaction()) $this->connection->rollBack();
            throw $exception;
        }
    }

    public function find(string $id): ?array
    {
        return $this->repository->find($id);
    }

    /**
     * Cria as subtarefas iniciais do fluxo quando a carta ainda não possui nenhuma.
     *
     * @throws InvalidArgumentException Se a carta não existir ou já possuir subtarefas.
     */
    public function criarPrimeiraSubtarefa(string $cartaId): void
    {
        $cartaId = trim($cartaId);
        if ($cartaId === '') {
            throw new InvalidArgumentException('Identificador da carta é obrigatório.');
        }
        $this->withAtomicConclusion(function () use ($cartaId): array {
            $parent = $this->checkedStatement('SELECT id, status FROM cartas_expedidas WHERE id = :id FOR UPDATE', [':id' => $cartaId]);
            $carta = $parent->fetch(PDO::FETCH_ASSOC);
            $parent->closeCursor();
            if (!$carta) throw new InvalidArgumentException('Carta expedida não encontrada.');
            if (in_array(mb_strtolower(trim((string) $carta['status']), 'UTF-8'), ['concluída', 'concluida', 'finalizada', 'cancelada'], true)) throw new InvalidArgumentException('Carta indisponível para manutenção.');
            $tasks = $this->checkedStatement('SELECT id FROM cartas_expedidas_subtarefas WHERE carta_expedida_id = :id ORDER BY ordem, id FOR UPDATE', [':id' => $cartaId]);
            $exists = $tasks->fetchColumn() !== false;
            $tasks->closeCursor();
            if ($exists) throw new InvalidArgumentException('Esta carta já possui subtarefas.');
            foreach ([1 => 'em_andamento', 2 => 'pendente', 3 => 'pendente'] as $order => $status) {
                $this->checkedStatement('INSERT INTO cartas_expedidas_subtarefas (id,carta_expedida_id,tipo,ordem,status,created_at,updated_at) VALUES (:id,:carta,:tipo,:ordem,:status,NOW(),NOW())', [
                    ':id' => 'CES-' . strtoupper(bin2hex(random_bytes(13))), ':carta' => $cartaId,
                    ':tipo' => CartasExpedidasSubtarefasRepository::tipoPorOrdem($order), ':ordem' => $order, ':status' => $status,
                ]);
            }
            $this->checkedStatement('UPDATE cartas_expedidas SET status = :status, updated_at = NOW() WHERE id = :id', [':status' => 'em_andamento', ':id' => $cartaId]);
            return [];
        });
    }
}
