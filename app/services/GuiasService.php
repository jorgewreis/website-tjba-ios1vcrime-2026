<?php
declare(strict_types=1);

require_once __DIR__ . '/../repositories/GuiasRepository.php';
require_once __DIR__ . '/../repositories/GuiasSubtarefasRepository.php';
require_once __DIR__ . '/../repositories/GuiasAlocadosRepository.php';
require_once __DIR__ . '/../repositories/AlocacoesRegrasRepository.php';
require_once __DIR__ . '/../repositories/ProcessosRepository.php';
require_once __DIR__ . '/../repositories/ProcessosPartesRepository.php';
require_once __DIR__ . '/../repositories/PartesRepository.php';
require_once __DIR__ . '/../repositories/ClassesRepository.php';
require_once __DIR__ . '/../repositories/SalarioMinimoRepository.php';
require_once __DIR__ . '/../helpers/TaskMovementEventRecorder.php';
require_once __DIR__ . '/../helpers/IdGenerator.php';
require_once __DIR__ . '/../helpers/CnjValidator.php';
require_once __DIR__ . '/../helpers/TextFormatter.php';
require_once __DIR__ . '/../helpers/AlocacaoTarefasPerfisHelper.php';
require_once __DIR__ . '/../helpers/CartorioTarefaStatusPrincipalHelper.php';
require_once __DIR__ . '/../helpers/ParteDocumentoLock.php';
require_once __DIR__ . '/../helpers/GuiasCadastroTransactionalGuard.php';
require_once __DIR__ . '/../helpers/GuiasIdempotencia.php';

final class GuiasService
{
    private bool $idempotencyReplayed = false;
    private PDO $connection;
    private GuiasRepository $repository;
    private GuiasSubtarefasRepository $subtarefasRepository;
    private GuiasAlocadosRepository $alocadosRepository;
    private AlocacoesRegrasRepository $alocacoesRegrasRepository;
    private ProcessosRepository $processosRepository;
    private ProcessosPartesRepository $processosPartesRepository;
    private PartesRepository $partesRepository;
    private ClassesRepository $classesRepository;
    private SalarioMinimoRepository $salarioMinimoRepository;
    private TaskMovementEventRecorder $eventRecorder;

    private const REGRA_ALOCAR_GUIAS = 'ALLOCATE-GUIAS';

    private const REGIMES_VALIDOS = ['Aberto', 'Semiaberto', 'Fechado'];

    public function __construct(PDO $connection)
    {
        $this->connection = $connection;
        $this->repository = new GuiasRepository($connection);
        $this->subtarefasRepository = new GuiasSubtarefasRepository($connection);
        $this->alocadosRepository = new GuiasAlocadosRepository($connection);
        $this->alocacoesRegrasRepository = new AlocacoesRegrasRepository($connection);
        $this->processosRepository = new ProcessosRepository($connection);
        $this->processosPartesRepository = new ProcessosPartesRepository($connection);
        $this->partesRepository = new PartesRepository($connection);
        $this->classesRepository = new ClassesRepository($connection);
        $this->salarioMinimoRepository = new SalarioMinimoRepository($connection);
        $this->eventRecorder = new TaskMovementEventRecorder();
    }

    /**
     * Calcula o valor da pena de multa em reais: (salário mínimo na data do fato × dias_multa) / 30.
     * Retorna o valor numérico para persistência em guias.valor_multa ou null se não houver salário vigente.
     */
    private function calcularValorPenaMulta(string $dataFato, int $diasMulta): ?float
    {
        if ($dataFato === '' || $diasMulta <= 0) {
            return null;
        }
        $salario = $this->salarioMinimoRepository->getValorPorData($dataFato);
        if ($salario === null) {
            return null;
        }
        return round(($salario * $diasMulta) / 30, 2);
    }

    /**
     * Calcula o valor para exibição, sem alterar a guia durante consultas.
     */
    private function preencherValorMultaParaExibicao(array $guia): array
    {
        $idGuia = trim((string) ($guia['id'] ?? $guia['IdGuia'] ?? ''));
        $dataFato = trim((string) ($guia['data_fato'] ?? ''));
        $diasMulta = isset($guia['dias_multa']) && $guia['dias_multa'] !== null ? (int) $guia['dias_multa'] : 0;
        $valorAtual = $guia['valor_multa'] ?? null;
        $valorAusente = $valorAtual === null || $valorAtual === '';

        if ($idGuia === '' || $dataFato === '' || $diasMulta <= 0 || !$valorAusente) {
            return $guia;
        }

        $valorCalculado = $this->calcularValorPenaMulta($dataFato, $diasMulta);
        if ($valorCalculado === null) {
            return $guia;
        }

        $guia['valor_multa'] = $valorCalculado;
        return $guia;
    }

