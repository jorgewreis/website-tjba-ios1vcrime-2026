<?php
declare(strict_types=1);

require_once __DIR__ . '/../repositories/SalaAudienciasPautaRepository.php';
require_once __DIR__ . '/SalaAudienciasPautaSequenceLock.php';
require_once __DIR__ . '/../repositories/SalaAudienciasPautaAlocadosRepository.php';
require_once __DIR__ . '/../repositories/SalaAudienciasPautaParteRepository.php';
require_once __DIR__ . '/../repositories/SalaAudienciasTiposRepository.php';
require_once __DIR__ . '/../repositories/ProcessosRepository.php';
require_once __DIR__ . '/../repositories/ClassesRepository.php';
require_once __DIR__ . '/../repositories/PartesRepository.php';
require_once __DIR__ . '/../repositories/ProcessosPartesRepository.php';
require_once __DIR__ . '/../helpers/SalaAudienciasDuracaoEstimadaHelper.php';
require_once __DIR__ . '/../helpers/PrioridadesProcessuaisCatalog.php';
require_once __DIR__ . '/ProcessoPrioridadesService.php';
require_once __DIR__ . '/../helpers/AlocacaoTarefasPerfisHelper.php';
require_once __DIR__ . '/../helpers/ProcessoBlocoListagemHelper.php';
require_once __DIR__ . '/../helpers/ProcessoSetorAuthorization.php';
require_once __DIR__ . '/../helpers/TaskMovementEventRecorder.php';

final class PautaVinculoSetorNegado extends RuntimeException {}

final class SalaAudienciasPautaService
{
    private PDO $connection;
    private SalaAudienciasPautaRepository $pautaRepository;
    private SalaAudienciasPautaAlocadosRepository $alocadosRepository;
    private SalaAudienciasPautaParteRepository $parteRepository;
    private SalaAudienciasTiposRepository $tiposRepository;
    private ProcessosRepository $processosRepository;
    private ClassesRepository $classesRepository;
    private PartesRepository $partesRepository;
    private ProcessosPartesRepository $processosPartesRepository;
    private ?ProcessoPrioridadesService $processoPrioridadesService = null;
    private TaskMovementEventRecorder $movementEvents;

    public function __construct(PDO $connection)
    {
        $this->connection = $connection;
        $this->pautaRepository = new SalaAudienciasPautaRepository($connection);
        $this->alocadosRepository = new SalaAudienciasPautaAlocadosRepository($connection);
        $this->parteRepository = new SalaAudienciasPautaParteRepository($connection);
        $this->tiposRepository = new SalaAudienciasTiposRepository($connection);
        $this->processosRepository = new ProcessosRepository($connection);
        $this->classesRepository = new ClassesRepository($connection);
        $this->partesRepository = new PartesRepository($connection);
        $this->processosPartesRepository = new ProcessosPartesRepository($connection);
        $this->movementEvents = new TaskMovementEventRecorder();
    }

    public function listTiposAtivos(): array
    {
        return $this->tiposRepository->listAtivos();
    }

    public function list(array $filters, int $limit, int $offset): array
    {
        $rows = $this->pautaRepository->fetchList($filters, $limit, $offset);
        $pautaIds = array_values(array_filter(array_map(static function (array $row): string {
            return trim((string) ($row['id_pauta'] ?? ''));
        }, $rows), static function (string $id): bool {
            return $id !== '';
        }));
        $cumprimentosByPauta = $this->parteRepository->listCumprimentosByPautaIds($pautaIds);
        $alocadosByPauta = $this->alocadosRepository->findByPautaIds($pautaIds);
        foreach ($rows as $idx => $row) {
            $idPauta = trim((string) ($row['id_pauta'] ?? ''));
            $rows[$idx]['partes_cumprimento'] = $idPauta !== '' ? ($cumprimentosByPauta[$idPauta] ?? []) : [];
            $rawAl = $idPauta !== '' ? ($alocadosByPauta[$idPauta] ?? []) : [];
            $rows[$idx]['Alocados'] = $this->formatAlocadosPresentation($rawAl);
        }

        foreach ($rows as $idx => $row) {
            if (!isset($rows[$idx]['classe_processo']) || trim((string) $rows[$idx]['classe_processo']) === '') {
                $rows[$idx]['classe_processo'] = (string) ($row['classe_nome'] ?? '');
            }
        }
        $rows = ProcessoBlocoListagemHelper::appendBlocoData($this->connection, $rows);

        return [
            'rows' => $rows,
            'total' => $this->pautaRepository->count($filters),
            'statusCounts' => $this->pautaRepository->countByStatus($filters),
        ];
    }

    public function find(string $id): ?array
    {
        $row = $this->pautaRepository->findById($id);
        if ($row === null) {
            return null;
        }
        $idPauta = trim((string) ($row['id_pauta'] ?? ''));
        $byPauta = $idPauta !== '' ? $this->alocadosRepository->findByPautaIds([$idPauta]) : [];
        $rawAl = $idPauta !== '' ? ($byPauta[$idPauta] ?? []) : [];
        $row['Alocados'] = $this->formatAlocadosPresentation($rawAl);

        return $row;
    }

    public function addAlocadoUsuario(string $idPauta, string $usuarioAlvoId, ?string $actorId = null): void
    {
        $idPauta = trim($idPauta);
        $usuarioAlvoId = trim($usuarioAlvoId);
        $actorId = trim((string) $actorId);
        if ($actorId === '') throw new InvalidArgumentException('Usuário autenticado necessário para designar responsável.');
        if ($usuarioAlvoId === '') {
            throw new InvalidArgumentException('Usuário é obrigatório.');
        }
        $this->withAtomicMovement(function () use ($idPauta, $usuarioAlvoId, $actorId): void {
            $before = $this->connection->prepare('SELECT `id` FROM `sala_audiencias_pauta_alocados` WHERE `pauta_id`=:pauta AND `usuario_id`=:usuario LIMIT 1 FOR UPDATE');
            $before->execute([':pauta' => $idPauta, ':usuario' => $usuarioAlvoId]);
            if ($before->fetchColumn() !== false) return;
            $this->alocadosRepository->addAlocado($idPauta, $usuarioAlvoId, SalaAudienciasPautaAlocadosRepository::TIPO_SPECIFIC);
            $pauta = $this->pautaRepository->findById($idPauta);
            if ($pauta === null) throw new InvalidArgumentException('Audiência não encontrada.');
            $this->recordTaskMovement($idPauta, null, 'assigned', 'alocacao', null, 'assigned', $actorId, $usuarioAlvoId, (string) ($pauta['processo'] ?? ''), 'manual', null, null);
        });
    }

    public function removeAlocado(string $alocadoId, string $requestUserId, bool $isGestao): bool
    {
        $alocadoId = trim($alocadoId);
        $requestUserId = trim($requestUserId);
        if ($alocadoId === '' || $requestUserId === '') {
            return false;
        }

        return $this->withAtomicMovement(function () use ($alocadoId, $requestUserId, $isGestao): bool {
            $read = $this->connection->prepare('SELECT a.`pauta_id`,a.`usuario_id`,a.`tipo`,p.`processo` FROM `sala_audiencias_pauta_alocados` a JOIN `sala_audiencias_pauta` p ON p.`id_pauta`=a.`pauta_id` WHERE a.`id`=:id LIMIT 1 FOR UPDATE');
            $read->execute([':id' => $alocadoId]);
            $row = $read->fetch(PDO::FETCH_ASSOC);
            if (!$row) return false;
            $pautaId = trim((string) ($row['pauta_id'] ?? ''));
            $targetId = trim((string) ($row['usuario_id'] ?? ''));
            $allocationType = trim((string) ($row['tipo'] ?? ''));
            $allocationSource = match ($allocationType) {
                SalaAudienciasPautaAlocadosRepository::TIPO_ALL => 'automatic',
                // Historical rule rows can survive without an identifiable
                // rule code in this module; record them as automatic instead
                // of fabricating a rule identifier.
                SalaAudienciasPautaAlocadosRepository::TIPO_RULE => 'automatic',
                default => 'manual',
            };
            if (!$this->alocadosRepository->deleteByIdForActor($alocadoId, $requestUserId, $isGestao)) return false;
            $remaining = $this->responsibleUserId($pautaId);
            $this->recordTaskMovement($pautaId, null, 'assigned', 'alocacao', $targetId !== '' ? 'assigned' : null, $remaining !== null ? 'assigned' : 'unassigned', $requestUserId, $remaining, (string) ($row['processo'] ?? ''), $allocationSource, null, $targetId !== '' ? $targetId : null);
            return true;
        });
    }

    /**
     * @param list<array<string, mixed>> $alocadosRaw
     * @return list<array{alocado_id: string, iniciais: string, nome_completo: string, usuario_id: string, tipo: string}>
     */
    private function formatAlocadosPresentation(array $alocadosRaw): array
    {
        // Exibir também eventual excesso legado para permitir a correção manual.
        $alocados = [];
        foreach ($alocadosRaw as $a) {
            $tipo = $this->normalizeTipoAlocado((string) ($a['tipo'] ?? ''));
            $alocados[] = [
                'alocado_id' => (string) ($a['id'] ?? ''),
                'iniciais' => (string) ($a['iniciais'] ?? '—'),
                'nome_completo' => (string) ($a['nome_completo'] ?? ''),
                'usuario_id' => (string) ($a['usuario_id'] ?? ''),
                'tipo' => $tipo,
            ];
        }
        usort($alocados, static function (array $a, array $b): int {
            static $order = ['rule' => 0, 'all' => 1, 'specific' => 2];

            return ($order[$a['tipo']] ?? 9) <=> ($order[$b['tipo']] ?? 9);
        });

        return $alocados;
    }

