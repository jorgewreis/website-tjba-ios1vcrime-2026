<?php
declare(strict_types=1);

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

    /** Aggregates only phases with an explicit current-state mapping. */
    public function operationalFlow(bool $authorized, int $periodDays = 30): array
    {
        $empty = ['disponivel'=>false,'escopo'=>'expedientes','periodo_dias'=>$periodDays,'etapas'=>['cadastradas'=>null,'aguardando_expedicao'=>null,'expedidas'=>null,'enviadas'=>null,'cumpridas'=>null],'cobertura'=>'indisponivel','desconhecidas'=>null,'total'=>null,'fontes'=>[],'fontes_etapas'=>[],'fontes_nao_mapeadas'=>['editais']];
        if (!$authorized || !in_array($periodDays, [7, 30, 90], true)) return $empty;
        $base = array_fill_keys(array_keys($empty['etapas']), 0); $sources = []; $sourceStages = []; $unknown = 0;
        try {
            $guides = $this->guideFlow(true, $periodDays);
            if ($guides['disponivel']) {
                foreach ($base as $key => $_) $base[$key] += (int) ($guides['etapas'][$key] ?? 0);
                $sources[] = 'guias'; $sourceStages['guias'] = $guides['etapas']; $unknown += (int) ($guides['desconhecidas'] ?? 0);
            } else $unknown++;

            if ($this->tableExists('cartas_expedidas') && $this->tableExists('cartas_expedidas_subtarefas')) {
                $states = $this->pdo->query(CartasExpedidasEstadoFluxo::consultaEstados(false, $periodDays))->fetchAll(PDO::FETCH_ASSOC);
                $letterStages = array_fill_keys(array_keys($base), 0);
                foreach ($states as $state) {
                    $stage = (string) ($state['etapa'] ?? 'indeterminada');
                    $status = CartasExpedidasEstadoFluxo::normalizar((string) ($state['status'] ?? ''));
                    if ($stage === 'indeterminada' || empty($state['created_at'])) { $unknown++; continue; }
                    $key = match ($stage) {
                        // Cartas expedidas are issued at registration; while they
                        // wait for proof of sending/return, they remain in the sent phase.
                        'envio' => 'expedidas',
                        'juntada_termo_envio', 'devolucao' => 'enviadas',
                        'encerrada' => in_array($status, ['cancelada','cancelado'], true) ? null : 'cumpridas',
                        default => null,
                    };
                    if ($key !== null) { $base[$key]++; $letterStages[$key]++; }
                }
                $sources[] = 'cartas expedidas'; $sourceStages['cartas expedidas'] = $letterStages;
            } else $unknown++;

            if ($this->tableExists('oficios_cartorio') && $this->tableExists('oficios_cartorio_subtarefas')) {
                $windowDays = $periodDays - 1;
                $rows = $this->pdo->query("SELECT p.id,p.created_at,p.status parent_status,s.tipo,s.ordem,s.status stage_status FROM oficios_cartorio p LEFT JOIN oficios_cartorio_subtarefas s ON s.oficio_cartorio_id=p.id WHERE ((p.created_at >= DATE_SUB(CURDATE(), INTERVAL {$windowDays} DAY) AND p.created_at < DATE_ADD(CURDATE(), INTERVAL 1 DAY)) OR p.created_at IS NULL) AND LOWER(REPLACE(TRIM(COALESCE(p.status,'')),'concluída','concluida')) NOT IN ('cancelada','cancelado') ORDER BY p.id,s.ordem")->fetchAll(PDO::FETCH_ASSOC);
                $officeStages = array_fill_keys(array_keys($base), 0);
                $current = null; $parentStatus = ''; $parentCreatedAt = null; $activeStages = [];
                $countOffice = static function () use (&$base,&$unknown,&$officeStages,&$activeStages,&$parentStatus,&$parentCreatedAt): void {
                    $status = CartasExpedidasEstadoFluxo::normalizar($parentStatus);
                    if ($parentCreatedAt === null || trim($parentCreatedAt) === '') { $unknown++; return; }
                    if (in_array($status,['concluida','finalizada'],true)) { $base['cumpridas']++; $officeStages['cumpridas']++; return; }
                    $running = array_values(array_filter($activeStages, static fn(array $stage): bool => $stage['status'] === 'em_andamento'));
                    if (count($running) > 1) { $unknown++; return; }
                    $active = $running[0] ?? null;
                    if ($active === null) {
                        $pending = array_values(array_filter($activeStages, static fn(array $stage): bool => $stage['status'] === 'pendente'));
                        usort($pending, static fn(array $a, array $b): int => ($a['ordem'] ?? PHP_INT_MAX) <=> ($b['ordem'] ?? PHP_INT_MAX));
                        $active = $pending[0] ?? null;
                    }
                    if ($active === null || $active['ordem'] === null) { $unknown++; return; }
                    $key = match ([$active['tipo'], $active['ordem']]) {
                        ['enviar_oficio', 1] => 'aguardando_expedicao',
                        ['juntar_termo_envio', 2] => 'enviadas',
                        default => null,
                    };
                    if ($key !== null) { $base[$key]++; $officeStages[$key]++; }
                    else $unknown++;
                };
                foreach ($rows as $row) {
                    $id = (string) ($row['id'] ?? '');
                    if ($current !== null && $current !== $id) { $countOffice(); $activeStages=[]; }
                    $current=$id; $parentStatus=(string) ($row['parent_status'] ?? ''); $parentCreatedAt=is_string($row['created_at'] ?? null) ? $row['created_at'] : null;
                    $stageStatus = CartasExpedidasEstadoFluxo::normalizar((string) ($row['stage_status'] ?? ''));
                    if (in_array($stageStatus, ['pendente','em_andamento'], true)) $activeStages[]=['tipo'=>(string)($row['tipo']??''),'ordem'=>is_numeric($row['ordem']??null)?(int)$row['ordem']:null,'status'=>$stageStatus];
                }
                if ($current !== null) $countOffice();
                $sources[]='ofícios'; $sourceStages['ofícios'] = $officeStages;
            } else $unknown++;

            // Editais ficam explícitos como fonte ainda sem uma fase equivalente validada.
            $complete = false;
            return ['disponivel'=>$sources!==[],'escopo'=>'expedientes','periodo_dias'=>$periodDays,'etapas'=>$base,'cobertura'=>$complete?'completa':'parcial','desconhecidas'=>$unknown,'total'=>array_sum($base),'fontes'=>$sources,'fontes_etapas'=>$sourceStages,'fontes_nao_mapeadas'=>['editais: sem fase equivalente comprovada']];
        } catch (Throwable $e) {
            error_log('dashboard resumo [fluxo operacional de expedientes]: falha interna.');
            return $empty;
        }
    }

    /**
     * Deadline buckets for dispatched outgoing letters, based only on the
     * transactional movement log. Legacy subtask updated_at is not proof of
     * dispatch because older migrations could rewrite it.
     */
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
            if ($coverage === null || $coverage > new DateTimeImmutable('now', new DateTimeZone('UTC'))) return $empty;

            $states = $this->pdo->query(CartasExpedidasEstadoFluxo::consultaEstados(true))->fetchAll(PDO::FETCH_ASSOC);
            $pending = [];
            foreach ($states as $state) {
                $stage = (string) ($state['etapa'] ?? '');
                if ($stage === 'indeterminada') return $empty;
                if ($stage !== 'devolucao') continue;
                $id = trim((string) ($state['id'] ?? ''));
                $days = $state['prazo_dias'] ?? null;
                if ($id === '' || !(is_int($days) || (is_string($days) && ctype_digit($days)))) return $empty;
                $days = (int) $days;
                if ($days > 0) $pending[$id] = $days;
            }

            $today = new DateTimeImmutable('today', $this->timezone);
            $counts = ['vencidos'=>0,'vence_hoje'=>0,'proximas_48_horas'=>0,'apos_48_horas_ate_7_dias'=>0];
            $largestOverdue = null;
            $nearest = null;
            if ($pending !== []) {
                $marks = implode(',', array_fill(0, count($pending), '?'));
                $query = $this->pdo->prepare(
                    "SELECT entidade_id,"
                    . "MAX(CASE WHEN evento='stage_completed' THEN ocorrido_em_utc END) envio_concluido_em,"
                    . "MAX(CASE WHEN evento='stage_started' THEN ocorrido_em_utc END) envio_reaberto_em "
                    . "FROM tarefa_movimentacoes WHERE entidade_tipo='carta_expedida' AND etapa='aguardando_envio' "
                    . "AND evento IN ('stage_started','stage_completed') AND entidade_id IN ({$marks}) GROUP BY entidade_id"
                );
                $query->execute(array_keys($pending));
                $events = [];
                foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $event) $events[(string) $event['entidade_id']] = $event;

                foreach ($pending as $id => $days) {
                    $event = $events[$id] ?? null;
                    $sent = is_array($event) && is_string($event['envio_concluido_em'] ?? null)
                        ? $this->parseUtc($event['envio_concluido_em']) : null;
                    $reopened = is_array($event) && $event['envio_reaberto_em'] !== null
                        ? (is_string($event['envio_reaberto_em']) ? $this->parseUtc($event['envio_reaberto_em']) : null) : null;
                    if ($sent === null || $sent < $coverage || ($reopened !== null && $reopened > $sent)) return $empty;

                    $due = $sent->setTimezone($this->timezone)->setTime(0, 0)->modify('+' . $days . ' days');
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
        $pendingKeys = ['cartas_prazos_vencidos','cartas_expedidas_envio','oficios_envio','oficios_juntada','guias_expedicao','guias_envio','editais_publicacao'];
        $unavailableDetails = array_fill_keys($pendingKeys, ['tempo_fila_dias'=>null,'tempo_fila_cobertura'=>'indisponivel']);
        $empty = ['faixas'=>array_map(static fn($item)=>$item+['count'=>null],$labels),'rastreadas'=>null,'total_pendencias'=>null,'sem_data'=>null,'completa'=>false,'detalhes'=>$unavailableDetails];
        if (!$authorized || !$this->tableExists('tarefa_movimentacoes') || !$this->tableExists('dashboard2_metric_coverage')) return $empty;
        foreach (['cartas_prazos_vencidos','cartas_expedidas_envio','oficios_envio','oficios_juntada','guias_expedicao','guias_envio','editais_publicacao'] as $key) {
            if (!isset($expectedCounts[$key]) || !is_int($expectedCounts[$key]) || $expectedCounts[$key] < 0) return $empty;
        }
        // Dates from legacy queue rows are not substituted for real stage-entry events.
        // If a pending row predates instrumentation, its age stays in sem_data.
        $expectedTotal = array_sum(array_map('intval', $expectedCounts));
        if ($expectedTotal === 0) {
            $details = array_fill_keys($pendingKeys, ['tempo_fila_dias'=>null,'tempo_fila_cobertura'=>'completa']);
            return ['faixas'=>array_map(static fn($item)=>$item+['count'=>0],$labels),'rastreadas'=>0,'total_pendencias'=>0,'sem_data'=>0,'completa'=>true,'detalhes'=>$details];
        }
        try {
            $coverage = $this->coverageStart('tarefa_movimentacoes');
            if ($coverage === null) return $empty;
            $tasks = $this->pendingStageRows($expectedCounts);
            if (count($tasks) !== $expectedTotal) throw new RuntimeException('Snapshot de pendências divergiu: esperado '.$expectedTotal.', recebido '.count($tasks).'.');
            $counts = array_fill_keys(array_column($labels,'key'),0); $tracked = 0;
            $ages = array_fill_keys($pendingKeys, []);
            $trackedByKey = array_fill_keys($pendingKeys, 0);
            $keyForTask = static function (array $task): ?string {
                return match ((string)($task['entity_type']??'') . ':' . (string)($task['stage']??'')) {
                    'carta_expedida:aguardando_devolucao', 'carta_recebida:cumprimento' => 'cartas_prazos_vencidos',
                    'carta_expedida:aguardando_envio' => 'cartas_expedidas_envio',
                    'oficio_cartorio:enviar_oficio' => 'oficios_envio',
                    'oficio_cartorio:juntar_termo_envio' => 'oficios_juntada',
                    'guia:expedicao_guia' => 'guias_expedicao',
                    'guia:envio_guia' => 'guias_envio',
                    'edital:certificacao_publicacao' => 'editais_publicacao',
                    default => null,
                };
            };
            foreach ($tasks as $task) {
                $detailKey = $keyForTask($task);
                if ($detailKey === null) throw new RuntimeException('Tipo de pendência fora do catálogo.');
                if (!is_string($task['occurred_at_utc'] ?? null)) continue;
                $occurred = $this->parseUtc($task['occurred_at_utc']);
                if ($occurred === null || $occurred > new DateTimeImmutable('now',new DateTimeZone('UTC'))) continue;
                // Aging buckets represent calendar days in Bahia, not elapsed
                // 24-hour periods. Normalize both instants to local midnight
                // so a task entered late yesterday is one day old today.
                $occurredLocalDate = $occurred->setTimezone($this->timezone)->setTime(0, 0);
                $todayLocalDate = new DateTimeImmutable('today', $this->timezone);
                $age = (int)$occurredLocalDate->diff($todayLocalDate)->format('%r%a');
                if ($age < 0) continue;
                $key = $age <= 7 ? 'ate_7_dias' : ($age <= 15 ? '8_a_15_dias' : ($age <= 30 ? '16_a_30_dias' : 'mais_de_30_dias'));
                $counts[$key]++; $tracked++;
                $trackedByKey[$detailKey]++;
                $ages[$detailKey][] = $age;
            }
            $details = [];
            foreach ($pendingKeys as $key) {
                $expectedCount = $expectedCounts[$key];
                $complete = $trackedByKey[$key] === $expectedCount;
                $details[$key] = [
                    'tempo_fila_dias'=>$complete && $expectedCount > 0 ? max($ages[$key]) : null,
                    'tempo_fila_cobertura'=>$complete ? 'completa' : 'parcial',
                ];
            }
            return [
                'faixas'=>array_map(static fn($item)=>$item+['count'=>$counts[$item['key']]],$labels),
                'rastreadas'=>$tracked,'total_pendencias'=>$expectedTotal,'sem_data'=>$expectedTotal-$tracked,
                'completa'=>$tracked===$expectedTotal,'detalhes'=>$details,
            ];
        } catch (Throwable $e) {
            error_log('dashboard resumo [envelhecimento de pendências]: '.$e->getMessage());
            return $empty;
        }
    }

    private function pendingStageRows(array $expected): array
    {
        $sql = [];
        $bindings = [];
        // MySQL's CURDATE() follows the session/server timezone, which is not
        // guaranteed to be America/Bahia. Pending deadlines are calendar dates
        // in Bahia, so derive today's date explicitly from UTC.
        $bahiaToday = "DATE(CONVERT_TZ(UTC_TIMESTAMP(),'+00:00','-03:00'))";
        if ($expected['cartas_prazos_vencidos'] > 0) {
            $sql[] = "SELECT 'carta_expedida' entity_type,p.id entity_id,s.id subtask_id,'aguardando_devolucao' stage FROM cartas_expedidas p JOIN cartas_expedidas_subtarefas s ON s.carta_expedida_id=p.id AND s.tipo='aguardando_devolucao' AND s.status='em_andamento' JOIN (SELECT entidade_id,MAX(CASE WHEN evento='stage_completed' THEN ocorrido_em_utc END) envio_concluido_em,MAX(CASE WHEN evento='stage_started' THEN ocorrido_em_utc END) envio_reaberto_em FROM tarefa_movimentacoes WHERE entidade_tipo='carta_expedida' AND etapa='aguardando_envio' AND evento IN ('stage_started','stage_completed') GROUP BY entidade_id) envio ON envio.entidade_id=p.id JOIN dashboard2_metric_coverage cobertura ON cobertura.metric_key='tarefa_movimentacoes' WHERE envio.envio_concluido_em>=cobertura.coverage_started_at_utc AND (envio.envio_reaberto_em IS NULL OR envio.envio_reaberto_em<=envio.envio_concluido_em) AND p.prazo_dias>0 AND DATE_ADD(DATE(CONVERT_TZ(envio.envio_concluido_em,'+00:00','-03:00')),INTERVAL p.prazo_dias DAY)<{$bahiaToday} AND LOWER(REPLACE(TRIM(COALESCE(p.status,'')),'concluída','concluida')) NOT IN ('concluida','cancelada','finalizada')";
            $sql[] = "SELECT 'carta_recebida' entity_type,p.id entity_id,s.id subtask_id,'cumprimento' stage FROM cartas_recebidas p JOIN cartas_recebidas_subtarefas s ON s.carta_recebida_id=p.id AND s.tipo='cumprimento' AND s.status='em_andamento' WHERE p.prazo_dias>0 AND p.data_recebimento IS NOT NULL AND DATE_ADD(DATE(p.data_recebimento),INTERVAL p.prazo_dias DAY)<{$bahiaToday} AND LOWER(REPLACE(TRIM(COALESCE(p.status,'')),'concluída','concluida')) NOT IN ('concluida','cancelada','finalizada')";
            $bindings['cartas_prazos_vencidos'] = $expected['cartas_prazos_vencidos'];
        }
        if ($expected['cartas_expedidas_envio'] > 0) {
            $sql[] = "SELECT 'carta_expedida' entity_type,p.id entity_id,s.id subtask_id,'aguardando_envio' stage FROM cartas_expedidas p JOIN cartas_expedidas_subtarefas s ON s.carta_expedida_id=p.id AND s.tipo='aguardando_envio' AND s.status='em_andamento' WHERE LOWER(REPLACE(TRIM(COALESCE(p.status,'')),'concluída','concluida')) NOT IN ('concluida','cancelada','finalizada')";
            $bindings['cartas_expedidas_envio'] = $expected['cartas_expedidas_envio'];
        }
        if ($expected['oficios_envio'] > 0 || $expected['oficios_juntada'] > 0) {
            $sql[] = "SELECT 'oficio_cartorio' entity_type,p.id entity_id,s.id subtask_id,s.tipo stage FROM oficios_cartorio p JOIN oficios_cartorio_subtarefas s ON s.oficio_cartorio_id=p.id AND s.status='em_andamento' AND s.tipo IN ('enviar_oficio','juntar_termo_envio') WHERE LOWER(REPLACE(TRIM(COALESCE(p.status,'')),'concluída','concluida')) NOT IN ('concluida','cancelada','finalizada')";
            $bindings['oficios_envio'] = $expected['oficios_envio'];
            $bindings['oficios_juntada'] = $expected['oficios_juntada'];
        }
        if ($expected['guias_expedicao'] > 0 || $expected['guias_envio'] > 0) {
            $query = $this->pdo->query("SELECT g.id entity_id,g.status parent_status,s.id subtask_id,s.tipo,s.ordem,s.status stage_status FROM guias g JOIN guias_subtarefas s ON s.guia_id=g.id WHERE LOWER(REPLACE(TRIM(COALESCE(g.status,'')),'concluída','concluida')) NOT IN ('concluida','finalizada','cancelada') AND ((s.ordem=3 AND s.tipo='expedicao_guia') OR (s.ordem=7 AND s.tipo='envio_guia')) ORDER BY g.id,s.ordem");
            $guideRows = [];
            foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) $guideRows[(string)$row['entity_id']][] = $row;
            $found = ['expedicao'=>0,'envio'=>0];
            foreach ($guideRows as $guideId=>$rows) {
                $state = Dashboard2GuiasPendencias::classify((string)($rows[0]['parent_status']??''),array_map(static fn($r)=>['id'=>$r['subtask_id'],'tipo'=>$r['tipo'],'ordem'=>$r['ordem'],'status'=>$r['stage_status']],$rows));
                if ($state === null) {
                    $stages = array_map(static fn($r)=>(string)$r['tipo'].'#'.(string)$r['ordem'].'='.((string)$r['stage_status']),$rows);
                    throw new RuntimeException('Estado atual de guia fora da cobertura da classificação de pendências: '.implode(',', $stages));
                }
                if ($state === 'aguardando_expedicao') {
                    $found['expedicao']++;
                    $matches = array_values(array_filter($rows,static fn($r)=>(int)$r['ordem']===3));
                    if (count($matches)!==1) throw new RuntimeException('Etapa de expedição da guia ambígua.');
                    $stage = $matches[0];
                    $guideTasks[] = ['entity_type'=>'guia','entity_id'=>$guideId,'subtask_id'=>(string)$stage['subtask_id'],'stage'=>'expedicao_guia'];
                }
                if ($state === 'aguardando_envio') {
                    $found['envio']++;
                    $matches = array_values(array_filter($rows,static fn($r)=>(int)$r['ordem']===7));
                    if (count($matches)!==1) throw new RuntimeException('Etapa de envio da guia ambígua.');
                    $stage = $matches[0];
                    $guideTasks[] = ['entity_type'=>'guia','entity_id'=>$guideId,'subtask_id'=>(string)$stage['subtask_id'],'stage'=>'envio_guia'];
                }
            }
            if ($expected['guias_expedicao'] !== $found['expedicao'] || $expected['guias_envio'] !== $found['envio']) throw new RuntimeException('Cobertura das filas de guias divergiu.');
            $bindings['guias_expedicao'] = $expected['guias_expedicao']; $bindings['guias_envio'] = $expected['guias_envio'];
        }
        if ($expected['editais_publicacao'] > 0) {
            $sql[] = "SELECT 'edital' entity_type,p.id entity_id,s.id subtask_id,'certificacao_publicacao' stage FROM editais p JOIN editais_subtarefas s ON s.edital_id=p.id AND s.tipo='certificacao_publicacao' AND s.status='em_andamento' WHERE LOWER(REPLACE(TRIM(COALESCE(p.status,'')),'concluída','concluida')) NOT IN ('concluida','cancelada','finalizada')";
            $bindings['editais_publicacao'] = $expected['editais_publicacao'];
        }
        if ($sql === [] && !isset($guideTasks)) return [];
        $tasks = $guideTasks ?? [];
        foreach ($sql as $union) foreach ($this->pdo->query($union)->fetchAll(PDO::FETCH_ASSOC) as $row) $tasks[] = $row;
        $countByType = [];
        foreach ($tasks as $task) $countByType[$task['entity_type'].':'.$task['stage']] = ($countByType[$task['entity_type'].':'.$task['stage']] ?? 0) + 1;
        foreach ($bindings as $key=>$expectedCount) {
            $actual = match ($key) {
                'cartas_prazos_vencidos' => ($countByType['carta_expedida:aguardando_devolucao']??0)+($countByType['carta_recebida:cumprimento']??0),
                'cartas_expedidas_envio' => $countByType['carta_expedida:aguardando_envio']??0,
                'oficios_envio' => $countByType['oficio_cartorio:enviar_oficio']??0,
                'oficios_juntada' => $countByType['oficio_cartorio:juntar_termo_envio']??0,
                'guias_expedicao' => $countByType['guia:expedicao_guia']??0,
                'guias_envio' => $countByType['guia:envio_guia']??0,
                'editais_publicacao' => $countByType['edital:certificacao_publicacao']??0,
                default => -1,
            };
            if ($actual !== $expectedCount) throw new RuntimeException('Contagem de pendências divergiu da lista do dashboard.');
        }
        if ($tasks === []) return [];
        $byGroup = [];
        foreach ($tasks as $task) $byGroup[$task['entity_type'] . ':' . $task['stage']][] = (string)$task['subtask_id'];
        $times = [];
        foreach ($byGroup as $key=>$ids) {
            [$entityType,$stage] = explode(':',$key,2);
            $marks = implode(',',array_fill(0,count($ids),'?'));
            $query = $this->pdo->prepare("SELECT subtarefa_id,MAX(ocorrido_em_utc) occurred_at_utc FROM tarefa_movimentacoes WHERE entidade_tipo=? AND evento='stage_started' AND etapa=? AND subtarefa_id IN ({$marks}) GROUP BY subtarefa_id");
            $query->execute([$entityType,$stage,...$ids]);
            foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
                // Subtask IDs are local to each module table and can collide.
                // Keep the same entity/stage scope used by the query grouping.
                $timeKey = $entityType . ':' . $stage . ':' . (string) $row['subtarefa_id'];
                $times[$timeKey] = (string) $row['occurred_at_utc'];
            }
        }
        foreach ($tasks as &$task) {
            $timeKey = (string) $task['entity_type'] . ':' . (string) $task['stage'] . ':' . (string) $task['subtask_id'];
            $task['occurred_at_utc'] = $times[$timeKey] ?? null;
        }
        unset($task);
        return $tasks;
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
}