    public function listGuias(array $filters, int $limit, int $offset): array
    {
        $rows = $this->repository->fetchList($filters, $limit, $offset);
        foreach ($rows as $i => $row) {
            $rows[$i] = $this->preencherValorMultaParaExibicao($row);
            $row = $rows[$i];
            $idGuia = (string) ($row['IdGuia'] ?? '');
            if ($idGuia !== '') {
                $rows[$i]['Subtarefas'] = $this->subtarefasRepository->findPendenteOuEmAndamentoByGuiaId($idGuia);
                $rows[$i]['SubtarefasAll'] = $this->subtarefasRepository->findByGuiaId($idGuia);
                $alocadosRaw = $this->alocadosRepository->findByGuiaId($idGuia);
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
                    static $order = ['rule' => 0, 'all' => 1, 'specific' => 2];
                    return ($order[$a['tipo']] ?? 9) <=> ($order[$b['tipo']] ?? 9);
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

    public function getTipoCounts(array $filters): array
    {
        return $this->repository->countByTipo($filters);
    }

    public function find(string $id): ?array
    {
        $guia = $this->repository->findById($id);
        if ($guia === null) {
            return null;
        }

        return $this->preencherValorMultaParaExibicao($guia);
    }

    /**
     * Verifica se já existe guia com o mesmo número do processo, mesmo denunciado (réu) e mesmo tipo.
     */
    public function existsGuiaComMesmoProcessoDenunciadoTipo(string $numeroProcesso, string $denunciado, string $tipo): bool
    {
        return $this->repository->existsByProcessoDenunciadoTipo($numeroProcesso, $denunciado, $tipo);
    }

    public function create(array $payload, ?string $authenticatedActorId = null): string
    {
        $this->idempotencyReplayed = false;
        if (ParteDocumentoLock::isConnectionUnsafe($this->connection)) throw new RuntimeException('Conexão indisponível para cadastro ou edição de guia.');
        $numero = trim((string) ($payload['numero_processo'] ?? $payload['processo'] ?? ''));
        if (!preg_match('/^(?:\d{20}|\d{7}-\d{2}\.\d{4}\.\d\.\d{2}\.\d{4})$/D', $numero)) {
            throw new InvalidArgumentException('Informe o número do processo no formato CNJ completo.');
        }
        CnjValidator::digits20OrThrow($numero);
        $regime = trim((string) ($payload['regime'] ?? ''));
        if ($regime !== '' && !in_array($regime, self::REGIMES_VALIDOS, true)) {
            throw new InvalidArgumentException('Regime inválido. Use: Aberto, Semiaberto ou Fechado.');
        }
        $parte = trim((string) ($payload['parte_id'] ?? $payload['reu_id'] ?? ''));
        $nome = trim((string) ($payload['denunciado'] ?? ''));
        $cpfInformado = trim((string) ($payload['cpf'] ?? ''));
        if ($parte === '' && $nome === '' && $cpfInformado === '') throw new InvalidArgumentException('Informe ou selecione a pessoa.');
        if ($parte === '' && $cpfInformado === '' && ($payload['confirmar_nova_pessoa'] ?? false) !== true) {
            throw new InvalidArgumentException('Selecione uma pessoa existente ou confirme o cadastro de uma nova pessoa.');
        }
        $key = strtolower(trim((string)($payload['idempotency_key'] ?? '')));
        // Attribution and idempotency scope must come from the validated session,
        // never from client-controlled form data.
        $actor = trim((string) ($authenticatedActorId ?? ($_SESSION['id_usuario'] ?? '')));
        if ($actor !== '' && strlen($actor) > 30) throw new InvalidArgumentException('Usuário autenticado inválido.');
        if ($key !== '' && ($actor === '' || preg_match('/^[a-f0-9]{64}$/D', $key) !== 1)) throw new InvalidArgumentException('Chave de envio inválida.');
        $hash = $key !== '' ? GuiasIdempotencia::payloadHash($payload) : '';
        $cpf = preg_replace('/\D+/', '', (string) ($payload['cpf'] ?? '')) ?? '';
        if (trim((string) ($payload['cpf'] ?? '')) !== '' && !Security::validarCPF($cpf)) {
            throw new InvalidArgumentException('CPF inválido. Verifique os dígitos.');
        }
        return $this->comTravaCpf($cpf, fn(): string => $this->executarTransacaoCadastroEdicao(function () use ($payload, $key, $actor, $hash): string {
            if ($key === '') return $this->createTransacional($payload, null, $actor);
            $candidate = IdGenerator::generateUniquePrefixedId($this->connection, $this->repository->getTableName(), 'id', 'GUI', 30);
            $reservation = GuiasIdempotencia::reserve($this->connection, $actor, $key, $hash, $candidate);
            $this->idempotencyReplayed = $reservation['replayed'];
            if ($reservation['replayed']) return $reservation['id'];
            return $this->createTransacional($payload, $candidate, $actor);
        }, $key !== '', $cpf !== ''));
    }

    /** A trava coordena somente os escritores que usam este protocolo. */
    private function comTravaCpf(string $cpf, callable $operation): mixed
    {
        if ($cpf !== '' && $this->connection->inTransaction()) throw new RuntimeException('Conexão indisponível para cadastro de guia.');
        return ParteDocumentoLock::run($this->connection, 'CPF', $cpf, $operation);
    }

    public function wasIdempotencyReplay(): bool { return $this->idempotencyReplayed; }

    /** A resposta de criação/replay não deve atualizar a guia após o commit. */
    public function findForCreateResponse(string $id): ?array { return $this->repository->findById($id); }

    private function createTransacional(array $payload, ?string $reservedId = null, ?string $actorId = null): string
    {
        $numeroProcesso = trim((string) ($payload['numero_processo'] ?? $payload['processo'] ?? ''));
        if ($numeroProcesso === '') {
            throw new InvalidArgumentException('O número do processo é obrigatório.');
        }

        $digits = preg_replace('/\D+/', '', $numeroProcesso);
        $numeroFormatado = strlen($digits) === 20 ? $this->formatarCNJ($digits) : $numeroProcesso;

        $parteId = trim((string) ($payload['parte_id'] ?? $payload['reu_id'] ?? ''));
        $denunciado = trim((string) ($payload['denunciado'] ?? ''));
        if ($denunciado !== '') {
            $denunciado = TextFormatter::formatProperName($denunciado, 255);
        }
        $tipo = trim((string) ($payload['tipo'] ?? 'Guia - Tipo não informado'));
        if ($tipo === '') {
            $tipo = 'Guia - Tipo não informado';
        }

        $regime = trim((string) ($payload['regime'] ?? ''));
        if ($regime !== '' && !in_array($regime, self::REGIMES_VALIDOS, true)) {
            throw new InvalidArgumentException('Regime inválido. Use: Aberto, Semiaberto ou Fechado.');
        }

        $dataFato = $this->parseDate($payload['data_fato'] ?? null);
        if ($dataFato !== null && $dataFato > date('Y-m-d')) {
            throw new InvalidArgumentException('A data do fato deve ser anterior à data de hoje.');
        }

        [$parteId, $denunciado] = $this->resolverParteCriacao($parteId, $denunciado, $payload, $actorId);

        $processoId = null;
        $classeCodigo = trim((string) ($payload['classe_codigo'] ?? ''));
        $classeDescricao = trim((string) ($payload['classe_descricao'] ?? $payload['classe'] ?? ''));
        if ($classeCodigo !== '' && strlen($digits) === 20) {
            $classeNome = $classeDescricao !== '' ? TextFormatter::formatProperName($classeDescricao, 200) : $classeCodigo;
            $classeId = $this->classesRepository->ensureClass($classeCodigo, $classeNome);
            $processoId = $this->processosRepository->ensureProcess($numeroFormatado, $classeId, $dataFato, null);
        } elseif (strlen($digits) === 20) {
            $processoId = $this->processosRepository->ensureProcess($numeroFormatado, null, $dataFato, null);
        }

        if ($parteId !== '' && $processoId !== null) {
            $existente = $this->processosPartesRepository->findByProcessoAndParte($processoId, $parteId);
            if ($existente === null) {
                $this->processosPartesRepository->addParte(
                    $processoId,
                    $parteId,
                    ProcessosPartesRepository::TIPO_SENTENCIADO,
                    ProcessosPartesRepository::POLO_PASSIVO
                );
            }
        }

        if ($denunciado === '' && $parteId !== '') {
            $parte = $this->partesRepository->findById($parteId);
            $denunciado = $parte !== null ? trim((string) ($parte['nome_completo'] ?? '')) : '';
        }

        $idGuia = $reservedId ?? IdGenerator::generateUniquePrefixedId(
            $this->connection,
            $this->repository->getTableName(),
            'id',
            'GUI',
            30
        );

        $row = [
            'id' => $idGuia,
            'numero_processo' => $numeroFormatado,
            'processo_id' => $processoId ?? $payload['processo_id'] ?? null,
            'denunciado' => $denunciado !== '' ? $denunciado : null,
            'parte_id' => $parteId !== '' ? $parteId : null,
            'tipo' => $tipo,
            'etapa' => null,
            'status' => 'pendente',
            'regime' => $regime !== '' ? $regime : null,
            'data_fato' => $dataFato,
            'dias_multa' => isset($payload['dias_multa']) ? (int) $payload['dias_multa'] : null,
            'observacoes' => null,
            'user_cadastro' => trim((string) ($payload['usuario_cadastro_id'] ?? '')),
        ];
        if ($row['user_cadastro'] === '') {
            $row['user_cadastro'] = null;
        }
        $usuarioCadastroId = trim((string) ($payload['usuario_cadastro_id'] ?? ''));
        if ($usuarioCadastroId !== '') {
            $row['criado_por'] = $usuarioCadastroId;
        }

        if ($row['data_fato'] !== null && isset($row['dias_multa']) && (int) $row['dias_multa'] > 0) {
            $valorMulta = $this->calcularValorPenaMulta((string) $row['data_fato'], (int) $row['dias_multa']);
            if ($valorMulta !== null) {
                $row['valor_multa'] = $valorMulta;
            }
        }

        $this->repository->insert($row);

        $regraRow = $this->alocacoesRegrasRepository->findByRegra(self::REGRA_ALOCAR_GUIAS);
        $usuarioIdRegra = ($regraRow !== null) ? trim((string) ($regraRow['usuario_id'] ?? '')) : '';

        $chefiaCadastro = $usuarioCadastroId !== ''
            && AlocacaoTarefasPerfisHelper::usuarioComPerfilChefiaSemAutoalocacao($usuarioCadastroId);
        $chefiaRegra = $usuarioIdRegra !== ''
            && AlocacaoTarefasPerfisHelper::usuarioComPerfilChefiaSemAutoalocacao($usuarioIdRegra);

        // Cadastrante: normalmente autoalocado como `all`; se for o mesmo usuário da regra ALLOCATE-GUIAS, usar `rule`
        // (evita duplicata e exibe chip “regra” conforme o cartório).
        if ($usuarioCadastroId !== '' && !$chefiaCadastro) {
            $mesmoUsuarioDaRegra = $usuarioIdRegra !== '' && $usuarioIdRegra === $usuarioCadastroId;
            try {
                if ($mesmoUsuarioDaRegra) {
                    if (!$chefiaRegra) {
                        $this->alocadosRepository->addAlocado($idGuia, $usuarioCadastroId, GuiasAlocadosRepository::TIPO_RULE);
                    }
                } else {
                    $this->alocadosRepository->addAlocado($idGuia, $usuarioCadastroId, GuiasAlocadosRepository::TIPO_ALL);
                }
            } catch (LimiteAlocadosException $e) {
                // limite já atingido ou duplicata, ignorar
            }
        }

        // Servidor definido na regra (outra pessoa além do cadastrante já coberto acima)
        if ($usuarioIdRegra !== '' && !$chefiaRegra && $usuarioIdRegra !== $usuarioCadastroId) {
            try {
                $this->alocadosRepository->addAlocado($idGuia, $usuarioIdRegra, GuiasAlocadosRepository::TIPO_RULE);
            } catch (LimiteAlocadosException $e) {
                // limite ou duplicata
            }
        }

        AlocacaoTarefasPerfisHelper::registrarAlocacoesDirecionadasNoCadastro(
            $this->connection,
            $usuarioCadastroId,
            $payload,
            function (string $uid) use ($idGuia): void {
                try {
                    $this->alocadosRepository->addAlocado($idGuia, $uid, GuiasAlocadosRepository::TIPO_SPECIFIC);
                } catch (LimiteAlocadosException $e) {
                    // limite ou duplicata
                }
            }
        );

        $repo = $this->subtarefasRepository;
        $repo->create($idGuia, $repo::TIPO_ORDEM_1, 1, 'em_andamento', null);
        $repo->create($idGuia, $repo::TIPO_ORDEM_2, 2, 'pendente', null);
        $repo->create($idGuia, $repo::TIPO_ORDEM_3, 3, 'pendente', null);
        $repo->create($idGuia, $repo::TIPO_ORDEM_4, 4, 'pendente', null);
        $repo->create($idGuia, $repo::TIPO_ORDEM_5, 5, 'pendente', null);
        $repo->create($idGuia, $repo::TIPO_ORDEM_6, 6, 'pendente', null);
        $repo->create($idGuia, $repo::TIPO_ORDEM_7, 7, 'pendente', null);
        $repo->create($idGuia, $repo::TIPO_ORDEM_8, 8, 'pendente', null);

        $this->repository->update($idGuia, ['status' => 'pendente']);

        $initialRuleOwner = null;
        $persistedAllocations = $this->alocadosRepository->findResponsibilityAssignments($idGuia);
        foreach ($persistedAllocations as $allocation) {
            if (trim((string) ($allocation['tipo'] ?? '')) === GuiasAlocadosRepository::TIPO_RULE) {
                $initialRuleOwner = trim((string) ($allocation['usuario_id'] ?? '')) ?: null;
                if ($initialRuleOwner !== null) break;
            }
        }
        $responsibleId = $initialRuleOwner;
        $this->recordTaskMovement('created', $idGuia, null, 'cadastro', null, 'pendente', trim((string) $actorId), $responsibleId, $processoId !== null ? (string) $processoId : null, 'create:' . $idGuia);
        foreach ($persistedAllocations as $allocation) {
            $assignedUserId = trim((string) ($allocation['usuario_id'] ?? ''));
            $allocationType = trim((string) ($allocation['tipo'] ?? ''));
            if ($assignedUserId === '') continue;
            $source = match ($allocationType) {
                GuiasAlocadosRepository::TIPO_RULE => 'rule',
                GuiasAlocadosRepository::TIPO_ALL => 'automatic',
                default => 'manual',
            };
            $ruleCode = $source === 'rule' ? self::REGRA_ALOCAR_GUIAS : null;
            $this->recordTaskMovement('assigned', $idGuia, null, 'alocacao', null, 'assigned', trim((string) $actorId), $assignedUserId, $processoId !== null ? (string) $processoId : null, 'create-allocation:' . $assignedUserId . ':' . $allocationType, $source, $ruleCode);
        }
        $initialStage = $this->subtarefasRepository->findByGuiaIdEOrdem($idGuia, 1);
        if ($initialStage !== null) {
            $this->recordTaskMovement('stage_started', $idGuia, (string) $initialStage['id'], (string) $initialStage['tipo'], null, (string) $initialStage['status'], trim((string) $actorId), $responsibleId !== '' ? $responsibleId : null, $processoId !== null ? (string) $processoId : null, 'stage-start:create:' . (string) $initialStage['id']);
        }

        // Se o cadastro já veio com data_fato e dias_multa, concluir a subtarefa 1 e ativar a 2
        $this->sincronizarDetalhamentoAposUpdate($idGuia, trim((string) $actorId));
        $this->applyRuleForCurrentStage($idGuia, trim((string) $actorId), $processoId !== null ? (string) $processoId : null);

        return $idGuia;
    }

    public function update(string $id, array $payload, ?string $actorId = null): bool
    {
        $actorId = trim((string) ($actorId ?? ($_SESSION['id_usuario'] ?? '')));
        if ($actorId !== '') $payload['usuario_id'] = $actorId;
        return $this->executarTransacaoCadastroEdicao(fn(): bool => $this->updateTransacional($id, $payload));
    }

    /** @return array{string, string} */
    private function resolverParteCriacao(string $parteId, string $nome, array $payload, ?string $actorId = null): array
    {
        $cpf = preg_replace('/\D+/', '', (string) ($payload['cpf'] ?? '')) ?? '';
        if ($cpf !== '') {
            $ids = $this->buscarPartesPorCpfCanonico($cpf);
            if (count($ids) > 1) throw new InvalidArgumentException('CPF associado a mais de uma pessoa. Corrija o cadastro antes de continuar.');
            if ($ids !== []) {
                if ($parteId !== '' && $parteId !== (string) $ids[0]) throw new InvalidArgumentException('CPF não corresponde à pessoa selecionada.');
                $parteId = (string) $ids[0];
            } elseif ($parteId !== '') {
                throw new InvalidArgumentException('CPF não corresponde à pessoa selecionada.');
            }
        }
        if ($parteId !== '') {
            $parte = $this->partesRepository->findById($parteId);
            if ($parte === null) throw new InvalidArgumentException('Pessoa selecionada não encontrada.');
            return [$parteId, trim((string) $parte['nome_completo'])];
        }
        if ($nome === '') throw new InvalidArgumentException('Informe o nome da pessoa.');
        if ($cpf === '' && ($payload['confirmar_nova_pessoa'] ?? false) !== true) {
            throw new InvalidArgumentException('Selecione uma pessoa existente ou confirme o cadastro de uma nova pessoa.');
        }
        $parteId = $this->partesRepository->insert(['nome_completo' => $nome, 'cpf' => $cpf], $actorId);
        if ($cpf !== '') {
            $statement = $this->connection->prepare("SELECT COUNT(*) FROM partes_documentos WHERE parte_id = ? AND UPPER(tipo) = 'CPF' AND numero = ?");
            $statement->execute([$parteId, $cpf]);
            if ((int) $statement->fetchColumn() !== 1) throw new RuntimeException('Persistência do documento não confirmada.');
        }
        return [$parteId, $nome];
    }

    /** @return list<string> */
    private function buscarPartesPorCpfCanonico(string $cpf): array
    {
        $ids = [];
        try {
            $statement = $this->connection->prepare(
                "SELECT id FROM partes WHERE REGEXP_REPLACE(COALESCE(cpf, ''), '[^0-9]', '') = ? "
                . "UNION SELECT parte_id FROM partes_documentos WHERE UPPER(tipo) = 'CPF' "
                . "AND REGEXP_REPLACE(COALESCE(numero, ''), '[^0-9]', '') = ?"
            );
            $statement->execute([$cpf, $cpf]);
            $ids = $statement->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable) {
            // Fallback para servidores sem REGEXP_REPLACE: normaliza em PHP
            // para manter o mesmo contrato de ParteDocumentoHelper.
            foreach ($this->connection->query("SELECT id, cpf FROM partes WHERE cpf IS NOT NULL AND cpf <> ''")->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (ParteDocumentoHelper::normalizarNumero('CPF', (string) ($row['cpf'] ?? '')) === $cpf) {
                    $ids[] = (string) $row['id'];
                }
            }
            foreach ($this->connection->query("SELECT parte_id, numero FROM partes_documentos WHERE UPPER(tipo) = 'CPF'")->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (ParteDocumentoHelper::normalizarNumero('CPF', (string) ($row['numero'] ?? '')) === $cpf) {
                    $ids[] = (string) $row['parte_id'];
                }
            }
        }

        $ids = array_values(array_unique(array_filter(array_map('strval', $ids), static fn(string $id): bool => trim($id) !== '')));
        return $ids;
    }

    /** @template T @param callable():T $operation @return T */
    private function executarTransacaoCadastroEdicao(callable $operation, bool $idempotency = false, bool $documentos = false): mixed
    {
        if (ParteDocumentoLock::isConnectionUnsafe($this->connection)) {
            throw new RuntimeException('Conexão indisponível para cadastro ou edição de guia.');
        }
        if ($this->connection->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            return $this->executarTransacaoCadastroEdicaoInterna($operation, null, $idempotency, $documentos);
        }
        $timeout = $this->connection->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn();
        if (!is_numeric($timeout) || (int)$timeout < 1) throw new RuntimeException('Timeout de linha inválido.');
        $timeout = (int)$timeout;
        $failure = null;
        $result = null;
        $restored = false;
        $restore = function () use ($timeout, &$restored): void {
            try {
                if ($this->connection->exec('SET SESSION innodb_lock_wait_timeout = ' . $timeout) === false) throw new RuntimeException('Não foi possível restaurar timeout de linha.');
                $restored = true;
            } catch (Throwable $e) {
                ParteDocumentoLock::markConnectionUnsafe($this->connection);
                throw $e;
            }
        };
        try {
            if ($this->connection->exec('SET SESSION innodb_lock_wait_timeout = ' . min(5, $timeout)) === false) {
                throw new RuntimeException('Não foi possível limitar espera de linha.');
            }
            $result = $this->executarTransacaoCadastroEdicaoInterna($operation, $restore, $idempotency, $documentos);
        } catch (Throwable $e) {
            $failure = $e;
        } finally {
            try {
                if (!$restored) $restore();
            } catch (Throwable $restoreFailure) {
                ParteDocumentoLock::markConnectionUnsafe($this->connection);
                if ($failure === null) $failure = $restoreFailure;
                else error_log('GuiasService: restauração de timeout de linha não confirmada.');
            }
        }
        if ($failure !== null) throw $failure;
        return $result;
    }

    /** @template T @param callable():T $operation @return T */
    private function executarTransacaoCadastroEdicaoInterna(callable $operation, ?callable $beforeCommit = null, bool $idempotency = false, bool $documentos = false): mixed
    {
        if ($this->connection->inTransaction()) {
            throw new RuntimeException('Cadastro e edição de guias exigem transação própria.');
        }
        if (!$this->connection->beginTransaction()) {
            throw new RuntimeException('Não foi possível iniciar a transação de guia.');
        }
        try {
            GuiasCadastroTransactionalGuard::requireTransactionalTables($this->connection, $idempotency, $documentos);
            $result = $operation();
            if ($result === false) {
                try {
                    if (!$this->connection->rollBack()) throw new RuntimeException('Não foi possível reverter a transação de guia.');
                } catch (Throwable $rollbackFailure) {
                    ParteDocumentoLock::markConnectionUnsafe($this->connection);
                    throw $rollbackFailure;
                }
                return false;
            }
            try {
                if ($beforeCommit !== null) $beforeCommit();
                if (!$this->connection->commit()) throw new RuntimeException('Não foi possível confirmar a transação de guia.');
            } catch (Throwable $commitFailure) {
                ParteDocumentoLock::markConnectionUnsafe($this->connection);
                throw $commitFailure;
            }
            return $result;
        } catch (Throwable $e) {
            try {
                if ($this->connection->inTransaction() && !$this->connection->rollBack()) throw new RuntimeException('Rollback não confirmado.');
            } catch (Throwable $rollbackFailure) {
                ParteDocumentoLock::markConnectionUnsafe($this->connection);
                error_log('GuiasService: rollback não confirmado.');
            }
            throw $e;
        }
    }

    private function updateTransacional(string $id, array $payload): bool
    {
        if (trim($id) === '') {
            throw new InvalidArgumentException('O identificador informado é inválido.');
        }

        $usuarioId = trim((string) ($payload['usuario_id'] ?? ''));
        unset($payload['usuario_id']);

        $allowed = [
            'denunciado', 'tipo', 'etapa', 'status',
            'regime', 'data_fato', 'dias_multa', 'observacoes', 'user_cadastro',
        ];
        $filtered = [];
        foreach ($allowed as $key) {
            if (array_key_exists($key, $payload)) {
                $filtered[$key] = $payload[$key];
            }
        }
        if (isset($filtered['denunciado']) && is_string($filtered['denunciado']) && $filtered['denunciado'] !== '') {
            $filtered['denunciado'] = TextFormatter::formatProperName($filtered['denunciado'], 255);
        }
        if (isset($filtered['regime'])) {
            $regime = trim((string) $filtered['regime']);
            if ($regime !== '' && !in_array($regime, self::REGIMES_VALIDOS, true)) {
                throw new InvalidArgumentException('Regime inválido. Use: Aberto, Semiaberto ou Fechado.');
            }
            $filtered['regime'] = $regime !== '' ? $regime : null;
        }
        if (isset($filtered['data_fato'])) {
            $filtered['data_fato'] = $this->parseDate($filtered['data_fato']);
            if ($filtered['data_fato'] !== null && $filtered['data_fato'] > date('Y-m-d')) {
                throw new InvalidArgumentException('A data do fato não pode ser futura.');
            }
        }
        if (array_key_exists('dias_multa', $filtered)) {
            $dm = $filtered['dias_multa'];
            if ($dm === null || $dm === '') {
                $filtered['dias_multa'] = null;
            } else {
                $filtered['dias_multa'] = (int) $dm;
            }
        }
        // The regular editor cannot reassign the guide's process/person. Keep
        // those identities stable instead of silently changing the guide row
        // while leaving processo-partes relations untouched.
        $current = $this->repository->lockForUpdate($id);
        if ($current === null) return false;
        $this->assertGuideIdentityUnchanged($payload, $current);
        if ($filtered === []) return false;
        if ($usuarioId !== '') {
            try {
                $alreadyAllocated = false;
                foreach ($this->alocadosRepository->findByGuiaId($id) as $allocated) {
                    if (trim((string) ($allocated['usuario_id'] ?? '')) === $usuarioId) {
                        $alreadyAllocated = true;
                        break;
                    }
                }
                $allocationId = $this->alocadosRepository->addAlocado($id, $usuarioId);
                if (!$alreadyAllocated) {
                    $this->recordTaskMovement(
                        'assigned', $id, null, 'alocacao', null, 'assigned',
                        $usuarioId, $usuarioId, isset($current['processo_id']) ? (string) $current['processo_id'] : null,
                        'assign:' . $allocationId, 'manual'
                    );
                }
            } catch (LimiteAlocadosException $e) {
                // O limite de alocação é uma condição de negócio tolerada.
            }
        }
        $this->repository->update($id, $filtered);
        if (array_key_exists('status', $filtered)) {
            $before = trim((string) ($current['status'] ?? ''));
            $after = trim((string) $filtered['status']);
            if ($before !== $after) {
                if ($usuarioId === '') throw new InvalidArgumentException('Usuário autenticado necessário para alterar o status da guia.');
                $eventType = mb_strtolower($after, 'UTF-8') === 'cancelada' ? 'cancelled' : 'status_changed';
                $this->recordTaskMovement($eventType, $id, null, 'cadastro', $before, $after, $usuarioId, $this->responsibleForGuide($id), isset($current['processo_id']) ? (string) $current['processo_id'] : null, 'update-status:' . (string) ($current['updated_at'] ?? $id));
            }
        }
        if (array_key_exists('data_fato', $filtered) || array_key_exists('dias_multa', $filtered)) {
            $guia = $this->repository->findById($id);
            if ($guia !== null && isset($guia['data_fato']) && $guia['data_fato'] !== null && $guia['data_fato'] !== ''
                && isset($guia['dias_multa']) && (int) $guia['dias_multa'] > 0) {
                $valorMulta = $this->calcularValorPenaMulta((string) $guia['data_fato'], (int) $guia['dias_multa']);
            } else {
                $valorMulta = null;
            }
            $this->repository->update($id, ['valor_multa' => $valorMulta]);
            $this->sincronizarDetalhamentoAposUpdate($id, $usuarioId);
        }
        return true;
    }

    /** @param array<string, mixed> $payload @param array<string, mixed> $current */
    private function assertGuideIdentityUnchanged(array $payload, array $current): void
    {
        if (array_key_exists('numero_processo', $payload)) {
            // Compare canonical digits without revalidating legacy rows; this
            // editor must preserve the current identity even if old data needs
            // a separate repair.
            $requested = CnjValidator::onlyDigits(trim((string) $payload['numero_processo']));
            $existing = CnjValidator::onlyDigits(trim((string) ($current['numero_processo'] ?? '')));
            if ($requested !== $existing) {
                throw new InvalidArgumentException('O processo da guia não pode ser alterado nesta edição.');
            }
        }

        foreach (['processo_id' => 'processo_id', 'parte_id' => 'parte_id', 'reu_id' => 'parte_id'] as $field => $currentField) {
            if (!array_key_exists($field, $payload)) continue;
            $requested = trim((string) ($payload[$field] ?? ''));
            $existing = trim((string) ($current[$currentField] ?? ''));
            if ($requested !== $existing) {
                throw new InvalidArgumentException('O processo ou a pessoa vinculada à guia não pode ser alterado nesta edição.');
            }
        }
        if (array_key_exists('parte_id', $payload) && array_key_exists('reu_id', $payload)
            && trim((string) ($payload['parte_id'] ?? '')) !== trim((string) ($payload['reu_id'] ?? ''))) {
            throw new InvalidArgumentException('Os identificadores de pessoa informados são incompatíveis.');
        }
    }

    /**
     * Se o cadastro da guia tiver data_fato e dias_multa preenchidos e a subtarefa atual for ordem 1 (Detalhamento),
     * conclui a subtarefa 1 e ativa a ordem 2, para que a subtarefa de Detalhamento não fique pendente à toa.
     */
    private function sincronizarDetalhamentoAposUpdate(string $idGuia, string $usuarioId = ''): void
    {
        $guia = $this->repository->findById($idGuia);
        if ($guia === null) {
            return;
        }
        $dataFato = isset($guia['data_fato']) && $guia['data_fato'] !== null && $guia['data_fato'] !== '' ? trim((string) $guia['data_fato']) : '';
        $diasMulta = isset($guia['dias_multa']) && $guia['dias_multa'] !== null ? (int) $guia['dias_multa'] : 0;
        if ($dataFato === '' || $diasMulta <= 0) {
            return;
        }

        $ordem1 = $this->subtarefasRepository->findByGuiaIdEOrdem($idGuia, 1);
        if ($ordem1 === null) {
            return;
        }
        $status1 = trim((string) ($ordem1['status'] ?? ''));
        if ($status1 !== 'pendente' && $status1 !== 'em_andamento') {
            return;
        }
        if (trim($usuarioId) === '') {
            throw new InvalidArgumentException('Usuário autenticado necessário para avançar automaticamente as etapas da guia.');
        }
        $ordem2Antes = $this->subtarefasRepository->findByGuiaIdEOrdem($idGuia, 2);
        $guiaAntes = $guia;

        $nomeUsuario = '';
        if ($usuarioId !== '') {
            $stmt = $this->connection->prepare('SELECT `nome`, `sobrenome` FROM `usuarios` WHERE `id_usuario` = :id LIMIT 1');
            $stmt->bindValue(':id', $usuarioId);
            $stmt->execute();
            $u = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($u !== false) {
                $nome = trim((string) ($u['nome'] ?? ''));
                $sobrenome = trim((string) ($u['sobrenome'] ?? ''));
                $nomeUsuario = $sobrenome !== '' ? $nome . ' ' . $sobrenome : $nome;
            }
        }

        $dadosEspecificos = json_encode(array_filter([
            'data_fato' => $dataFato,
            'dias_multa' => $diasMulta,
            'nome' => $nomeUsuario,
            'usuario_id' => $usuarioId,
        ], static function ($v) { return $v !== '' && $v !== null; }));

        $subtarefa1Id = (string) ($ordem1['id'] ?? '');
        if ($subtarefa1Id !== '') {
            $this->subtarefasRepository->atualizarDadosEspecificos($subtarefa1Id, $dadosEspecificos);
            $this->subtarefasRepository->marcarConcluida($subtarefa1Id);
        }

        $ordem2 = $this->subtarefasRepository->findByGuiaIdEOrdem($idGuia, 2);
        if ($ordem2 !== null) {
            $this->subtarefasRepository->atualizarStatus((string) $ordem2['id'], 'em_andamento');
        }
        $updatePayload = ['status' => 'em_andamento'];
        $valorMulta = $this->calcularValorPenaMulta($dataFato, $diasMulta);
        if ($valorMulta !== null) {
            $updatePayload['valor_multa'] = $valorMulta;
        }
        $this->repository->update($idGuia, $updatePayload);
        $this->applyRuleForCurrentStage($idGuia, trim($usuarioId), isset($guiaAntes['processo_id']) ? (string) $guiaAntes['processo_id'] : null);

        $ordem1Depois = $this->subtarefasRepository->findByGuiaIdEOrdem($idGuia, 1);
        if ($ordem1Depois !== null && trim((string) ($ordem1Depois['status'] ?? '')) === 'concluida'
            && $status1 !== 'concluida') {
            $subtarefaId = (string) ($ordem1Depois['id'] ?? '');
            if ($subtarefaId !== '') {
                $this->recordTaskMovement(
                    'stage_completed', $idGuia, $subtarefaId, (string) ($ordem1Depois['tipo'] ?? ''),
                    $status1, 'concluida', trim($usuarioId), $this->responsibleForGuide($idGuia),
                    isset($guiaAntes['processo_id']) ? (string) $guiaAntes['processo_id'] : null,
                    'auto-detail:complete:' . $subtarefaId . ':' . (string) ($ordem1['updated_at'] ?? $ordem1['created_at'] ?? 'new')
                );
            }
        }

        $ordem2Depois = $this->subtarefasRepository->findByGuiaIdEOrdem($idGuia, 2);
        if ($ordem2Antes !== null && $ordem2Depois !== null
            && trim((string) ($ordem2Antes['status'] ?? '')) !== 'em_andamento'
            && trim((string) ($ordem2Depois['status'] ?? '')) === 'em_andamento') {
            $subtarefaId = (string) ($ordem2Depois['id'] ?? '');
            if ($subtarefaId !== '') {
                $this->recordTaskMovement(
                    'stage_started', $idGuia, $subtarefaId, (string) ($ordem2Depois['tipo'] ?? ''),
                    trim((string) ($ordem2Antes['status'] ?? '')), 'em_andamento', trim($usuarioId),
                    $this->responsibleForGuide($idGuia), isset($guiaAntes['processo_id']) ? (string) $guiaAntes['processo_id'] : null,
                    'auto-detail:start:' . $subtarefaId . ':' . (string) ($ordem2Antes['updated_at'] ?? $ordem2Antes['created_at'] ?? 'new')
                );
            }
        }

        $guiaDepois = $this->repository->findById($idGuia);
        $statusAntes = trim((string) ($guiaAntes['status'] ?? ''));
        $statusDepois = trim((string) ($guiaDepois['status'] ?? ''));
        if ($statusAntes !== $statusDepois) {
            $this->recordTaskMovement(
                'status_changed', $idGuia, null, 'cadastro', $statusAntes, $statusDepois, trim($usuarioId),
                $this->responsibleForGuide($idGuia), isset($guiaAntes['processo_id']) ? (string) $guiaAntes['processo_id'] : null,
                'auto-detail:status:' . (string) ($guiaAntes['updated_at'] ?? $idGuia)
            );
        }
    }

    public function cancel(string $id, ?string $actorId = null): bool
    {
        if (trim($id) === '') {
            throw new InvalidArgumentException('O identificador informado é inválido.');
        }
        $actorId = trim((string) $actorId);
        if ($actorId === '') throw new InvalidArgumentException('Usuário autenticado necessário para cancelar a guia.');
        if ($this->connection->inTransaction()) throw new RuntimeException('Cancelamento requer transação própria.');
        $this->connection->beginTransaction();
        try {
            $row = $this->repository->lockForUpdate($id);
            if ($row === null) throw new InvalidArgumentException('Guia não encontrada.');
            $before = (string) ($row['status'] ?? '');
            if ($before === 'cancelada') { $this->connection->commit(); return true; }
            if (!$this->repository->update($id, ['status' => 'cancelada'])) throw new RuntimeException('Não foi possível cancelar a guia.');
            $this->recordTaskMovement('cancelled', $id, null, 'cadastro', $before, 'cancelada', $actorId, $this->responsibleForGuide($id), isset($row['processo_id']) ? (string) $row['processo_id'] : null, 'cancel:' . (string) ($row['updated_at'] ?? $id));
            $this->connection->commit();
            return true;
        } catch (Throwable $exception) {
            if ($this->connection->inTransaction()) $this->connection->rollBack();
            throw $exception;
        }
    }

    public function delete(string $id): array
    {
        if (trim($id) === '') {
            throw new InvalidArgumentException('O identificador informado é inválido.');
        }

        if ($this->connection->inTransaction()) {
            throw new RuntimeException('Exclusão requer conexão sem transação anterior.');
        }
        $this->connection->beginTransaction();
        try {
            $lock = $this->connection->prepare('SELECT `id` FROM `guias` WHERE `id` = :id FOR UPDATE');
            $lock->execute([':id' => $id]);
            $exists = $lock->fetchColumn() !== false;
            $lock->closeCursor();
            $messages = [];
            if ($exists) {
                foreach ($this->subtarefasRepository->findByGuiaId($id) as $subtask) {
                    $type = trim((string) ($subtask['tipo'] ?? 'subtarefa'));
                    if ($type !== '') $messages[] = 'Subtarefa excluída: ' . str_replace('_', ' ', $type) . '.';
                }
                $this->subtarefasRepository->deleteByGuiaId($id);
                $this->alocadosRepository->deleteByGuiaId($id);
                if (!$this->repository->delete($id)) {
                    throw new RuntimeException('Não foi possível excluir a guia bloqueada.');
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

    /**
     * Conclui a subtarefa. Retorna array com chave valor_multa_calculado (valor formatado em R$) quando
     * o sistema calcular automaticamente a pena de multa (ordem 1 concluída com data_fato e dias_multa).
     *
     * @return array{valor_multa_calculado?: string}
     */
    public function concluirSubtarefa(string $subtarefaId, ?string $dadosJson = null, ?string $usuarioIdDashboard = null): array
    {
        if ($this->connection->inTransaction()) {
            throw new RuntimeException('A conclusão da guia deve controlar sua própria transação.');
        }

        require_once __DIR__ . '/../helpers/CartorioSubtarefaUsuarioSessao.php';
        $dadosJson = CartorioSubtarefaUsuarioSessao::mergeDadosEspecificosComSessao($this->connection, $dadosJson);
        $inicial = $this->subtarefasRepository->findById($subtarefaId);
        $guiaId = trim((string) ($inicial['guia_id'] ?? ''));
        if ($inicial === null || $guiaId === '') {
            throw new InvalidArgumentException('Subtarefa ou guia não encontrada.');
        }

        $this->connection->beginTransaction();
        try {
            $guia = $this->repository->lockForUpdate($guiaId);
            $atual = $this->subtarefasRepository->findById($subtarefaId);
            if ($guia === null || $atual === null || trim((string) ($atual['guia_id'] ?? '')) !== $guiaId) {
                throw new InvalidArgumentException('Subtarefa ou guia não encontrada.');
            }
            $guiaStatus = trim((string) ($guia['status'] ?? ''));
            $ordem = (int) ($atual['ordem'] ?? 0);
            $tipoSubtarefa = trim((string) ($atual['tipo'] ?? ''));
            $isExpedicaoGuia = $tipoSubtarefa === 'expedicao_guia';
            $status = trim((string) ($atual['status'] ?? ''));
            if ($ordem < 1 || $ordem > 8) {
                throw new InvalidArgumentException('Ordem da subtarefa inválida.');
            }
            if (($ordem === 3) !== $isExpedicaoGuia) {
                throw new InvalidArgumentException('Tipo ou ordem da etapa de expedição da guia inválido.');
            }
            if ($status === 'concluida') {
                if ($ordem === 8 && $guiaStatus !== 'concluída') {
                    throw new RuntimeException('Estado inconsistente da conclusão da guia.');
                }
                $this->connection->commit();
                return $ordem === 8
                    ? ['tarefa_principal_concluida' => true, 'tarefa_principal_mensagem' => 'A guia já foi concluída.']
                    : ['tarefa_principal_concluida' => false];
            }
            if (in_array($guiaStatus, ['cancelada', 'concluída'], true)) {
                throw new InvalidArgumentException('Não é possível alterar subtarefas desta guia.');
            }
            if (!in_array($status, ['pendente', 'em_andamento'], true)) {
                throw new InvalidArgumentException('Esta subtarefa não pode ser concluída.');
            }

            $etapas = $this->subtarefasRepository->findByGuiaId($guiaId);
            for ($anterior = 1; $anterior < $ordem; $anterior++) {
                $encontrada = false;
                foreach ($etapas as $etapa) {
                    if ((int) ($etapa['ordem'] ?? 0) !== $anterior) {
                        continue;
                    }
                    $estado = trim((string) ($etapa['status'] ?? ''));
                    $permitida = $estado === 'concluida'
                        || ($anterior === 1 && $estado === GuiasSubtarefasRepository::STATUS_CANCELADA)
                        || ($anterior === 2 && $estado === GuiasSubtarefasRepository::STATUS_PULADA);
                    if (!$permitida) {
                        throw new InvalidArgumentException('Conclua as etapas anteriores da guia primeiro.');
                    }
                    $encontrada = true;
                }
                if (!$encontrada) {
                    throw new InvalidArgumentException('Etapa anterior da guia não encontrada.');
                }
            }

            $dados = $dadosJson === null || $dadosJson === '' ? [] : json_decode($dadosJson, true);
            if (!is_array($dados)) {
                throw new InvalidArgumentException('Dados da subtarefa inválidos.');
            }
            if ($ordem === 1 && trim((string) ($dados['data_fato'] ?? '')) !== '') {
                $data = trim((string) $dados['data_fato']);
                $dt = DateTime::createFromFormat('!Y-m-d', $data);
                if ($dt === false || $dt->format('Y-m-d') !== $data) {
                    throw new InvalidArgumentException('A data do fato informada é inválida.');
                }
                if ($dt >= (new DateTime('today'))->modify('-10 days')) {
                    throw new InvalidArgumentException('A data do fato deve ser anterior aos últimos 10 dias (não pode ser de hoje, futura ou dentro desse período).');
                }
            }
            if ($ordem === 3) {
                $tipoGuia = trim((string) ($dados['tipo_guia'] ?? ''));
                if (!in_array($tipoGuia, ['Guia de Execução Definitiva', 'Guia de Recolhimento Provisória', 'Guia de Recolhimento Definitiva'], true)) {
                    throw new InvalidArgumentException($tipoGuia === '' ? 'Selecione o tipo da guia expedida.' : 'Tipo de guia inválido. Selecione uma opção permitida.');
                }
            }
            if ($ordem === 5) {
                $juntada = mb_strtolower(trim((string) ($dados['tipo_juntada'] ?? '')), 'UTF-8');
                $juntada = str_replace(['á', 'à', 'â', 'ã', 'ä'], 'a', $juntada);
                if (!in_array($juntada, ['automatica', 'manual'], true)) {
                    throw new InvalidArgumentException($juntada === '' ? 'Selecione o tipo de juntada (automática ou manual).' : 'Tipo de juntada inválido. Selecione automática ou manual.');
                }
            }
            if ($ordem === 6) {
                $quantidade = filter_var($dados['qtd_docs'] ?? null, FILTER_VALIDATE_INT);
                if ($quantidade === false || $quantidade < 4) {
                    throw new InvalidArgumentException('Informe no mínimo 4 documentos.');
                }
            }
            if ($ordem === 7) {
                $tipoEnvio = trim((string) ($dados['tipo_envio'] ?? ''));
                $destinatario = trim((string) ($dados['destinatario'] ?? ''));
                if (!in_array($tipoEnvio, ['E-mail', 'Malote Digital', 'PJe', 'eSAJ', 'ePROC'], true)
                    || !in_array($destinatario, ['VEP', 'SEEU'], true)) {
                    throw new InvalidArgumentException('Selecione um tipo de envio e destinatário válidos.');
                }
            }

            $usuarioId = trim((string) ($usuarioIdDashboard ?? $_SESSION['id_usuario'] ?? ''));
            if ($usuarioId === '') throw new RuntimeException('Usuário autenticado obrigatório para registrar a movimentação da guia.');
            if ($isExpedicaoGuia && $usuarioId === '') {
                throw new RuntimeException('Usuário autenticado obrigatório para registrar expedição da guia.');
            }
            $resultado = $this->concluirSubtarefaInterna($subtarefaId, $dadosJson);
            $this->applyRuleForCurrentStage($guiaId, $usuarioId, isset($guia['processo_id']) ? (string) $guia['processo_id'] : null);
            $this->recordTaskMovement(
                'stage_completed', $guiaId, $subtarefaId, $tipoSubtarefa,
                $status, 'concluida', $usuarioId,
                $this->responsibleForGuide($guiaId), isset($guia['processo_id']) ? (string) $guia['processo_id'] : null,
                'stage:' . (string) ($atual['updated_at'] ?? $subtarefaId)
            );
            $beforeStages = [];
            foreach ($etapas as $stageRow) $beforeStages[(string) ($stageRow['id'] ?? '')] = $stageRow;
            foreach ($this->subtarefasRepository->findByGuiaId($guiaId) as $stageRow) {
                $stageId = (string) ($stageRow['id'] ?? '');
                if ($stageId === '') continue;
                $previous = $beforeStages[$stageId] ?? null;
                $previousStatus = trim((string) ($previous['status'] ?? ''));
                $currentStatus = trim((string) ($stageRow['status'] ?? ''));
                if ($currentStatus !== 'em_andamento' || $previousStatus === 'em_andamento') continue;
                $this->recordTaskMovement(
                    'stage_started', $guiaId, $stageId, (string) ($stageRow['tipo'] ?? ''),
                    $previous !== null ? $previousStatus : null, $currentStatus, $usuarioId,
                    $this->responsibleForGuide($guiaId), isset($guia['processo_id']) ? (string) $guia['processo_id'] : null,
                    'stage-start:' . $stageId . ':' . (string) ($previous['updated_at'] ?? $previous['created_at'] ?? 'new')
                );
            }
            $guiaApos = $this->repository->findById($guiaId);
            $statusGuiaAnterior = trim((string) ($guia['status'] ?? ''));
            $statusGuiaNovo = trim((string) ($guiaApos['status'] ?? $statusGuiaAnterior));
            if ($statusGuiaAnterior !== $statusGuiaNovo) {
                $this->recordTaskMovement(
                    'status_changed', $guiaId, null, 'cadastro', $statusGuiaAnterior, $statusGuiaNovo,
                    $usuarioId, $this->responsibleForGuide($guiaId), isset($guia['processo_id']) ? (string) $guia['processo_id'] : null,
                    'parent-status:' . (string) ($guia['updated_at'] ?? $guiaId)
                );
            }
            if ($isExpedicaoGuia) {
                // The generic stage_completed event above is the sole source for
                // guide expedition history and keeps actor, assignee and process linked.
            }
            if ($usuarioId !== '') {
                require_once __DIR__ . '/DashboardResumoService.php';
                DashboardResumoService::registrarConclusao($this->connection, ['id' => $subtarefaId, 'status' => $status], 'guias', 'CARTORIO', $usuarioId);
            }
            $this->connection->commit();
            return $resultado;
        } catch (Throwable $e) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $e;
        }
    }

    private function concluirSubtarefaInterna(string $subtarefaId, ?string $dadosJson = null): array
    {
        require_once __DIR__ . '/../helpers/CartorioSubtarefaUsuarioSessao.php';
        $dadosJson = CartorioSubtarefaUsuarioSessao::mergeDadosEspecificosComSessao($this->connection, $dadosJson);

        $tiposGuiaPermitidos = [
            'Guia de Execução Definitiva',
            'Guia de Recolhimento Provisória',
            'Guia de Recolhimento Definitiva',
        ];

        $subtarefa = $this->subtarefasRepository->findById($subtarefaId);
        if ($subtarefa === null) {
            throw new InvalidArgumentException('Subtarefa não encontrada.');
        }

        $ordem = (int) ($subtarefa['ordem'] ?? 0);
        $guiaId = trim((string) ($subtarefa['guia_id'] ?? ''));
        $resultado = [];

        if ($guiaId === '') {
            throw new InvalidArgumentException('Guia da subtarefa não identificada.');
        }

        $usuarioIdMovimentacao = null;
        $dadosArray = [];
        if ($dadosJson !== null && $dadosJson !== '') {
            $dadosArray = json_decode($dadosJson, true);
            if (is_array($dadosArray)) {
                $usuarioIdMovimentacao = trim((string) ($dadosArray['usuario_id'] ?? ''));
            }
        }
        if ($usuarioIdMovimentacao !== null && $usuarioIdMovimentacao !== '') {
            try {
                $this->alocadosRepository->addAlocado($guiaId, $usuarioIdMovimentacao);
            } catch (LimiteAlocadosException $e) {
                // Limite atingido; erros de persistência precisam reverter a transação.
            }
        }

        if ($ordem === 2 && (!isset($dadosArray['valor_multa']) || $dadosArray['valor_multa'] === '' || $dadosArray['valor_multa'] === null)) {
            $guia = $this->repository->findById($guiaId);
            if ($guia !== null && isset($guia['valor_multa']) && $guia['valor_multa'] !== null && $guia['valor_multa'] !== '') {
                $dadosArray['valor_multa'] = 'R$ ' . number_format((float) $guia['valor_multa'], 2, ',', '.');
                $dadosJson = json_encode($dadosArray);
            }
        }

        if ($dadosJson !== null && $dadosJson !== '') {
            $this->subtarefasRepository->atualizarDadosEspecificos($subtarefaId, $dadosJson);
        }

        $this->subtarefasRepository->marcarConcluida($subtarefaId);

        if ($ordem === 1) {
            $dataFato = isset($dadosArray['data_fato']) ? trim((string) $dadosArray['data_fato']) : '';
            $diasMulta = isset($dadosArray['dias_multa']) ? (int) $dadosArray['dias_multa'] : 0;
            if ($dataFato !== '') {
                $dtFato = \DateTime::createFromFormat('Y-m-d', $dataFato);
                if ($dtFato === false) {
                    throw new InvalidArgumentException('A data do fato informada é inválida.');
                }
                $hoje = new \DateTime('today');
                $limiteInferior = (clone $hoje)->modify('-10 days');
                if ($dtFato >= $limiteInferior) {
                    throw new InvalidArgumentException('A data do fato deve ser anterior aos últimos 10 dias (não pode ser de hoje, futura ou dentro desse período).');
                }
            }
            $temDados = $dataFato !== '' && $diasMulta > 0;
            $guia = $this->repository->findById($guiaId);
            if ($temDados && $guia !== null) {
                $payloadGuia = ['data_fato' => $dataFato, 'dias_multa' => $diasMulta];
                $valorMulta = $this->calcularValorPenaMulta($dataFato, $diasMulta);
                if ($valorMulta !== null) {
                    $payloadGuia['valor_multa'] = $valorMulta;
                    $resultado['valor_multa_calculado'] = 'R$ ' . number_format($valorMulta, 2, ',', '.');
                }
                $this->repository->update($guiaId, $payloadGuia);
            }
            if ($temDados) {
                $proxima = $this->subtarefasRepository->findByGuiaIdEOrdem($guiaId, 2);
                if ($proxima !== null) {
                    $this->subtarefasRepository->atualizarStatus((string) $proxima['id'], 'em_andamento');
                }
            } else {
                $ordem2 = $this->subtarefasRepository->findByGuiaIdEOrdem($guiaId, 2);
                if ($ordem2 !== null) {
                    $this->subtarefasRepository->atualizarStatus((string) $ordem2['id'], GuiasSubtarefasRepository::STATUS_PULADA);
                }
                $ordem3 = $this->subtarefasRepository->findByGuiaIdEOrdem($guiaId, 3);
                if ($ordem3 !== null) {
                    $this->subtarefasRepository->atualizarStatus((string) $ordem3['id'], 'em_andamento');
                }
            }
            $this->repository->update($guiaId, ['status' => 'em_andamento']);
            $resultado['tarefa_principal_concluida'] = false;
            return $resultado;
        }

        if ($ordem < 8) {
            if ($ordem === 3) {
                $tipoGuiaRaw = trim((string) ($dadosArray['tipo_guia'] ?? ''));
                if ($tipoGuiaRaw === '') {
                    throw new InvalidArgumentException('Selecione o tipo da guia expedida.');
                }
                if (!in_array($tipoGuiaRaw, $tiposGuiaPermitidos, true)) {
                    throw new InvalidArgumentException('Tipo de guia inválido. Selecione uma opção permitida.');
                }
                $this->repository->update($guiaId, ['tipo' => $tipoGuiaRaw]);
            }
            if ($ordem === 5) {
                $tipoJuntadaRaw = trim((string) ($dadosArray['tipo_juntada'] ?? ''));
                if ($tipoJuntadaRaw === '') {
                    throw new InvalidArgumentException('Selecione o tipo de juntada (automática ou manual).');
                }
                $tipoJuntadaNormalizado = str_replace(['á', 'à', 'â', 'ã', 'ä'], 'a', mb_strtolower($tipoJuntadaRaw, 'UTF-8'));
                if (!in_array($tipoJuntadaNormalizado, ['automatica', 'manual'], true)) {
                    throw new InvalidArgumentException('Tipo de juntada inválido. Selecione automática ou manual.');
                }
            }
            $proximaOrdem = $ordem + 1;
            $proxima = $this->subtarefasRepository->findByGuiaIdEOrdem($guiaId, $proximaOrdem);
            if ($proxima !== null) {
                $statusProx = trim((string) ($proxima['status'] ?? ''));
                if ($statusProx !== 'concluida' && $statusProx !== GuiasSubtarefasRepository::STATUS_PULADA) {
                    $this->subtarefasRepository->atualizarStatus((string) $proxima['id'], 'em_andamento');
                } else {
                    $next = $proximaOrdem + 1;
                    while ($next <= 8) {
                        $seg = $this->subtarefasRepository->findByGuiaIdEOrdem($guiaId, $next);
                        if ($seg !== null && trim((string) ($seg['status'] ?? '')) !== 'concluida' && trim((string) ($seg['status'] ?? '')) !== GuiasSubtarefasRepository::STATUS_PULADA) {
                            $this->subtarefasRepository->atualizarStatus((string) $seg['id'], 'em_andamento');
                            break;
                        }
                        $next++;
                    }
                }
            }
            $this->repository->update($guiaId, ['status' => 'em_andamento']);
            $resultado['tarefa_principal_concluida'] = false;
        } else {
            $this->repository->update($guiaId, ['status' => 'concluída']);
            $guia = $this->repository->findById($guiaId);
            $processo = trim((string) ($guia['numero_processo'] ?? ''));
            $tipo = trim((string) ($guia['tipo'] ?? ''));
            $denunciado = trim((string) ($guia['denunciado'] ?? ''));
            $resultado['tarefa_principal_concluida'] = true;
            $resultado['tarefa_principal_mensagem'] =
                'Tarefa principal concluída automaticamente: guia do processo '
                . ($processo !== '' ? $processo : 'não informado')
                . ' (' . ($tipo !== '' ? $tipo : 'tipo não informado')
                . ' - ' . ($denunciado !== '' ? $denunciado : 'denunciado não informado') . ').';
        }

        return $resultado;
    }

    public function cancelarSubtarefa(string $subtarefaId, ?string $actorId = null): void
    {
        if ($this->connection->inTransaction()) {
            throw new RuntimeException('O cancelamento da guia deve controlar sua própria transação.');
        }
        $inicial = $this->subtarefasRepository->findById($subtarefaId);
        if ($inicial === null) {
            throw new InvalidArgumentException('Subtarefa não encontrada.');
        }
        $guiaId = trim((string) ($inicial['guia_id'] ?? ''));
        $actorId = trim((string) $actorId);
        if ($actorId === '') throw new InvalidArgumentException('Usuário autenticado necessário para cancelar a etapa da guia.');
        if ($guiaId === '') {
            throw new InvalidArgumentException('Guia da subtarefa não identificada.');
        }

        $this->connection->beginTransaction();
        try {
            $guia = $this->repository->lockForUpdate($guiaId);
            $subtarefa = $this->subtarefasRepository->findById($subtarefaId);
            if ($guia === null || $subtarefa === null || trim((string) ($subtarefa['guia_id'] ?? '')) !== $guiaId) {
                throw new InvalidArgumentException('Subtarefa ou guia não encontrada.');
            }
            if ((int) ($subtarefa['ordem'] ?? 0) !== 1) {
                throw new InvalidArgumentException('Apenas a subtarefa "Detalhamento de informações" pode ser cancelada.');
            }
            if (in_array(trim((string) ($guia['status'] ?? '')), ['cancelada', 'concluída'], true)) {
                throw new InvalidArgumentException('Não é possível alterar subtarefas desta guia.');
            }
            $status = trim((string) ($subtarefa['status'] ?? ''));
            if ($status === GuiasSubtarefasRepository::STATUS_CANCELADA) {
                $this->connection->commit();
                return;
            }
            if (!in_array($status, ['pendente', 'em_andamento'], true)) {
                throw new InvalidArgumentException('Esta subtarefa não pode ser cancelada.');
            }

            $stageSnapshot = $this->subtarefasRepository->findByGuiaId($guiaId);
            $this->subtarefasRepository->atualizarStatus($subtarefaId, GuiasSubtarefasRepository::STATUS_CANCELADA);
            $this->recordTaskMovement(
                'cancelled', $guiaId, $subtarefaId, (string) ($subtarefa['tipo'] ?? ''),
                $status, 'cancelada', $actorId, $this->responsibleForGuide($guiaId),
                isset($guia['processo_id']) ? (string) $guia['processo_id'] : null,
                'cancel-stage:' . (string) ($subtarefa['updated_at'] ?? $subtarefaId)
            );
            $ordem2 = $this->subtarefasRepository->findByGuiaIdEOrdem($guiaId, 2);
            if ($ordem2 !== null) {
                $this->subtarefasRepository->atualizarStatus((string) $ordem2['id'], GuiasSubtarefasRepository::STATUS_PULADA);
            }
            $ordem3 = $this->subtarefasRepository->findByGuiaIdEOrdem($guiaId, 3);
            if ($ordem3 !== null) {
                $this->subtarefasRepository->atualizarStatus((string) $ordem3['id'], 'em_andamento');
            }
            $this->repository->update($guiaId, ['status' => 'em_andamento']);
            $statusGuiaAnterior = trim((string) ($guia['status'] ?? ''));
            if ($statusGuiaAnterior !== 'em_andamento') {
                $this->recordTaskMovement('status_changed', $guiaId, null, 'cadastro', $statusGuiaAnterior, 'em_andamento', $actorId, $this->responsibleForGuide($guiaId), isset($guia['processo_id']) ? (string) $guia['processo_id'] : null, 'parent-status:' . (string) ($guia['updated_at'] ?? $guiaId));
            }
            $previousById = [];
            foreach ($stageSnapshot as $stageRow) $previousById[(string) ($stageRow['id'] ?? '')] = $stageRow;
            foreach ($this->subtarefasRepository->findByGuiaId($guiaId) as $stageRow) {
                $stageId = (string) ($stageRow['id'] ?? '');
                $previous = $previousById[$stageId] ?? null;
                $previousStatus = trim((string) ($previous['status'] ?? ''));
                $currentStatus = trim((string) ($stageRow['status'] ?? ''));
                if ($stageId === '' || $currentStatus !== 'em_andamento' || $previousStatus === 'em_andamento') continue;
                $this->recordTaskMovement('stage_started', $guiaId, $stageId, (string) ($stageRow['tipo'] ?? ''), $previous !== null ? $previousStatus : null, $currentStatus, $actorId, $this->responsibleForGuide($guiaId), isset($guia['processo_id']) ? (string) $guia['processo_id'] : null, 'stage-start:cancel:' . $stageId . ':' . (string) ($previous['updated_at'] ?? $previous['created_at'] ?? 'new'));
            }
            $this->connection->commit();
        } catch (Throwable $e) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $e;
        }
    }

    public function criarPrimeiraSubtarefa(string $guiaId, ?string $usuarioId = null): void
    {
        $guiaId = trim($guiaId);
        if ($guiaId === '') {
            throw new InvalidArgumentException('Identificador da guia é obrigatório.');
        }
        if ($this->connection->inTransaction()) {
            throw new RuntimeException('A inicialização das subtarefas deve controlar sua própria transação.');
        }

        $this->connection->beginTransaction();
        try {
            // Lock before reading subtasks: completion/cancellation use this same
            // parent row to serialize every state transition for the guide.
            $guia = $this->repository->lockForUpdate($guiaId);
            if ($guia === null) {
                throw new InvalidArgumentException('Guia não encontrada.');
            }
            $statusGuia = trim((string) ($guia['status'] ?? ''));
            if (in_array($statusGuia, ['cancelada', 'concluída'], true)) {
                throw new InvalidArgumentException('Não é possível criar ou ativar subtarefas de uma guia encerrada.');
            }

            $dadosGuia = $this->repository->findById($guiaId) ?? $guia;
            $guiaComValor = $this->preencherValorMultaParaExibicao($dadosGuia);
            if (($guiaComValor['valor_multa'] ?? null) !== ($dadosGuia['valor_multa'] ?? null)) {
                $this->repository->update($guiaId, ['valor_multa' => $guiaComValor['valor_multa']]);
            }
            $existentes = $this->subtarefasRepository->findByGuiaId($guiaId);
            if (count($existentes) === 0) {
                $this->subtarefasRepository->ensureOitoSubtarefas($guiaId);
                $todas = $this->subtarefasRepository->findByGuiaId($guiaId);
                $status = CartorioTarefaStatusPrincipalHelper::principalStatusPadrao(
                    $todas,
                    ['concluida', GuiasSubtarefasRepository::STATUS_PULADA],
                    'concluída'
                );
                $this->repository->update($guiaId, ['status' => $status]);
            } else {
                $ordem1 = $this->subtarefasRepository->findByGuiaIdEOrdem($guiaId, 1);
                if ($ordem1 !== null && trim((string) ($ordem1['status'] ?? '')) !== 'concluida' && trim((string) ($ordem1['status'] ?? '')) !== GuiasSubtarefasRepository::STATUS_CANCELADA) {
                    $this->subtarefasRepository->atualizarStatus((string) $ordem1['id'], 'em_andamento');
                }
                $todas = $this->subtarefasRepository->findByGuiaId($guiaId);
                $status = CartorioTarefaStatusPrincipalHelper::principalStatusPadrao(
                    $todas,
                    ['concluida', GuiasSubtarefasRepository::STATUS_PULADA],
                    'concluída'
                );
                $this->repository->update($guiaId, ['status' => $status]);
            }

            if ($usuarioId !== null && trim($usuarioId) !== '') {
                try {
                    $this->alocadosRepository->addAlocado($guiaId, trim($usuarioId));
                } catch (LimiteAlocadosException $e) {
                    // Atingir o limite é permitido; persistência inválida deve reverter.
                }
            }
            $previousById = [];
            foreach ($existentes as $stageRow) $previousById[(string) ($stageRow['id'] ?? '')] = $stageRow;
            foreach ($this->subtarefasRepository->findByGuiaId($guiaId) as $stageRow) {
                $stageId = (string) ($stageRow['id'] ?? '');
                $previous = $previousById[$stageId] ?? null;
                $previousStatus = trim((string) ($previous['status'] ?? ''));
                $currentStatus = trim((string) ($stageRow['status'] ?? ''));
                if ($stageId === '' || $currentStatus !== 'em_andamento' || $previousStatus === 'em_andamento') continue;
                $this->recordTaskMovement(
                    'stage_started', $guiaId, $stageId, (string) ($stageRow['tipo'] ?? ''),
                    $previous !== null ? $previousStatus : null, $currentStatus, trim((string) ($usuarioId ?? '')),
                    $this->responsibleForGuide($guiaId), isset($guia['processo_id']) ? (string) $guia['processo_id'] : null,
                    'stage-start:init:' . $stageId . ':' . (string) ($previous['updated_at'] ?? $previous['created_at'] ?? 'new')
                );
            }
            $this->connection->commit();
        } catch (Throwable $e) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $e;
        }
    }

    private function normalizeTipoAlocado(string $tipo): string
    {
        $t = trim($tipo);
        if ($t === GuiasAlocadosRepository::TIPO_RULE || $t === 'rule') {
            return 'rule';
        }
        if ($t === GuiasAlocadosRepository::TIPO_ALL || $t === 'all') {
            return 'all';
        }
        return 'specific';
    }

    public function removeAlocado(string $alocadoId, string $requestUserId, bool $isGestao): bool
    {
        $alocadoId     = trim($alocadoId);
        $requestUserId = trim($requestUserId);
        if ($alocadoId === '' || $requestUserId === '') {
            return false;
        }
        return $this->executarTransacaoCadastroEdicao(function () use ($alocadoId, $requestUserId, $isGestao): bool {
            $read = $this->connection->prepare(
                'SELECT a.guia_id,a.usuario_id,a.tipo,g.processo_id FROM guias_alocados a '
                . 'JOIN guias g ON g.id=a.guia_id WHERE a.id=:id LIMIT 1 FOR UPDATE'
            );
            $read->execute([':id' => $alocadoId]);
            $row = $read->fetch(PDO::FETCH_ASSOC);
            if (!$row) return false;
            $allocationType = trim((string) ($row['tipo'] ?? ''));
            $allocationSource = match ($allocationType) {
                GuiasAlocadosRepository::TIPO_RULE => 'rule',
                GuiasAlocadosRepository::TIPO_ALL => 'automatic',
                default => 'manual',
            };
            $allocationRule = $allocationSource === 'rule' ? $this->ruleCodeForCurrentStage((string) $row['guia_id']) : null;
            if (!$this->alocadosRepository->deleteByIdForActor($alocadoId, $requestUserId, $isGestao)) return false;
            $remaining = null;
            foreach ($this->alocadosRepository->findResponsibilityAssignments((string) $row['guia_id']) as $allocation) {
                $remaining = trim((string) ($allocation['usuario_id'] ?? '')) ?: null;
                if ($remaining !== null) break;
            }
            $this->recordTaskMovement(
                'assigned', (string) $row['guia_id'], null, 'alocacao', 'assigned', $remaining !== null ? 'assigned' : 'unassigned',
                $requestUserId, $remaining,
                isset($row['processo_id']) ? (string) $row['processo_id'] : null,
                'unassign:' . $alocadoId, $allocationSource, $allocationRule, (string) ($row['usuario_id'] ?? '') ?: null
            );
            return true;
        });
    }

    public function alocarUsuarioDirecionado(string $guiaId, string $targetUsuarioId, string $actorId): void
    {
        $guiaId = trim($guiaId);
        if ($guiaId === '') {
            throw new InvalidArgumentException('Identificador da guia inválido.');
        }
        $this->executarTransacaoCadastroEdicao(function () use ($guiaId, $targetUsuarioId, $actorId): bool {
            $row = $this->repository->lockForUpdate($guiaId);
            if ($row === null) throw new InvalidArgumentException('Guia não encontrada.');
            $st = trim((string) ($row['status'] ?? ''));
            if (in_array($st, ['cancelada', 'concluída'], true)) {
                throw new InvalidArgumentException('Não é possível alterar alocações neste status.');
            }
            $targetUsuarioId = trim($targetUsuarioId);
            $alreadyAssigned = false;
            foreach ($this->alocadosRepository->findByGuiaId($guiaId) as $allocated) {
                if (trim((string) ($allocated['usuario_id'] ?? '')) === $targetUsuarioId) {
                    $alreadyAssigned = true;
                    break;
                }
            }
            $newAllocationId = null;
            AlocacaoTarefasPerfisHelper::registrarAlocacaoDirecionadaNaEdicao(
                $this->connection,
                $actorId,
                $targetUsuarioId,
                function (string $uid) use ($guiaId, &$newAllocationId): void {
                    $newAllocationId = $this->alocadosRepository->addAlocado($guiaId, $uid, GuiasAlocadosRepository::TIPO_SPECIFIC);
                },
                true
            );
            if (!$alreadyAssigned && is_string($newAllocationId) && $newAllocationId !== '') {
                $this->recordTaskMovement(
                    'assigned', $guiaId, null, 'alocacao', null, 'assigned',
                    $actorId, $targetUsuarioId, isset($row['processo_id']) ? (string) $row['processo_id'] : null,
                    'assign:' . $newAllocationId, 'manual'
                );
            }
            return true;
        });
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

    private function responsibleForGuide(string $guiaId): ?string
    {
        foreach ($this->alocadosRepository->findResponsibilityAssignments($guiaId) as $allocation) {
            if (trim((string) ($allocation['tipo'] ?? '')) !== GuiasAlocadosRepository::TIPO_RULE) continue;
            $userId = trim((string) ($allocation['usuario_id'] ?? ''));
            if ($userId !== '') return $userId;
        }
        $rule = $this->alocacoesRegrasRepository->findByRegra(self::REGRA_ALOCAR_GUIAS);
        $userId = trim((string) ($rule['usuario_id'] ?? ''));
        return $userId !== '' ? $userId : null;
    }

    private function ruleCodeForCurrentStage(string $guiaId): string
    {
        $rules = [
            GuiasSubtarefasRepository::TIPO_ORDEM_2 => 'ALLOCATE-GUIAS-CALCULO',
            GuiasSubtarefasRepository::TIPO_ORDEM_3 => 'ALLOCATE-GUIAS-EXPEDICAO',
            GuiasSubtarefasRepository::TIPO_ORDEM_4 => 'ALLOCATE-GUIAS-ASSINATURA',
            GuiasSubtarefasRepository::TIPO_ORDEM_5 => 'ALLOCATE-GUIAS-JUNTADA-AUTOMATICA',
            GuiasSubtarefasRepository::TIPO_ORDEM_6 => 'ALLOCATE-GUIAS-GERAR-PDF',
            GuiasSubtarefasRepository::TIPO_ORDEM_7 => 'ALLOCATE-GUIAS-ENVIO',
            GuiasSubtarefasRepository::TIPO_ORDEM_8 => 'ALLOCATE-GUIAS-JUNTADA-TERMO',
        ];
        foreach ($this->subtarefasRepository->findByGuiaId($guiaId) as $stage) {
            if (trim((string) ($stage['status'] ?? '')) !== 'em_andamento') continue;
            return $rules[trim((string) ($stage['tipo'] ?? ''))] ?? self::REGRA_ALOCAR_GUIAS;
        }
        return self::REGRA_ALOCAR_GUIAS;
    }

    private function applyRuleForCurrentStage(string $guiaId, string $actorId, ?string $processId): void
    {
        $rules = [
            GuiasSubtarefasRepository::TIPO_ORDEM_2 => 'ALLOCATE-GUIAS-CALCULO',
            GuiasSubtarefasRepository::TIPO_ORDEM_3 => 'ALLOCATE-GUIAS-EXPEDICAO',
            GuiasSubtarefasRepository::TIPO_ORDEM_4 => 'ALLOCATE-GUIAS-ASSINATURA',
            GuiasSubtarefasRepository::TIPO_ORDEM_5 => 'ALLOCATE-GUIAS-JUNTADA-AUTOMATICA',
            GuiasSubtarefasRepository::TIPO_ORDEM_6 => 'ALLOCATE-GUIAS-GERAR-PDF',
            GuiasSubtarefasRepository::TIPO_ORDEM_7 => 'ALLOCATE-GUIAS-ENVIO',
            GuiasSubtarefasRepository::TIPO_ORDEM_8 => 'ALLOCATE-GUIAS-JUNTADA-TERMO',
        ];
        foreach ($this->subtarefasRepository->findByGuiaId($guiaId) as $stage) {
            if (trim((string) ($stage['status'] ?? '')) !== 'em_andamento') continue;
            $ruleCode = $rules[trim((string) ($stage['tipo'] ?? ''))] ?? null;
            if ($ruleCode === null) return;
            // Remove somente a atribuição automática da etapa anterior. Vínculos
            // manuais continuam preservados quando a nova etapa não tem regra.
            $previous = null;
            foreach ($this->alocadosRepository->findResponsibilityAssignments($guiaId) as $allocation) {
                if (trim((string) ($allocation['tipo'] ?? '')) === GuiasAlocadosRepository::TIPO_RULE) { $previous = trim((string) ($allocation['usuario_id'] ?? '')) ?: null; break; }
            }
            $this->alocadosRepository->deleteRuleAlocadosByParentId($guiaId);
            require_once __DIR__ . '/CartorioAlocacaoRegrasService.php';
            $next = null;
            $persisted = false;
            $assigned = (new CartorioAlocacaoRegrasService($this->connection))->assignToTask($ruleCode, function (string $userId) use ($guiaId, &$next, &$persisted): void {
                $next = $userId;
                try {
                    $this->alocadosRepository->addAlocado($guiaId, $userId, GuiasAlocadosRepository::TIPO_RULE);
                    $persisted = true;
                } catch (LimiteAlocadosException) {
                    // A regra automática nunca deve bloquear a operação da guia.
                }
            });
            if ($assigned && $persisted && $next !== null && $next !== $previous) {
                $this->recordTaskMovement('assigned', $guiaId, (string) ($stage['id'] ?? ''), 'alocacao', $previous !== null ? 'assigned' : null, 'assigned', $actorId, $next, $processId, 'rule:' . $ruleCode . ':' . bin2hex(random_bytes(8)), 'rule', $ruleCode, $previous);
            } elseif ($previous !== null && (!$assigned || !$persisted || $next === null)) {
                $this->recordTaskMovement('assigned', $guiaId, (string) ($stage['id'] ?? ''), 'alocacao', 'assigned', 'unassigned', $actorId, null, $processId, 'rule-clear:' . $ruleCode . ':' . bin2hex(random_bytes(8)), 'rule', $ruleCode, $previous);
            }
            return;
        }
    }

    private function recordTaskMovement(string $event, string $entityId, ?string $subtaskId, ?string $stage, ?string $from, ?string $to, string $actorId, ?string $responsibleId, ?string $processId, ?string $operationToken = null, ?string $allocationSource = null, ?string $allocationRule = null, ?string $previousResponsibleId = null): void
    {
        if ($actorId === '') throw new InvalidArgumentException('Usuário autenticado necessário para registrar a movimentação da guia.');
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $occurredAt = $now->format('Y-m-d\TH:i:s.u\Z');
        $this->eventRecorder->record($this->connection, [
            'entity_type' => 'guia', 'entity_id' => $entityId, 'subtask_id' => $subtaskId,
            'event' => $event, 'stage' => $stage, 'from' => $from, 'to' => $to,
            'user_id' => $actorId, 'responsible_user_id' => $responsibleId, 'process_id' => $processId,
            'previous_responsible_user_id' => $previousResponsibleId, 'allocation_source' => $allocationSource, 'allocation_rule' => $allocationRule,
            'occurred_at_utc' => $occurredAt,
            'idempotency_key' => hash('sha256', implode('|', ['guia', $entityId, $subtaskId ?? '', $event, $stage ?? '', $from ?? '', $to ?? '', $operationToken ?? $occurredAt])),
        ]);
    }

}