    private function normalizeTipoAlocado(string $tipo): string
    {
        $t = trim($tipo);
        if ($t === SalaAudienciasPautaAlocadosRepository::TIPO_RULE || $t === 'rule') {
            return 'rule';
        }
        if ($t === SalaAudienciasPautaAlocadosRepository::TIPO_ALL || $t === 'all') {
            return 'all';
        }

        return 'specific';
    }

    public function findParte(string $idParte): ?array
    {
        return $this->parteRepository->findById($idParte);
    }

    public function listPartes(string $idPauta): array
    {
        return $this->parteRepository->listByPauta($idPauta);
    }

    public function create(array $payload, ?string $usuarioId): string
    {
        return $this->withScheduleLock(fn () => $this->createWithScheduleLock($payload, $usuarioId));
    }

    private function createWithScheduleLock(array $payload, ?string $usuarioId): string
    {
        $usuarioId = trim((string) $usuarioId);
        if ($usuarioId === '') throw new InvalidArgumentException('Usuário autenticado necessário para cadastrar a audiência.');
        $numeroProcesso = trim((string) ($payload['numero_processo'] ?? ''));
        if ($numeroProcesso === '') {
            throw new InvalidArgumentException('Número do processo é obrigatório.');
        }
        $tipo = trim((string) ($payload['tipo_audiencia'] ?? ''));
        $data = trim((string) ($payload['data_audiencia'] ?? ''));
        $hora = trim((string) ($payload['hora_audiencia'] ?? ''));
        $local = trim((string) ($payload['localizacao'] ?? ''));
        $linkAudiencia = $this->normalizeLinkAudiencia($payload['link_audiencia'] ?? null);
        if ($tipo === '' || $data === '' || $hora === '' || $local === '') {
            throw new InvalidArgumentException('Preencha os campos obrigatórios da audiência.');
        }

        $this->assertDataAudienciaNaoPassada($data);
        $hora = $this->normalizarHoraNaGradeCadastro($hora);

        if ($this->pautaRepository->existsActiveSlotEm($data, $hora, null)) {
            throw new InvalidArgumentException('Já existe audiência designada neste dia e horário. Escolha outro horário.');
        }

        $ano = (int) date('Y');
        $sequenceLock = new SalaAudienciasPautaSequenceLock($this->connection);
        $sequenceLock->acquire($ano);
        $transactionStarted = false;
        try {
            // O lock MySQL é adquirido antes da transação para que o MAX+1 não
            // use um snapshot REPEATABLE READ aberto antes da serialização.
            $this->connection->beginTransaction();
            $transactionStarted = true;
            $classeId = null;
            $classeCodigo = trim((string) ($payload['classe_codigo'] ?? ''));
            $classeDescricao = trim((string) ($payload['classe_descricao'] ?? $payload['classe'] ?? ''));
            // O texto de fallback do DataJud representa ausência, não uma classe.
            if (preg_match('/^classe\s+n[aã]o\s+informada$/iu', $classeDescricao) === 1) {
                $classeDescricao = '';
            }
            if ($classeDescricao !== '' || $classeCodigo !== '') {
                if ($classeCodigo === '') {
                    $classeCodigo = strtoupper(substr(md5($classeDescricao), 0, 10));
                }
                $classeNome = $classeDescricao !== '' ? $classeDescricao : $classeCodigo;
                $classeId = $this->classesRepository->ensureClass($classeCodigo, $classeNome);
            }

            $processoId = $this->processosRepository->ensureProcess($numeroProcesso, $classeId, null, null);
            if ($this->pautaRepository->existsBlockingPautaForProcesso($processoId)) {
                throw new InvalidArgumentException(
                    'Já existe audiência ativa para este número de processo. Só é permitido cadastrar outra quando a anterior estiver cancelada, redesignada, finalizada ou realizada.'
                );
            }
            $status = $this->finalizeStatusPauta(trim((string) ($payload['status'] ?? '')), 'designada');
            if ($status === 'em_andamento') {
                throw new InvalidArgumentException('Cadastre a audiência antes de iniciá-la.');
            }

            $seq = $this->pautaRepository->nextSequencialForYear($ano);
            $id = $this->pautaRepository->insert([
                'numero_sequencial' => $seq,
                'ano' => $ano,
                'processo' => $processoId,
                'tipo_audiencia' => $tipo,
                'data_audiencia' => $data,
                'hora_audiencia' => $hora,
                'localizacao' => $local,
                'status' => $status,
                'observacoes' => trim((string) ($payload['observacoes'] ?? '')) ?: null,
                'link_audiencia' => $linkAudiencia,
                'criado_por' => $usuarioId,
                'atualizado_por' => $usuarioId,
            ]);
            $this->sincronizarDuracaoEHorariosPauta($id);
            $uidCad = $usuarioId !== null ? trim((string) $usuarioId) : '';
            if ($uidCad !== ''
                && !AlocacaoTarefasPerfisHelper::usuarioComPerfilChefiaSemAutoalocacao($uidCad)) {
                $this->alocadosRepository->addAlocado($id, $uidCad, SalaAudienciasPautaAlocadosRepository::TIPO_ALL);
            }
            $responsavel = $this->responsibleUserId($id);
            $this->recordTaskMovement($id, null, 'created', 'designacao', null, $status, $usuarioId, $responsavel, $processoId);
            foreach (($this->alocadosRepository->findByPautaIds([$id])[$id] ?? []) as $allocation) {
                $assignedUserId = trim((string) ($allocation['usuario_id'] ?? ''));
                $allocationType = trim((string) ($allocation['tipo'] ?? ''));
                if ($assignedUserId === '') continue;
                $allocationSource = match ($allocationType) {
                    SalaAudienciasPautaAlocadosRepository::TIPO_RULE => 'rule',
                    SalaAudienciasPautaAlocadosRepository::TIPO_ALL => 'automatic',
                    default => 'manual',
                };
                // Audiências não usam regra global de alocação; o enum RULE é
                // mantido por compatibilidade e precisa de código para o ledger.
                if ($allocationSource === 'rule') throw new LogicException('Audiência não possui regra de alocação configurada.');
                $this->recordTaskMovement($id, null, 'assigned', 'alocacao', null, 'assigned', $usuarioId, $assignedUserId, $processoId, 'create-alloc:' . $assignedUserId . ':' . $allocationType, $allocationSource);
            }
            $this->connection->commit();
            $transactionStarted = false;
            return $id;
        } catch (Throwable $e) {
            if ($transactionStarted && $this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $e;
        } finally {
            $sequenceLock->release();
        }
    }

    public function update(string $id, array $payload, ?string $usuarioId): bool
    {
        return $this->withScheduleLock(fn () => $this->updateWithScheduleLock($id, $payload, $usuarioId));
    }

    private function updateWithScheduleLock(string $id, array $payload, ?string $usuarioId): bool
    {
        $usuarioId = trim((string) $usuarioId);
        if ($usuarioId === '') throw new InvalidArgumentException('Usuário autenticado necessário para atualizar a audiência.');
        return $this->withAtomicMovement(fn (): bool => $this->updateWithScheduleLockAtomic($id, $payload, $usuarioId));
    }

    private function updateWithScheduleLockAtomic(string $id, array $payload, string $usuarioId): bool
    {
        $tipo = trim((string) ($payload['tipo_audiencia'] ?? ''));
        $data = trim((string) ($payload['data_audiencia'] ?? ''));
        $hora = trim((string) ($payload['hora_audiencia'] ?? ''));
        $local = trim((string) ($payload['localizacao'] ?? ''));
        $linkAudiencia = $this->normalizeLinkAudiencia($payload['link_audiencia'] ?? null);
        $statusIn = trim((string) ($payload['status'] ?? ''));
        if ($tipo === '' || $data === '' || $hora === '' || $local === '') {
            throw new InvalidArgumentException('Preencha os campos obrigatórios da audiência.');
        }
        $atual = $this->pautaRepository->findById($id);
        if ($atual === null) {
            throw new InvalidArgumentException('Audiência não encontrada.');
        }
        $statusAtualNorm = $this->normalizeLegacyStatus(trim((string) ($atual['status'] ?? 'designada')));
        $status = $this->finalizeStatusPauta($statusIn, $statusAtualNorm);
        if ($status === 'em_andamento') {
            $this->assertPodeFicarEmAndamento($id, $data, $statusAtualNorm);
        }
        if (in_array($status, ['designada', 'em_andamento'], true)) {
            $this->assertProcessoSemOutraPautaAtiva((string) ($atual['processo'] ?? ''), $id);
        }
        $dataAtual = trim((string) ($atual['data_audiencia'] ?? ''));
        $horaAtualRaw = trim((string) ($atual['hora_audiencia'] ?? ''));

        if ($status === 'designada') {
            // Na edição, só exige data futura ao (re)designar ou ao alterar a data; registros antigos
            // podem permanecer designados com data passada até mudarem de situação ou de data.
            if ($statusAtualNorm !== 'designada' || $data !== $dataAtual) {
                $this->assertDataAudienciaNaoPassada($data);
            }
            if ($statusAtualNorm !== 'designada' || $this->horaAudienciaAlterada($hora, $horaAtualRaw)) {
                $hora = $this->normalizarHoraNaGradeCadastro($hora);
            } else {
                $hora = $this->normalizarHoraAudienciaArmazenamento($hora);
            }
            if ($this->pautaRepository->existsActiveSlotEm($data, $hora, $id)) {
                throw new InvalidArgumentException('Já existe audiência designada neste dia e horário. Escolha outro horário.');
            }
        } else {
            $hora = $this->normalizarHoraAudienciaArmazenamento($hora);
        }

        $ok = $this->pautaRepository->update($id, [
            'tipo_audiencia' => $tipo,
            'data_audiencia' => $data,
            'hora_audiencia' => $hora,
            'localizacao' => $local,
            'status' => $status,
            'observacoes' => trim((string) ($payload['observacoes'] ?? '')) ?: null,
            'link_audiencia' => $linkAudiencia,
            'atualizado_por' => $usuarioId,
        ]);
        if ($ok) {
            if ($statusAtualNorm !== $status) {
                $event = $status === 'cancelada' ? 'cancelled' : 'status_changed';
                $this->recordTaskMovement($id, null, $event, 'designacao', $statusAtualNorm, $status, $usuarioId, $this->responsibleUserId($id), (string) ($atual['processo'] ?? ''));
                if ($status === 'em_andamento') {
                    $this->recordTaskMovement($id, null, 'stage_started', 'realizacao', null, 'em_andamento', $usuarioId, $this->responsibleUserId($id), (string) ($atual['processo'] ?? ''));
                } elseif ($status === 'finalizada') {
                    $this->recordTaskMovement($id, null, 'stage_completed', 'realizacao', $statusAtualNorm, 'finalizada', $usuarioId, $this->responsibleUserId($id), (string) ($atual['processo'] ?? ''));
                }
            }
            if ($dataAtual !== $data || $this->horaAudienciaAlterada($hora, $horaAtualRaw) || trim((string) ($atual['tipo_audiencia'] ?? '')) !== $tipo) {
                $this->recordTaskMovement($id, null, 'updated', 'redesignacao', null, null, $usuarioId, $this->responsibleUserId($id), (string) ($atual['processo'] ?? ''));
            }
            $this->executarPosUpdatePauta($id, $status, $payload, $usuarioId);
        }

        return $ok;
    }

    /**
     * Ações rápidas na lista da pauta: reiniciar → designada, iniciar → em_andamento,
     * encerrar → finalizada e redesignar → redesignada.
     * Atualiza `data_hora_inicio_efetivo` / `data_hora_fim_efetivo` conforme a ação.
     * Só permitido no dia da audiência; com outra em andamento no mesmo dia, demais ficam bloqueadas na UI.
     *
     * @param 'reiniciar'|'iniciar'|'encerrar'|'redesignar' $acao
     */
    public function setStatusPainel(string $idPauta, string $acao, ?string $usuarioId): void
    {
        $usuarioId = trim((string) $usuarioId);
        if ($usuarioId === '') throw new InvalidArgumentException('Usuário autenticado necessário para movimentar a audiência.');
        $this->withScheduleLock(fn () => $this->withAtomicMovement(fn () => $this->setStatusPainelWithScheduleLock($idPauta, $acao, $usuarioId)));
    }

    private function setStatusPainelWithScheduleLock(string $idPauta, string $acao, ?string $usuarioId): void
    {
        $idPauta = trim($idPauta);
        $acao = strtolower(trim($acao));
        if (!in_array($acao, ['reiniciar', 'iniciar', 'encerrar', 'redesignar'], true)) {
            throw new InvalidArgumentException('Ação inválida.');
        }
        $hoje = date('Y-m-d');
        $readPauta = $this->connection->prepare('SELECT * FROM `sala_audiencias_pauta` WHERE `id_pauta`=:id LIMIT 1 FOR UPDATE');
        $readPauta->execute([':id' => $idPauta]);
        $pauta = $readPauta->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($pauta === null) {
            throw new InvalidArgumentException('Audiência não encontrada.');
        }
        $dataAud = trim((string) ($pauta['data_audiencia'] ?? ''));
        if ($dataAud !== $hoje) {
            throw new InvalidArgumentException('O painel só pode ser usado no dia da audiência.');
        }
        $stAtual = trim((string) ($pauta['status'] ?? ''));
        if ($stAtual === 'agendada') {
            $stAtual = 'designada';
        }
        if ($stAtual === 'adiada') {
            $stAtual = 'redesignada';
        }
        if ($stAtual === 'realizada') {
            $stAtual = 'finalizada';
        }

        $outroEmAndamento = $this->pautaRepository->findIdEmAndamentoNaData($hoje);
        if ($outroEmAndamento !== null && $outroEmAndamento !== $idPauta) {
            throw new InvalidArgumentException('Já existe uma audiência em andamento. Conclua ou reinicie-a antes de movimentar outras.');
        }

        if ($acao === 'iniciar') {
            $this->assertPodeFicarEmAndamento($idPauta, $dataAud, $stAtual, false);
            $this->assertProcessoSemOutraPautaAtiva((string) ($pauta['processo'] ?? ''), $idPauta);
        } elseif ($acao === 'reiniciar') {
            if ($stAtual === 'designada') {
                throw new InvalidArgumentException('Não é possível reiniciar uma audiência com status Designada.');
            }
            $this->assertProcessoSemOutraPautaAtiva((string) ($pauta['processo'] ?? ''), $idPauta);
            $horaBruta = trim((string) ($pauta['hora_audiencia'] ?? ''));
            $this->assertDataAudienciaNaoPassada($dataAud);
            $horaNorm = $this->normalizarHoraNaGradeCadastro($horaBruta);
            if ($this->pautaRepository->existsActiveSlotEm($dataAud, $horaNorm, $idPauta)) {
                throw new InvalidArgumentException('Já existe audiência designada neste dia e horário. Não é possível reiniciar para Designada.');
            }
        } elseif ($acao === 'encerrar') {
            if ($stAtual !== 'em_andamento') {
                throw new InvalidArgumentException('Só é possível encerrar uma audiência em andamento.');
            }
        } elseif ($acao === 'redesignar') {
            if (in_array($stAtual, ['finalizada', 'redesignada'], true)) {
                throw new InvalidArgumentException('Não é possível redesignar uma audiência Finalizada ou Redesignada.');
            }
        }

        $ok = $this->pautaRepository->applyPainelAcao($idPauta, $acao, $usuarioId);
        if (!$ok) {
            throw new RuntimeException('Não foi possível atualizar a audiência.');
        }
        $after = $this->pautaRepository->findById($idPauta) ?? [];
        $statusFinal = trim((string) ($after['status'] ?? ''));
        if ($statusFinal !== '' && $statusFinal !== $stAtual) {
            $this->recordTaskMovement($idPauta, null, 'status_changed', 'realizacao', $stAtual, $statusFinal, $usuarioId, $this->responsibleUserId($idPauta), (string) ($pauta['processo'] ?? ''));
        }
        if ($acao === 'iniciar' && $stAtual !== 'em_andamento') {
            $this->recordTaskMovement($idPauta, null, 'stage_started', 'realizacao', null, 'em_andamento', $usuarioId, $this->responsibleUserId($idPauta), (string) ($pauta['processo'] ?? ''));
        } elseif ($acao === 'encerrar' && $statusFinal === 'finalizada') {
            $this->recordTaskMovement($idPauta, null, 'stage_completed', 'realizacao', 'em_andamento', 'finalizada', $usuarioId, $this->responsibleUserId($idPauta), (string) ($pauta['processo'] ?? ''));
        }
        $this->sincronizarDuracaoEHorariosPauta($idPauta);
    }

    private function withScheduleLock(callable $operation): mixed
    {
        // Um mutex por banco coordena cadastro, edição e painel mesmo com mudança de data.
        $lock = new SalaAudienciasPautaSequenceLock($this->connection);
        $lock->acquire((int) date('Y'), 5, true);
        try {
            return $operation();
        } finally {
            $lock->release();
        }
    }

    private function assertProcessoSemOutraPautaAtiva(string $processoId, string $id): void
    {
        if ($this->pautaRepository->existsBlockingPautaForProcesso($processoId, $id)) {
            throw new InvalidArgumentException('Já existe outra audiência ativa para este número de processo.');
        }
    }

    private function assertPodeFicarEmAndamento(string $id, string $data, string $atual, bool $allowExisting = true): void
    {
        if ($data !== date('Y-m-d')) {
            throw new InvalidArgumentException('A audiência só pode ficar em andamento na data designada.');
        }
        if ($atual !== 'designada' && !($allowExisting && $atual === 'em_andamento')) {
            throw new InvalidArgumentException('Só é possível iniciar audiências com status Designada.');
        }
        $outra = $this->pautaRepository->findIdEmAndamentoNaData($data, $id);
        if ($outra !== null) {
            throw new InvalidArgumentException('Já existe outra audiência em andamento.');
        }
    }

    public function findIdEmAndamentoNaData(string $dataYmd): ?string
    {
        return $this->pautaRepository->findIdEmAndamentoNaData($dataYmd);
    }

    public function cancel(string $id, ?string $usuarioId): bool
    {
        $usuarioId = trim((string) $usuarioId);
        if ($usuarioId === '') throw new InvalidArgumentException('Usuário autenticado necessário para cancelar a audiência.');
        return $this->withScheduleLock(fn (): bool => $this->withAtomicMovement(function () use ($id, $usuarioId): bool {
            $id = trim($id);
            $lock = $this->connection->prepare('SELECT `processo`,`status` FROM `sala_audiencias_pauta` WHERE `id_pauta`=:id AND `ativo`=1 LIMIT 1 FOR UPDATE');
            $lock->execute([':id' => $id]);
            $row = $lock->fetch(PDO::FETCH_ASSOC);
            if (!$row) throw new InvalidArgumentException('Audiência não encontrada.');
            $before = trim((string) ($row['status'] ?? ''));
            if ($before === 'cancelada') return true;
            $ok = $this->pautaRepository->setStatus($id, 'cancelada', $usuarioId);
            if (!$ok) throw new RuntimeException('Não foi possível cancelar a audiência.');
            $this->recordTaskMovement($id, null, 'cancelled', 'designacao', $before, 'cancelada', $usuarioId, $this->responsibleUserId($id), (string) ($row['processo'] ?? ''));
            return true;
        }));
    }

    public function delete(string $id, ?string $usuarioId): bool
    {
        $usuarioId = trim((string) $usuarioId);
        if ($usuarioId === '') throw new InvalidArgumentException('Usuário autenticado necessário para excluir a audiência.');
        return $this->withScheduleLock(function () use ($id, $usuarioId): bool {
            if ($this->connection->inTransaction() || !$this->connection->beginTransaction()) {
                throw new LogicException('A exclusão da pauta exige transação própria.');
            }
            try {
                $read = $this->connection->prepare('SELECT `processo`,`status` FROM `sala_audiencias_pauta` WHERE `id_pauta`=:id AND `ativo`=1 LIMIT 1 FOR UPDATE');
                $read->execute([':id' => trim($id)]);
                $row = $read->fetch(PDO::FETCH_ASSOC);
                if (!$row) {
                    $this->connection->commit();
                    return false;
                }
                // O UPDATE mantém o lock da pauta até o commit. Alocações novas
                // também exigem o lock da pauta ativa, na mesma ordem.
                $ok = $this->pautaRepository->softDelete($id, $usuarioId);
                if ($ok) {
                    $this->recordTaskMovement($id, null, 'deleted', 'designacao', (string) ($row['status'] ?? ''), null, $usuarioId, $this->responsibleUserId($id), (string) ($row['processo'] ?? ''));
                    $this->alocadosRepository->deleteByPautaId($id);
                }
                if (!$this->connection->commit()) {
                    throw new RuntimeException('Não foi possível confirmar a exclusão da pauta.');
                }
                return $ok;
            } catch (Throwable $error) {
                if ($this->connection->inTransaction()) {
                    $this->connection->rollBack();
                }
                throw $error;
            }
        });
    }

    public function addParte(string $idPauta, array $payload, ?string $usuarioId): string
    {
        $usuarioId = trim((string) $usuarioId);
        if ($usuarioId === '') throw new InvalidArgumentException('Usuário autenticado necessário para cadastrar parte da audiência.');
        $pauta = $this->pautaRepository->findById($idPauta);
        if ($pauta === null) {
            throw new InvalidArgumentException('Audiência não encontrada.');
        }
        $processoId = trim((string) ($pauta['processo'] ?? ''));
        if ($processoId === '') {
            throw new InvalidArgumentException('Processo vinculado à audiência é inválido.');
        }

        $nome = trim((string) ($payload['nome_parte'] ?? ''));
        $tipo = trim((string) ($payload['tipo_parte'] ?? ''));
        $maioridade = trim((string) ($payload['maioridade'] ?? ''));
        $expedicao = trim((string) ($payload['expedicao'] ?? 'Não expedido'));
        $cumprimento = trim((string) ($payload['cumprimento'] ?? 'pendente'));
        $contatos = self::sanitizeContatosParte($payload['contatos'] ?? null);
        if ($nome === '' || $tipo === '' || $maioridade === '') {
            throw new InvalidArgumentException('Preencha os campos obrigatórios da parte.');
        }

        $this->connection->beginTransaction();
        try {
            // Acquire process and user-sector locks before the pauta and any link.
            // A pure witness without a link remains allowed even when this is false.
            $canAlterarVinculo = ProcessoSetorAuthorization::canModifyProcess($this->connection, (string) $usuarioId, $processoId);
            $this->assertPautaProcessoEstavel($idPauta, $processoId);
            [$tipoProcesso, $poloProcesso] = $this->mapPautaTipoToProcessoTipoEPolo($tipo);
            $isTestemunha = $tipo === 'testemunha_defesa' || $tipo === 'testemunha_denuncia';

            // Para testemunhas: se já existir vínculo (processo↔parte) para esse nome,
            // reutilizamos o `parte_id` existente em vez de criar um novo cadastro global.
            $nomeNormRaw = function_exists('mb_strtolower') ? mb_strtolower($nome, 'UTF-8') : strtolower($nome);
            $nomeNorm = preg_replace('/\s+/u', ' ', trim($nomeNormRaw));
            $parteGlobalId = trim((string) ($payload['parte_id_global'] ?? ''));
            $processoParteId = trim((string) ($payload['processo_parte_id'] ?? ''));

            if ($isTestemunha && ($parteGlobalId === '' || $processoParteId === '')) {
                $vinculos = $this->processosPartesRepository->findByProcessoId($processoId, $tipoProcesso);
                foreach ($vinculos as $v) {
                    $vNome = trim((string) ($v['nome_completo'] ?? ''));
                    $vNomeNormRaw = function_exists('mb_strtolower') ? mb_strtolower($vNome, 'UTF-8') : strtolower($vNome);
                    $vNomeNorm = preg_replace('/\s+/u', ' ', trim($vNomeNormRaw));
                    if ($vNomeNorm !== '' && $nomeNorm !== '' && $vNomeNorm === $nomeNorm) {
                        if ($parteGlobalId === '') {
                            $parteGlobalId = trim((string) ($v['parte_id'] ?? ''));
                        }
                        if ($processoParteId === '') {
                            $processoParteId = trim((string) ($v['id'] ?? ''));
                        }
                        break;
                    }
                }
            }

            if (!$canAlterarVinculo && (!$isTestemunha || $parteGlobalId !== '' || $processoParteId !== '' || $this->defensorPodeAlterarVinculo($payload, $tipo))) {
                throw new PautaVinculoSetorNegado('Acesso setorial necessário para alterar vínculo do processo.');
            }
            if ($processoParteId !== '') {
                $this->assertVinculoPauta($processoParteId, $processoId, $parteGlobalId);
            }

            if ($parteGlobalId === '') {
                if ($isTestemunha) {
                    $parteGlobalId = '';
                } else {
                    $parteGlobalId = $this->partesRepository->ensureParteByNomeOuCpf($nome, null, null, $usuarioId);
                }
            }

            if ($parteGlobalId !== '') {
                $parteGlobal = $this->partesRepository->findById($parteGlobalId);
                if ($parteGlobal === null) {
                    throw new InvalidArgumentException('Pessoa cadastrada não encontrada. Selecione outra pessoa.');
                }
                $nome = trim((string) ($parteGlobal['nome_completo'] ?? ''));
                if ($nome === '') {
                    throw new InvalidArgumentException('A pessoa cadastrada não possui nome válido.');
                }
            }

            if ($parteGlobalId !== '') {
                if ($processoParteId === '') {
                    $processoParte = $this->processosPartesRepository->findByProcessoAndParte($processoId, $parteGlobalId);
                    if ($processoParte === null) {
                        $processoParteId = $this->processosPartesRepository->addParte($processoId, $parteGlobalId, $tipoProcesso, $poloProcesso);
                    } else {
                        $processoParteId = (string) ($processoParte['id'] ?? '');
                        $this->assertVinculoPauta($processoParteId, $processoId, $parteGlobalId);
                        $this->processosPartesRepository->update($processoParteId, [
                            'tipo_parte' => $tipoProcesso,
                            'polo' => $poloProcesso,
                        ]);
                    }
                } else {
                    // Mesmo reaproveitando, garantimos o tipo/polo corretos no vínculo.
                    $this->processosPartesRepository->update($processoParteId, [
                        'tipo_parte' => $tipoProcesso,
                        'polo' => $poloProcesso,
                    ]);
                }
            }

            $this->normalizeDefensorPayloadForSave($payload, $tipo, $usuarioId);

            $tipoDef = trim((string) ($payload['tipo_defensor'] ?? ''));
            if (($tipo === 'reu' || $tipo === 'vitima') && ($tipoDef === 'publico' || $tipoDef === 'privado')) {
                $defId = $tipoDef === 'publico'
                    ? trim((string) ($payload['defensor_publico_id'] ?? ''))
                    : trim((string) ($payload['defensor_privado_id'] ?? ''));
                $this->ensureDefensorVinculadoAoProcesso($processoId, $tipoDef, $defId);
            }

            $idPartePauta = $this->parteRepository->insert([
                'pauta' => $idPauta,
                'parte_id_global' => $parteGlobalId,
                'processo_parte_id' => $processoParteId,
                'nome_parte' => $nome,
                'tipo_parte' => $tipo,
                'tipo_defensor' => trim((string) ($payload['tipo_defensor'] ?? '')) ?: null,
                'defensor_publico_id' => trim((string) ($payload['defensor_publico_id'] ?? '')) ?: null,
                'defensor_publico_outro' => trim((string) ($payload['defensor_publico_outro'] ?? '')) ?: null,
                'defensor_privado_id' => trim((string) ($payload['defensor_privado_id'] ?? '')) ?: null,
                'defensor_privado_outro' => trim((string) ($payload['defensor_privado_outro'] ?? '')) ?: null,
                'maioridade' => $maioridade,
                'expedicao' => $expedicao,
                'cumprimento' => $cumprimento,
                'id_documento_expedido' => trim((string) ($payload['id_documento_expedido'] ?? '')) ?: null,
                'id_documento_cumprido' => trim((string) ($payload['id_documento_cumprido'] ?? '')) ?: null,
                'contatos' => $contatos,
                'criado_por' => $usuarioId,
                'atualizado_por' => $usuarioId,
            ]);

            $this->sincronizarDuracaoEHorariosPauta($idPauta);
            $numeroProcPauta = trim((string) ($pauta['numero_processo'] ?? ''));
            $this->sincronizarPrioridadesProcessoAposPartes($processoId, $numeroProcPauta);
            $this->recordTaskMovement($idPauta, null, 'updated', 'partes', null, null, $usuarioId, $this->responsibleUserId($idPauta), $processoId);
            $this->connection->commit();

            return $idPartePauta;
        } catch (Throwable $e) {
            if ($this->connection->inTransaction()) $this->connection->rollBack();
            throw $e;
        }
    }

    /**
     * @return array{ok: bool, altered: bool}
     */
    public function updateParte(string $idParte, array $payload, ?string $usuarioId): array
    {
        $usuarioId = trim((string) $usuarioId);
        if ($usuarioId === '') throw new InvalidArgumentException('Usuário autenticado necessário para atualizar parte da audiência.');
        $parteAtual = $this->parteRepository->findById($idParte);
        if ($parteAtual === null) {
            throw new InvalidArgumentException('Parte da audiência não encontrada.');
        }

        $nome = trim((string) ($payload['nome_parte'] ?? ''));
        $tipo = trim((string) ($payload['tipo_parte'] ?? ''));
        $maioridade = trim((string) ($payload['maioridade'] ?? ''));
        $expedicao = trim((string) ($payload['expedicao'] ?? ''));
        $cumprimento = trim((string) ($payload['cumprimento'] ?? ''));
        $contatos = self::sanitizeContatosParte($payload['contatos'] ?? null);
        if ($nome === '' || $tipo === '' || $maioridade === '' || $expedicao === '' || $cumprimento === '') {
            throw new InvalidArgumentException('Preencha os campos obrigatórios da parte.');
        }

        $this->connection->beginTransaction();
        try {
            $processoId = trim((string) ($parteAtual['processo'] ?? ''));
            $idPauta = trim((string) ($parteAtual['pauta'] ?? ''));
            $canAlterarVinculo = ProcessoSetorAuthorization::canModifyProcess($this->connection, (string) $usuarioId, $processoId);
            $this->assertPautaProcessoEstavel($idPauta, $processoId);
            $parteAtual = $this->carregarPartePautaBloqueada($idParte, $idPauta, $parteAtual);
            $parteGlobalId = trim((string) ($payload['parte_id_global'] ?? ''));
            if ($parteGlobalId === '') {
                $parteGlobalId = trim((string) ($parteAtual['parte_id_global'] ?? ''));
            }
            $processoParteId = trim((string) ($payload['processo_parte_id'] ?? ''));
            if ($processoParteId === '') {
                $processoParteId = trim((string) ($parteAtual['processo_parte_id'] ?? ''));
            }
            $isTestemunha = $tipo === 'testemunha_defesa' || $tipo === 'testemunha_denuncia';
            if (!$canAlterarVinculo && (!$isTestemunha || $parteGlobalId !== '' || $processoParteId !== '' || $this->defensorPodeAlterarVinculo($payload, $tipo))) {
                throw new PautaVinculoSetorNegado('Acesso setorial necessário para alterar vínculo do processo.');
            }
            if ($processoParteId !== '') {
                $this->assertVinculoPauta($processoParteId, $processoId, $parteGlobalId);
            }
            if ($parteGlobalId === '' && !$isTestemunha) {
                $parteGlobalId = $this->partesRepository->ensureParteByNomeOuCpf($nome, null, null, $usuarioId);
            } elseif ($parteGlobalId !== '') {
                $parteGlobal = $this->partesRepository->findById($parteGlobalId);
                if ($parteGlobal === null) {
                    throw new InvalidArgumentException('Pessoa cadastrada não encontrada.');
                }
                $nome = trim((string) ($parteGlobal['nome_completo'] ?? ''));
                if ($nome === '') {
                    throw new InvalidArgumentException('A pessoa cadastrada não possui nome válido.');
                }
            }

            [$tipoProcesso, $poloProcesso] = $this->mapPautaTipoToProcessoTipoEPolo($tipo);
            if ($processoParteId !== '') {
                $this->processosPartesRepository->update($processoParteId, [
                    'tipo_parte' => $tipoProcesso,
                    'polo' => $poloProcesso,
                ]);
            } elseif ($parteGlobalId !== '') {
                $processoId = trim((string) ($parteAtual['processo'] ?? ''));
                if ($processoId !== '') {
                    $vinculoAtual = $this->processosPartesRepository->findByProcessoAndParte($processoId, $parteGlobalId);
                    if ($vinculoAtual === null) {
                        $processoParteId = $this->processosPartesRepository->addParte($processoId, $parteGlobalId, $tipoProcesso, $poloProcesso);
                    } else {
                        $processoParteId = (string) ($vinculoAtual['id'] ?? '');
                        $this->assertVinculoPauta($processoParteId, $processoId, $parteGlobalId);
                        $this->processosPartesRepository->update($processoParteId, [
                            'tipo_parte' => $tipoProcesso,
                            'polo' => $poloProcesso,
                        ]);
                    }
                }
            }

            $this->normalizeDefensorPayloadForSave($payload, $tipo, $usuarioId);
            $processoId = trim((string) ($parteAtual['processo'] ?? ''));
            $tipoDef = trim((string) ($payload['tipo_defensor'] ?? ''));
            if (($tipo === 'reu' || $tipo === 'vitima') && $processoId !== '' && ($tipoDef === 'publico' || $tipoDef === 'privado')) {
                $defId = $tipoDef === 'publico'
                    ? trim((string) ($payload['defensor_publico_id'] ?? ''))
                    : trim((string) ($payload['defensor_privado_id'] ?? ''));
                $this->ensureDefensorVinculadoAoProcesso($processoId, $tipoDef, $defId);
            }

            $updateRow = [
                'parte_id_global' => $parteGlobalId,
                'processo_parte_id' => $processoParteId !== '' ? $processoParteId : null,
                'nome_parte' => $nome,
                'tipo_parte' => $tipo,
                'tipo_defensor' => trim((string) ($payload['tipo_defensor'] ?? '')) ?: null,
                'defensor_publico_id' => trim((string) ($payload['defensor_publico_id'] ?? '')) ?: null,
                'defensor_publico_outro' => trim((string) ($payload['defensor_publico_outro'] ?? '')) ?: null,
                'defensor_privado_id' => trim((string) ($payload['defensor_privado_id'] ?? '')) ?: null,
                'defensor_privado_outro' => trim((string) ($payload['defensor_privado_outro'] ?? '')) ?: null,
                'maioridade' => $maioridade,
                'expedicao' => $expedicao,
                'cumprimento' => $cumprimento,
                'id_documento_expedido' => trim((string) ($payload['id_documento_expedido'] ?? '')) ?: null,
                'id_documento_cumprido' => trim((string) ($payload['id_documento_cumprido'] ?? '')) ?: null,
                'contatos' => $contatos,
                'atualizado_por' => $usuarioId,
            ];

            $houveAlteracaoRelevante = $this->partePautaCamposAlterados($parteAtual, $updateRow);

            $ok = $this->parteRepository->update($idParte, $updateRow);

            $idPautaSync = trim((string) ($parteAtual['pauta'] ?? ''));
            if ($idPautaSync !== '') {
                $this->sincronizarDuracaoEHorariosPauta($idPautaSync);
            }
            $processoIdAtual = trim((string) ($parteAtual['processo'] ?? ''));
            $numeroProcAtual = trim((string) ($parteAtual['numero_processo'] ?? ''));
            $this->sincronizarPrioridadesProcessoAposPartes($processoIdAtual, $numeroProcAtual);
            if ($ok && $houveAlteracaoRelevante) {
                $this->recordTaskMovement($idPauta, null, 'updated', 'partes', null, null, $usuarioId, $this->responsibleUserId($idPauta), $processoIdAtual);
            }
            $this->connection->commit();

            return [
                'ok' => $ok,
                'altered' => $ok && $houveAlteracaoRelevante,
            ];
        } catch (Throwable $e) {
            if ($this->connection->inTransaction()) $this->connection->rollBack();
            throw $e;
        }
    }

    private function defensorPodeAlterarVinculo(array $payload, string $tipo): bool
    {
        if ($tipo !== 'reu' && $tipo !== 'vitima') return false;
        $kind = trim((string) ($payload['tipo_defensor'] ?? ''));
        if ($kind !== 'publico' && $kind !== 'privado') return false;
        $id = trim((string) ($payload['defensor_' . $kind . '_id'] ?? ''));
        $other = trim((string) ($payload['defensor_' . $kind . '_outro'] ?? ''));
        return ($id === 'outro' && $other !== '') || $this->isParteGlobalId($id);
    }

    private function assertPautaProcessoEstavel(string $pautaId, string $processoId): void
    {
        if ($pautaId === '' || $processoId === '' || !$this->connection->inTransaction()) {
            throw new InvalidArgumentException('Audiência ou processo inválido.');
        }
        $lock = $this->connection->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $st = $this->connection->prepare('SELECT `processo` FROM `sala_audiencias_pauta` WHERE `id_pauta`=:id AND `ativo`=1' . $lock);
        $st->execute([':id' => $pautaId]);
        $current = $st->fetchColumn();
        $st->closeCursor();
        if ($current === false || !hash_equals($processoId, trim((string) $current))) {
            throw new InvalidArgumentException('Audiência ou processo foi alterado.');
        }
    }

    private function carregarPartePautaBloqueada(string $parteId, string $pautaId, array $original): array
    {
        $lock = $this->connection->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $st = $this->connection->prepare('SELECT `pauta`,`parte_id_global`,`processo_parte_id` FROM `sala_audiencias_pauta_parte` WHERE `id_parte`=:id AND `ativo`=1' . $lock);
        $st->execute([':id' => $parteId]);
        $current = $st->fetch(PDO::FETCH_ASSOC);
        $st->closeCursor();
        if ($current === false || trim((string) $current['pauta']) !== $pautaId
            || trim((string) $current['parte_id_global']) !== trim((string) ($original['parte_id_global'] ?? ''))
            || trim((string) $current['processo_parte_id']) !== trim((string) ($original['processo_parte_id'] ?? ''))) {
            throw new InvalidArgumentException('Parte da audiência foi alterada.');
        }
        $fresh = $this->parteRepository->findById($parteId);
        if ($fresh === null || trim((string) ($fresh['pauta'] ?? '')) !== $pautaId) {
            throw new InvalidArgumentException('Parte da audiência foi alterada.');
        }
        return $fresh;
    }

    private function assertVinculoPauta(string $linkId, string $processoId, string $parteId): void
    {
        if (!$this->connection->inTransaction() || $linkId === '' || $processoId === '' || $parteId === '') {
            throw new InvalidArgumentException('Vínculo de processo e pessoa incompatível com a audiência.');
        }
        $lock = $this->connection->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $st = $this->connection->prepare('SELECT `processo_id`,`parte_id` FROM `processos_partes` WHERE `id`=:id' . $lock);
        $st->execute([':id' => $linkId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $st->closeCursor();
        if ($row === false || !hash_equals($processoId, trim((string) $row['processo_id'])) || !hash_equals($parteId, trim((string) $row['parte_id']))) {
            throw new InvalidArgumentException('Vínculo de processo e pessoa incompatível com a audiência.');
        }
    }

    private static function normPartePautaValor($v): string
    {
        if ($v === null) {
            return '';
        }

        return trim((string) $v);
    }

    /**
     * Normaliza o campo "contatos" da parte da audiência: trim, colapsa espaços
     * múltiplos e limita a 200 caracteres (alinhado à coluna VARCHAR(200)).
     * Retorna `null` quando vazio para preservar `NULL` no banco.
     */
    private static function sanitizeContatosParte($valor): ?string
    {
        if ($valor === null) {
            return null;
        }
        $str = trim((string) $valor);
        if ($str === '') {
            return null;
        }
        $str = preg_replace('/\s+/u', ' ', $str) ?? $str;
        if (function_exists('mb_substr')) {
            $str = mb_substr($str, 0, 200, 'UTF-8');
        } else {
            $str = substr($str, 0, 200);
        }
        return $str !== '' ? $str : null;
    }

    /**
     * @param array<string, mixed> $atual
     * @param array<string, mixed> $novo
     */
    private function partePautaCamposAlterados(array $atual, array $novo): bool
    {
        $keys = [
            'nome_parte',
            'tipo_parte',
            'parte_id_global',
            'processo_parte_id',
            'tipo_defensor',
            'defensor_publico_id',
            'defensor_publico_outro',
            'defensor_privado_id',
            'defensor_privado_outro',
            'maioridade',
            'expedicao',
            'cumprimento',
            'id_documento_expedido',
            'id_documento_cumprido',
            'contatos',
        ];
        foreach ($keys as $k) {
            if (self::normPartePautaValor($atual[$k] ?? null) !== self::normPartePautaValor($novo[$k] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /** Zera todos os campos de defensor no payload (persistência). */
    private function clearDefensorPayloadFields(array &$payload): void
    {
        $payload['tipo_defensor'] = null;
        $payload['defensor_publico_id'] = null;
        $payload['defensor_publico_outro'] = null;
        $payload['defensor_privado_id'] = null;
        $payload['defensor_privado_outro'] = null;
    }

    /**
     * Ajusta IDs de defensor (incl. opção "outro" → cadastro em `partes`) e zera campos não usados.
     * Defensor público/privado é sempre opcional: dados incompletos limpam o bloco em vez de exigir preenchimento.
     */
    private function normalizeDefensorPayloadForSave(array &$payload, string $tipoParte, ?string $usuarioId): void
    {
        if ($tipoParte !== 'reu' && $tipoParte !== 'vitima') {
            $this->clearDefensorPayloadFields($payload);

            return;
        }

        $tipoDef = trim((string) ($payload['tipo_defensor'] ?? ''));
        if ($tipoDef !== 'publico' && $tipoDef !== 'privado') {
            $this->clearDefensorPayloadFields($payload);

            return;
        }

        if ($tipoDef === 'publico') {
            $id = trim((string) ($payload['defensor_publico_id'] ?? ''));
            $outro = trim((string) ($payload['defensor_publico_outro'] ?? ''));
            if ($id === '' && $outro === '') {
                $this->clearDefensorPayloadFields($payload);

                return;
            }
            if ($id === 'outro') {
                if ($outro === '') {
                    $this->clearDefensorPayloadFields($payload);

                    return;
                }
                $payload['defensor_publico_id'] = $this->partesRepository->ensureParteByNomeOuCpf($outro, null, PartesRepository::PROFISSAO_DEFENSOR_PUBLICO, $usuarioId);
                $payload['defensor_publico_outro'] = null;
            } else {
                if ($id === '') {
                    $this->clearDefensorPayloadFields($payload);

                    return;
                }
                $payload['defensor_publico_outro'] = null;
            }
            $payload['tipo_defensor'] = 'publico';
            $payload['defensor_privado_id'] = null;
            $payload['defensor_privado_outro'] = null;

            return;
        }

        $id = trim((string) ($payload['defensor_privado_id'] ?? ''));
        $outro = trim((string) ($payload['defensor_privado_outro'] ?? ''));
        if ($id === '' && $outro === '') {
            $this->clearDefensorPayloadFields($payload);

            return;
        }
        if ($id === 'outro') {
            if ($outro === '') {
                $this->clearDefensorPayloadFields($payload);

                return;
            }
                $payload['defensor_privado_id'] = $this->partesRepository->ensureParteByNomeOuCpf($outro, null, PartesRepository::PROFISSAO_ADVOGADO, $usuarioId);
            $payload['defensor_privado_outro'] = null;
        } else {
            if ($id === '') {
                $this->clearDefensorPayloadFields($payload);

                return;
            }
            $payload['defensor_privado_outro'] = null;
        }
        $payload['tipo_defensor'] = 'privado';
        $payload['defensor_publico_id'] = null;
        $payload['defensor_publico_outro'] = null;
    }

    /**
     * Garante em `processos_partes` o vínculo do defensor/advogado ao processo (polo terceiros).
     */
    private function ensureDefensorVinculadoAoProcesso(string $processoId, string $tipoDefensor, string $defensorParteId): void
    {
        $defensorParteId = trim($defensorParteId);
        if ($processoId === '' || $defensorParteId === '' || $defensorParteId === 'outro') {
            return;
        }
        if (!$this->isParteGlobalId($defensorParteId)) {
            return;
        }
        $tipo = $tipoDefensor === 'publico'
            ? ProcessosPartesRepository::TIPO_DEFENSOR_PUBLICO
            : ProcessosPartesRepository::TIPO_ADVOGADO;
        $polo = ProcessosPartesRepository::POLO_TERCEIROS;
        $v = $this->processosPartesRepository->findByProcessoAndParte($processoId, $defensorParteId);
        if ($v === null) {
            $this->processosPartesRepository->addParte($processoId, $defensorParteId, $tipo, $polo);
        } else {
            $this->assertVinculoPauta((string) ($v['id'] ?? ''), $processoId, $defensorParteId);
            $this->processosPartesRepository->update((string) $v['id'], ['tipo_parte' => $tipo, 'polo' => $polo]);
        }
    }

    private function isParteGlobalId(string $id): bool
    {
        return (bool) preg_match('/^[A-Z]{3}-[a-f0-9]{26}$/i', $id);
    }

    /**
     * @return 'designada'|'realizada'|'redesignada'|'cancelada'|'em_andamento'|'finalizada'
     */
    private function finalizeStatusPauta(string $statusIn, string $whenEmpty): string
    {
        $s = strtolower(trim($statusIn));
        if ($s === '') {
            $s = strtolower(trim($whenEmpty));
        }
        $s = $this->normalizeLegacyStatus($s);
        if (!in_array($s, ['designada', 'redesignada', 'cancelada', 'em_andamento', 'finalizada'], true)) {
            throw new InvalidArgumentException('Status da audiência inválido.');
        }

        return $s;
    }

    /** Compatível com valores antigos armazenados ou enviados pelo cliente (agendada / adiada / realizada). */
    private function normalizeLegacyStatus(string $s): string
    {
        $s = strtolower(trim($s));
        if ($s === 'agendada') {
            return 'designada';
        }
        if ($s === 'adiada') {
            return 'redesignada';
        }
        if ($s === 'realizada') {
            return 'finalizada';
        }

        return $s;
    }

    /**
     * Horários permitidos no cadastro: 09:00 a 16:00, de 10 em 10 minutos (24 h, formato HH:MM).
     *
     * @return list<string>
     */
    public static function horariosGradeCadastroAudiencia(): array
    {
        $slots = [];
        for ($min = 9 * 60; $min <= 16 * 60; $min += 10) {
            $slots[] = sprintf('%02d:%02d', intdiv($min, 60), $min % 60);
        }
        return $slots;
    }

    /**
     * Grade padrão menos horários já ocupados por outra audiência (designada/agendada).
     *
     * @return list<string>
     */
    public function listHorariosDisponiveisCadastro(string $data, ?string $exceptIdPauta = null): array
    {
        $data = trim($data);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $data)) {
            throw new InvalidArgumentException('Data inválida.');
        }
        $grade = self::horariosGradeCadastroAudiencia();
        $occupied = $this->pautaRepository->listHorariosOcupadosNaData($data, $exceptIdPauta);
        $occupiedSet = array_flip($occupied);
        $available = [];
        foreach ($grade as $hm) {
            if (!isset($occupiedSet[$hm])) {
                $available[] = $hm;
            }
        }

        return $available;
    }

    private function assertDataAudienciaNaoPassada(string $data): void
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $data)) {
            throw new InvalidArgumentException('Data da audiência inválida.');
        }
        $informada = \DateTimeImmutable::createFromFormat('Y-m-d', $data);
        if ($informada === false || $informada->format('Y-m-d') !== $data) {
            throw new InvalidArgumentException('Data da audiência inválida.');
        }
        $hoje = new \DateTimeImmutable('today');
        if ($informada < $hoje) {
            throw new InvalidArgumentException('A data da audiência não pode ser anterior a hoje.');
        }
    }

    private function normalizarHoraNaGradeCadastro(string $hora): string
    {
        $hora = trim($hora);
        $hm = null;
        if (preg_match('/^(\d{1,2}):(\d{2})$/', $hora, $m)) {
            $hm = sprintf('%02d:%02d', (int) $m[1], (int) $m[2]);
        } elseif (preg_match('/^(\d{1,2}):(\d{2}):(\d{2})$/', $hora, $m)) {
            $hm = sprintf('%02d:%02d', (int) $m[1], (int) $m[2]);
        }
        if ($hm === null) {
            throw new InvalidArgumentException('Hora da audiência inválida.');
        }
        if (!in_array($hm, self::horariosGradeCadastroAudiencia(), true)) {
            throw new InvalidArgumentException('Selecione um horário entre 09:00 e 16:00, em intervalos de 10 minutos.');
        }
        return $hm . ':00';
    }

    /** Normaliza hora para TIME no BD quando o status não exige a grade (redesignada, cancelada, realizada). */
    private function normalizarHoraAudienciaArmazenamento(string $hora): string
    {
        $hora = trim($hora);
        if (preg_match('/^(\d{1,2}):(\d{2})$/', $hora, $m)) {
            return sprintf('%02d:%02d:00', (int) $m[1], (int) $m[2]);
        }
        if (preg_match('/^(\d{1,2}):(\d{2}):(\d{2})$/', $hora, $m)) {
            return sprintf('%02d:%02d:%02d', (int) $m[1], (int) $m[2], (int) $m[3]);
        }
        throw new InvalidArgumentException('Hora da audiência inválida.');
    }

    private function normalizeLinkAudiencia(mixed $value): ?string
    {
        $link = trim((string) ($value ?? ''));
        if ($link === '') {
            return null;
        }
        if (mb_strlen($link) > 1000) {
            throw new InvalidArgumentException('O link da audiência deve ter no máximo 1000 caracteres.');
        }
        if (!filter_var($link, FILTER_VALIDATE_URL)) {
            throw new InvalidArgumentException('Informe um link válido para a audiência.');
        }

        return $link;
    }

    private function horaAudienciaAlterada(string $horaNova, string $horaAtualRaw): bool
    {
        $horaAtualRaw = trim($horaAtualRaw);
        if ($horaAtualRaw === '') {
            return true;
        }
        try {
            return $this->normalizarHoraAudienciaArmazenamento($horaNova)
                !== $this->normalizarHoraAudienciaArmazenamento($horaAtualRaw);
        } catch (InvalidArgumentException $e) {
            return true;
        }
    }

    /** @return array{0:string,1:string} */
    private function mapPautaTipoToProcessoTipoEPolo(string $tipoPauta): array
    {
        $tipo = strtolower(trim($tipoPauta));
        if ($tipo === 'reu') {
            return [ProcessosPartesRepository::TIPO_REU, ProcessosPartesRepository::POLO_PASSIVO];
        }
        if ($tipo === 'advogado') {
            return [ProcessosPartesRepository::TIPO_ADVOGADO, ProcessosPartesRepository::POLO_TERCEIROS];
        }
        if ($tipo === 'defensor_publico' || $tipo === 'defensoria_publica') {
            return [ProcessosPartesRepository::TIPO_DEFENSOR_PUBLICO, ProcessosPartesRepository::POLO_TERCEIROS];
        }
        if ($tipo === 'vitima') {
            return [ProcessosPartesRepository::TIPO_VITIMA, ProcessosPartesRepository::POLO_ATIVO];
        }
        if ($tipo === 'testemunha_denuncia') {
            return [ProcessosPartesRepository::TIPO_TESTEMUNHA_DENUNCIA, ProcessosPartesRepository::POLO_TERCEIROS];
        }
        if ($tipo === 'testemunha_defesa') {
            return [ProcessosPartesRepository::TIPO_TESTEMUNHA_DEFESA, ProcessosPartesRepository::POLO_TERCEIROS];
        }

        return [ProcessosPartesRepository::TIPO_REQUERENTE, ProcessosPartesRepository::POLO_ATIVO];
    }

    public function deleteParte(string $idParte, ?string $usuarioId): bool
    {
        $usuarioId = trim((string) $usuarioId);
        if ($usuarioId === '') throw new InvalidArgumentException('Usuário autenticado necessário para remover parte da audiência.');
        $parte = $this->parteRepository->findById($idParte);
        if ($parte === null) {
            return false;
        }
        $idPauta = trim((string) ($parte['pauta'] ?? ''));
        $processoIdParte = trim((string) ($parte['processo'] ?? ''));
        $numeroProcParte = trim((string) ($parte['numero_processo'] ?? ''));
        if ($this->connection->inTransaction()) throw new LogicException('Remoção de parte exige transação própria.');
        $this->connection->beginTransaction();
        try {
        $ok = $this->parteRepository->softDelete($idParte, $usuarioId);
        if ($ok && $idPauta !== '') {
            $this->sincronizarDuracaoEHorariosPauta($idPauta);
        }
        if ($ok && $idPauta !== '') {
            $this->recordTaskMovement($idPauta, null, 'updated', 'partes', null, null, $usuarioId, $this->responsibleUserId($idPauta), $processoIdParte);
        }
        if ($ok && $processoIdParte !== '') {
            $this->sincronizarPrioridadesProcessoAposPartes($processoIdParte, $numeroProcParte);
        }

        $this->connection->commit();
        return $ok;
        } catch (Throwable $exception) {
            if ($this->connection->inTransaction()) $this->connection->rollBack();
            throw $exception;
        }
    }

    /** Recalcula duração estimada e horários derivados (útil após migração ou ajuste manual). */
    public function refreshDuracaoEstimadaPauta(string $idPauta): void
    {
        $this->sincronizarDuracaoEHorariosPauta($idPauta);
    }

    private function sincronizarDuracaoEHorariosPauta(string $idPauta): void
    {
        $idPauta = trim($idPauta);
        if ($idPauta === '') {
            return;
        }
        $pauta = $this->pautaRepository->findById($idPauta);
        if ($pauta === null) {
            return;
        }
        $partes = $this->parteRepository->listByPauta($idPauta);
        $tipoAud = trim((string) ($pauta['tipo_audiencia'] ?? ''));
        $dur = SalaAudienciasDuracaoEstimadaHelper::totalEstimadoMinutos($tipoAud, $partes);
        $data = trim((string) ($pauta['data_audiencia'] ?? ''));
        $hora = trim((string) ($pauta['hora_audiencia'] ?? ''));
        $dataHoraDes = SalaAudienciasDuracaoEstimadaHelper::montarDataHoraDesignacao($data, $hora);
        $horaInicio = SalaAudienciasDuracaoEstimadaHelper::normalizarHoraParaSql($hora);
        $horaFim = SalaAudienciasDuracaoEstimadaHelper::horaFimApartirDeInicio($data, $horaInicio, $dur);
        $this->pautaRepository->updateTimingEstimado($idPauta, $dataHoraDes, $horaInicio, $horaFim, $dur);
    }

    private function responsibleUserId(string $pautaId): ?string
    {
        $byPauta = $this->alocadosRepository->findByPautaIds([$pautaId]);
        foreach ($byPauta[$pautaId] ?? [] as $alocado) {
            $id = trim((string) ($alocado['usuario_id'] ?? ''));
            if ($id !== '') return $id;
        }
        return null;
    }

    private function recordTaskMovement(string $entityId, ?string $subtaskId, string $event, ?string $stage, ?string $from, ?string $to, ?string $actorId, ?string $responsibleId, ?string $processId, ?string $allocationSource = null, ?string $allocationRule = null, ?string $previousResponsibleId = null): void
    {
        $occurredAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\\TH:i:s.u\\Z');
        $key = hash('sha256', implode('|', ['audiencia', $entityId, $subtaskId ?? '', $event, $stage ?? '', $from ?? '', $to ?? '', $actorId ?? '', $occurredAt]));
        $this->movementEvents->record($this->connection, [
            'entity_type' => 'audiencia', 'entity_id' => $entityId, 'subtask_id' => $subtaskId,
            'event' => $event, 'stage' => $stage, 'from' => $from, 'to' => $to,
            'user_id' => trim((string) $actorId), 'responsible_user_id' => $responsibleId,
            'previous_responsible_user_id' => $previousResponsibleId, 'allocation_source' => $allocationSource, 'allocation_rule' => $allocationRule,
            'process_id' => $processId, 'occurred_at_utc' => $occurredAt, 'idempotency_key' => $key,
        ]);
    }

    private function withAtomicMovement(callable $operation): mixed
    {
        $owns = !$this->connection->inTransaction();
        $savepoint = $owns ? null : 'pauta_evento_' . bin2hex(random_bytes(8));
        if ($owns) $this->connection->beginTransaction();
        else $this->connection->exec('SAVEPOINT ' . $savepoint);
        try {
            $result = $operation();
            if ($owns) $this->connection->commit();
            else $this->connection->exec('RELEASE SAVEPOINT ' . $savepoint);
            return $result;
        } catch (Throwable $exception) {
            if ($this->connection->inTransaction()) {
                if ($owns) $this->connection->rollBack();
                else {
                    $this->connection->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                    $this->connection->exec('RELEASE SAVEPOINT ' . $savepoint);
                }
            }
            throw $exception;
        }
    }

    private function processoPrioridadesService(): ProcessoPrioridadesService
    {
        if ($this->processoPrioridadesService === null) {
            $this->processoPrioridadesService = new ProcessoPrioridadesService($this->connection);
        }

        return $this->processoPrioridadesService;
    }

    private function sincronizarPrioridadesProcessoAposPartes(string $processoId, string $numeroProcesso): void
    {
        $processoId = trim($processoId);
        if ($processoId === '') {
            return;
        }
        $nPauta = $this->parteRepository->countPartesMenoresAtivasPorProcesso($processoId);
        $this->processoPrioridadesService()->reconciliarAutomaticas($processoId, trim($numeroProcesso), $nPauta);
    }

    /**
     * Estado das prioridades do processo na tela de edição da audiência.
     *
     * @return array<string, mixed>
     */
    public function listPrioridadesEdicaoAudiencia(string $idPauta): array
    {
        $pauta = $this->pautaRepository->findById($idPauta);
        if ($pauta === null) {
            throw new InvalidArgumentException('Audiência não encontrada.');
        }
        $processoId = trim((string) ($pauta['processo'] ?? ''));
        if ($processoId === '') {
            throw new InvalidArgumentException('Processo vinculado à audiência é inválido.');
        }
        $nPauta = $this->parteRepository->countPartesMenoresAtivasPorProcesso($processoId);
        $estado = $this->processoPrioridadesService()->getEstadoEdicaoPorProcessoId($processoId, $nPauta);

        $labels = array_map(static function (array $p): string {
            return (string) ($p['label'] ?? '');
        }, $estado['prioridades']);

        return array_merge($estado, [
            'prioridades_labels' => $labels,
            'prioridade_bloqueada_se_menor' => PrioridadesProcessuaisCatalog::labelForCodigo(PrioridadesProcessuaisCatalog::codigoAutomaticaParteMenor()),
            'prioridade_bloqueada_se_reu_preso' => PrioridadesProcessuaisCatalog::labelForCodigo(PrioridadesProcessuaisCatalog::codigoAutomaticaReuPreso()),
            'prioridade_bloqueada_se_sigiloso' => PrioridadesProcessuaisCatalog::labelForCodigo(PrioridadesProcessuaisCatalog::codigoSigiloso()),
            'prioridade_bloqueada_se_sigiloso_menor_ou_vd' => 'menor ou violência doméstica',
        ]);
    }

    /**
     * @return bool true se a prioridade foi incluída como linha nova no processo
     */
    public function addPrioridadeCatalogoAudiencia(string $idPauta, string $prioridade, ?string $usuarioId): bool
    {
        unset($usuarioId);
        $prioridade = trim($prioridade);
        if ($prioridade === '' || !PrioridadesProcessuaisCatalog::isValid($prioridade)) {
            throw new InvalidArgumentException('Selecione uma prioridade válida do catálogo.');
        }
        $pauta = $this->pautaRepository->findById($idPauta);
        if ($pauta === null) {
            throw new InvalidArgumentException('Audiência não encontrada.');
        }
        $processoId = trim((string) ($pauta['processo'] ?? ''));
        if ($processoId === '') {
            throw new InvalidArgumentException('Processo vinculado à audiência é inválido.');
        }

        return $this->processoPrioridadesService()->adicionarManualPorCodigoOuRotulo($processoId, $prioridade);
    }

    public function removePrioridadeCatalogoAudiencia(string $idPauta, string $prioridade, ?string $usuarioId): void
    {
        unset($usuarioId);
        $prioridade = trim($prioridade);
        if ($prioridade === '' || !PrioridadesProcessuaisCatalog::isValid($prioridade)) {
            throw new InvalidArgumentException('Prioridade inválida.');
        }
        $pauta = $this->pautaRepository->findById($idPauta);
        if ($pauta === null) {
            throw new InvalidArgumentException('Audiência não encontrada.');
        }
        $processoId = trim((string) ($pauta['processo'] ?? ''));
        if ($processoId === '') {
            throw new InvalidArgumentException('Processo vinculado à audiência é inválido.');
        }
        $nPauta = $this->parteRepository->countPartesMenoresAtivasPorProcesso($processoId);
        $this->processoPrioridadesService()->removerPorCodigoOuRotulo($processoId, $prioridade, $nPauta);
    }

    /**
     * Pós-processamento após UPDATE principal. Falhas aqui não devem invalidar o salvamento
     * (evita toast de erro com dados já persistidos).
     */
    private function executarPosUpdatePauta(string $id, string $status, array $payload, ?string $usuarioId): void
    {
        try {
            $this->pautaRepository->ensureEffectiveTimesByStatus($id, $status, $usuarioId);
        } catch (Throwable $e) {
            error_log('[SalaAudienciasPauta.update] ensureEffectiveTimesByStatus: ' . $e->getMessage());
        }

        try {
            $this->sincronizarDuracaoEHorariosPauta($id);
        } catch (Throwable $e) {
            error_log('[SalaAudienciasPauta.update] sincronizarDuracaoEHorariosPauta: ' . $e->getMessage());
        }

        $usuarioAloc = trim((string) ($payload['usuario_id'] ?? ''));
        if ($usuarioAloc !== '') {
            // A alocação faz parte da mesma operação de edição e precisa registrar o ator
            // autenticado. Deixar a falha propagar permite que withAtomicMovement reverta
            // a edição inteira, em vez de responder sucesso com o responsável desatualizado.
            $this->addAlocadoUsuario($id, $usuarioAloc, $usuarioId);
        }

    }
}

