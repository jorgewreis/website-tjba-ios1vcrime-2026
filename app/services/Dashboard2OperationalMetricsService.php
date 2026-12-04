<?php
declare(strict_types=1);

require_once __DIR__ . '/../helpers/CartasExpedidasEstadoFluxo.php';
require_once __DIR__ . '/../helpers/CartasRecebidasFilaHelper.php';
require_once __DIR__ . '/../helpers/EditaisUiCopy.php';

/** Aggregates real unit workflow and prospective movement data for Dashboard 2. */
final class Dashboard2OperationalMetricsService
{
    private PDO $pdo;
    private DateTimeZone $timezone;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
        $this->timezone = new DateTimeZone('America/Bahia');
    }

    public function guideFlow(bool $authorized, int $periodDays = 30): array
    {
        $empty = [
            'disponivel' => false,
            'escopo' => 'guias',
            'etapas' => ['cadastradas'=>null,'aguardando_expedicao'=>null,'expedidas'=>null,'enviadas'=>null,'cumpridas'=>null],
            'cobertura' => 'indisponivel',
            'desconhecidas' => null,
            'total' => null,
        ];
        if (!$authorized || !in_array($periodDays, [7, 30, 90], true)
            || !$this->tableExists('guias') || !$this->tableExists('guias_subtarefas')) return $empty;

        try {
            if ((int) $this->pdo->query('SELECT TIMESTAMPDIFF(MINUTE, UTC_TIMESTAMP(), NOW())')->fetchColumn() !== -180) return $empty;
            $windowDays = $periodDays - 1;
            $sql = "SELECT g.id,g.created_at,g.status AS parent_status,s.id AS subtask_id,s.tipo,s.ordem,s.status AS stage_status\n"
                . "FROM guias g LEFT JOIN guias_subtarefas s ON s.guia_id=g.id\n"
                . "WHERE ((g.created_at >= DATE_SUB(CURDATE(), INTERVAL {$windowDays} DAY) AND g.created_at < DATE_ADD(CURDATE(), INTERVAL 1 DAY)) OR g.created_at IS NULL)\n"
                . "AND LOWER(REPLACE(TRIM(COALESCE(g.status,'')),'concluída','concluida')) NOT IN ('cancelada','cancelado')\n"
                . "ORDER BY g.id,s.ordem,s.id";
            $rows = $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
            $counts = ['cadastradas'=>0,'aguardando_expedicao'=>0,'expedidas'=>0,'enviadas'=>0,'cumpridas'=>0];
            $known = 0;
            $unknown = 0;
            $currentId = null;
            $parentStatus = '';
            $parentCreatedAt = null;
            $stages = [];
            $classify = static function (string $status, ?string $createdAt, array $stages) use (&$counts, &$known, &$unknown): void {
                if ($createdAt === null || trim($createdAt) === '') { $unknown++; return; }
                $normalizedParent = str_replace('concluída', 'concluida', mb_strtolower(trim($status), 'UTF-8'));
                $finished = in_array($normalizedParent, ['concluida','finalizada'], true);
                if (!$finished && !in_array($normalizedParent, ['pendente','em_andamento','em andamento','a fazer'], true)) {
                    $unknown++; return;
                }
                if (count($stages) !== 8) { $unknown++; return; }
                $byOrder = [];
                foreach ($stages as $stage) {
                    $order = (int) ($stage['ordem'] ?? 0);
                    $type = (string) ($stage['tipo'] ?? '');
                    $stepStatus = str_replace('concluída', 'concluida', mb_strtolower(trim((string) ($stage['stage_status'] ?? '')), 'UTF-8'));
                    $expected = [1=>'detalhamento_informacoes',2=>'calculo_pena_multa',3=>'expedicao_guia',4=>'aguardando_assinatura',5=>'juntada_automatica',6=>'gerar_pdf',7=>'envio_guia',8=>'juntada_termo_envio'];
                    if ($order < 1 || $order > 8 || isset($byOrder[$order]) || $type !== $expected[$order]
                        || !in_array($stepStatus, ['pendente','em_andamento','concluida','pulada','cancelada'], true)) {
                        $unknown++; return;
                    }
                    $byOrder[$order] = $stepStatus;
                }
                for ($order=1; $order<=8; $order++) if (!isset($byOrder[$order])) { $unknown++; return; }

                $firstOpen = null;
                foreach ($byOrder as $order=>$stepStatus) {
                    if (in_array($stepStatus, ['pendente','em_andamento'], true)) { $firstOpen = $order; break; }
                }
                if ($firstOpen === null) {
                    if ($finished && $byOrder[8] === 'concluida') $counts['cumpridas']++;
                    else { $unknown++; return; }
                    $known++; return;
                }
                if ($finished) { $unknown++; return; }
                if ($firstOpen <= 2) $counts['cadastradas']++;
                elseif ($firstOpen === 3) $counts['aguardando_expedicao']++;
                elseif ($firstOpen <= 7) $counts['expedidas']++;
                else $counts['enviadas']++;
                $known++;
            };

            foreach ($rows as $row) {
                $id = trim((string) ($row['id'] ?? ''));
                if ($id === '') { $unknown++; continue; }
                if ($currentId !== null && $currentId !== $id) {
                    $classify($parentStatus, $parentCreatedAt, $stages);
                    $stages = [];
                }
                $currentId = $id;
                $parentStatus = (string) ($row['parent_status'] ?? '');
                $parentCreatedAt = is_string($row['created_at'] ?? null) ? $row['created_at'] : null;
                if (($row['subtask_id'] ?? null) !== null) $stages[] = $row;
            }
            if ($currentId !== null) $classify($parentStatus, $parentCreatedAt, $stages);
            $total = array_sum($counts);
            if ($known === 0 && $unknown > 0) return [...$empty, 'desconhecidas'=>$unknown];
            return [
                'disponivel' => $known > 0 || $unknown === 0,
                'escopo' => 'guias',
                'etapas' => $counts,
                'cobertura' => $unknown === 0 ? 'completa' : 'parcial',
                'desconhecidas' => $unknown,
                'total' => $total,
            ];
        } catch (Throwable $e) {
            error_log('dashboard resumo [fluxo real de guias]: falha interna.');
            return $empty;
        }
    }

    /**
     * Current-stage snapshots for modules whose active stage can be proven.
     * Counts are never combined across different modules or stage vocabularies.
     */
    public function operationalFlow(bool $authorized, int $periodDays = 30): array
    {
        $empty = [
            'disponivel'=>false,
            'escopo'=>'posicao_atual',
            'fluxos'=>[],
            'fontes_nao_mapeadas'=>[],
        ];
        if (!$authorized || !in_array($periodDays, [7,30,90], true)
            || $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') return $empty;
        try {
            if ((int) $this->pdo->query('SELECT TIMESTAMPDIFF(MINUTE, UTC_TIMESTAMP(), NOW())')->fetchColumn() !== -180) return $empty;
        } catch (Throwable) {
            return $empty;
        }
        $windowDays = $periodDays - 1;

        $flows = [];
        $unmapped = [];

        try {
            $guide = $this->guideFlow(true, $periodDays);
            if ($guide['disponivel']) {
                $flows[] = [
                    'chave'=>'guias',
                    'titulo'=>'Guias',
                    'etapas'=>[
                        ['key'=>'cadastradas','label'=>'Cadastradas','count'=>$guide['etapas']['cadastradas']],
                        ['key'=>'aguardando_expedicao','label'=>'Aguardando expedição','count'=>$guide['etapas']['aguardando_expedicao']],
                        ['key'=>'expedidas','label'=>'Expedidas','count'=>$guide['etapas']['expedidas']],
                        ['key'=>'enviadas','label'=>'Enviadas','count'=>$guide['etapas']['enviadas']],
                        ['key'=>'cumpridas','label'=>'Cumpridas','count'=>$guide['etapas']['cumpridas']],
                    ],
                    'cobertura'=>$guide['cobertura'],
                    'escopo'=>'cadastros_no_periodo_estado_atual',
                    'periodo_dias'=>$periodDays,
                    'nota'=>'Etapa atual das guias cadastradas no período selecionado.',
                    'desconhecidas'=>$guide['desconhecidas'],
                ];
            } else {
                $unmapped[] = 'Guias: fonte de etapas indisponível.';
            }
        } catch (Throwable $e) {
            error_log('dashboard resumo [fluxo de guias]: falha interna.');
            $unmapped[] = 'Guias: fonte de etapas indisponível.';
        }

        if ($this->tableExists('cartas_expedidas') && $this->tableExists('cartas_expedidas_subtarefas')) {
            try {
                $states = $this->pdo->query(CartasExpedidasEstadoFluxo::consultaEstados(false, $periodDays))->fetchAll(PDO::FETCH_ASSOC);
                $counts = ['cadastro_expedicao'=>0,'aguardando_assinatura'=>0,'envio'=>0,'juntada_termo_envio'=>0,'finalizadas'=>0];
                $unknown = 0;
                foreach ($states as $state) {
                    $status = CartasExpedidasEstadoFluxo::normalizar((string)($state['status'] ?? ''));
                    if ($status === 'cancelada' || $status === 'cancelado') continue;
                    $stage = (string)($state['etapa'] ?? 'indeterminada');
                    if ($stage === 'cadastro_expedicao') $counts['cadastro_expedicao']++;
                    elseif ($stage === 'aguardando_assinatura') $counts['aguardando_assinatura']++;
                    elseif ($stage === 'envio') $counts['envio']++;
                    elseif ($stage === 'juntada_termo_envio') $counts['juntada_termo_envio']++;
                    elseif ($stage === 'devolucao') continue; // etapa de devolução não é exibida no fluxo operacional
                    elseif ($stage === 'encerrada' && in_array($status, ['concluida','finalizada'], true)) $counts['finalizadas']++;
                    else $unknown++;
                }
                $flows[] = [
                    'chave'=>'cartas_expedidas',
                    'titulo'=>'Cartas expedidas',
                    'etapas'=>[
                        ['key'=>'cadastro_expedicao','label'=>'Cadastro/Expedição','count'=>$counts['cadastro_expedicao']],
                        ['key'=>'aguardando_assinatura','label'=>'Aguardando assinatura','count'=>$counts['aguardando_assinatura']],
                        ['key'=>'envio','label'=>'Aguardando envio','count'=>$counts['envio']],
                        ['key'=>'juntada_termo_envio','label'=>'Juntada do termo de envio','count'=>$counts['juntada_termo_envio']],
                        ['key'=>'finalizadas','label'=>'Finalizadas','count'=>$counts['finalizadas']],
                    ],
                    'cobertura'=>$unknown === 0 ? 'completa' : 'parcial',
                    'escopo'=>'cadastros_no_periodo_estado_atual',
                    'periodo_dias'=>$periodDays,
                    'nota'=>'Etapa atual das cartas expedidas cadastradas no período.'.($unknown > 0 ? ' Há cartas com etapa a conferir.' : ''),
                    'desconhecidas'=>$unknown,
                ];
            } catch (Throwable $e) {
                error_log('dashboard resumo [fluxo de cartas expedidas]: falha interna.');
                $unmapped[] = 'Cartas expedidas: fonte de etapas indisponível.';
            }
        } else {
            $unmapped[] = 'Cartas expedidas: subtarefas operacionais indisponíveis.';
        }

        if ($this->tableExists('cartas_recebidas') && $this->tableExists('cartas_recebidas_subtarefas')) {
            try {
                $rows = $this->pdo->query(
                    "SELECT p.id,p.status parent_status,s.id subtask_id,s.tipo,s.ordem,s.status stage_status,s.created_at,s.updated_at "
                    ."FROM cartas_recebidas p LEFT JOIN cartas_recebidas_subtarefas s ON s.carta_recebida_id=p.id "
                    ."WHERE ((p.created_at >= DATE_SUB(CURDATE(), INTERVAL {$windowDays} DAY) AND p.created_at < DATE_ADD(CURDATE(), INTERVAL 1 DAY)) OR p.created_at IS NULL) "
                    ."ORDER BY p.id,s.ordem,s.id"
                )->fetchAll(PDO::FETCH_ASSOC);
                $counts = ['cumprimento'=>0,'devolucao'=>0,'finalizadas'=>0];
                $unknown = 0; $currentId = null; $parentStatus = ''; $stages = [];
                $classify = static function () use (&$counts,&$unknown,&$parentStatus,&$stages): void {
                    $status = CartasRecebidasFilaHelper::resolver(['status'=>$parentStatus], $stages);
                    if (($status['grupo'] ?? '') === 'cancelada') return;
                    if (($status['consistente'] ?? false) !== true) { $unknown++; return; }
                    if (($status['grupo'] ?? '') === 'cumprimento') $counts['cumprimento']++;
                    elseif (($status['grupo'] ?? '') === 'devolucao') $counts['devolucao']++;
                    elseif (($status['grupo'] ?? '') === 'encerrada') $counts['finalizadas']++;
                    else $unknown++;
                };
                foreach ($rows as $row) {
                    $id = trim((string)($row['id'] ?? ''));
                    if ($id === '') { $unknown++; continue; }
                    if ($currentId !== null && $id !== $currentId) { $classify(); $stages=[]; }
                    $currentId = $id;
                    $parentStatus = (string)($row['parent_status'] ?? '');
                    if (($row['subtask_id'] ?? null) !== null) $stages[] = [
                        'id'=>$row['subtask_id'],'tipo'=>$row['tipo'],'ordem'=>$row['ordem'],
                        'status'=>$row['stage_status'],'created_at'=>$row['created_at'],'updated_at'=>$row['updated_at'],
                    ];
                }
                if ($currentId !== null) $classify();
                $flows[] = [
                    'chave'=>'cartas_recebidas',
                    'titulo'=>'Cartas recebidas',
                    'etapas'=>[
                        ['key'=>'cumprimento','label'=>'Aguardando cumprimento','count'=>$counts['cumprimento']],
                        ['key'=>'devolucao','label'=>'Aguardando devolução','count'=>$counts['devolucao']],
                        ['key'=>'finalizadas','label'=>'Finalizadas','count'=>$counts['finalizadas']],
                    ],
                    'cobertura'=>$unknown === 0 ? 'completa' : 'parcial',
                    'escopo'=>'cadastros_no_periodo_estado_atual',
                    'periodo_dias'=>$periodDays,
                    'nota'=>'Etapa atual das cartas recebidas cadastradas no período.'.($unknown > 0 ? ' Há cartas com etapa a conferir.' : ''),
                    'desconhecidas'=>$unknown,
                ];
            } catch (Throwable $e) {
                error_log('dashboard resumo [fluxo de cartas recebidas]: falha interna.');
                $unmapped[] = 'Cartas recebidas: fonte de etapas indisponível.';
            }
        } else {
            $unmapped[] = 'Cartas recebidas: subtarefas operacionais indisponíveis.';
        }

        $genericModules = [
            [
                'chave'=>'oficios', 'titulo'=>'Ofícios do Cartório', 'parent'=>'oficios_cartorio',
                'child'=>'oficios_cartorio_subtarefas', 'foreign'=>'oficio_cartorio_id',
                'phaseTypes'=>['enviar_oficio'=>'envio','juntar_termo_envio'=>'juntada'],
                'phaseLabels'=>['envio'=>'Aguardando envio','juntada'=>'Aguardando juntada','finalizadas'=>'Finalizados'],
                'activeParentStatuses'=>['pendente'],
            ],
            [
                'chave'=>'editais', 'titulo'=>'Editais', 'parent'=>'editais',
                'child'=>'editais_subtarefas', 'foreign'=>'edital_id',
                'phaseTypes'=>['certificacao_publicacao'=>'publicacao','certificacao_decurso_prazo'=>'decurso'],
                'phaseLabels'=>['publicacao'=>'Aguardando publicação','decurso'=>'Aguardando decurso de prazo','finalizadas'=>'Finalizados'],
                'activeParentStatuses'=>[
                    CartasExpedidasEstadoFluxo::normalizar(EditaisUiCopy::STATUS_AGUARDANDO_PUBLICACAO),
                    CartasExpedidasEstadoFluxo::normalizar(EditaisUiCopy::STATUS_AGUARDANDO_DECURSO),
                    'pendente','em_andamento',
                ],
            ],
        ];
        foreach ($genericModules as $module) {
            if (!$this->tableExists($module['parent']) || !$this->tableExists($module['child'])) {
                $unmapped[] = $module['titulo'].': subtarefas operacionais indisponíveis.';
                continue;
            }
            try {
                $rows = $this->pdo->query(
                    "SELECT p.id,p.status parent_status,s.id subtask_id,s.tipo,s.ordem,s.status stage_status "
                    ."FROM {$module['parent']} p LEFT JOIN {$module['child']} s ON s.{$module['foreign']}=p.id "
                    ."WHERE ((p.created_at >= DATE_SUB(CURDATE(), INTERVAL {$windowDays} DAY) AND p.created_at < DATE_ADD(CURDATE(), INTERVAL 1 DAY)) OR p.created_at IS NULL) "
                    ."ORDER BY p.id,s.ordem,s.id"
                )->fetchAll(PDO::FETCH_ASSOC);
                $counts = array_fill_keys(array_keys($module['phaseLabels']), 0);
                $unknown = 0; $currentId = null; $parentStatus = ''; $stages = [];
                $classify = static function () use (&$counts,&$unknown,&$parentStatus,&$stages,$module): void {
                    $parent = CartasExpedidasEstadoFluxo::normalizar($parentStatus);
                    if (in_array($parent,['cancelada','cancelado','excluida','excluido'],true)) return;
                    if (!in_array($parent,['concluida','finalizada'],true)
                        && !in_array($parent,$module['activeParentStatuses'],true)) { $unknown++; return; }
                    if ($stages === []) { $unknown++; return; }
                    $valid = ['pendente','em_andamento','concluida','pulada','cancelada'];
                    foreach ($stages as $stage) {
                        if (!in_array(CartasExpedidasEstadoFluxo::normalizar((string)$stage['stage_status']),$valid,true)) { $unknown++; return; }
                    }
                    if (in_array($parent,['concluida','finalizada'],true)) {
                        foreach ($stages as $stage) {
                            if (!in_array(CartasExpedidasEstadoFluxo::normalizar((string)$stage['stage_status']),['concluida','pulada'],true)) { $unknown++; return; }
                        }
                        $counts['finalizadas']++; return;
                    }
                    $orders = [];
                    foreach ($stages as $candidate) {
                        $order = (string)($candidate['ordem'] ?? '');
                        if ($order === '' || isset($orders[$order])) { $unknown++; return; }
                        $orders[$order] = true;
                    }
                    usort($stages,static fn(array $a,array $b): int => ((int)($a['ordem']??PHP_INT_MAX)) <=> ((int)($b['ordem']??PHP_INT_MAX)));
                    $active = array_values(array_filter($stages,static fn(array $stage): bool => CartasExpedidasEstadoFluxo::normalizar((string)$stage['stage_status']) === 'em_andamento'));
                    if (count($active)>1) { $unknown++; return; }
                    if (count($active)===1) {
                        $stage=$active[0]; $seenActive=false;
                        foreach ($stages as $candidate) {
                            $candidateStatus=CartasExpedidasEstadoFluxo::normalizar((string)$candidate['stage_status']);
                            if ($candidate === $stage) { $seenActive=true; continue; }
                            if ((!$seenActive && !in_array($candidateStatus,['concluida','pulada'],true))
                                || ($seenActive && $candidateStatus!=='pendente')) { $unknown++; return; }
                        }
                    }
                    else {
                        $pending = array_values(array_filter($stages,static fn(array $stage): bool => CartasExpedidasEstadoFluxo::normalizar((string)$stage['stage_status']) === 'pendente'));
                        if ($pending===[]) { $unknown++; return; }
                        $stage=$pending[0];
                        foreach ($stages as $candidate) {
                            $candidateStatus=CartasExpedidasEstadoFluxo::normalizar((string)$candidate['stage_status']);
                            if ((int)$candidate['ordem'] < (int)$stage['ordem'] && !in_array($candidateStatus,['concluida','pulada'],true)) { $unknown++; return; }
                            if ((int)$candidate['ordem'] > (int)$stage['ordem'] && $candidateStatus!=='pendente') { $unknown++; return; }
                        }
                    }
                    $type = trim((string)($stage['tipo']??''));
                    $phase = $module['phaseTypes'][$type] ?? null;
                    if ($phase===null || !array_key_exists($phase,$counts)) { $unknown++; return; }
                    $counts[$phase]++;
                };
                foreach ($rows as $row) {
                    $id=trim((string)($row['id']??''));
                    if ($id==='' ) { $unknown++; continue; }
                    if ($currentId!==null && $id!==$currentId) { $classify(); $stages=[]; }
                    $currentId=$id; $parentStatus=(string)($row['parent_status']??'');
                    if (($row['subtask_id']??null)!==null) $stages[]=$row;
                }
                if ($currentId!==null) $classify();
                $stagesOutput=[];
                foreach ($module['phaseLabels'] as $key=>$label) $stagesOutput[]=['key'=>$key,'label'=>$label,'count'=>$counts[$key]];
                $flows[]=[
                    'chave'=>$module['chave'],'titulo'=>$module['titulo'],'etapas'=>$stagesOutput,
                    'cobertura'=>$unknown===0?'completa':'parcial',
                    'escopo'=>'cadastros_no_periodo_estado_atual','periodo_dias'=>$periodDays,
                    'nota'=>'Etapa atual dos cadastros no período.'.($unknown>0?' Há registros com etapa a conferir.':''),
                    'desconhecidas'=>$unknown,
                ];
            } catch (Throwable $e) {
                error_log('dashboard resumo [fluxo '.$module['chave'].']: falha interna.');
                $unmapped[] = $module['titulo'].': fonte de etapas indisponível.';
            }
        }

        // CEJUSC stores the referral, but no operational status transition that
        // would identify a current protection-measure stage.
        $unmapped[] = 'Medidas protetivas: o encaminhamento não registra a etapa operacional atual.';
        $unmapped[] = 'Ofícios do Gabinete e monitoramento eletrônico: sem mapeamento de etapa atual validado.';

        return [
            'disponivel'=>$flows!==[],
            'escopo'=>'posicao_atual',
            'periodo_dias'=>$periodDays,
            'fluxos'=>$flows,
            'fontes_nao_mapeadas'=>$unmapped,
        ];
    }

    /** Uses the same completed-send timestamp as the outgoing-letters queue. */
    public function outgoingLetterDeadlineBuckets(bool $authorized): array
    {
        $empty = [
            'disponivel'=>false, 'escopo'=>'cartas_expedidas', 'cobertura'=>'indisponivel',
            'vencidos'=>null, 'vence_hoje'=>null, 'proximas_48_horas'=>null,
            'apos_48_horas_ate_7_dias'=>null, 'proximos_7_dias'=>null,
            'total_monitorado'=>null, 'maior_atraso_dias'=>null, 'proximo_vencimento'=>null,
        ];
        if (!$authorized || $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql'
            || !$this->tableExists('cartas_expedidas') || !$this->tableExists('cartas_expedidas_subtarefas')
            || !$this->tableExists('tarefa_movimentacoes') || !$this->tableExists('dashboard2_metric_coverage')) return $empty;

        try {
            $offsetMinutes = (int) $this->pdo->query('SELECT TIMESTAMPDIFF(MINUTE, UTC_TIMESTAMP(), NOW())')->fetchColumn();
            if ($offsetMinutes !== -180) return $empty;
            $coverage = $this->coverageStart('tarefa_movimentacoes');
            if ($coverage === null) return $empty;
            $states = $this->pdo->query(CartasExpedidasEstadoFluxo::consultaEstados(true))->fetchAll(PDO::FETCH_ASSOC);
            $pending = [];
            $stageIds = $this->pdo->prepare("SELECT id FROM cartas_expedidas_subtarefas WHERE carta_expedida_id=? AND tipo=? AND status=? ORDER BY id LIMIT 2");
            $movement = $this->pdo->prepare("SELECT ocorrido_em_utc FROM tarefa_movimentacoes WHERE entidade_tipo='carta_expedida' AND entidade_id=? AND subtarefa_id=? AND evento=? AND etapa=? AND ocorrido_em_utc>=? AND expires_at_utc>UTC_TIMESTAMP(6) ORDER BY ocorrido_em_utc DESC,id DESC LIMIT 1");
            foreach ($states as $state) {
                $stage = (string) ($state['etapa'] ?? '');
                if ($stage === 'indeterminada') return $empty;
                if ($stage !== 'devolucao') continue;
                $id = trim((string) ($state['id'] ?? ''));
                $days = $state['prazo_dias'] ?? null;
                if ($id === '' || !(is_int($days) || (is_string($days) && ctype_digit($days)))) return $empty;
                $days = (int) $days;
                if ($days > 0) {
                    $stageIds->execute([$id, 'aguardando_envio', 'concluida']);
                    $sendIds = $stageIds->fetchAll(PDO::FETCH_COLUMN);
                    $stageIds->execute([$id, 'aguardando_devolucao', 'em_andamento']);
                    $returnIds = $stageIds->fetchAll(PDO::FETCH_COLUMN);
                    if (count($sendIds) !== 1 || count($returnIds) !== 1) return $empty;
                    $coverageUtc = $coverage->format('Y-m-d H:i:s.u');
                    $movement->execute([$id, (string)$sendIds[0], 'stage_completed', 'aguardando_envio', $coverageUtc]);
                    $sentAt = $movement->fetchColumn();
                    $movement->execute([$id, (string)$returnIds[0], 'stage_started', 'aguardando_devolucao', $coverageUtc]);
                    $returnStarted = $movement->fetchColumn();
                    if (!is_string($sentAt) || !is_string($returnStarted)) return $empty;
                    $sentUtc = new DateTimeImmutable($sentAt, new DateTimeZone('UTC'));
                    $returnUtc = new DateTimeImmutable($returnStarted, new DateTimeZone('UTC'));
                    if ($returnUtc <= $sentUtc) return $empty;
                    $sentDate = $sentUtc->setTimezone($this->timezone)->format('Y-m-d');
                    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $sentDate, $this->timezone);
                    if ($parsed === false || $parsed->format('Y-m-d') !== $sentDate) return $empty;
                    $pending[$id] = ['days'=>$days,'sent'=>$parsed];
                }
            }

            $today = new DateTimeImmutable('today', $this->timezone);
            $counts = ['vencidos'=>0,'vence_hoje'=>0,'proximas_48_horas'=>0,'apos_48_horas_ate_7_dias'=>0];
            $largestOverdue = null;
            $nearest = null;
            if ($pending !== []) {
                foreach ($pending as $item) {
                    $due = $item['sent']->modify('+' . $item['days'] . ' days');
                    if ($due < $today) {
                        $counts['vencidos']++;
                        $largestOverdue = max($largestOverdue ?? 0, (int) $due->diff($today)->days);
                    } elseif ($due <= $today->modify('+6 days')) {
                        if ($due == $today) $counts['vence_hoje']++;
                        elseif ($due <= $today->modify('+2 days')) $counts['proximas_48_horas']++;
                        else $counts['apos_48_horas_ate_7_dias']++;
                        $iso = $due->format('Y-m-d');
                        if ($nearest === null || $iso < $nearest) $nearest = $iso;
                    }
                }
            }
            $upcoming = $counts['vence_hoje'] + $counts['proximas_48_horas'] + $counts['apos_48_horas_ate_7_dias'];
            return [
                'disponivel'=>true, 'escopo'=>'cartas_expedidas', 'cobertura'=>'completa',
                ...$counts, 'proximos_7_dias'=>$upcoming, 'total_monitorado'=>$counts['vencidos'] + $upcoming,
                'maior_atraso_dias'=>$largestOverdue, 'proximo_vencimento'=>$nearest,
            ];
        } catch (Throwable $e) {
            error_log('dashboard resumo [datas comprovadas de expedição]: falha interna.');
            return $empty;
        }
    }

    /** Datas de decurso de editais são datas civis, sem horário de vencimento. */
    public function editalDeadlineBuckets(bool $authorized): array
    {
        $empty = [
            'disponivel'=>false, 'escopo'=>'editais', 'granularidade'=>'dia_calendario', 'cobertura'=>'indisponivel',
            'vencidos'=>null, 'vence_hoje'=>null, 'proximos_2_dias'=>null, 'dias_3_a_7'=>null,
            'proximos_7_dias'=>null, 'total_monitorado'=>null,
        ];
        if (!$authorized || $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql'
            || !$this->tableExists('editais') || !$this->tableExists('editais_subtarefas')
            || !$this->columnExists('editais', 'data_decurso_prazo')) return $empty;

        try {
            $rows = $this->pdo->query("SELECT p.id,p.data_decurso_prazo,s.status etapa_status
                FROM editais p JOIN editais_subtarefas s ON s.edital_id=p.id
                WHERE s.tipo='certificacao_decurso_prazo' AND s.status='em_andamento'
                  AND LOWER(REPLACE(TRIM(COALESCE(p.status,'')),'concluída','concluida')) NOT IN ('concluida','finalizada','cancelada')
                ORDER BY p.id,s.id")->fetchAll(PDO::FETCH_ASSOC);
            $counts = ['vencidos'=>0,'vence_hoje'=>0,'proximos_2_dias'=>0,'dias_3_a_7'=>0];
            $seen = [];
            $today = new DateTimeImmutable('today', $this->timezone);
            foreach ($rows as $row) {
                $id = trim((string)($row['id'] ?? ''));
                $raw = trim((string)($row['data_decurso_prazo'] ?? ''));
                if ($id === '' || isset($seen[$id]) || !in_array((string)($row['etapa_status'] ?? ''), ['em_andamento'], true)) return $empty;
                $seen[$id] = true;
                $due = DateTimeImmutable::createFromFormat('!Y-m-d', $raw, $this->timezone);
                if ($due === false || $due->format('Y-m-d') !== $raw) return $empty;
                if ($due < $today) $counts['vencidos']++;
                elseif ($due == $today) $counts['vence_hoje']++;
                elseif ($due <= $today->modify('+2 days')) $counts['proximos_2_dias']++;
                elseif ($due <= $today->modify('+6 days')) $counts['dias_3_a_7']++;
            }
            $upcoming = $counts['vence_hoje'] + $counts['proximos_2_dias'] + $counts['dias_3_a_7'];
            return [
                'disponivel'=>true, 'escopo'=>'editais', 'granularidade'=>'dia_calendario', 'cobertura'=>'completa',
                ...$counts, 'proximos_7_dias'=>$upcoming, 'total_monitorado'=>$counts['vencidos'] + $upcoming,
            ];
        } catch (Throwable) {
            error_log('dashboard resumo [datas civis de decurso de editais]: falha interna.');
            return $empty;
        }
    }

    /** Entradas/conclusões de etapa por dia; saldo é a variação acumulada no período. */
    public function queueEvolution(int $periodDays): array
    {
        $labels = $this->labels($periodDays);
        $empty = ['labels'=>$labels,'entradas'=>array_fill(0,$periodDays,null),'conclusoes'=>array_fill(0,$periodDays,null),'saldo'=>array_fill(0,$periodDays,null),'cobertura_inicio'=>null,'completa'=>false];
        $range = $this->range($periodDays);
        if ($range === null || !$this->tableExists('tarefa_movimentacoes') || !$this->tableExists('dashboard2_metric_coverage')) return $empty;
        try {
            $coverage = $this->coverageStart('tarefa_movimentacoes');
            if ($coverage === null) return $empty;
            if (!preg_match('/^[+-](?:0[0-9]|1[0-4]):[0-5][0-9]$/D', $range['offset'])) return $empty;
            $first = $range['start'];
            $from = $coverage > $first ? $coverage : $first;
            $localDate = "DATE(CONVERT_TZ(ocorrido_em_utc,'+00:00','{$range['offset']}'))";
            $stmt = $this->pdo->prepare(
                "SELECT {$localDate} dia,"
                . "SUM(evento='stage_started') entradas,SUM(evento='stage_completed') conclusoes "
                . "FROM tarefa_movimentacoes WHERE ocorrido_em_utc>=:from AND ocorrido_em_utc<:until "
                . "AND entidade_tipo IN ('carta_expedida','carta_recebida','guia','oficio_cartorio','oficio_gabinete','edital','audiencia','monitoramento_eletronico') "
                . "AND evento IN ('stage_started','stage_completed') GROUP BY {$localDate}"
            );
            $stmt->execute([
                ':from'=>$from->format('Y-m-d H:i:s.u'), ':until'=>$range['until']->format('Y-m-d H:i:s.u'),
            ]);
            $entries = $complete = array_fill(0, $periodDays, null);
            $coverageLocal = $coverage->setTimezone($this->timezone);
            foreach ($range['dates'] as $index=>$date) {
                $dayStart = new DateTimeImmutable($date . ' 00:00:00', $this->timezone);
                if ($coverageLocal <= $dayStart) { $entries[$index] = 0; $complete[$index] = 0; }
            }
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $idx = array_search((string)($row['dia']??''), $range['dates'], true);
                $in = $this->nonNegativeInt($row['entradas'] ?? null);
                $out = $this->nonNegativeInt($row['conclusoes'] ?? null);
                if ($idx === false || $in === null || $out === null) throw new RuntimeException('Evento diário inválido.');
                $entries[$idx] = $in; $complete[$idx] = $out;
            }
            $saldo = array_fill(0, $periodDays, null); $running = 0; $known = false;
            foreach ($range['dates'] as $index=>$date) {
                if ($entries[$index] === null || $complete[$index] === null) continue;
                $known = true; $running += $entries[$index] - $complete[$index]; $saldo[$index] = $running;
            }
            if (!$known) return $empty;
            return ['labels'=>$labels,'entradas'=>$entries,'conclusoes'=>$complete,'saldo'=>$saldo,'cobertura_inicio'=>$coverageLocal->format(DateTimeInterface::ATOM),'completa'=>$coverage <= $range['start'],'interpretacao'=>'variacao_acumulada_sem_estoque_inicial','escopo'=>'tarefas_com_trilha'];
        } catch (Throwable $e) {
            error_log('dashboard resumo [evolução de etapas]: '.$e->getMessage());
            return $empty;
        }
    }

    /** Counts only stages with a recorded completion timestamp, never a synthetic backfill. */
    public function unitActivities(int $periodDays): array
    {
        $empty = ['labels'=>$this->labels($periodDays),'atividades'=>array_fill(0,$periodDays,null),'periodo_anterior'=>array_fill(0,$periodDays,null),'total'=>null,'periodo_anterior_total'=>null,'cobertura_inicio'=>null,'completa'=>false,'escopo'=>'etapas_concluidas_trilha'];
        $range = $this->range($periodDays);
        if ($range === null || !$this->tableExists('tarefa_movimentacoes') || !$this->tableExists('dashboard2_metric_coverage')) return $empty;
        try {
            $coverage = $this->coverageStart('tarefa_movimentacoes');
            if ($coverage === null) return $empty;
            if (!preg_match('/^[+-](?:0[0-9]|1[0-4]):[0-5][0-9]$/D', $range['offset'])) return $empty;
            $previousStart = $range['start']->modify('-'.$periodDays.' days');
            $from = $coverage > $previousStart ? $coverage : $previousStart;
            $localDate = "DATE(CONVERT_TZ(ocorrido_em_utc,'+00:00','{$range['offset']}'))";
            $stmt = $this->pdo->prepare(
                "SELECT {$localDate} dia,COUNT(*) total "
                . "FROM tarefa_movimentacoes WHERE evento='stage_completed' AND ocorrido_em_utc>=:from AND ocorrido_em_utc<:until "
                . "AND entidade_tipo IN ('carta_expedida','carta_recebida','guia','oficio_cartorio','oficio_gabinete','edital','audiencia','monitoramento_eletronico') "
                . "GROUP BY {$localDate}"
            );
            $stmt->execute([':from'=>$from->format('Y-m-d H:i:s.u'),':until'=>$range['until']->format('Y-m-d H:i:s.u')]);
            $current = $previous = array_fill(0,$periodDays,null);
            for ($i=0;$i<$periodDays;$i++) {
                $currentStart = new DateTimeImmutable($range['dates'][$i].' 00:00:00',$this->timezone);
                $prevDate = $currentStart->modify('-'.$periodDays.' days')->format('Y-m-d');
                if ($coverage->setTimezone($this->timezone) <= $currentStart) $current[$i] = 0;
                if ($coverage->setTimezone($this->timezone) <= new DateTimeImmutable($prevDate.' 00:00:00',$this->timezone)) $previous[$i] = 0;
            }
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $day = (string)($row['dia']??''); $count = $this->nonNegativeInt($row['total']??null);
                if ($count === null) throw new RuntimeException('Contagem de atividades inválida.');
                $currentIndex = array_search($day,$range['dates'],true);
                if ($currentIndex !== false) { $current[$currentIndex] = $count; continue; }
                $previousDate = (new DateTimeImmutable($day.' 00:00:00',$this->timezone))->modify('+'.$periodDays.' days')->format('Y-m-d');
                $previousIndex = array_search($previousDate,$range['dates'],true);
                if ($previousIndex !== false) $previous[$previousIndex] = $count;
                else throw new RuntimeException('Dia fora dos períodos solicitados.');
            }
            if (!array_filter($current,static fn($v)=>$v!==null)) return $empty;
            $currentKnown = array_values(array_filter($current,static fn($v)=>$v!==null));
            $previousKnown = array_values(array_filter($previous,static fn($v)=>$v!==null));
            $coverageLocal = $coverage->setTimezone($this->timezone);
            return [
                'labels'=>$range['labels'],'atividades'=>$current,'periodo_anterior'=>$previous,
                'total'=>array_sum($currentKnown),
                'periodo_anterior_total'=>count($previousKnown)===$periodDays ? array_sum($previousKnown) : null,
                'cobertura_inicio'=>$coverageLocal->format(DateTimeInterface::ATOM),
                'completa'=>$coverage <= $previousStart,'escopo'=>'etapas_concluidas_trilha',
            ];
        } catch (Throwable $e) {
            error_log('dashboard resumo [atividades da unidade]: falha interna.');
            return $empty;
        }
    }

    /** This dashboard row uses only pending guide and publication stage tracking available today. */
    public function pendingAging(bool $authorized, array $expectedCounts): array
    {
        $labels = [
            ['key'=>'ate_7_dias','label'=>'Até 7 dias'],
            ['key'=>'8_a_15_dias','label'=>'De 8 a 15 dias'],
            ['key'=>'16_a_30_dias','label'=>'De 16 a 30 dias'],
            ['key'=>'mais_de_30_dias','label'=>'Mais de 30 dias'],
        ];
        $pendingKeys = ['cartas_prazos_vencidos','cartas_expedidas_cadastro','cartas_expedidas_envio','oficios_envio','oficios_juntada','guias_expedicao','guias_envio','editais_publicacao'];
        $unavailableDetails = array_fill_keys($pendingKeys, ['tempo_fila_dias'=>null,'tempo_fila_cobertura'=>'indisponivel']);
        $empty = ['faixas'=>array_map(static fn($item)=>$item+['count'=>null],$labels),'rastreadas'=>null,'total_pendencias'=>null,'sem_data'=>null,'completa'=>false,'detalhes'=>$unavailableDetails,'cobertura'=>'indisponivel'];
        if (!$authorized || $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql'
            || !$this->tableExists('tarefa_movimentacoes') || !$this->tableExists('dashboard2_metric_coverage')) return $empty;
        $movementCoverage = $this->coverageStart('tarefa_movimentacoes');
        if ($movementCoverage === null) return $empty;

        $sources = [
            ['keys'=>['cartas_prazos_vencidos'],'tables'=>['cartas_expedidas','cartas_expedidas_subtarefas','cartas_recebidas','cartas_recebidas_subtarefas']],
            ['keys'=>['cartas_expedidas_cadastro'],'tables'=>['cartas_expedidas','cartas_expedidas_subtarefas']],
            ['keys'=>['cartas_expedidas_envio'],'tables'=>['cartas_expedidas','cartas_expedidas_subtarefas']],
            ['keys'=>['oficios_envio','oficios_juntada'],'tables'=>['oficios_cartorio','oficios_cartorio_subtarefas']],
            ['keys'=>['guias_expedicao','guias_envio'],'tables'=>['guias','guias_subtarefas']],
            ['keys'=>['editais_publicacao'],'tables'=>['editais','editais_subtarefas']],
        ];
        $sourceReady = array_fill_keys($pendingKeys, false);
        $expected = [];
        $expectedKnown = true;
        foreach ($pendingKeys as $key) {
            $value = $expectedCounts[$key] ?? null;
            if (!is_int($value) || $value < 0) { $expectedKnown = false; $expected[$key] = 0; }
            else $expected[$key] = $value;
        }

        $tasks = [];
        foreach ($sources as $source) {
            $sourceKeys = $source['keys'];
            $tablesAvailable = true;
            foreach ($source['tables'] as $table) if (!$this->tableExists($table)) { $tablesAvailable = false; break; }
            $hasCounts = true;
            foreach ($sourceKeys as $key) if (!isset($expectedCounts[$key]) || !is_int($expectedCounts[$key]) || $expectedCounts[$key] < 0) $hasCounts = false;
            if (!$tablesAvailable || !$hasCounts) continue;

            $subset = array_fill_keys($pendingKeys, 0);
            foreach ($sourceKeys as $key) $subset[$key] = $expected[$key];
            try {
                $moduleTasks = $this->pendingStageRows($subset, $movementCoverage);
                foreach ($sourceKeys as $key) $sourceReady[$key] = true;
                array_push($tasks, ...$moduleTasks);
            } catch (Throwable $e) {
                error_log('dashboard resumo [envelhecimento '.implode(',', $sourceKeys).']: fonte indisponível.');
            }
        }

        $bucketKeys = array_column($labels,'key');
        $counts = array_fill_keys($bucketKeys,0);
        $ages = array_fill_keys($pendingKeys, []);
        $bucketCountsByKey = array_map(static fn()=>array_fill_keys($bucketKeys,0),array_flip($pendingKeys));
        $trackedByKey = array_fill_keys($pendingKeys, 0);
        $invalidDateByKey = array_fill_keys($pendingKeys, false);
        $keyForTask = static function (array $task): ?string {
            return match ((string)($task['entity_type']??'') . ':' . (string)($task['stage']??'')) {
                'carta_expedida:aguardando_devolucao', 'carta_recebida:cumprimento' => 'cartas_prazos_vencidos',
                'carta_expedida:cadastro_expedicao' => 'cartas_expedidas_cadastro',
                'carta_expedida:aguardando_envio' => 'cartas_expedidas_envio',
                'oficio_cartorio:enviar_oficio' => 'oficios_envio',
                'oficio_cartorio:juntar_termo_envio' => 'oficios_juntada',
                'guia:expedicao_guia' => 'guias_expedicao',
                'guia:envio_guia' => 'guias_envio',
                'edital:certificacao_publicacao' => 'editais_publicacao',
                default => null,
            };
        };
        $today = new DateTimeImmutable('today',$this->timezone);
        foreach ($tasks as $task) {
            $detailKey = $keyForTask($task);
            if ($detailKey === null || !isset($trackedByKey[$detailKey])) continue;
            $value = is_string($task['occurred_at_local'] ?? null) ? trim($task['occurred_at_local']) : '';
            $occurred = $value === '' ? false : DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $value, $this->timezone);
            if ($occurred === false && $value !== '') $occurred = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, $this->timezone);
            if ($occurred === false && $value !== '') $occurred = DateTimeImmutable::createFromFormat('!Y-m-d', substr($value, 0, 10), $this->timezone);
            if ($occurred === false || $occurred > new DateTimeImmutable('now',$this->timezone)) {
                $invalidDateByKey[$detailKey] = true;
                continue;
            }
            // Age uses Bahia calendar days, not elapsed 24-hour periods.
            $occurredLocalDate = $occurred->setTimezone($this->timezone)->setTime(0, 0);
            $age = (int)$occurredLocalDate->diff($today)->format('%r%a');
            if ($age < 0) { $invalidDateByKey[$detailKey] = true; continue; }
            $bucket = $age <= 7 ? 'ate_7_dias' : ($age <= 15 ? '8_a_15_dias' : ($age <= 30 ? '16_a_30_dias' : 'mais_de_30_dias'));
            $counts[$bucket]++;
            $bucketCountsByKey[$detailKey][$bucket]++;
            $trackedByKey[$detailKey]++;
            $ages[$detailKey][] = $age;
        }

        $details = [];
        $allSourcesReady = true;
        $tracked = array_sum($trackedByKey);
        foreach ($pendingKeys as $key) {
            $expectedCount = $expected[$key];
            $complete = $sourceReady[$key] && $expectedKnown && !$invalidDateByKey[$key] && $trackedByKey[$key] === $expectedCount;
            $allSourcesReady = $allSourcesReady && $complete;
            $details[$key] = [
                // A known subset remains useful, but is explicitly lower-bound/partial.
                'tempo_fila_dias'=>$ages[$key] !== [] ? max($ages[$key]) : null,
                'tempo_fila_cobertura'=>$complete ? 'completa' : ($ages[$key] !== [] ? 'parcial' : 'indisponivel'),
                'tarefas_rastreadas'=>$trackedByKey[$key],
                'tarefas_esperadas'=>$expectedKnown ? $expectedCount : null,
                'faixas'=>array_map(static fn(array $item): array => $item+[
                    'count'=>$sourceReady[$key] ? $bucketCountsByKey[$key][$item['key']] : null,
                ],$labels),
            ];
        }
        $expectedTotal = $expectedKnown ? array_sum($expected) : null;
        $anySourceReady = in_array(true, $sourceReady, true);
        $faixas = array_map(static fn($item)=>$item+['count'=>$anySourceReady ? $counts[$item['key']] : null],$labels);
        return [
            'faixas'=>$faixas,
            'rastreadas'=>$anySourceReady ? $tracked : null,
            'total_pendencias'=>$expectedTotal,
            'sem_data'=>$expectedTotal !== null && $anySourceReady ? max(0,$expectedTotal-$tracked) : null,
            'completa'=>$allSourcesReady && $expectedKnown,
            'cobertura'=>$allSourcesReady && $expectedKnown ? 'completa' : ($anySourceReady ? 'parcial' : 'indisponivel'),
            'detalhes'=>$details,
        ];
    }

    private function pendingStageRows(array $expected, DateTimeImmutable $coverage): array
    {
        $tasks = [];
        $today = new DateTimeImmutable('today', $this->timezone);
        if ($expected['cartas_prazos_vencidos'] > 0) {
            foreach ($this->pdo->query("SELECT p.id entity_id,s.id subtask_id,p.prazo_dias FROM cartas_expedidas p JOIN cartas_expedidas_subtarefas s ON s.carta_expedida_id=p.id AND s.tipo='aguardando_devolucao' AND s.status='em_andamento' WHERE p.prazo_dias>0 AND LOWER(REPLACE(TRIM(COALESCE(p.status,'')),'concluída','concluida')) NOT IN ('concluida','cancelada','finalizada')")->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $tasks[] = ['entity_type'=>'carta_expedida','entity_id'=>(string)$row['entity_id'],'subtask_id'=>(string)$row['subtask_id'],'stage'=>'aguardando_devolucao','prazo_dias'=>(int)$row['prazo_dias'],'needs_send_date'=>true];
            }
            foreach ($this->pdo->query("SELECT p.id entity_id,s.id subtask_id,p.prazo_dias,p.data_recebimento FROM cartas_recebidas p JOIN cartas_recebidas_subtarefas s ON s.carta_recebida_id=p.id AND s.tipo='cumprimento' AND s.status='em_andamento' WHERE p.prazo_dias>0 AND p.data_recebimento IS NOT NULL AND LOWER(REPLACE(TRIM(COALESCE(p.status,'')),'concluída','concluida')) NOT IN ('concluida','cancelada','finalizada')")->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $received = DateTimeImmutable::createFromFormat('!Y-m-d', (string)$row['data_recebimento'], $this->timezone);
                if ($received === false || $received->modify('+' . (int)$row['prazo_dias'] . ' days') >= $today) continue;
                $tasks[] = ['entity_type'=>'carta_recebida','entity_id'=>(string)$row['entity_id'],'subtask_id'=>(string)$row['subtask_id'],'stage'=>'cumprimento'];
            }
        }
        if ($expected['cartas_expedidas_envio'] > 0) {
            foreach ($this->pdo->query("SELECT p.id entity_id,s.id subtask_id FROM cartas_expedidas p JOIN cartas_expedidas_subtarefas s ON s.carta_expedida_id=p.id AND s.tipo='aguardando_envio' AND s.status='em_andamento' WHERE LOWER(REPLACE(TRIM(COALESCE(p.status,'')),'concluída','concluida')) NOT IN ('concluida','cancelada','finalizada')")->fetchAll(PDO::FETCH_ASSOC) as $row) $tasks[] = ['entity_type'=>'carta_expedida','entity_id'=>(string)$row['entity_id'],'subtask_id'=>(string)$row['subtask_id'],'stage'=>'aguardando_envio'];
        }
        if ($expected['cartas_expedidas_cadastro'] > 0) {
            foreach ($this->pdo->query("SELECT p.id entity_id,s.id subtask_id FROM cartas_expedidas p JOIN cartas_expedidas_subtarefas s ON s.carta_expedida_id=p.id AND s.tipo='cadastro_expedicao' AND s.status='em_andamento' WHERE LOWER(REPLACE(TRIM(COALESCE(p.status,'')),'concluída','concluida')) NOT IN ('concluida','cancelada','finalizada')")->fetchAll(PDO::FETCH_ASSOC) as $row) $tasks[] = ['entity_type'=>'carta_expedida','entity_id'=>(string)$row['entity_id'],'subtask_id'=>(string)$row['subtask_id'],'stage'=>'cadastro_expedicao'];
        }
        if ($expected['oficios_envio'] > 0 || $expected['oficios_juntada'] > 0) {
            foreach ($this->pdo->query("SELECT p.id entity_id,s.id subtask_id,s.tipo stage FROM oficios_cartorio p JOIN oficios_cartorio_subtarefas s ON s.oficio_cartorio_id=p.id AND s.status='em_andamento' AND s.tipo IN ('enviar_oficio','juntar_termo_envio') WHERE LOWER(REPLACE(TRIM(COALESCE(p.status,'')),'concluída','concluida')) NOT IN ('concluida','cancelada','finalizada')")->fetchAll(PDO::FETCH_ASSOC) as $row) $tasks[] = ['entity_type'=>'oficio_cartorio','entity_id'=>(string)$row['entity_id'],'subtask_id'=>(string)$row['subtask_id'],'stage'=>(string)$row['stage']];
        }
        if ($expected['guias_expedicao'] > 0 || $expected['guias_envio'] > 0) {
            $query = $this->pdo->query("SELECT g.id entity_id,g.status parent_status,s.id subtask_id,s.tipo,s.ordem,s.status stage_status FROM guias g JOIN guias_subtarefas s ON s.guia_id=g.id WHERE LOWER(REPLACE(TRIM(COALESCE(g.status,'')),'concluída','concluida')) NOT IN ('concluida','finalizada','cancelada') AND ((s.ordem=3 AND s.tipo='expedicao_guia') OR (s.ordem=7 AND s.tipo='envio_guia')) ORDER BY g.id,s.ordem");
            $guideRows = [];
            foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) $guideRows[(string)$row['entity_id']][] = $row;
            $found = ['expedicao'=>0,'envio'=>0];
            foreach ($guideRows as $guideId=>$rows) {
                $state = Dashboard2GuiasPendencias::classify((string)($rows[0]['parent_status']??''),array_map(static fn($r)=>['id'=>$r['subtask_id'],'tipo'=>$r['tipo'],'ordem'=>$r['ordem'],'status'=>$r['stage_status']],$rows));
                if ($state === null) throw new RuntimeException('Estado atual de guia fora da classificação de pendências.');
                foreach ([['state'=>'aguardando_expedicao','order'=>3,'key'=>'expedicao','stage'=>'expedicao_guia'],['state'=>'aguardando_envio','order'=>7,'key'=>'envio','stage'=>'envio_guia']] as $definition) {
                    if ($state !== $definition['state']) continue;
                    $matches = array_values(array_filter($rows,static fn($r)=>(int)$r['ordem']===$definition['order']));
                    if (count($matches)!==1) throw new RuntimeException('Etapa da guia ambígua.');
                    $stage = $matches[0]; $found[$definition['key']]++;
                    $tasks[] = ['entity_type'=>'guia','entity_id'=>$guideId,'subtask_id'=>(string)$stage['subtask_id'],'stage'=>$definition['stage']];
                }
            }
            if ($expected['guias_expedicao'] !== $found['expedicao'] || $expected['guias_envio'] !== $found['envio']) throw new RuntimeException('Cobertura das filas de guias divergiu.');
        }
        if ($expected['editais_publicacao'] > 0) {
            foreach ($this->pdo->query("SELECT p.id entity_id,s.id subtask_id,s.tipo stage FROM editais p JOIN editais_subtarefas s ON s.edital_id=p.id AND s.tipo='certificacao_publicacao' AND s.status='em_andamento' WHERE LOWER(REPLACE(TRIM(COALESCE(p.status,'')),'concluída','concluida')) NOT IN ('concluida','cancelada','finalizada')")->fetchAll(PDO::FETCH_ASSOC) as $row) $tasks[] = ['entity_type'=>'edital','entity_id'=>(string)$row['entity_id'],'subtask_id'=>(string)$row['subtask_id'],'stage'=>(string)$row['stage']];
        }

        $outgoingIds = [];
        foreach ($tasks as $task) if (($task['needs_send_date'] ?? false) === true) $outgoingIds[] = $task['entity_id'];
        $sendDates = [];
        foreach (array_chunk(array_values(array_unique($outgoingIds)), 100) as $ids) {
            if ($ids === []) continue;
            $in = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $this->pdo->prepare("SELECT entidade_id,MAX(ocorrido_em_utc) envio_em FROM tarefa_movimentacoes WHERE entidade_tipo='carta_expedida' AND evento='stage_completed' AND etapa='aguardando_envio' AND expires_at_utc>UTC_TIMESTAMP(6) AND ocorrido_em_utc>=? AND entidade_id IN ({$in}) GROUP BY entidade_id");
            $stmt->execute(array_merge([$coverage->format('Y-m-d H:i:s.u')], $ids));
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $sendDates[(string)$row['entidade_id']] = (string)$row['envio_em'];
        }
        $currentEvents = [];
        $uniqueTasks = [];
        foreach ($tasks as $task) {
            $task['subtask_id'] = trim((string)($task['subtask_id'] ?? ''));
            if ($task['subtask_id'] === '') continue;
            $key = implode("\x1f", [$task['entity_type'],$task['entity_id'],$task['subtask_id'],$task['stage']]);
            $uniqueTasks[$key] = $task;
        }
        foreach (array_chunk(array_values($uniqueTasks), 100) as $chunk) {
            $where = []; $params = [$coverage->format('Y-m-d H:i:s.u')];
            foreach ($chunk as $task) { $where[] = '(entidade_tipo=? AND entidade_id=? AND subtarefa_id=? AND etapa=?)'; array_push($params,$task['entity_type'],$task['entity_id'],$task['subtask_id'],$task['stage']); }
            if ($where === []) continue;
            $stmt = $this->pdo->prepare("SELECT entidade_tipo,entidade_id,subtarefa_id,etapa,evento,ocorrido_em_utc FROM tarefa_movimentacoes WHERE ocorrido_em_utc>=? AND expires_at_utc>UTC_TIMESTAMP(6) AND evento IN ('stage_started','stage_completed') AND (".implode(' OR ',$where).") ORDER BY ocorrido_em_utc,id");
            $stmt->execute($params);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $event) {
                $key = implode("\x1f", [$event['entidade_tipo'],$event['entidade_id'],$event['subtarefa_id'],$event['etapa']]);
                $currentEvents[$key][] = $event;
            }
        }
        $resolved = [];
        foreach ($uniqueTasks as $key=>$task) {
            $activeStart = null;
            foreach ($currentEvents[$key] ?? [] as $event) {
                if ($event['evento'] === 'stage_started') $activeStart = (string)$event['ocorrido_em_utc'];
                elseif ($event['evento'] === 'stage_completed') $activeStart = null;
            }
            $task['occurred_at_local'] = $activeStart === null ? null : (new DateTimeImmutable($activeStart, new DateTimeZone('UTC')))->setTimezone($this->timezone)->format('Y-m-d H:i:s.u');
            if (($task['needs_send_date'] ?? false) === true) {
                $sentAt = $sendDates[$task['entity_id']] ?? null;
                if ($sentAt === null || $activeStart === null || new DateTimeImmutable($activeStart, new DateTimeZone('UTC')) <= new DateTimeImmutable($sentAt, new DateTimeZone('UTC'))) continue;
                $sentLocalDate = (new DateTimeImmutable($sentAt, new DateTimeZone('UTC')))->setTimezone($this->timezone)->setTime(0,0);
                if ($sentLocalDate->modify('+' . (int)$task['prazo_dias'] . ' days') >= $today) continue;
            }
            unset($task['needs_send_date'],$task['prazo_dias']);
            $resolved[] = $task;
        }
        $countByType = [];
        foreach ($resolved as $task) $countByType[$task['entity_type'].':'.$task['stage']] = ($countByType[$task['entity_type'].':'.$task['stage']] ?? 0) + 1;
        $expectedByKey = [
            'cartas_prazos_vencidos'=>($countByType['carta_expedida:aguardando_devolucao']??0)+($countByType['carta_recebida:cumprimento']??0),
            'cartas_expedidas_cadastro'=>$countByType['carta_expedida:cadastro_expedicao']??0,
            'cartas_expedidas_envio'=>$countByType['carta_expedida:aguardando_envio']??0,
            'oficios_envio'=>$countByType['oficio_cartorio:enviar_oficio']??0,
            'oficios_juntada'=>$countByType['oficio_cartorio:juntar_termo_envio']??0,
            'guias_expedicao'=>$countByType['guia:expedicao_guia']??0,
            'guias_envio'=>$countByType['guia:envio_guia']??0,
            'editais_publicacao'=>$countByType['edital:certificacao_publicacao']??0,
        ];
        foreach ($expectedByKey as $key=>$actual) if (isset($expected[$key]) && $expected[$key] !== $actual) throw new RuntimeException('Contagem de pendências divergiu da fonte operacional.');
        return $resolved;
    }

    private function labels(int $days): array
    {
        if (!in_array($days,[7,30,90],true)) return [];
        $today = new DateTimeImmutable('today',$this->timezone); $labels=[];
        for($i=$days-1;$i>=0;$i--) $labels[]=$today->modify('-'.$i.' days')->format('d/m');
        return $labels;
    }

    private function range(int $days): ?array
    {
        if (!in_array($days,[7,30,90],true)) return null;
        $today = new DateTimeImmutable('today',$this->timezone);
        $start = $today->modify('-'.($days-1).' days'); $until=$today->modify('+1 day');
        $offset = $today->format('P');
        $dates=[]; $labels=[];
        for($i=0;$i<$days;$i++){ $day=$start->modify('+'.$i.' days'); $dates[]=$day->format('Y-m-d'); $labels[]=$day->format('d/m'); }
        return ['start'=>$start->setTimezone(new DateTimeZone('UTC')),'until'=>$until->setTimezone(new DateTimeZone('UTC')),'offset'=>$offset,'dates'=>$dates,'labels'=>$labels];
    }

    private function coverageStart(string $key): ?DateTimeImmutable
    {
        $stmt=$this->pdo->prepare('SELECT coverage_started_at_utc FROM dashboard2_metric_coverage WHERE metric_key=? LIMIT 1');
        $stmt->execute([$key]); $value=$stmt->fetchColumn();
        return is_string($value) ? $this->parseUtc($value) : null;
    }

    private function parseUtc(string $value): ?DateTimeImmutable
    {
        $date=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u',$value,new DateTimeZone('UTC'));
        if ($date && $date->format('Y-m-d H:i:s.u')===$value) return $date;
        $date=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$value,new DateTimeZone('UTC'));
        return $date && $date->format('Y-m-d H:i:s')===$value ? $date : null;
    }

    private function nonNegativeInt(mixed $value): ?int
    {
        return (is_int($value) && $value>=0) || (is_string($value) && ctype_digit($value)) ? (int)$value : null;
    }

    private function tableExists(string $table): bool
    {
        try { $stmt=$this->pdo->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? LIMIT 1'); $stmt->execute([$table]); return $stmt->fetchColumn()!==false; }
        catch(Throwable $e) { return false; }
    }

    private function columnExists(string $table, string $column): bool
    {
        try { $stmt=$this->pdo->prepare('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=? LIMIT 1'); $stmt->execute([$table,$column]); return $stmt->fetchColumn()!==false; }
        catch(Throwable $e) { return false; }
    }
}
