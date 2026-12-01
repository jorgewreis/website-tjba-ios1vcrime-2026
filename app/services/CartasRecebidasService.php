<?php
declare(strict_types=1);

require_once __DIR__ . '/../repositories/CartasRecebidasRepository.php';
require_once __DIR__ . '/../repositories/CartasRecebidasSubtarefasRepository.php';
require_once __DIR__ . '/../repositories/CartasRecebidasAlocadosRepository.php';
require_once __DIR__ . '/../repositories/ProcessosRepository.php';
require_once __DIR__ . '/../repositories/ClassesRepository.php';
require_once __DIR__ . '/../repositories/TribunaisRepository.php';
require_once __DIR__ . '/../repositories/ComarcasRepository.php';
require_once __DIR__ . '/../repositories/VarasRepository.php';
require_once __DIR__ . '/../helpers/IdGenerator.php';
require_once __DIR__ . '/../helpers/TextFormatter.php';
require_once __DIR__ . '/../helpers/CartasRecebidasUiCopy.php';
require_once __DIR__ . '/../helpers/TaskMovementEventRecorder.php';

final class CartasRecebidasService
{
    // Classes criminais das Tabelas Processuais Unificadas (CNJ).
    public const TIPOS_CARTA = [
        'precatoria' => ['codigo' => '355', 'nome' => 'Carta Precatória Criminal'],
        'ordem' => ['codigo' => '335', 'nome' => 'Carta de Ordem Criminal'],
        'rogatoria' => ['codigo' => '375', 'nome' => 'Carta Rogatória Criminal'],
    ];

    private PDO $connection;
    private CartasRecebidasRepository $repository;
    private CartasRecebidasSubtarefasRepository $subtarefasRepository;
    private CartasRecebidasAlocadosRepository $alocadosRepository;
    private ProcessosRepository $processosRepository;
    private ClassesRepository $classesRepository;
    private TribunaisRepository $tribunaisRepository;
    private ComarcasRepository $comarcasRepository;
    private VarasRepository $varasRepository;
    private TaskMovementEventRecorder $movementEvents;


    public function __construct(PDO $connection)
    {
        $this->connection = $connection;
        $this->repository = new CartasRecebidasRepository($connection);
        $this->subtarefasRepository = new CartasRecebidasSubtarefasRepository($connection);
        $this->alocadosRepository = new CartasRecebidasAlocadosRepository($connection);
        $this->processosRepository = new ProcessosRepository($connection);
        $this->classesRepository = new ClassesRepository($connection);
        $this->tribunaisRepository = new TribunaisRepository($connection);
        $this->comarcasRepository = new ComarcasRepository($connection);
        $this->varasRepository = new VarasRepository($connection);
        $this->movementEvents = new TaskMovementEventRecorder();
    }

    public function listCartas(array $filters, int $limit, int $offset): array
    {
        $rows = $this->repository->fetchList($filters, $limit, $offset);
        return [
            'rows' => $rows,
            'total' => $this->repository->count($filters),
        ];
    }

    /** @return array{rows:list<array<string,mixed>>,total:int} */
    public function listCartasParaFila(array $filters, int $limit, int $offset): array
    {
        $result = $this->listCartas($filters, $limit, $offset);
        $ids = array_values(array_filter(array_map(
            static fn (array $row): string => trim((string) ($row['IdCarta'] ?? '')),
            $result['rows']
        )));
        $subtarefasPorCarta = $this->subtarefasRepository->findByCartaIds($ids);
        foreach ($result['rows'] as &$row) {
            $id = trim((string) ($row['IdCarta'] ?? ''));
            $row['SubtarefasAll'] = $subtarefasPorCarta[$id] ?? [];
        }
        unset($row);
        return $result;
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

    public function create(array $payload, ?string $actorId = null): string
    {
        $actorId = trim((string) ($actorId ?? $payload['usuario_cadastro_id'] ?? ''));
        if ($actorId === '') throw new InvalidArgumentException('Usuário autenticado necessário para cadastrar a carta recebida.');
        $numero=trim((string)($payload['numero_processo_origem']??$payload['processo']??''));
        $digits=preg_replace('/\D+/', '', $numero);
        if(strlen($digits)!==20)throw new InvalidArgumentException('O número do processo de origem deve conter os 20 dígitos do CNJ.');
        $classe = self::classeParaCadastro($payload);
        $lockName='cr_cnj_'.substr(hash('sha256',$digits),0,56);
        $lock=$this->connection->prepare('SELECT GET_LOCK(?, 10)');$lock->execute([$lockName]);
        if((int)$lock->fetchColumn()!==1)throw new RuntimeException('Não foi possível verificar o cadastro da carta. Tente novamente.');
        $ownsTransaction=!$this->connection->inTransaction();
        try {
            if($ownsTransaction)$this->connection->beginTransaction();
            if($this->repository->existsByNumeroProcessoOrigem($digits)){
                throw new InvalidArgumentException('Já existe uma carta recebida cadastrada para o processo '.$this->formatarCNJ($digits).'. Reinicie o registro existente.');
            }
            $id=$this->createCarta($payload, $classe);
            $carta = $this->repository->find($id) ?? [];
            $this->recordTaskMovement($id, null, 'created', 'cadastro', null, (string) ($carta['status'] ?? 'aguardando_cumprimento'), $actorId, $this->responsibleUserId($id), isset($carta['processo_origem_id']) ? (string) $carta['processo_origem_id'] : null);
            $this->applyRuleAllocation('ALLOCATE-CARTASRECEBIDAS', $id, $actorId, isset($carta['processo_origem_id']) ? (string) $carta['processo_origem_id'] : null);
            $firstStage = $this->subtarefasRepository->findByCartaIdEOrdem($id, CartasRecebidasSubtarefasRepository::ORDEM_CUMPRIMENTO);
            if ($firstStage !== null) $this->recordTaskMovement($id, (string) ($firstStage['id'] ?? ''), 'stage_started', (string) ($firstStage['tipo'] ?? 'cumprimento'), null, (string) ($firstStage['status'] ?? 'em_andamento'), $actorId, $this->responsibleUserId($id), isset($carta['processo_origem_id']) ? (string) $carta['processo_origem_id'] : null);
            if($ownsTransaction)$this->connection->commit();
            return $id;
        } catch(Throwable $e) {
            if($ownsTransaction&&$this->connection->inTransaction())$this->connection->rollBack();
            throw $e;
        } finally {
            try {$release=$this->connection->prepare('SELECT RELEASE_LOCK(?)');$release->execute([$lockName]);}
            catch(Throwable $releaseError){error_log('liberar bloqueio carta recebida: '.$releaseError->getMessage());}
        }
    }

    private function createCarta(array $payload, array $classe): string
    {
        $numeroProcesso = trim((string) ($payload['numero_processo_origem'] ?? $payload['processo'] ?? ''));
        if ($numeroProcesso === '') {
            throw new InvalidArgumentException('O número do processo de origem é obrigatório.');
        }

        $digits = preg_replace('/\D+/', '', $numeroProcesso);
        $numeroFormatado = strlen($digits) === 20
            ? $this->formatarCNJ($digits)
            : $numeroProcesso;

        $ufOrigem = strtoupper(trim((string) ($payload['uf_origem'] ?? $payload['estado'] ?? $payload['uf'] ?? '')));
        if (strlen($ufOrigem) !== 2) {
            throw new InvalidArgumentException('A UF de origem é obrigatória (2 caracteres).');
        }

        $cidadeOrigem = trim((string) ($payload['cidade_origem'] ?? $payload['cidade'] ?? ''));
        if ($cidadeOrigem === '') {
            throw new InvalidArgumentException('A cidade de origem é obrigatória.');
        }
        $cidadeOrigem = TextFormatter::formatProperName($cidadeOrigem, 120);

        [$cidadeOrigem, $comarcaOrigemId] = $this->resolverLocalidadeCadastro($cidadeOrigem, $ufOrigem);

        $dataRecebimento = $this->parseDate($payload['data_recebimento'] ?? null);
        $finalidade = trim((string) ($payload['finalidade'] ?? ''));
        if ($finalidade === '') {
            throw new InvalidArgumentException('A finalidade é obrigatória.');
        }
        $prazoDias = (int) $this->sanitizePrazo((string) ($payload['prazo_dias'] ?? $payload['prazo'] ?? '30'));

        // A classe já é gravada no cadastro. A fila DataJud continua independente.
        $classeId = $this->classesRepository->ensureClass($classe['codigo'], $classe['nome']);
        $processoOrigemId = $this->processosRepository->ensureProcess($numeroFormatado, $classeId, null, null);

        $idCarta = IdGenerator::generateUniquePrefixedId(
            $this->connection,
            $this->repository->getTableName(),
            'id',
            'CPR',
            30
        );

        $row = [
            'id' => $idCarta,
            'processo_origem_id' => $processoOrigemId,
            'numero_processo_origem' => $numeroFormatado,
            'comarca_origem_id' => $comarcaOrigemId,
            'cidade_origem' => $cidadeOrigem,
            'uf_origem' => $ufOrigem,
            'data_recebimento' => $dataRecebimento,
            'finalidade' => $finalidade,
            'prazo_dias' => $prazoDias,
            'status' => 'aguardando cumprimento',
            'observacoes' => trim((string) ($payload['observacoes'] ?? '')),
        ];

        $usuarioCadastroId = trim((string) ($payload['usuario_cadastro_id'] ?? ''));
        if ($usuarioCadastroId !== '') {
            $row['criado_por'] = $usuarioCadastroId;
        }

        $this->repository->insert($row);

        $repo = $this->subtarefasRepository;
        $repo->create($idCarta, $repo::TIPO_CUMPRIMENTO, $repo::ORDEM_CUMPRIMENTO, 'em_andamento', null);
        $repo->create($idCarta, $repo::TIPO_DEVOLUCAO, $repo::ORDEM_DEVOLUCAO, 'pendente', null);
        $repo->create($idCarta, $repo::TIPO_JUNTADA_TERMO_DEVOLUCAO, $repo::ORDEM_JUNTADA_TERMO_DEVOLUCAO, 'pendente', null);
        $repo->create($idCarta, $repo::TIPO_BAIXA, $repo::ORDEM_BAIXA, 'pendente', null);

        $this->repository->update($idCarta, ['status' => CartasRecebidasUiCopy::STATUS_AGUARDANDO_CUMPRIMENTO]);

        return $idCarta;
    }

    /** @return array{codigo:string,nome:string} */
    private static function classeParaCadastro(array $payload): array
    {
        if (array_key_exists('tipo_carta', $payload)) {
            $tipo = $payload['tipo_carta'];
            if (!is_string($tipo) || !isset(self::TIPOS_CARTA[$tipo])) {
                throw new InvalidArgumentException('Selecione um tipo de carta válido.');
            }
            return self::TIPOS_CARTA[$tipo];
        }
        // Compatibilidade com chamadas anteriores que enviavam o código.
        $codigo = $payload['classe_codigo'] ?? null;
        if (is_string($codigo) || is_int($codigo)) {
            foreach (self::TIPOS_CARTA as $classe) {
                if ($classe['codigo'] === trim((string) $codigo)) return $classe;
            }
        }
        throw new InvalidArgumentException('Selecione o tipo da carta antes de cadastrar.');
    }

    /** @return array{0:string,1:string} Nome e ID canônicos para o cadastro. */
    private function resolverLocalidadeCadastro(string $cidadeOrigem, string $ufOrigem): array
    {
        $tribunalId = $this->tribunaisRepository->ensureTribunal('TJ' . $ufOrigem, 'Tribunal de Justiça do Estado');
        $comarca = $this->comarcasRepository->findFirstByNomeOuCidade($cidadeOrigem, $ufOrigem, $tribunalId);
        if ($comarca === null && $this->comarcasRepository->existeNomeOuCidade($cidadeOrigem, $ufOrigem, $tribunalId)) {
            throw new InvalidArgumentException('A cidade possui mais de uma comarca possível.');
        }
        if ($comarca === null) {
            return [$cidadeOrigem, $this->comarcasRepository->ensureComarca($tribunalId, $ufOrigem, $cidadeOrigem)];
        }
        if ((string) ($comarca['tribunal_id'] ?? '') !== $tribunalId) {
            throw new InvalidArgumentException('A comarca não pertence ao tribunal da UF informada.');
        }
        $sede = $this->comarcasRepository->resolverCidadeUf((string) $comarca['id'], $cidadeOrigem, $ufOrigem, true);
        if ($sede === null || (string) ($sede['tribunal_id'] ?? '') !== $tribunalId) {
            throw new InvalidArgumentException('Não foi possível identificar a comarca-sede da cidade.');
        }
        if ((string) $sede['id'] !== (string) $comarca['id']) $cidadeOrigem = (string) $sede['nome'];
        return [$cidadeOrigem, (string) $sede['id']];
    }

    public function concluirSubtarefa(string $subtarefaId, ?string $dadosJson = null, ?string $actorId = null): array
    {
        $actorId = trim((string) ($actorId ?? $_SESSION['id_usuario'] ?? ''));
        if ($actorId === '') throw new InvalidArgumentException('Usuário autenticado necessário para concluir a carta recebida.');
        require_once __DIR__ . '/../helpers/CartorioSubtarefaUsuarioSessao.php';
        $dadosJson = CartorioSubtarefaUsuarioSessao::mergeDadosEspecificosComSessao($this->connection, $dadosJson);
        $ownsTransaction = !$this->connection->inTransaction();
        $savepoint = $ownsTransaction ? null : 'carta_recebida_conclusao_' . bin2hex(random_bytes(8));

        if ($ownsTransaction) {
            $this->connection->beginTransaction();
        } else {
            $this->connection->exec('SAVEPOINT ' . $savepoint);
        }

        try {
            // A carta é o mutex por fluxo: duas requisições concorrentes para
            // cumprimento/devolução serializam antes de validar e gravar.
            $cartaLookup = $this->connection->prepare('SELECT `id` FROM `cartas_recebidas` WHERE `id` = :id LIMIT 1 FOR UPDATE');
            $cartaLookup->execute([':id' => trim($this->subtarefasRepository->findById($subtarefaId)['carta_recebida_id'] ?? '')]);
            $cartaLockId = $cartaLookup->fetchColumn();
            if ($cartaLockId === false || trim((string) $cartaLockId) === '') {
                throw new InvalidArgumentException('Subtarefa não encontrada.');
            }

            $taskLookup = $this->connection->prepare('SELECT `id`, `carta_recebida_id`, `tipo`, `ordem`, `status` FROM `cartas_recebidas_subtarefas` WHERE `id` = :id LIMIT 1 FOR UPDATE');
            $taskLookup->execute([':id' => trim($subtarefaId)]);
            $subtarefa = $taskLookup->fetch(PDO::FETCH_ASSOC);
            if ($subtarefa === false) {
                throw new InvalidArgumentException('Subtarefa não encontrada.');
            }

            $ordem = (int) ($subtarefa['ordem'] ?? 0);
            $cartaId = trim((string) ($subtarefa['carta_recebida_id'] ?? ''));
            $tipoAtual = trim((string) ($subtarefa['tipo'] ?? ''));
            $statusAtual = strtolower(trim((string) ($subtarefa['status'] ?? '')));

            if ($cartaId === '' || $cartaId !== trim((string) $cartaLockId)) {
                throw new InvalidArgumentException('Carta da subtarefa não identificada.');
            }
            if (!CartasRecebidasSubtarefasRepository::isOrdemAtiva($ordem)
                || !CartasRecebidasSubtarefasRepository::isTipoAtivo($tipoAtual)
                || CartasRecebidasSubtarefasRepository::tipoPorOrdem($ordem) !== $tipoAtual) {
                throw new InvalidArgumentException('Subtarefa inválida para o fluxo atual.');
            }

            // Use locking reads after the parent lock so a transaction that waited
            // behind another stage completion cannot validate against an older
            // REPEATABLE READ snapshot.
            $allStages = $this->subtarefasRepository->findByCartaIdForUpdate($cartaId);
            $byOrder = [];
            foreach ($allStages as $stage) {
                $stageOrder = (int) ($stage['ordem'] ?? 0);
                if (isset($byOrder[$stageOrder])) throw new InvalidArgumentException('Fluxo de etapas duplicado; revise a carta recebida.');
                $byOrder[$stageOrder] = $stage;
            }
            for ($priorOrder = CartasRecebidasSubtarefasRepository::ORDEM_CUMPRIMENTO; $priorOrder < $ordem; $priorOrder++) {
                $prior = $byOrder[$priorOrder] ?? null;
                $priorStatus = self::normalizarStatusSubtarefa((string) ($prior['status'] ?? ''));
                if (!is_array($prior) || $priorStatus !== 'concluida') {
                    throw new InvalidArgumentException('Conclua as etapas anteriores antes de avançar a carta recebida.');
                }
            }

            $jaConcluida = in_array($statusAtual, ['concluida', 'concluída'], true);
            if (!$jaConcluida && $statusAtual !== 'em_andamento') {
                throw new InvalidArgumentException('Somente a subtarefa em andamento pode ser concluída.');
            }

            if (!$jaConcluida) {
                $this->subtarefasRepository->marcarConcluidaComDados($subtarefaId, $dadosJson);
                $carta = $this->repository->find($cartaId) ?? [];
                $this->recordTaskMovement($cartaId, $subtarefaId, 'stage_completed', $tipoAtual, $statusAtual, 'concluida', $actorId, $this->responsibleUserId($cartaId), isset($carta['processo_origem_id']) ? (string) $carta['processo_origem_id'] : null);

                $proximaOrdem = $this->subtarefasRepository->obterProximaOrdem($ordem);
                if ($proximaOrdem !== null) {
                    $proximoTipo = $this->subtarefasRepository->obterProximoTipo($ordem);
                    $existente = $byOrder[$proximaOrdem] ?? null;
                    if ($existente === null) {
                        $this->subtarefasRepository->create($cartaId, (string) $proximoTipo, $proximaOrdem, 'em_andamento', null);
                        $novoStage = $this->subtarefasRepository->findByCartaIdEOrdem($cartaId, $proximaOrdem);
                        if ($novoStage !== null) $this->recordTaskMovement($cartaId, (string) ($novoStage['id'] ?? ''), 'stage_started', (string) ($novoStage['tipo'] ?? $proximoTipo), null, 'em_andamento', $actorId, $this->responsibleUserId($cartaId), isset($carta['processo_origem_id']) ? (string) $carta['processo_origem_id'] : null);
                    } else {
                        $statusProx = strtolower(trim((string) ($existente['status'] ?? '')));
                        if ($statusProx === 'concluída') {
                            $statusProx = 'concluida';
                        }
                        if ($statusProx !== 'concluida' && $statusProx !== CartasRecebidasSubtarefasRepository::STATUS_CANCELADA) {
                            $this->subtarefasRepository->atualizarStatus((string) ($existente['id'] ?? ''), 'em_andamento');
                            if ($statusProx !== 'em_andamento') $this->recordTaskMovement($cartaId, (string) ($existente['id'] ?? ''), 'stage_started', (string) ($existente['tipo'] ?? $proximoTipo), $statusProx, 'em_andamento', $actorId, $this->responsibleUserId($cartaId), isset($carta['processo_origem_id']) ? (string) $carta['processo_origem_id'] : null);
                        }
                    }
                    if ($proximaOrdem === CartasRecebidasSubtarefasRepository::ORDEM_DEVOLUCAO) {
                        $this->applyRuleAllocation('ALLOCATE-CARTASRECEBIDAS-DEVOLUCAO', $cartaId, $actorId, isset($carta['processo_origem_id']) ? (string) $carta['processo_origem_id'] : null);
                    } elseif ($proximaOrdem === CartasRecebidasSubtarefasRepository::ORDEM_BAIXA) {
                        $this->applyRuleAllocation('ALLOCATE-CARTASRECEBIDAS-BAIXA', $cartaId, $actorId, isset($carta['processo_origem_id']) ? (string) $carta['processo_origem_id'] : null);
                    }
                    $this->repository->update($cartaId, ['status' => self::statusPorOrdem($proximaOrdem)]);
                    $result = ['tarefa_principal_concluida' => false];
                } else {
                    $this->repository->update($cartaId, ['status' => 'concluída']);
                    $result = $this->resultadoConclusaoCarta($cartaId);
                }
            } else {
                $result = $ordem === CartasRecebidasSubtarefasRepository::ORDEM_BAIXA
                    ? $this->resultadoConclusaoCarta($cartaId)
                    : ['tarefa_principal_concluida' => false];
            }

            if ($ownsTransaction) {
                $this->connection->commit();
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

    private function resultadoConclusaoCarta(string $cartaId): array
    {
        $carta = $this->repository->find($cartaId);
        $processo = trim((string) ($carta['numero_processo_origem'] ?? ''));
        $finalidade = trim((string) ($carta['finalidade'] ?? ''));
        $cidade = trim((string) ($carta['cidade_origem'] ?? ''));
        $uf = trim((string) ($carta['uf_origem'] ?? ''));
        $msg = 'Tarefa principal concluída automaticamente: carta recebida do processo '
            . ($processo !== '' ? $processo : 'não informado')
            . ' (' . ($finalidade !== '' ? $finalidade : 'finalidade não informada')
            . ' de ' . (($cidade !== '' ? $cidade : 'comarca não informada') . ($uf !== '' ? '/' . $uf : '')) . ').';

        return ['tarefa_principal_concluida' => true, 'tarefa_principal_mensagem' => $msg];
    }

    public function cancelarSubtarefa(string $subtarefaId): void
    {
        throw new InvalidArgumentException('Cancelamento de subtarefa não está disponível neste fluxo.');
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

    private function sanitizePrazo(string $valor): string
    {
        $digits = preg_replace('/\D+/', '', $valor);
        return $digits === '' ? '30' : substr($digits, 0, 3);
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
        $actorId = trim((string) ($actorId ?? $payload['usuario_id'] ?? ''));
        unset($payload['usuario_id'], $payload['alocar_usuario_ids']);
        $locationKeys = ['cidade_origem', 'uf_origem', 'comarca_origem_id'];
        $operationalKeys = ['data_recebimento', 'prazo_dias', 'finalidade', 'processo_origem_id'];
        $tracksOperationalChange = array_intersect(array_merge($locationKeys, $operationalKeys), array_keys($payload)) !== [];
        $tracksStatusChange = array_key_exists('status', $payload);
        if (!$tracksOperationalChange && !$tracksStatusChange) return $this->repository->update($id, $payload);
        if ($actorId === '') throw new InvalidArgumentException('Usuário autenticado necessário para atualizar a carta recebida.');
        if ($tracksStatusChange && trim((string) $payload['status']) === '') throw new InvalidArgumentException('Status da carta recebida inválido.');

        $ownsTransaction = !$this->connection->inTransaction();
        $savepoint = $ownsTransaction ? null : 'carta_update_' . bin2hex(random_bytes(8));
        if ($ownsTransaction) $this->connection->beginTransaction();
        else $this->connection->exec('SAVEPOINT ' . $savepoint);
        try {
            $fields = array_merge($operationalKeys, ['cidade_origem', 'uf_origem', 'comarca_origem_id', 'status']);
            $select = implode(',', array_map(static fn(string $field): string => '`' . $field . '`', $fields));
            $beforeQuery = $this->connection->prepare('SELECT ' . $select . ' FROM `cartas_recebidas` WHERE `id`=:id LIMIT 1 FOR UPDATE');
            $beforeQuery->execute([':id' => trim($id)]);
            $before = $beforeQuery->fetch(PDO::FETCH_ASSOC);
            if (!$before) throw new InvalidArgumentException('Carta recebida não encontrada.');

            if (array_intersect($locationKeys, array_keys($payload)) !== []) {
                $cidade = trim((string) (array_key_exists('cidade_origem', $payload) ? $payload['cidade_origem'] : ($before['cidade_origem'] ?? '')));
                $uf = trim((string) (array_key_exists('uf_origem', $payload) ? $payload['uf_origem'] : ($before['uf_origem'] ?? '')));
                $comarca = trim((string) (array_key_exists('comarca_origem_id', $payload) ? $payload['comarca_origem_id'] : ($before['comarca_origem_id'] ?? '')));
                $sede = $this->comarcasRepository->resolverCidadeUf($comarca, $cidade, $uf, true);
                $tribunal = $this->tribunaisRepository->findBySigla('TJ' . strtoupper($uf));
                if ($sede === null || $tribunal === null || (string) $sede['tribunal_id'] !== (string) $tribunal['id']) {
                    throw new InvalidArgumentException('A comarca não corresponde à cidade e ao estado informados.');
                }
                $payload['comarca_origem_id'] = (string) $sede['id'];
                $payload['cidade_origem'] = (string) $sede['nome'];
                $payload['uf_origem'] = strtoupper(trim((string) $sede['uf']));
            }

            if (!$this->repository->update($id, $payload)) throw new RuntimeException('Não foi possível atualizar a carta recebida.');
            $afterQuery = $this->connection->prepare('SELECT ' . $select . ' FROM `cartas_recebidas` WHERE `id`=:id LIMIT 1');
            $afterQuery->execute([':id' => trim($id)]);
            $after = $afterQuery->fetch(PDO::FETCH_ASSOC) ?: [];
            $processId = isset($after['processo_origem_id']) ? (string) $after['processo_origem_id'] : null;
            $responsibleId = $this->responsibleUserId($id);
            if ($tracksStatusChange && strcasecmp(trim((string) $before['status']), trim((string) $after['status'])) !== 0) {
                $newStatus = trim((string) $after['status']);
                $eventType = strcasecmp($newStatus, 'cancelada') === 0 ? 'cancelled' : 'status_changed';
                $this->recordTaskMovement($id, null, $eventType, 'cadastro', trim((string) $before['status']), $newStatus, $actorId, $responsibleId, $processId);
            }
            $beforeOperational = array_intersect_key($before, array_flip(array_merge($operationalKeys, $locationKeys)));
            $afterOperational = array_intersect_key($after, array_flip(array_merge($operationalKeys, $locationKeys)));
            if ($tracksOperationalChange && $beforeOperational !== $afterOperational) {
                $this->recordTaskMovement($id, null, 'updated', 'dados_operacionais', null, null, $actorId, $responsibleId, $processId);
            }
            if ($ownsTransaction) $this->connection->commit();
            else $this->connection->exec('RELEASE SAVEPOINT ' . $savepoint);
            return true;
        } catch (Throwable $exception) {
            try {
                if ($this->connection->inTransaction()) {
                    if ($ownsTransaction) $this->connection->rollBack();
                    else {
                        $this->connection->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                        $this->connection->exec('RELEASE SAVEPOINT ' . $savepoint);
                    }
                }
            } catch (Throwable $rollbackError) {
                error_log('rollback atualização de carta recebida: ' . $rollbackError->getMessage());
            }
            throw $exception;
        }
    }

    public function cancel(string $id, ?string $actorId = null): bool
    {
        if (trim($id) === '') {
            throw new InvalidArgumentException('O identificador informado é inválido.');
        }
        $actorId = trim((string) ($actorId ?? $_SESSION['id_usuario'] ?? ''));
        if ($actorId === '') throw new InvalidArgumentException('Usuário autenticado necessário para cancelar a carta recebida.');
        if ($this->connection->inTransaction()) throw new LogicException('Cancelamento deve controlar sua própria transação.');
        $this->connection->beginTransaction();
        try {
            $lock = $this->connection->prepare('SELECT `id`,`processo_origem_id`,`status` FROM `cartas_recebidas` WHERE `id`=:id FOR UPDATE');
            $lock->execute([':id' => trim($id)]);
            $row = $lock->fetch(PDO::FETCH_ASSOC);
            if (!$row) throw new InvalidArgumentException('Carta recebida não encontrada.');
            $before = trim((string) ($row['status'] ?? ''));
            if (mb_strtolower($before, 'UTF-8') === 'cancelada') {
                $this->connection->commit();
                return true;
            }
            $updated = $this->repository->update($id, ['status' => 'cancelada']);
            if (!$updated) throw new RuntimeException('Não foi possível cancelar a carta recebida.');
            $this->recordTaskMovement($id, null, 'cancelled', 'cadastro', $before, 'cancelada', $actorId, $this->responsibleUserId($id), isset($row['processo_origem_id']) ? (string) $row['processo_origem_id'] : null);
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
        $actorId = trim((string) $actorId);
        if ($actorId === '') throw new InvalidArgumentException('Usuário autenticado necessário para excluir a carta recebida.');

        if ($this->connection->inTransaction()) {
            throw new RuntimeException('Exclusão requer conexão sem transação anterior.');
        }
        $this->connection->beginTransaction();
        try {
            $lock = $this->connection->prepare('SELECT `id`,`processo_origem_id`,`status` FROM `cartas_recebidas` WHERE `id` = :id FOR UPDATE');
            $lock->execute([':id' => $id]);
            $row = $lock->fetch(PDO::FETCH_ASSOC);
            $exists = $row !== false;
            $lock->closeCursor();
            $messages = [];
            if ($exists) {
                $this->recordTaskMovement($id, null, 'deleted', 'cadastro', (string) ($row['status'] ?? ''), null, $actorId, $this->responsibleUserId($id), isset($row['processo_origem_id']) ? (string) $row['processo_origem_id'] : null);
                require_once __DIR__ . '/CartasReinicioService.php';
                CartasReinicioService::excluirHistorico($this->connection, 'recebidas', $id);
                foreach ($this->subtarefasRepository->findByCartaId($id) as $subtask) {
                    $type = trim((string) ($subtask['tipo'] ?? 'subtarefa'));
                    if ($type !== '') $messages[] = 'Subtarefa excluída: ' . str_replace('_', ' ', $type) . '.';
                }
                $this->subtarefasRepository->deleteByCartaId($id);
                $this->alocadosRepository->deleteByCartaId($id);
                if (!$this->repository->delete($id)) {
                    throw new RuntimeException('Não foi possível excluir a carta recebida bloqueada.');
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

    private function responsibleUserId(string $cartaId): ?string
    {
        foreach ($this->alocadosRepository->findByCartaId($cartaId) as $alocado) {
            $id = trim((string) ($alocado['usuario_id'] ?? ''));
            if ($id !== '') return $id;
        }
        return null;
    }

    private function recordTaskMovement(string $entityId, ?string $subtaskId, string $event, ?string $stage, ?string $from, ?string $to, ?string $actorId, ?string $responsibleId, ?string $processId, ?string $operationToken = null, ?string $allocationSource = null, ?string $allocationRule = null, ?string $previousResponsibleId = null): void
    {
        $occurredAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\\TH:i:s.u\\Z');
        $key = hash('sha256', implode('|', ['carta_recebida', $entityId, $subtaskId ?? '', $event, $stage ?? '', $from ?? '', $to ?? '', $actorId ?? '', $occurredAt]));
        $this->movementEvents->record($this->connection, [
            'entity_type' => 'carta_recebida', 'entity_id' => $entityId, 'subtask_id' => $subtaskId,
            'event' => $event, 'stage' => $stage, 'from' => $from, 'to' => $to,
            'user_id' => trim((string) $actorId), 'responsible_user_id' => $responsibleId,
            'previous_responsible_user_id' => $previousResponsibleId, 'allocation_source' => $allocationSource, 'allocation_rule' => $allocationRule,
            'process_id' => $processId, 'occurred_at_utc' => $occurredAt, 'idempotency_key' => $key,
        ]);
    }

    public function criarPrimeiraSubtarefa(string $cartaId, ?string $actorId = null): void
    {
        $cartaId = trim($cartaId);
        $actorId = trim((string) ($actorId ?? $_SESSION['id_usuario'] ?? ''));
        if ($cartaId === '') {
            throw new InvalidArgumentException('Identificador da carta é obrigatório.');
        }
        if ($actorId === '') throw new InvalidArgumentException('Usuário autenticado necessário para criar a etapa da carta recebida.');
        $ownsTransaction = !$this->connection->inTransaction();
        $savepoint = $ownsTransaction ? null : 'carta_primeira_etapa_' . bin2hex(random_bytes(8));
        if ($ownsTransaction) $this->connection->beginTransaction();
        else $this->connection->exec('SAVEPOINT ' . $savepoint);
        try {
            $lock = $this->connection->prepare('SELECT `id`,`processo_origem_id`,`status` FROM `cartas_recebidas` WHERE `id`=:id LIMIT 1 FOR UPDATE');
            $lock->execute([':id' => $cartaId]);
            $carta = $lock->fetch(PDO::FETCH_ASSOC);
            if ($carta === false) throw new InvalidArgumentException('Carta recebida não encontrada.');
            $existentes = $this->subtarefasRepository->findByCartaId($cartaId);
            if (count($existentes) > 0) throw new InvalidArgumentException('Esta carta já possui subtarefas.');
            $repo = $this->subtarefasRepository;
            $stageId = $repo->create($cartaId, $repo::TIPO_CUMPRIMENTO, $repo::ORDEM_CUMPRIMENTO, 'em_andamento', null);
            $repo->create($cartaId, $repo::TIPO_DEVOLUCAO, $repo::ORDEM_DEVOLUCAO, 'pendente', null);
            $repo->create($cartaId, $repo::TIPO_JUNTADA_TERMO_DEVOLUCAO, $repo::ORDEM_JUNTADA_TERMO_DEVOLUCAO, 'pendente', null);
            $repo->create($cartaId, $repo::TIPO_BAIXA, $repo::ORDEM_BAIXA, 'pendente', null);
            $newStatus = CartasRecebidasUiCopy::STATUS_AGUARDANDO_CUMPRIMENTO;
            $this->repository->update($cartaId, ['status' => $newStatus]);
            $processId = isset($carta['processo_origem_id']) ? (string) $carta['processo_origem_id'] : null;
            $this->recordTaskMovement($cartaId, $stageId, 'stage_started', $repo::TIPO_CUMPRIMENTO, null, 'em_andamento', $actorId, $this->responsibleUserId($cartaId), $processId);
            if (strcasecmp((string) ($carta['status'] ?? ''), $newStatus) !== 0) {
                $this->recordTaskMovement($cartaId, null, 'status_changed', 'cadastro', (string) ($carta['status'] ?? ''), $newStatus, $actorId, $this->responsibleUserId($cartaId), $processId);
            }
            if ($ownsTransaction) $this->connection->commit();
            else $this->connection->exec('RELEASE SAVEPOINT ' . $savepoint);
        } catch (Throwable $exception) {
            if ($this->connection->inTransaction()) {
                if ($ownsTransaction) $this->connection->rollBack();
                else {
                    $this->connection->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                    $this->connection->exec('RELEASE SAVEPOINT ' . $savepoint);
                }
            }
            throw $exception;
        }
    }
    private function applyRuleAllocation(string $ruleCode, string $cartaId, string $actorId, ?string $processId): void
    {
        require_once __DIR__ . '/CartorioAlocacaoRegrasService.php';
        $previous = null;
        foreach ($this->alocadosRepository->findByCartaId($cartaId) as $allocation) {
            if (trim((string) ($allocation['tipo'] ?? '')) === CartasRecebidasAlocadosRepository::TIPO_RULE) { $previous = trim((string) ($allocation['usuario_id'] ?? '')) ?: null; break; }
        }
        $next = null;
        $assigned = (new CartorioAlocacaoRegrasService($this->connection))->assignToTask($ruleCode, function (string $userId) use ($cartaId, &$next): void {
            $this->alocadosRepository->deleteRuleAlocadosByParentId($cartaId);
            $next = $userId;
            $this->alocadosRepository->addAlocado($cartaId, $userId, CartasRecebidasAlocadosRepository::TIPO_RULE);
        });
        if ($assigned && $next !== null && $next !== $previous) {
            $this->recordTaskMovement($cartaId, null, 'assigned', 'alocacao', $previous !== null ? 'assigned' : null, 'assigned', $actorId, $next, $processId, 'rule:' . $ruleCode . ':' . bin2hex(random_bytes(8)), 'rule', $ruleCode, $previous);
        } elseif (!$assigned && $previous !== null) {
            $this->alocadosRepository->deleteRuleAlocadosByParentId($cartaId);
            $this->recordTaskMovement($cartaId, null, 'assigned', 'alocacao', 'assigned', 'unassigned', $actorId, null, $processId, 'rule-clear:' . $ruleCode . ':' . bin2hex(random_bytes(8)), 'rule', $ruleCode, $previous);
        }
    }

    private static function normalizarStatusSubtarefa(string $status): string
    {
        $status = mb_strtolower(trim($status), 'UTF-8');
        return $status === 'concluída' ? 'concluida' : $status;
    }

    private static function statusPorOrdem(int $ordem): string
    {
        return match ($ordem) {
            CartasRecebidasSubtarefasRepository::ORDEM_CUMPRIMENTO => CartasRecebidasUiCopy::STATUS_AGUARDANDO_CUMPRIMENTO,
            CartasRecebidasSubtarefasRepository::ORDEM_DEVOLUCAO => CartasRecebidasUiCopy::STATUS_AGUARDANDO_DEVOLUCAO,
            CartasRecebidasSubtarefasRepository::ORDEM_JUNTADA_TERMO_DEVOLUCAO => CartasRecebidasUiCopy::STATUS_AGUARDANDO_JUNTADA_TERMO,
            CartasRecebidasSubtarefasRepository::ORDEM_BAIXA => CartasRecebidasUiCopy::STATUS_AGUARDANDO_BAIXA,
            default => throw new InvalidArgumentException('Ordem de etapa inválida para carta recebida.'),
        };
    }
}
