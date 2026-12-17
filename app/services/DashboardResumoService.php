<?php
declare(strict_types=1);

require_once __DIR__ . '/../helpers/CartasExpedidasEstadoFluxo.php';
require_once __DIR__ . '/../repositories/CartasExpedidasAlocadosRepository.php';
require_once __DIR__ . '/Dashboard2GuiasPendencias.php';
require_once __DIR__ . '/DashboardAgendaDetalhes.php';
require_once __DIR__ . '/Dashboard2OperationalMetricsService.php';

/** Consultas agregadas usadas pelo dashboard interno. Filas contam somente subtarefas executáveis. */
final class DashboardResumoService
{
    private PDO $pdo;
    private bool $strictDashboard2Metrics;
    private bool $agendaDetailsAuthorized;
    private const MODULES = [
        'cartas_expedidas' => ['label'=>'Cartas expedidas','table' => 'cartas_expedidas_subtarefas', 'parent' => 'cartas_expedidas', 'fk' => 'carta_expedida_id', 'route' => 'cartasexpedidas', 'types'=>['cadastro_expedicao'=>'Cadastro/Expedição','aguardando_assinatura'=>'Aguardando assinatura','aguardando_envio'=>'Envio','juntada_termo_envio'=>'Juntada de termo de envio','aguardando_devolucao'=>'Juntada/devolução de carta']],
        'cartas_recebidas' => ['label'=>'Cartas recebidas','table' => 'cartas_recebidas_subtarefas', 'parent' => 'cartas_recebidas', 'fk' => 'carta_recebida_id', 'route' => 'cartasrecebidas', 'types'=>['cumprimento'=>'Cumprimento de carta recebida','devolucao'=>'Devolução de carta recebida','juntada_termo_devolucao'=>'Juntada do termo de devolução','baixa'=>'Baixa de carta recebida']],
        'guias' => ['label'=>'Guias','table' => 'guias_subtarefas', 'parent' => 'guias', 'fk' => 'guia_id', 'route' => 'guias', 'types'=>['detalhamento_informacoes'=>'Detalhamento de informações','calculo_pena_multa'=>'Cálculo da pena de multa','expedicao_guia'=>'Expedição de guia','aguardando_assinatura'=>'Assinatura de guia','juntada_automatica'=>'Juntada aos autos','gerar_pdf'=>'Geração de PDF','envio_guia'=>'Envio de guia','juntada_termo_envio'=>'Juntada do termo de envio'],'orders'=>['detalhamento_informacoes'=>1,'calculo_pena_multa'=>2,'expedicao_guia'=>3,'aguardando_assinatura'=>4,'juntada_automatica'=>5,'gerar_pdf'=>6,'envio_guia'=>7,'juntada_termo_envio'=>8]],
        'editais' => ['label'=>'Editais','table' => 'editais_subtarefas', 'parent' => 'editais', 'fk' => 'edital_id', 'route' => 'editais', 'types'=>['certificacao_publicacao'=>'Publicação de edital','certificacao_decurso_prazo'=>'Decurso de prazo']],
        'oficios' => ['label'=>'Ofícios','table' => 'oficios_cartorio_subtarefas', 'parent' => 'oficios_cartorio', 'fk' => 'oficio_cartorio_id', 'route' => 'oficioscartorio', 'types'=>['enviar_oficio'=>'Envio de ofício','juntar_termo_envio'=>'Juntada do termo de envio']],
    ];

    public function __construct(PDO $pdo, bool $strictDashboard2Metrics = false, bool $agendaDetailsAuthorized = false)
    {
        $this->pdo = $pdo;
        $this->strictDashboard2Metrics = $strictDashboard2Metrics;
        $this->agendaDetailsAuthorized = $agendaDetailsAuthorized;
    }

    public static function areasAutorizadas(array $profiles): array
    {
        $areas = [];
        foreach ($profiles as $profile) {
            $p = strtoupper(trim((string) $profile));
            if (preg_match('/^(?:ESTAGIARIO|SERVIDOR)-(CARTORIO|GABINETE|AUDIENCIAS)$/', $p, $m)) {
                $areas[] = $m[1];
            }
            if (in_array($p, ['ADMIN','CHEFIA','DIRETORA','MAGISTRADA'], true)) $areas = ['CARTORIO','GABINETE','AUDIENCIAS'];
        }
        return array_values(array_unique($areas));
    }

    public function resumo(string $userId, array $areas, ?string $selectedArea = null, int $periodDays = 30): array
    {
        if (!in_array($periodDays, [7, 30, 90], true)) {
            throw new InvalidArgumentException('Período inválido.');
        }
        if ($selectedArea !== null && !in_array($selectedArea, $areas, true)) {
            throw new InvalidArgumentException('Setor não autorizado.');
        }
        $activeAreas = $selectedArea ? [$selectedArea] : $areas;
        $includeCartorio = in_array('CARTORIO', $activeAreas, true);
        $queues = [];
        $expedidasResumo = null;
        $estadosExpedidas = [];
        $total = 0;
        $hasQueueErrors = false;
        $oldest = null;
        $oldestLabel = null;
        $oldestReturns = null;
        $lettersRegistered = ['expedidas'=>null,'recebidas'=>null];
        $last30DaysLabels=[];$last30DaysLetters=['expedidas'=>array_fill(0,30,0),'recebidas'=>array_fill(0,30,0)];
        $officesRegistered=['cartorio'=>null,'gabinete'=>null];
        $last30DaysOffices=['cartorio'=>array_fill(0,30,0),'gabinete'=>array_fill(0,30,0)];
        $registrationTimezoneAligned = !$this->strictDashboard2Metrics || $this->databaseTimezoneAligned();
        $last30DaysDates=[];
        for($i=29;$i>=0;$i--){$day=(new DateTimeImmutable('today'))->modify('-'.$i.' days');$last30DaysDates[]=$day->format('Y-m-d');$last30DaysLabels[]=$day->format('d/m');}
        foreach(['expedidas'=>'cartas_expedidas','recebidas'=>'cartas_recebidas'] as $kind=>$table){
            try {
                if (!$this->tableExists($table)) {
                    if ($this->strictDashboard2Metrics) $last30DaysLetters[$kind] = array_fill(0, 30, null);
                    continue;
                }
                if (!$registrationTimezoneAligned) {
                    $lettersRegistered[$kind] = null;
                    $last30DaysLetters[$kind] = array_fill(0, 30, null);
                    continue;
                }
                // Cadastros são uma série histórica; filas operacionais usam o snapshot do fluxo abaixo.
                $lettersRegistered[$kind]=0;
                $dateFilter = 'created_at >= DATE_SUB(CURDATE(), INTERVAL 29 DAY) AND created_at < DATE_ADD(CURDATE(), INTERVAL 1 DAY)';
                if ($this->strictDashboard2Metrics) {
                    $dateFilter = '(' . $dateFilter . ") OR created_at IS NULL OR CAST(created_at AS CHAR) LIKE '0000-00-00%'";
                }
                $recent=$this->pdo->query("SELECT DATE(created_at) dia, COUNT(*) total FROM `{$table}` WHERE {$dateFilter} GROUP BY DATE(created_at)");
                $hasUnmappedDay = false;
                foreach($recent->fetchAll(PDO::FETCH_ASSOC) as $dayRow){$idx=array_search(substr((string)$dayRow['dia'],0,10),$last30DaysDates,true);$count=(int)$dayRow['total'];if($idx!==false){$last30DaysLetters[$kind][$idx]=$count;$lettersRegistered[$kind]+=$count;}else{$hasUnmappedDay=true;}}
                if ($this->strictDashboard2Metrics && $hasUnmappedDay) {
                    $lettersRegistered[$kind] = null;
                    $last30DaysLetters[$kind] = array_fill(0, 30, null);
                }
            } catch(Throwable $e) {
                if ($this->strictDashboard2Metrics) {
                    $lettersRegistered[$kind] = null;
                    $last30DaysLetters[$kind] = array_fill(0, 30, null);
                }
                error_log('dashboard resumo [cadastros '.$kind.']: '.$e->getMessage());
            }
        }
        foreach(['cartorio'=>'oficios_cartorio','gabinete'=>'oficios_gabinete'] as $kind=>$table){
            try {
                if (!$this->tableExists($table)) continue;
                $annual=$this->pdo->query("SELECT COUNT(*) FROM `{$table}` WHERE created_at >= MAKEDATE(YEAR(CURDATE()),1) AND created_at < MAKEDATE(YEAR(CURDATE())+1,1)");
                $officesRegistered[$kind]=(int)$annual->fetchColumn();
                $recent=$this->pdo->query("SELECT DATE(created_at) dia, COUNT(*) total FROM `{$table}` WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 29 DAY) AND created_at < DATE_ADD(CURDATE(), INTERVAL 1 DAY) GROUP BY DATE(created_at)");
                foreach($recent->fetchAll(PDO::FETCH_ASSOC) as $dayRow){$idx=array_search(substr((string)$dayRow['dia'],0,10),$last30DaysDates,true);if($idx!==false)$last30DaysOffices[$kind][$idx]=(int)$dayRow['total'];}
            } catch(Throwable $e) { error_log('dashboard resumo [cadastros oficios '.$kind.']: '.$e->getMessage()); }
        }
        $officeSeries = ['labels'=>$last30DaysLabels,'cartorio'=>$last30DaysOffices['cartorio'],'gabinete'=>$last30DaysOffices['gabinete']];
        if ($this->strictDashboard2Metrics) {
            $officeSeries = $this->strictUnitRegistrations();
            $editalSeries = ['labels' => $officeSeries['labels'], 'values' => $officeSeries['editais'], 'total' => $officeSeries['totais']['editais']];
            $audienciaSeries = ['labels' => $officeSeries['labels'], 'values' => $officeSeries['audiencias'], 'total' => $officeSeries['totais']['audiencias']];
            $medidaSeries = ['labels' => $officeSeries['labels'], 'values' => $officeSeries['medidas'], 'total' => $officeSeries['totais']['medidas']];
            unset($officeSeries['editais'], $officeSeries['totais']['editais'], $officeSeries['audiencias'], $officeSeries['totais']['audiencias'], $officeSeries['medidas'], $officeSeries['totais']['medidas']);
        }
        $registrations = array_fill(0,6,0);
        $registrationLabels=[];
        for($i=5;$i>=0;$i--){$d=(new DateTimeImmutable('first day of this month'))->modify('-'.$i.' months');$registrationLabels[]=$d->format('m/Y');}
        {
            foreach (self::MODULES as $key => $meta) {
                try {
                    if (!$this->tableExists($meta['table']) || !$this->tableExists($meta['parent'])) { $hasQueueErrors=true; $queues[]=['key'=>$key,'label'=>$meta['label'],'count'=>null,'route'=>$meta['route'],'error'=>true]; continue; }
                    $types=array_keys($meta['types']);$marks=implode(',',array_fill(0,count($types),'?'));
                    $guideStateCounts = null;
                    if ($key === 'guias') {
                        // Guide milestones come from the validated step state, not the
                        // parent status: an open guide can already be dispatched.
                        $guideStateCounts = $this->strictGuidePendingCounts();
                        if (!is_int($guideStateCounts['expedicao'] ?? null) || !is_int($guideStateCounts['envio'] ?? null)) {
                            throw new RuntimeException('Estado operacional das guias indisponível.');
                        }
                        // Validate every unresolved step, including future pending steps hidden behind the current one.
                        $validation = $this->pdo->query("SELECT s.guia_id,s.tipo,s.ordem,s.status FROM `guias_subtarefas` s JOIN `guias` p ON p.id=s.guia_id WHERE LOWER(COALESCE(p.status,'')) NOT IN ('concluída','concluida','cancelada','finalizada') AND (s.status IN ('pendente','em_andamento') OR COALESCE(s.status,'') NOT IN ('pendente','em_andamento','concluida','cancelada','pulada'))");
                        $seenOrders = [];
                        foreach ($validation->fetchAll(PDO::FETCH_ASSOC) as $step) {
                            $status = (string) ($step['status'] ?? '');
                            if (!in_array($status, ['pendente','em_andamento','concluida','cancelada','pulada'], true)) {
                                throw new RuntimeException('Guia com status de etapa desconhecido.');
                            }
                            $type = (string) ($step['tipo'] ?? '');
                            $order = $step['ordem'] ?? null;
                            $expectedOrder = $meta['orders'][$type] ?? null;
                            if ($status === 'pendente' || $status === 'em_andamento') {
                                if ($expectedOrder === null) throw new RuntimeException('Guia com etapa ativa desconhecida.');
                                if ($order === null || (int) $order !== $expectedOrder) throw new RuntimeException('Tipo e ordem de etapa da guia não correspondem.');
                                $guideOrder = (string) $step['guia_id'] . ':' . (string) $order;
                                if (isset($seenOrders[$guideOrder])) throw new RuntimeException('Guia com etapas ativas de mesma ordem.');
                                $seenOrders[$guideOrder] = true;
                            }
                        }
                    }
                    // GuiasSubtarefasRepository treats the first pending/in-progress step as executable.
                    $active = $key === 'guias'
                        ? "((s.status IN ('pendente','em_andamento') AND NOT EXISTS (SELECT 1 FROM `guias_subtarefas` anterior WHERE anterior.guia_id=s.guia_id AND anterior.ordem<s.ordem AND anterior.status IN ('pendente','em_andamento'))) OR COALESCE(s.status,'') NOT IN ('pendente','em_andamento','concluida','cancelada','pulada'))"
                        : "s.status='em_andamento'";
                    // The repository does not define a tie-break for equal order; fail closed on ambiguity.
                    $ambiguity = $key === 'guias' ? ",MAX((SELECT COUNT(*) FROM `guias_subtarefas` empate WHERE empate.guia_id=s.guia_id AND empate.ordem=s.ordem AND empate.status IN ('pendente','em_andamento'))) ambiguas, SUM(CASE WHEN s.ordem IS NULL THEN 1 ELSE 0 END) ordens_invalidas" : '';
                    $orderAggregates = $key === 'guias' ? ',MIN(s.ordem) menor_ordem,MAX(s.ordem) maior_ordem' : '';
                    $statusAggregate = $key === 'guias' ? ",SUM(CASE WHEN COALESCE(s.status,'') NOT IN ('pendente','em_andamento','concluida','cancelada','pulada') THEN 1 ELSE 0 END) statuses_invalidos" : '';
                    // Include every guide type so an active unknown type cannot disappear from the dashboard.
                    $typeFilter = $key === 'guias' ? '1=1' : "s.tipo IN ({$marks})";
                    if ($key === 'cartas_expedidas') {
                        $snapshot = $this->pdo->query(CartasExpedidasEstadoFluxo::consultaEstados(true));
                        if ($snapshot === false) throw new RuntimeException('Consulta de cartas expedidas indisponível.');
                        $estadosExpedidas = $snapshot->fetchAll(PDO::FETCH_ASSOC);
                        $expedidasResumo = CartasExpedidasEstadoFluxo::resumir($estadosExpedidas);
                        if ($expedidasResumo['cadastros'] === null || $expedidasResumo['assinaturas'] === null || $expedidasResumo['envios'] === null || $expedidasResumo['termos'] === null) throw new RuntimeException('Etapa efetiva de cartas expedidas indeterminada.');
                        $moduleCount=0;
                        $rows=[
                            ['tipo'=>'cadastro_expedicao','total'=>$expedidasResumo['cadastros'],'oldest'=>null],
                            ['tipo'=>'aguardando_assinatura','total'=>$expedidasResumo['assinaturas'],'oldest'=>null],
                            ['tipo'=>'aguardando_assinatura','total'=>$expedidasResumo['assinaturas'],'oldest'=>null],
                            ['tipo'=>'aguardando_envio','total'=>$expedidasResumo['envios'],'oldest'=>$expedidasResumo['envio_mais_antigo']],
                            ['tipo'=>'juntada_termo_envio','total'=>$expedidasResumo['termos'],'oldest'=>null],
                            ['tipo'=>'aguardando_devolucao','total'=>$expedidasResumo['devolucoes'],'oldest'=>null],
                        ];
                    } else {
                        $stmt = $this->pdo->prepare("SELECT s.tipo,COUNT(*) total,MIN(s.updated_at) oldest{$orderAggregates}{$ambiguity}{$statusAggregate} FROM `{$meta['table']}` s JOIN `{$meta['parent']}` p ON p.id=s.`{$meta['fk']}` WHERE {$active} AND {$typeFilter} AND LOWER(COALESCE(p.status,'')) NOT IN ('concluída','concluida','cancelada','finalizada') GROUP BY s.tipo");
                        $stmt->execute($key === 'guias' ? [] : $types);$moduleCount=0;
                        $rows=$stmt->fetchAll(PDO::FETCH_ASSOC);
                    }
                    foreach($rows as $row){
                        if(($row['ambiguas']??0)>1)throw new RuntimeException('Guia com etapas ativas de mesma ordem.');
                        if(($row['ordens_invalidas']??0)>0)throw new RuntimeException('Guia com etapa ativa sem ordem.');
                        if($key==='guias'){
                            $type=(string)($row['tipo']??'');
                            if(!array_key_exists($type,$meta['types'])) throw new RuntimeException('Guia com etapa ativa desconhecida.');
                            if((int)($row['statuses_invalidos']??0)>0) throw new RuntimeException('Guia com status de etapa desconhecido.');
                            $expectedOrder=$meta['orders'][$type]??null;
                            if($expectedOrder===null || (int)($row['menor_ordem']??0)!==$expectedOrder || (int)($row['maior_ordem']??0)!==$expectedOrder) throw new RuntimeException('Tipo e ordem de etapa da guia não correspondem.');
                        }
                    }
                    foreach($rows as $row){
                        $count=(int)$row['total'];$moduleCount+=$count;$date=$row['oldest']??null;
                        if($key==='guias'&&$row['tipo']==='expedicao_guia')$count=$guideStateCounts['expedicao'];
                        // Aguardando envio = guias com a expedição concluída e o envio ainda não
                        // concluído: soma as etapas de assinatura, juntada, PDF e envio.
                        if($key==='guias'&&$row['tipo']==='envio_guia')$count=$guideStateCounts['envio'];
                        $isSending=$key==='cartas_expedidas'&&$row['tipo']==='aguardando_envio';
                        $isReturning=$key==='cartas_recebidas'&&$row['tipo']==='devolucao';
                        if($count>0&&$date&&($isSending||$isReturning)){
                            [$oldest,$oldestLabel]=self::selectOldestQueue(
                                $oldest,
                                $oldestLabel,
                                (string)$date,
                                $isSending?'Cartas Expedidas aguardando envio':"Cartas Recebidas aguardando devolu\u{00e7}\u{00e3}o"
                            );
                        }
                        if($isReturning&&$count>0)$oldestReturns=$date;
                        $queues[]=['key'=>$key,'type'=>$row['tipo'],'label'=>$meta['types'][$row['tipo']]??$key,'count'=>$count,'route'=>$meta['route']];
                    }
                    if($key==='guias'&&!array_filter($queues,static fn(array $queue):bool=>($queue['key']??'')==='guias'&&($queue['type']??'')==='expedicao_guia')){
                        $queues[]=['key'=>'guias','type'=>'expedicao_guia','label'=>$meta['types']['expedicao_guia'],'count'=>$guideStateCounts['expedicao'],'route'=>$meta['route']];
                    }
                    if($key==='guias'&&!array_filter($queues,static fn(array $queue):bool=>($queue['key']??'')==='guias'&&($queue['type']??'')==='envio_guia')){
                        $queues[]=['key'=>'guias','type'=>'envio_guia','label'=>$meta['types']['envio_guia'],'count'=>$guideStateCounts['envio'],'route'=>$meta['route']];
                    }
                    $total += $moduleCount;
                    try { $monthStmt=$this->pdo->query("SELECT DATE_FORMAT(p.created_at,'%m/%Y') mes,COUNT(*) total FROM `{$meta['parent']}` p WHERE p.created_at >= DATE_SUB(DATE_FORMAT(CURDATE(),'%Y-%m-01'), INTERVAL 5 MONTH) GROUP BY DATE_FORMAT(p.created_at,'%m/%Y') ORDER BY MIN(p.created_at)"); foreach($monthStmt->fetchAll(PDO::FETCH_ASSOC) as $monthRow){$idx=array_search((string)$monthRow['mes'],$registrationLabels,true);if($idx!==false)$registrations[$idx]+=(int)$monthRow['total'];} } catch (Throwable $ignored) {}
                } catch (Throwable $e) { error_log('dashboard resumo [fila '.$key.']: '.$e->getMessage()); $hasQueueErrors=true; $queues[] = ['key'=>$key,'label'=>$meta['label'],'count'=>null,'route'=>$meta['route'],'error'=>true]; }
            }
        }
        $completed = ['7d'=>0,'30d'=>0,'weekly'=>array_fill(0,7,0),'weekly_by_module'=>['cartas_expedidas'=>array_fill(0,7,0),'cartas_recebidas'=>array_fill(0,7,0),'oficios'=>array_fill(0,7,0)],'modules'=>[],'oficios_expedidos_30d'=>0,'medidas_protetivas_expedidas_30d'=>null];
        try {
            if ($this->tableExists('dashboard_conclusoes')) {
                $scope="usuario_id=? AND modulo IN ('cartas_expedidas','cartas_recebidas','oficios')";
                $st=$this->pdo->prepare("SELECT COUNT(*) FROM dashboard_conclusoes WHERE {$scope} AND concluido_em >= DATE_SUB(NOW(), INTERVAL 7 DAY)"); $st->execute([$userId]); $completed['7d']=(int)$st->fetchColumn();
                $st=$this->pdo->prepare("SELECT COUNT(*) FROM dashboard_conclusoes WHERE {$scope} AND concluido_em >= DATE_SUB(NOW(), INTERVAL 30 DAY)"); $st->execute([$userId]); $completed['30d']=(int)$st->fetchColumn();
                $st=$this->pdo->prepare("SELECT modulo, COUNT(*) total FROM dashboard_conclusoes WHERE {$scope} AND concluido_em >= DATE_SUB(NOW(), INTERVAL 30 DAY) GROUP BY modulo"); $st->execute([$userId]); $completed['modules']=$st->fetchAll(PDO::FETCH_ASSOC);
                $st=$this->pdo->prepare("SELECT modulo,DATEDIFF(CURDATE(),DATE(concluido_em)) age,COUNT(*) total FROM dashboard_conclusoes WHERE {$scope} AND concluido_em >= DATE_SUB(CURDATE(), INTERVAL 6 DAY) GROUP BY modulo, DATEDIFF(CURDATE(),DATE(concluido_em))"); $st->execute([$userId]);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) { $i=6-(int)$row['age'];$module=(string)$row['modulo'];if($i>=0&&$i<7){$completed['weekly'][$i]+=(int)$row['total'];if(isset($completed['weekly_by_module'][$module]))$completed['weekly_by_module'][$module][$i]=(int)$row['total'];} }
            }
        } catch (Throwable $e) { error_log('dashboard resumo [produtividade]: '.$e->getMessage()); }
        try {
            $officeTables = ['oficios_cartorio', 'oficios_gabinete'];
            $counts = [];
            foreach ($officeTables as $table) {
                if (!$this->tableExists($table)) continue;
                $st = $this->pdo->prepare("SELECT COUNT(*) FROM `{$table}` WHERE criado_por=? AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)");
                $st->execute([$userId]);
                $counts[] = (int) $st->fetchColumn();
            }
            $completed['oficios_expedidos_30d'] = array_sum($counts);
        } catch (Throwable $e) { error_log('dashboard resumo [oficios expedidos]: '.$e->getMessage()); }
        try {
            if ($this->tableExists('cejusc_registros')) {
                $st=$this->pdo->prepare('SELECT COUNT(*) FROM cejusc_registros WHERE criado_por=? AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)');
                $st->execute([$userId]);
                $completed['medidas_protetivas_expedidas_30d']=(int)$st->fetchColumn();
            }
        } catch(Throwable $e) { error_log('dashboard resumo [medidas protetivas expedidas]: '.$e->getMessage()); }
        $calendar=['audiencias_7d'=>null,'dias_nao_uteis_30d'=>null];
        try { if ($this->tableExists('sala_audiencias_pauta')) { $st=$this->pdo->query("SELECT COUNT(*) FROM sala_audiencias_pauta WHERE ativo=1 AND data_audiencia BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY) AND LOWER(COALESCE(status,'')) NOT IN ('cancelada','cancelado')"); $calendar['audiencias_7d']=(int)$st->fetchColumn(); } } catch(Throwable $e) {}
        try {
            if ($this->tableExists('feriados')) {
                $st=$this->pdo->query("SELECT data_inicio,data_fim FROM feriados WHERE ativo=1 AND data_fim>=CURDATE() AND data_inicio<=DATE_ADD(CURDATE(), INTERVAL 30 DAY)");
                $intervals=$st->fetchAll(PDO::FETCH_ASSOC); $days=[]; $start=new DateTimeImmutable('today');
                for($i=0;$i<30;$i++){ $day=$start->modify('+'.$i.' days'); $weekday=(int)$day->format('N'); $iso=$day->format('Y-m-d'); if($weekday>=6) $days[$iso]=true; foreach($intervals as $holiday){if($iso >= (string)$holiday['data_inicio'] && $iso <= (string)$holiday['data_fim']) {$days[$iso]=true;break;}} }
                $calendar['dias_nao_uteis_30d']=count($days);
            }
        } catch(Throwable $e) {}
        $globalCompletions=array_fill(0,7,0);
        try { if($this->tableExists('dashboard_conclusoes')){ $st=$this->pdo->query("SELECT DATEDIFF(CURDATE(),DATE(concluido_em)) age,COUNT(*) total FROM dashboard_conclusoes WHERE concluido_em>=DATE_SUB(CURDATE(),INTERVAL 6 DAY) GROUP BY DATEDIFF(CURDATE(),DATE(concluido_em))"); foreach($st->fetchAll(PDO::FETCH_ASSOC) as $r){$idx=6-(int)$r['age'];if($idx>=0&&$idx<7)$globalCompletions[$idx]=(int)$r['total'];} } } catch(Throwable $e) { error_log('dashboard resumo [conclusoes gerais]: '.$e->getMessage()); }
        $cartasEmDevolucao=$this->queueCount($queues,'cartas_recebidas','devolucao');
        $deadlinesSoon=null;
        $nearestDeadline=null;
        $nearestReceivedDeadline=null;
        $receivedUpcomingBuckets=['vence_hoje'=>null,'proximas_48_horas'=>null,'apos_48_horas_ate_7_dias'=>null,'proximos_7_dias'=>null];
        try {
            if ($this->strictDashboard2Metrics && !$registrationTimezoneAligned) {
                throw new RuntimeException('Fuso do banco não corresponde à janela do dashboard.');
            }
            $deadlinesSoon=0;
            if ($expedidasResumo === null || $expedidasResumo['proximos'] === null) throw new RuntimeException('Prazos de cartas expedidas indisponíveis.');
            $deadlinesSoon += $expedidasResumo['proximos'];
            $nearestDeadline = $expedidasResumo['proximo_vencimento'];
            $hasReceivedDeadlineTables = $this->tableExists('cartas_recebidas') && $this->tableExists('cartas_recebidas_subtarefas');
            if ($this->strictDashboard2Metrics && !$hasReceivedDeadlineTables) {
                throw new RuntimeException('Fonte de prazos de cartas recebidas indisponível.');
            }
            if ($hasReceivedDeadlineTables) {
                if ($this->strictDashboard2Metrics) {
                    $invalid = $this->pdo->query("SELECT COUNT(DISTINCT c.id) FROM cartas_recebidas c JOIN cartas_recebidas_subtarefas s ON s.carta_recebida_id=c.id WHERE s.tipo='cumprimento' AND s.status='em_andamento' AND c.prazo_dias>0 AND (c.data_recebimento IS NULL OR CAST(c.data_recebimento AS CHAR) LIKE '0000-00-00%') AND LOWER(COALESCE(c.status,'')) NOT IN ('concluída','concluida','cancelada','finalizada')");
                    if ((int) $invalid->fetchColumn() > 0) throw new RuntimeException('Carta recebida ativa sem data de início de prazo.');
                }
                $dueDate='DATE_ADD(DATE(c.data_recebimento), INTERVAL c.prazo_dias DAY)';
                $st=$this->pdo->query("SELECT "
                    . "COUNT(DISTINCT CASE WHEN {$dueDate}=CURDATE() THEN c.id END) vence_hoje, "
                    . "COUNT(DISTINCT CASE WHEN {$dueDate}>CURDATE() AND {$dueDate}<=DATE_ADD(CURDATE(), INTERVAL 2 DAY) THEN c.id END) proximas_48_horas, "
                    . "COUNT(DISTINCT CASE WHEN {$dueDate}>DATE_ADD(CURDATE(), INTERVAL 2 DAY) AND {$dueDate}<=DATE_ADD(CURDATE(), INTERVAL 6 DAY) THEN c.id END) apos_48_horas_ate_7_dias, "
                    . "COUNT(DISTINCT CASE WHEN {$dueDate} BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 6 DAY) THEN c.id END) proximos_7_dias, "
                    . "MIN(CASE WHEN {$dueDate} BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 6 DAY) THEN {$dueDate} END) proximo "
                    . "FROM cartas_recebidas c JOIN cartas_recebidas_subtarefas s ON s.carta_recebida_id=c.id "
                    . "WHERE s.tipo='cumprimento' AND s.status='em_andamento' AND c.prazo_dias>0 AND c.data_recebimento IS NOT NULL "
                    . "AND LOWER(COALESCE(c.status,'')) NOT IN ('concluída','concluida','cancelada','finalizada')");
                $deadline=$st->fetch(PDO::FETCH_ASSOC)?:[];
                foreach (array_keys($receivedUpcomingBuckets) as $bucket) {
                    if (!isset($deadline[$bucket]) || !(is_int($deadline[$bucket]) || (is_string($deadline[$bucket]) && ctype_digit($deadline[$bucket])))) {
                        throw new RuntimeException('Faixa de prazos de cartas recebidas inválida.');
                    }
                    $receivedUpcomingBuckets[$bucket]=(int)$deadline[$bucket];
                }
                $deadlinesSoon += $receivedUpcomingBuckets['proximos_7_dias'];
                if (!empty($deadline['proximo'])) {
                    $nearestReceivedDeadline = (string) $deadline['proximo'];
                    if ($nearestDeadline === null || $nearestReceivedDeadline < $nearestDeadline) $nearestDeadline = $nearestReceivedDeadline;
                }
            }
        } catch(Throwable $e) { $deadlinesSoon=null;$receivedUpcomingBuckets=['vence_hoje'=>null,'proximas_48_horas'=>null,'apos_48_horas_ate_7_dias'=>null,'proximos_7_dias'=>null];error_log('dashboard resumo [prazos]: '.$e->getMessage()); }
        $trustedOutgoingDeadlines = null;
        if ($this->strictDashboard2Metrics) {
            $trustedOutgoingDeadlines = (new Dashboard2OperationalMetricsService($this->pdo))
                ->outgoingLetterDeadlineBuckets($includeCartorio);
            if (!$includeCartorio || ($trustedOutgoingDeadlines['disponivel'] ?? false) !== true
                || !is_int($receivedUpcomingBuckets['proximos_7_dias'] ?? null)) {
                // The legacy sent-subtask updated_at can be rewritten by old
                // migrations. Keep all combined deadline indicators unavailable
                // until every active dispatched letter has a verified movement.
                $deadlinesSoon = null;
                $nearestDeadline = null;
            } else {
                $deadlinesSoon = $trustedOutgoingDeadlines['proximos_7_dias'] + $receivedUpcomingBuckets['proximos_7_dias'];
                $nearestDeadline = $trustedOutgoingDeadlines['proximo_vencimento'];
                if ($nearestReceivedDeadline !== null && ($nearestDeadline === null || $nearestReceivedDeadline < $nearestDeadline)) {
                    $nearestDeadline = $nearestReceivedDeadline;
                }
            }
        }
        $overdueDeadlines=['expedidas'=>null,'recebidas'=>null];
        $mostOverdueExpedidaDays=null;
        $mostOverdueRecebidaDays=null;
        if($includeCartorio){
            if ($this->strictDashboard2Metrics) {
                if (($trustedOutgoingDeadlines['disponivel'] ?? false) === true) {
                    $overdueDeadlines['expedidas'] = $trustedOutgoingDeadlines['vencidos'];
                    $mostOverdueExpedidaDays = $trustedOutgoingDeadlines['maior_atraso_dias'];
                }
            } elseif ($expedidasResumo !== null) {
                $overdueDeadlines['expedidas']=$expedidasResumo['vencidos'];
                $mostOverdueExpedidaDays=$expedidasResumo['maior_atraso'];
            }
            try {
                if($this->tableExists('cartas_recebidas')&&$this->tableExists('cartas_recebidas_subtarefas')){
                    $st=$this->pdo->query("SELECT COUNT(DISTINCT c.id) total,MAX(DATEDIFF(CURDATE(),DATE_ADD(DATE(c.data_recebimento), INTERVAL c.prazo_dias DAY))) maior_atraso FROM cartas_recebidas c JOIN cartas_recebidas_subtarefas pendente ON pendente.carta_recebida_id=c.id AND pendente.tipo='cumprimento' AND pendente.status='em_andamento' WHERE c.prazo_dias>0 AND c.data_recebimento IS NOT NULL AND DATE_ADD(DATE(c.data_recebimento), INTERVAL c.prazo_dias DAY)<CURDATE() AND LOWER(COALESCE(c.status,'')) NOT IN ('concluída','concluida','cancelada','finalizada')");
                    $overdueRecebidas=$st->fetch(PDO::FETCH_ASSOC)?:[];
                    $overdueDeadlines['recebidas']=(int)($overdueRecebidas['total']??0);
                    $mostOverdueRecebidaDays=isset($overdueRecebidas['maior_atraso'])?(int)$overdueRecebidas['maior_atraso']:null;
                }
            } catch(Throwable $e) { error_log('dashboard resumo [prazos vencidos recebidas]: '.$e->getMessage()); }
        }
        // O total agregado não pode ocultar cartas sem data nem usar o dia de um fuso divergente.
        if ($this->strictDashboard2Metrics && !$registrationTimezoneAligned) {
            $overdueDeadlines = ['expedidas' => null, 'recebidas' => null];
            $mostOverdueExpedidaDays = null;
            $mostOverdueRecebidaDays = null;
        }
        $overdueLetters = $overdueDeadlines['expedidas'] !== null && $overdueDeadlines['recebidas'] !== null
            ? $overdueDeadlines['expedidas'] + $overdueDeadlines['recebidas']
            : null;
        $pendingCartorioItems = [
            'cartas_prazos_vencidos' => $overdueLetters,
            'cartas_expedidas_envio' => $this->queueCount($queues, 'cartas_expedidas', 'aguardando_envio'),
            'oficios_envio' => null,
            'oficios_juntada' => null,
            'guias_expedicao' => $this->queueCount($queues, 'guias', 'expedicao_guia'),
            'guias_envio' => $this->queueCount($queues, 'guias', 'envio_guia'),
            'editais_publicacao' => $this->queueCount($queues, 'editais', 'certificacao_publicacao'),
        ];
        if ($includeCartorio && $this->strictDashboard2Metrics) {
            $officePending = $this->strictOfficePendingCounts();
            $pendingCartorioItems['oficios_envio'] = $officePending['envio'];
            $pendingCartorioItems['oficios_juntada'] = $officePending['juntada'];
        }
        $guideCoverage = null;
        if ($includeCartorio && $this->strictDashboard2Metrics) {
            $guidePending = $this->strictGuidePendingCounts();
            $pendingCartorioItems['guias_expedicao'] = $guidePending['expedicao'];
            $pendingCartorioItems['guias_envio'] = $guidePending['envio'];
            $guideCoverage = $guidePending['cobertura'];
        }
        $pendingCartorio = [
            'disponivel' => $includeCartorio && !in_array(null, $pendingCartorioItems, true),
            'escopo' => 'cartorio',
            'escopo_prazos' => 'cartas_expedidas_e_recebidas',
            'itens' => $pendingCartorioItems,
        ];
        if ($guideCoverage !== null) $pendingCartorio['cobertura_guias'] = $guideCoverage;
        $responsaveisRegras = [];
        $responsaveisProprios = [];
        $configuredRuleOwnerIds = [];
        $alocacoesCartasExpedidas = [];
        $activeLetters = [];
        $responsaveisIds = [];
        $cartasEnvioRuleOwner = null;
        if ($includeCartorio) {
            try {
                foreach ($estadosExpedidas as $state) {
                    $stage = trim((string) ($state['etapa'] ?? ''));
                    $letterId = trim((string) ($state['id'] ?? ''));
                    if ($letterId !== '' && in_array($stage, ['cadastro_expedicao', 'aguardando_assinatura', 'envio', 'juntada_termo_envio', 'devolucao'], true)) {
                        // A juntada do termo de envio usa o mesmo responsável da etapa Envio.
                        $activeLetters[$letterId] = match ($stage) {
                            'cadastro_expedicao' => 'cadastro',
                            'aguardando_assinatura' => 'cadastro',
                            'juntada_termo_envio' => 'envio',
                            default => $stage,
                        };
                    }
                }
                if ($activeLetters !== []) {
                    $alocacoesCartasExpedidas = (new CartasExpedidasAlocadosRepository($this->pdo))->findByCartaIds(array_keys($activeLetters));
                    $stmt = $this->pdo->prepare('SELECT u.id_usuario FROM alocacoes_regras r JOIN usuarios u ON u.id_usuario COLLATE utf8mb4_unicode_ci = r.usuario_id COLLATE utf8mb4_unicode_ci WHERE r.regra = ? LIMIT 1');
                    $stmt->execute(['ALLOCATE-CARTAS-EXPEDIDAS-DEVOLUCAO']);
                    $configuredReturnOwner = $stmt->fetch(PDO::FETCH_ASSOC);
                    if ($configuredReturnOwner) {
                        $configuredRuleOwnerIds['cartas_expedidas_devolucao'] = trim((string) ($configuredReturnOwner['id_usuario'] ?? ''));
                    }
                    $ownersByStage = ['cadastro' => [], 'envio' => [], 'devolucao' => []];
                    foreach ($activeLetters as $letterId => $stage) {
                        $allocation = null;
                        foreach ($alocacoesCartasExpedidas[$letterId] ?? [] as $candidate) {
                            $tipo = trim((string) ($candidate['tipo'] ?? ''));
                            // The current schema does not retain which stage a RULE allocation
                            // belongs to. If the Devolução rule is empty, a retained Envio
                            // allocation cannot be treated as the current stage owner.
                            if ($stage === 'devolucao'
                                && $tipo === CartorioAlocacaoTipo::RULE
                                && !isset($configuredRuleOwnerIds['cartas_expedidas_devolucao'])) {
                                continue;
                            }
                            $allocation = $candidate;
                            break;
                        }
                        if (!is_array($allocation)) continue;
                        $ownerId = trim((string) ($allocation['usuario_id'] ?? ''));
                        $ownerName = trim((string) ($allocation['nome_completo'] ?? ''));
                        if ($ownerId !== '' && $ownerName !== '') {
                            $ownersByStage[$stage][$ownerId] = $ownerName;
                        }
                    }
                    foreach (['envio' => 'cartas_expedidas_envio', 'devolucao' => 'cartas_expedidas_devolucao'] as $stage => $key) {
                        if ($ownersByStage[$stage] === []) continue;
                        $responsaveisRegras[$key] = implode(', ', array_values($ownersByStage[$stage]));
                        $responsaveisProprios[$key] = trim($userId) !== '' && array_key_exists(trim($userId), $ownersByStage[$stage]);
                    }
                }
            } catch (Throwable $e) { error_log('dashboard resumo [responsáveis pelas etapas das cartas expedidas]: falha interna.'); }
            try {
                $stmt = $this->pdo->prepare('SELECT u.id_usuario,u.nome,u.sobrenome FROM alocacoes_regras r JOIN usuarios u ON u.id_usuario COLLATE utf8mb4_unicode_ci = r.usuario_id COLLATE utf8mb4_unicode_ci WHERE r.regra = ? LIMIT 1');
                $ruleMappings = [
                    'guias' => 'ALLOCATE-GUIAS',
                    'guias_expedicao' => 'ALLOCATE-GUIAS-EXPEDICAO',
                    // Decisão do usuário: o responsável por "Guias aguardando envio"
                    // é o mesmo da regra de expedição da Guia.
                    'guias_envio' => 'ALLOCATE-GUIAS-EXPEDICAO',
                    'oficios' => 'ALLOCATE-CARTORIOOFICIOS',
                ];
                if ($this->strictDashboard2Metrics) {
                    $ruleMappings['oficios_envio'] = 'ALLOCATE-CARTORIOOFICIOS';
                    $ruleMappings['oficios_juntada'] = 'ALLOCATE-CARTORIOOFICIOS-JUNTADA';
                }
                $ruleMappings['cartas_expedidas_envio'] = 'ALLOCATE-CARTAS-EXPEDIDAS-ENVIO';
                $ruleMappings['cartas_expedidas_cadastro'] = 'ALLOCATE-CARTAS-EXPEDIDAS-CADASTRO';
                $ruleMappings['cartas_expedidas_devolucao'] = 'ALLOCATE-CARTAS-EXPEDIDAS-DEVOLUCAO';
                foreach ($ruleMappings as $key=>$regra) {
                    $stmt->execute([$regra]);
                    $usuario=$stmt->fetch(PDO::FETCH_ASSOC);
                    $nome=$usuario ? trim(trim((string)($usuario['nome']??'')) . ' ' . trim((string)($usuario['sobrenome']??''))) : '';
                    if (str_starts_with($key, 'cartas_expedidas_') && $usuario) {
                        $configuredRuleOwnerIds[$key] = trim((string) ($usuario['id_usuario'] ?? ''));
                    }
                    if ($nome !== '') {
                        $responsaveisIds[$key] = trim((string) ($usuario['id_usuario'] ?? ''));
                        if ($key === 'cartas_expedidas_envio') {
                            // A fila de vencidas não separa cartas por etapa. Use a
                            // regra de Envio como referência, nunca a de Devolução.
                            $responsaveisRegras['cartas_expedidas_vencidas'] = $nome;
                            $responsaveisProprios['cartas_expedidas_vencidas'] = trim($userId) !== ''
                                && (string) ($usuario['id_usuario'] ?? '') === trim($userId);
                        }
                        if ($activeLetters === [] || !str_starts_with($key, 'cartas_expedidas_')) {
                            // With open letters, keep displaying their persisted owner so a
                            // later rule edit does not silently rewrite assignment history.
                            $responsaveisRegras[$key]=$nome;
                            $responsaveisProprios[$key]=trim($userId)!=='' && (string)($usuario['id_usuario']??'')===trim($userId);
                        }
                    }
                }
            } catch (Throwable $e) { error_log('dashboard resumo [responsáveis por regra]: falha interna.'); }
        }
        if ($includeCartorio && $this->strictDashboard2Metrics) {
            try {
                $stmt = $this->pdo->prepare('SELECT r.usuario_id,u.id_usuario,u.nome,u.sobrenome FROM alocacoes_regras r LEFT JOIN usuarios u ON u.id_usuario COLLATE utf8mb4_unicode_ci = r.usuario_id COLLATE utf8mb4_unicode_ci WHERE r.regra = ? LIMIT 2');
                $stmt->execute(['ALLOCATE-CARTAS-EXPEDIDAS-ENVIO']);
                $assignments = $stmt->fetchAll(PDO::FETCH_ASSOC);
                $assigned = count($assignments) === 1 ? $assignments[0] : null;
                $ownerId = trim((string) ($assigned['id_usuario'] ?? ''));
                $ownerName = trim(trim((string) ($assigned['nome'] ?? '')) . ' ' . trim((string) ($assigned['sobrenome'] ?? '')));
                if ($ownerId !== '' && $ownerId === trim((string) ($assigned['usuario_id'] ?? '')) && $ownerName !== '') {
                    $cartasEnvioRuleOwner = [
                        'nome'=>$ownerName,
                        'proprio'=>trim($userId) !== '' && trim($userId) === $ownerId,
                        'vinculo'=>'regra_envio',
                    ];
                }
            } catch (Throwable $e) { error_log('dashboard resumo [responsável da regra de envio de cartas]: falha interna.'); }
        }
        $responsibleOrder = ['cartas_expedidas_cadastro' => 0, 'cartas_expedidas_envio' => 1, 'cartas_expedidas_devolucao' => 2, 'cartas_expedidas_vencidas' => 3, 'guias' => 4, 'guias_expedicao' => 5, 'guias_envio' => 6, 'oficios' => 7, 'oficios_envio' => 8, 'oficios_juntada' => 9];
        uksort($responsaveisRegras, static fn (string $a, string $b): int => ($responsibleOrder[$a] ?? 99) <=> ($responsibleOrder[$b] ?? 99));
        uksort($responsaveisProprios, static fn (string $a, string $b): int => ($responsibleOrder[$a] ?? 99) <=> ($responsibleOrder[$b] ?? 99));
        $pendingCartorio['detalhes'] = [];
        if (is_int($overdueDeadlines['expedidas'] ?? null) && is_int($overdueDeadlines['recebidas'] ?? null)) {
            $lateDays = [];
            foreach (['expedidas', 'recebidas'] as $letterType) {
                $count = $overdueDeadlines[$letterType];
                $days = $letterType === 'expedidas' ? $mostOverdueExpedidaDays : $mostOverdueRecebidaDays;
                if ($count === 0) $lateDays[] = 0;
                elseif (is_int($days) && $days >= 0) $lateDays[] = $days;
            }
            if (count($lateDays) === 2) {
                $pendingCartorio['detalhes']['cartas_prazos_vencidos']['atraso_maximo_dias'] = max($lateDays);
            }
        }
        foreach (['envio' => 'cartas_expedidas_envio', 'devolucao' => 'cartas_expedidas_devolucao'] as $stage => $key) {
            $people = [];
            foreach ($estadosExpedidas as $state) {
                if (trim((string) ($state['etapa'] ?? '')) !== $stage) continue;
                $letterId = trim((string) ($state['id'] ?? ''));
                $allocation = null;
                foreach ($letterId !== '' ? ($alocacoesCartasExpedidas[$letterId] ?? []) : [] as $candidate) {
                    $tipo = trim((string) ($candidate['tipo'] ?? ''));
                    if ($stage === 'devolucao'
                        && $tipo === CartorioAlocacaoTipo::RULE
                        && !isset($configuredRuleOwnerIds['cartas_expedidas_devolucao'])) {
                        continue;
                    }
                    $allocation = $candidate;
                    break;
                }
                if (!is_array($allocation)) continue;
                $ownerId = trim((string) ($allocation['usuario_id'] ?? ''));
                $ownerName = trim((string) ($allocation['nome_completo'] ?? ''));
                if ($ownerId === '' || $ownerName === '') continue;
                $people[$ownerId] = [
                    'nome' => $ownerName,
                    'proprio' => trim($userId) !== '' && trim($userId) === $ownerId,
                    'vinculo' => $tipo === CartorioAlocacaoTipo::RULE
                        ? ($stage === 'envio' ? 'regra_envio' : 'regra_devolucao')
                        : 'alocacao_manual',
                ];
            }
            if ($people !== []) {
                $pendingCartorio['detalhes'][$key] = ['responsaveis' => array_values($people)];
            } elseif ($activeLetters === [] && isset($responsaveisRegras[$key], $responsaveisIds[$key])) {
                $people[$responsaveisIds[$key]] = [
                    'nome' => $responsaveisRegras[$key],
                    'proprio' => $responsaveisProprios[$key] ?? false,
                    'vinculo' => $stage === 'envio' ? 'regra_envio' : 'regra_devolucao',
                ];
                $pendingCartorio['detalhes'][$key] = ['responsaveis' => array_values($people)];
            }
        }
        if ($cartasEnvioRuleOwner !== null
            && empty($pendingCartorio['detalhes']['cartas_expedidas_envio']['responsaveis'])) {
            $pendingCartorio['detalhes']['cartas_expedidas_envio'] = [
                'responsaveis' => [$cartasEnvioRuleOwner],
            ];
        }
        if (isset($pendingCartorio['detalhes']['cartas_expedidas_envio']['responsaveis'])) {
            // The overdue row combines outgoing and received letters. Per the
            // Dashboard 2 rule, its owner is the same configured assignment as
            // outgoing-letter dispatch; do not derive an owner from the mixed set.
            $pendingCartorio['detalhes']['cartas_prazos_vencidos']['responsaveis'] =
                $pendingCartorio['detalhes']['cartas_expedidas_envio']['responsaveis'];
        }
        foreach (['guias_expedicao', 'guias_envio'] as $key) {
            if (!isset($responsaveisRegras[$key], $responsaveisIds[$key])) continue;
            $pendingCartorio['detalhes'][$key] = [
                'responsaveis' => [[
                    'nome' => $responsaveisRegras[$key],
                    'proprio' => $responsaveisProprios[$key] ?? false,
                    'vinculo' => 'regra_alocacao',
                ]],
            ];
        }
        foreach (['oficios_envio', 'oficios_juntada'] as $key) {
            if (!isset($responsaveisRegras[$key], $responsaveisIds[$key])) continue;
            $pendingCartorio['detalhes'][$key] = [
                'responsaveis' => [[
                    'nome' => $responsaveisRegras[$key],
                    'proprio' => $responsaveisProprios[$key] ?? false,
                    'vinculo' => 'regra_alocacao',
                ]],
            ];
        }
        if ($includeCartorio && $this->strictDashboard2Metrics) {
            $pendingCartorio['detalhes']['editais_publicacao'] = $this->tempoFilaEditaisPublicacao($pendingCartorioItems['editais_publicacao']);
        }
        $sectorQueues=$includeCartorio?$queues:[];$reportedTotal=$hasQueueErrors?null:$total;$sectorTotal=$includeCartorio?$reportedTotal:null;
        $alerts=$this->letterAlerts($oldest,$oldestLabel,$cartasEmDevolucao,$oldestReturns,$deadlinesSoon,$nearestDeadline,$mostOverdueExpedidaDays);
        $result = ['geral'=>['tarefas_abertas'=>$reportedTotal,'filas'=>$queues,'cartas_cadastradas'=>['expedidas'=>$lettersRegistered['expedidas'],'recebidas'=>$lettersRegistered['recebidas'],'ultimos_30_dias'=>['labels'=>$last30DaysLabels,'expedidas'=>$last30DaysLetters['expedidas'],'recebidas'=>$last30DaysLetters['recebidas']]],'oficios_cadastrados'=>['ano'=>['cartorio'=>$officesRegistered['cartorio'],'gabinete'=>$officesRegistered['gabinete']],'ultimos_30_dias'=>$officeSeries],'cadastros_mensais'=>['labels'=>$registrationLabels,'values'=>$registrations],'conclusoes_semanais'=>$globalCompletions], 'setor'=>['areas'=>$areas,'selecionado'=>$selectedArea,'conectado'=>$includeCartorio,'tarefas_abertas'=>$sectorTotal,'filas'=>$sectorQueues,'responsaveis_regras'=>$responsaveisRegras,'responsaveis_proprios'=>$responsaveisProprios,'prazos_vencidos'=>$overdueDeadlines,'prazos_vencidos_dias'=>['expedidas'=>$mostOverdueExpedidaDays,'recebidas'=>$mostOverdueRecebidaDays],'cadastros_mensais'=>$includeCartorio?['labels'=>$registrationLabels,'values'=>$registrations]:['labels'=>[],'values'=>[]]], 'usuario'=>$completed, 'agenda'=>$calendar,'alertas'=>$alerts,'fila_mais_antiga_em'=>$oldest,'fila_mais_antiga_etapa'=>$oldestLabel,'prazos_proximos_7d'=>$deadlinesSoon,'cartas_recebidas_aguardando_devolucao'=>$cartasEmDevolucao,'atualizado_em'=>date(DATE_ATOM),'fila_parcial'=>$hasQueueErrors,'cartas_expedidas_inconsistencias'=>$expedidasResumo['inconsistencias']??null];
        if ($this->strictDashboard2Metrics) {
            $operationalMetrics = new Dashboard2OperationalMetricsService($this->pdo);
            $result['geral']['fluxo_operacional'] = $operationalMetrics->operationalFlow($includeCartorio, $periodDays);
            $result['geral']['evolucao_fila'] = $operationalMetrics->queueEvolution($periodDays);
            $result['geral']['visao_vara'] = $operationalMetrics->unitActivities($periodDays);
            $pendingAging = $operationalMetrics->pendingAging($includeCartorio, $pendingCartorioItems);
            $result['geral']['envelhecimento_pendencias'] = $pendingAging;
            if ($includeCartorio) {
                foreach (($pendingAging['detalhes'] ?? []) as $key => $detail) {
                    if ($key !== 'editais_publicacao') $pendingCartorio['detalhes'][$key] = array_merge($pendingCartorio['detalhes'][$key] ?? [], $detail);
                }
                $editalOwners = $this->strictEditalPendingOwners($pendingCartorioItems['editais_publicacao'], $userId);
                if ($editalOwners !== []) $pendingCartorio['detalhes']['editais_publicacao']['responsaveis'] = $editalOwners;
            }
            $result['agenda'] = $this->strictAgendaWeek(in_array('AUDIENCIAS', $activeAreas, true));
            $result['agenda']['prontidao'] = $this->strictHearingReadiness(in_array('AUDIENCIAS', $activeAreas, true) && $this->agendaDetailsAuthorized);
            $result['usuario']['dashboard2'] = $this->strictPersonalMetrics($userId, $periodDays);
            $result['geral']['editais_cadastrados'] = ['ultimos_30_dias' => $editalSeries];
            $result['geral']['audiencias_cadastradas'] = ['ultimos_30_dias' => $audienciaSeries];
            $result['geral']['medidas_cejusc_cadastradas'] = [
                'ultimos_30_dias' => $medidaSeries,
                'ultimos_6_meses' => $this->strictMonthlyRegistrationSeries('cejusc_registros'),
            ];
            $result['geral']['guias_expedidas'] = [
                'ultimos_30_dias' => $this->strictGuideExpeditionSeries(),
            ];
            $result['geral']['cartas_cadastradas']['periodo'] = $this->strictPeriodLetters($periodDays);
            $periodSeries = $this->strictPeriodUnitRegistrations($periodDays);
            $result['geral']['oficios_cadastrados']['periodo'] = [
                'labels' => $periodSeries['labels'],
                'cartorio' => $periodSeries['cartorio'],
                'gabinete' => $periodSeries['gabinete'],
                'previous_total' => $periodSeries['cartorio_previous_total'] !== null && $periodSeries['gabinete_previous_total'] !== null
                    ? $periodSeries['cartorio_previous_total'] + $periodSeries['gabinete_previous_total'] : null,
                'totais' => [
                    'cartorio' => $periodSeries['cartorio_total'],
                    'gabinete' => $periodSeries['gabinete_total'],
                ],
            ];
            foreach ([
                'editais_cadastrados' => 'editais',
                'audiencias_cadastradas' => 'audiencias',
                'medidas_cejusc_cadastradas' => 'medidas',
            ] as $card => $source) {
                $result['geral'][$card]['periodo'] = [
                    'labels' => $periodSeries['labels'],
                    'values' => $periodSeries[$source],
                    'total' => $periodSeries[$source . '_total'],
                    'previous_total' => $periodSeries[$source . '_previous_total'],
                ];
            }
            $guidePeriod = $this->strictGuideExpeditionSeries($periodDays);
            $guidePrevious = $this->strictGuideExpeditionSeries($periodDays, null, $periodDays);
            $guidePeriod['previous_total'] = $guidePrevious['complete'] === true ? $guidePrevious['total'] : null;
            $guidePeriod['previous_complete'] = $guidePrevious['complete'] === true;
            $result['geral']['guias_expedidas']['periodo'] = $guidePeriod;
            $result['periodo_dias'] = $periodDays;
            $overdueLetters = $overdueDeadlines['expedidas'] !== null && $overdueDeadlines['recebidas'] !== null
                ? $overdueDeadlines['expedidas'] + $overdueDeadlines['recebidas']
                : null;
            $outgoingDeadlineSource = $this->strictDashboard2Metrics
                ? (($trustedOutgoingDeadlines['disponivel'] ?? false) === true ? $trustedOutgoingDeadlines : [])
                : ($expedidasResumo ?? []);
            $todayOutgoing = $outgoingDeadlineSource['vence_hoje'] ?? null;
            $next48HoursOutgoing = $outgoingDeadlineSource['proximas_48_horas'] ?? null;
            $restOfWeekOutgoing = $outgoingDeadlineSource['apos_48_horas_ate_7_dias'] ?? null;
            $todayLetters = is_int($todayOutgoing) && is_int($receivedUpcomingBuckets['vence_hoje'] ?? null)
                ? $todayOutgoing + $receivedUpcomingBuckets['vence_hoje']
                : null;
            $next48HoursLetters = is_int($next48HoursOutgoing) && is_int($receivedUpcomingBuckets['proximas_48_horas'] ?? null)
                ? $next48HoursOutgoing + $receivedUpcomingBuckets['proximas_48_horas']
                : null;
            $restOfWeekLetters = is_int($restOfWeekOutgoing) && is_int($receivedUpcomingBuckets['apos_48_horas_ate_7_dias'] ?? null)
                ? $restOfWeekOutgoing + $receivedUpcomingBuckets['apos_48_horas_ate_7_dias']
                : null;
            $monitoredTotal = $overdueLetters !== null && $todayLetters !== null && $next48HoursLetters !== null && $restOfWeekLetters !== null
                ? $overdueLetters + $todayLetters + $next48HoursLetters + $restOfWeekLetters
                : null;
            $result['geral']['radar_prazos_cartas'] = [
                'disponivel' => $monitoredTotal !== null && is_int($deadlinesSoon),
                'escopo' => 'cartas_expedidas_e_recebidas',
                'vencidos' => $overdueLetters,
                'vence_hoje' => $todayLetters,
                'proximas_48_horas' => $next48HoursLetters,
                'apos_48_horas_ate_7_dias' => $restOfWeekLetters,
                'proximos_7_dias' => is_int($deadlinesSoon) ? $deadlinesSoon : null,
                'total_monitorado' => $monitoredTotal,
            ];
            $editalDeadlines = $this->strictDashboard2Metrics
                ? (new Dashboard2OperationalMetricsService($this->pdo))->editalDeadlineBuckets($includeCartorio)
                : ['disponivel'=>false];
            if (($result['geral']['radar_prazos_cartas']['disponivel'] ?? false) === true
                && ($editalDeadlines['disponivel'] ?? false) === true) {
                $unitCounts = [
                    'vencidos' => $overdueLetters + $editalDeadlines['vencidos'],
                    'vence_hoje' => $todayLetters + $editalDeadlines['vence_hoje'],
                    'proximos_2_dias' => $next48HoursLetters + $editalDeadlines['proximos_2_dias'],
                    'dias_3_a_7' => $restOfWeekLetters + $editalDeadlines['dias_3_a_7'],
                ];
                $unitUpcoming = $unitCounts['vence_hoje'] + $unitCounts['proximos_2_dias'] + $unitCounts['dias_3_a_7'];
                $result['geral']['radar_prazos_unidade'] = [
                    'disponivel'=>true,
                    'escopo'=>'cartas_e_editais',
                    'granularidade'=>'dia_calendario',
                    ...$unitCounts,
                    'proximos_7_dias'=>$unitUpcoming,
                    'total_monitorado'=>$unitCounts['vencidos'] + $unitUpcoming,
                ];
            } else {
                $result['geral']['radar_prazos_unidade'] = [
                    'disponivel'=>false, 'escopo'=>'cartas_e_editais', 'granularidade'=>'dia_calendario',
                    'vencidos'=>null, 'vence_hoje'=>null, 'proximos_2_dias'=>null, 'dias_3_a_7'=>null,
                    'proximos_7_dias'=>null, 'total_monitorado'=>null,
                ];
            }
            if (is_int($overdueLetters) && $overdueLetters >= 0
                && ($result['geral']['radar_prazos_cartas']['disponivel'] ?? false) !== true) {
                // As vencidas podem ter cobertura comprovada mesmo que os buckets
                // futuros não tenham uma fonte íntegra. Mantém-se o radar geral
                // parcial e identifica explicitamente essa cobertura independente.
                $result['geral']['radar_prazos_cartas']['vencidos_disponivel'] = true;
                $result['geral']['radar_prazos_cartas']['cobertura_vencidos'] = 'completa';
            }
            // Quando recebidas não têm fonte íntegra, uma série separada permite
            // apresentar somente expedidas, sem atribuir zero às recebidas.
            $outgoingBuckets = [];
            foreach (['vencidos', 'vence_hoje', 'proximas_48_horas', 'apos_48_horas_ate_7_dias', 'proximos'] as $key) {
                $value = $this->strictDashboard2Metrics
                    ? ($trustedOutgoingDeadlines[
                        $key === 'proximos' ? 'proximos_7_dias' : $key
                    ] ?? null)
                    : ($expedidasResumo[$key] ?? null);
                $outgoingBuckets[$key] = is_int($value) && $value >= 0 ? $value : null;
            }
            $outgoingComplete = $includeCartorio && $registrationTimezoneAligned
                && (!$this->strictDashboard2Metrics || ($trustedOutgoingDeadlines['disponivel'] ?? false) === true)
                && !in_array(null, $outgoingBuckets, true)
                && $outgoingBuckets['proximos'] === $outgoingBuckets['vence_hoje'] + $outgoingBuckets['proximas_48_horas'] + $outgoingBuckets['apos_48_horas_ate_7_dias'];
            $result['geral']['radar_prazos_cartas_expedidas'] = [
                'disponivel' => $outgoingComplete,
                'escopo' => 'cartas_expedidas',
                'vencidos' => $outgoingComplete ? $outgoingBuckets['vencidos'] : null,
                'vence_hoje' => $outgoingComplete ? $outgoingBuckets['vence_hoje'] : null,
                'proximas_48_horas' => $outgoingComplete ? $outgoingBuckets['proximas_48_horas'] : null,
                'apos_48_horas_ate_7_dias' => $outgoingComplete ? $outgoingBuckets['apos_48_horas_ate_7_dias'] : null,
                'proximos_7_dias' => $outgoingComplete ? $outgoingBuckets['proximos'] : null,
                'total_monitorado' => $outgoingComplete ? $outgoingBuckets['vencidos'] + $outgoingBuckets['proximos'] : null,
            ];
            $result['pendencias_cartorio'] = $pendingCartorio;
        }
        return $result;
    }

    /**
     * Guides are counted from the central task movement log. Earlier days and
     * the partial coverage-start day remain null; no timestamp is backfilled.
     *
     * @return array{labels:list<string>, values:list<?int>, total:?int, coverage_started_at:?string, complete:bool}
     */
    private function strictGuideExpeditionSeries(int $periodDays = 30, ?string $userId = null, int $windowOffsetDays = 0): array
    {
        return $this->strictRecordedEventSeries('guias_expedidas', $periodDays, $userId, $windowOffsetDays);
    }

    private static function strictUtcTimestamp($value): ?DateTimeImmutable
    {
        if (!is_string($value) || !preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})(?:\.(\d{1,6}))?$/D', $value, $parts)) return null;
        $normalized = $parts[1] . '.' . str_pad($parts[2] ?? '', 6, '0');
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $normalized, new DateTimeZone('UTC'));
        return $date && $date->format('Y-m-d H:i:s.u') === $normalized ? $date : null;
    }

    private static function clocksCompatible(DateTimeImmutable $databaseNow, DateTimeImmutable $phpNow, DateTimeZone $timezone): bool
    {
        return abs((float) $databaseNow->format('U.u') - (float) $phpNow->format('U.u')) <= 60.0
            && $databaseNow->setTimezone($timezone)->format('Y-m-d') === $phpNow->setTimezone($timezone)->format('Y-m-d');
    }

    /** Séries prospectivas; fontes fechadas para o SQL e sem backfill de datas mutáveis. */
    private function strictRecordedEventSeries(string $metric, int $periodDays, ?string $userId, int $windowOffsetDays = 0): array
    {
        $sources = [
            ...$this->strictOperationalEventDefinitions(),
            'consultas_realizadas' => [
                'table' => 'dashboard2_consultas_eventos', 'coverage' => 'consultas_realizadas',
                'conditions' => ["(evento_origem IS NULL OR evento_origem IN ('visualizacao_ficha', 'busca_listagem'))"], 'bindings' => [], 'description' => 'histórico de consultas e buscas concluídas',
            ],
        ];
        if (!isset($sources[$metric])) throw new InvalidArgumentException('Métrica desconhecida.');
        $source = $sources[$metric];
        $table = $source['table'];
        $timezone = new DateTimeZone('America/Bahia');
        $today = new DateTimeImmutable('today', $timezone);
        $anchorDay = $today->modify('-' . max(0, $windowOffsetDays) . ' days');
        $dates = [];
        $labels = [];
        for ($index = $periodDays - 1; $index >= 0; $index--) {
            $day = $anchorDay->modify('-' . $index . ' days');
            $dates[] = $day->format('Y-m-d');
            $labels[] = $day->format('d/m');
        }
        $unavailable = [
            'labels' => $labels,
            'values' => array_fill(0, $periodDays, null),
            'total' => null,
            'coverage_started_at' => null,
            'complete' => false,
        ];

        try {
            if (!$this->tableExists($table) || !$this->tableExists('dashboard2_metric_coverage')) {
                return $this->minimumIdentifiedEventSeries($metric, $periodDays, $userId, $unavailable, $windowOffsetDays);
            }
            $coverageQuery = $this->pdo->prepare(
                'SELECT coverage_started_at_utc FROM dashboard2_metric_coverage WHERE metric_key = :metric LIMIT 1'
            );
            $coverageQuery->execute([':metric' => $source['coverage']]);
            $coverageUtcRaw = $coverageQuery->fetchColumn();
            if (!is_string($coverageUtcRaw) || trim($coverageUtcRaw) === '') {
                return $this->minimumIdentifiedEventSeries($metric, $periodDays, $userId, $unavailable, $windowOffsetDays);
            }

            $coverageUtc = self::strictUtcTimestamp($coverageUtcRaw);
            $databaseNow = self::strictUtcTimestamp($this->pdo->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn());
            // O período usa o relógio PHP; diferenças de até 60 s acomodam
            // latência e pequenos desvios, sem admitir dias incorretos.
            if ($coverageUtc === null || $databaseNow === null || $coverageUtc > $databaseNow
                || !self::clocksCompatible($databaseNow, new DateTimeImmutable('now', new DateTimeZone('UTC')), $timezone)
                || $databaseNow->setTimezone($timezone)->format('Y-m-d') !== $today->format('Y-m-d')) {
                return $this->minimumIdentifiedEventSeries($metric, $periodDays, $userId, $unavailable, $windowOffsetDays);
            }
            $coverageLocal = $coverageUtc->setTimezone($timezone);
            $fromLocal = new DateTimeImmutable($dates[0] . ' 00:00:00', $timezone);
            $untilLocal = $anchorDay->modify('+1 day');
            $fromUtc = $coverageUtc > $fromLocal ? $coverageUtc : $fromLocal;
            $offset = $coverageLocal->format('P');
            $actorFilter = $userId === null ? '' : ' AND usuario_id = :user_id';
            $sourceFilter = $source['conditions'] === [] ? '' : ' AND ' . implode(' AND ', $source['conditions']);
            $statement = $this->pdo->prepare(
                "SELECT DATE(CONVERT_TZ(ocorrido_em_utc, '+00:00', :offset)) dia, COUNT(*) total, MAX(ocorrido_em_utc) ultimo "
                . "FROM `{$table}` WHERE ocorrido_em_utc >= :from_utc AND ocorrido_em_utc < :until_utc "
                . $actorFilter . $sourceFilter . ' '
                . "GROUP BY DATE(CONVERT_TZ(ocorrido_em_utc, '+00:00', :offset_group))"
            );
            $bindings = [
                ':offset' => $offset,
                ':from_utc' => $fromUtc->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'),
                ':until_utc' => $untilLocal->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'),
                ':offset_group' => $offset,
            ];
            foreach ($source['bindings'] as $key => $value) $bindings[$key] = $value;
            if ($userId !== null) $bindings[':user_id'] = $userId;
            $statement->execute($bindings);
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
            // Um evento pode ser confirmado enquanto a consulta está em curso.
            $afterQuery = self::strictUtcTimestamp($this->pdo->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn());
            if ($afterQuery === null || $afterQuery < $databaseNow
                || !self::clocksCompatible($afterQuery, new DateTimeImmutable('now', new DateTimeZone('UTC')), $timezone)
                || $afterQuery->setTimezone($timezone)->format('Y-m-d') !== $today->format('Y-m-d')) return $unavailable;

            $values = [];
            foreach ($dates as $date) {
                $dayStart = new DateTimeImmutable($date . ' 00:00:00', $timezone);
                // Não apresente um dia iniciado no meio da cobertura como completo.
                $values[] = $coverageLocal > $dayStart ? null : 0;
            }
            $seen = [];
            foreach ($rows as $row) {
                $day = (string) ($row['dia'] ?? '');
                $index = array_search($day, $dates, true);
                $count = $row['total'] ?? null;
                $latestEvent = self::strictUtcTimestamp($row['ultimo'] ?? null);
                if ($index === false || isset($seen[$day])
                    || !(is_int($count) || (is_string($count) && ctype_digit($count))) || (int) $count < 0
                    || $latestEvent === null || $latestEvent > $afterQuery) {
                    throw new RuntimeException('Série de eventos operacionais inválida.');
                }
                $seen[$day] = true;
                $values[$index] = (int) $count;
            }

            $coveredValues = array_values(array_filter($values, static fn (?int $value): bool => $value !== null));
            // Falhas no fallback de gravação impedem comprovar zeros de consulta.
            $complete = $metric !== 'consultas_realizadas' && $coverageLocal <= $fromLocal;
            return [
                'labels' => $labels,
                'values' => $values,
                'total' => array_sum($coveredValues),
                'coverage_started_at' => $coverageLocal->format(DateTimeInterface::ATOM),
                'complete' => $complete,
            ];
        } catch (Throwable $e) {
            error_log('dashboard resumo [' . $source['description'] . ']: falha interna.');
            return $this->minimumIdentifiedEventSeries($metric, $periodDays, $userId, $unavailable, $windowOffsetDays);
        }
    }

    /**
     * Retorna somente eventos observados quando falta um marco de cobertura
     * confiável. Dias desconhecidos ficam nulos: a série é um mínimo identificado,
     * não pode sustentar comparação entre usuários nem provar ausência de atividade.
     *
     * @param array{labels:list<string>,values:list<?int>,total:?int,coverage_started_at:?string,complete:bool} $unavailable
     * @return array<string, mixed>
     */
    private function minimumIdentifiedEventSeries(string $metric, int $periodDays, ?string $userId, array $unavailable, int $windowOffsetDays = 0): array
    {
        $sources = [
            ...$this->strictOperationalEventDefinitions(),
            'consultas_realizadas' => [
                'table' => 'dashboard2_consultas_eventos',
                'conditions' => ["(evento_origem IS NULL OR evento_origem IN ('visualizacao_ficha', 'busca_listagem'))"],
                'bindings' => [],
            ],
        ];
        $source = $sources[$metric] ?? null;
        if (!is_array($source) || !is_string($source['table'] ?? null) || !$this->tableExists($source['table'])) return $unavailable;

        $timezone = new DateTimeZone('America/Bahia');
        $utc = new DateTimeZone('UTC');
        $today = new DateTimeImmutable('today', $timezone);
        $anchorDay = $today->modify('-' . max(0, $windowOffsetDays) . ' days');
        $dates = [];
        foreach ($unavailable['labels'] as $index => $_label) {
            $dates[] = $anchorDay->modify('-' . (count($unavailable['labels']) - 1 - $index) . ' days')->format('Y-m-d');
        }
        $fromLocal = new DateTimeImmutable($dates[0] . ' 00:00:00', $timezone);
        $untilLocal = $anchorDay->modify('+1 day');
        $actorFilter = $userId === null ? '' : ' AND usuario_id = :user_id';
        $sourceFilter = ($source['conditions'] ?? []) === [] ? '' : ' AND ' . implode(' AND ', $source['conditions']);
        $table = $source['table'];
        try {
            $before = self::strictUtcTimestamp($this->pdo->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn());
            if ($before === null || !self::clocksCompatible($before, new DateTimeImmutable('now', $utc), $timezone)
                || $before->setTimezone($timezone)->format('Y-m-d') !== $today->format('Y-m-d')) return $unavailable;
            $statement = $this->pdo->prepare(
                "SELECT DATE(CONVERT_TZ(ocorrido_em_utc, '+00:00', :offset)) dia, COUNT(*) total, MAX(ocorrido_em_utc) ultimo "
                . "FROM `{$table}` WHERE ocorrido_em_utc >= :from_utc AND ocorrido_em_utc < :until_utc"
                . $actorFilter . $sourceFilter . ' '
                . "GROUP BY DATE(CONVERT_TZ(ocorrido_em_utc, '+00:00', :offset_group))"
            );
            $bindings = [
                ':offset' => $today->format('P'),
                ':offset_group' => $today->format('P'),
                ':from_utc' => $fromLocal->setTimezone($utc)->format('Y-m-d H:i:s.u'),
                ':until_utc' => $untilLocal->setTimezone($utc)->format('Y-m-d H:i:s.u'),
            ];
            foreach (($source['bindings'] ?? []) as $key => $value) $bindings[$key] = $value;
            if ($userId !== null) $bindings[':user_id'] = $userId;
            $statement->execute($bindings);
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
            $after = self::strictUtcTimestamp($this->pdo->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn());
            if ($after === null || $after < $before || !self::clocksCompatible($after, new DateTimeImmutable('now', $utc), $timezone)
                || $after->setTimezone($timezone)->format('Y-m-d') !== $today->format('Y-m-d')) return $unavailable;

            $values = array_fill(0, $periodDays, null);
            $seen = [];
            foreach ($rows as $row) {
                $day = (string) ($row['dia'] ?? '');
                $index = array_search($day, $dates, true);
                $count = $row['total'] ?? null;
                $latest = self::strictUtcTimestamp($row['ultimo'] ?? null);
                if ($index === false || isset($seen[$day])
                    || !(is_int($count) || (is_string($count) && ctype_digit($count))) || (int) $count <= 0
                    || $latest === null || $latest > $after) return $unavailable;
                $seen[$day] = true;
                $values[$index] = (int) $count;
            }
            if ($seen === []) return $unavailable;
            return [
                'labels' => $unavailable['labels'],
                'values' => $values,
                'total' => array_sum(array_filter($values, static fn (?int $value): bool => $value !== null)),
                'coverage_started_at' => null,
                'complete' => false,
                'identified_partial' => true,
                'coverage_note' => 'Somente eventos observados; dias sem cobertura comprovada permanecem indisponíveis.',
            ];
        } catch (Throwable $e) {
            error_log('dashboard resumo [eventos identificados parcialmente]: falha interna.');
            return $unavailable;
        }
    }

    /** The same source definitions feed personal series and peer comparisons. */
    private function strictOperationalEventDefinitions(): array
    {
        $common = ['table' => 'tarefa_movimentacoes', 'coverage' => 'tarefa_movimentacoes'];
        return [
            'cartas_expedidas' => $common + [
                'conditions' => ['entidade_tipo = :entity_type', 'evento = :event_type', 'etapa = :stage'],
                'bindings' => [':entity_type' => 'carta_expedida', ':event_type' => 'created', ':stage' => 'cadastro'],
                'peer_conditions' => "entidade_tipo = :entity_type AND evento = :event_type AND etapa = :stage",
                'description' => 'cadastro de cartas expedidas',
            ],
            'oficios_expedidos' => $common + [
                'conditions' => ["evento = :event_type AND etapa = :stage AND entidade_tipo IN ('oficio_cartorio', 'oficio_gabinete')"],
                'bindings' => [':event_type' => 'created', ':stage' => 'cadastro'],
                'peer_conditions' => "evento = :event_type AND etapa = :stage AND entidade_tipo IN ('oficio_cartorio', 'oficio_gabinete')",
                'description' => 'cadastro de ofícios',
            ],
            'editais_expedidos' => $common + [
                'conditions' => ['entidade_tipo = :entity_type', 'evento = :event_type', 'etapa = :stage'],
                'bindings' => [':entity_type' => 'edital', ':event_type' => 'created', ':stage' => 'cadastro'],
                'peer_conditions' => "entidade_tipo = :entity_type AND evento = :event_type AND etapa = :stage",
                'description' => 'cadastro de editais',
            ],
            'guias_expedidas' => $common + [
                'conditions' => ['entidade_tipo = :entity_type', 'evento = :event_type', 'etapa = :stage'],
                'bindings' => [':entity_type' => 'guia', ':event_type' => 'stage_completed', ':stage' => 'expedicao_guia'],
                'peer_conditions' => 'entidade_tipo = :entity_type AND evento = :event_type AND etapa = :stage',
                'description' => 'histórico de expedição de guias',
            ],
        ];
    }

    /** Global party records only become attributable after an authenticated insert is recorded. */
    private function strictUserPeopleSeries(string $userId, int $periodDays): array
    {
        $timezone = new DateTimeZone('America/Bahia');
        $today = new DateTimeImmutable('today', $timezone);
        $dates = [];
        $labels = [];
        for ($index = $periodDays - 1; $index >= 0; $index--) {
            $day = $today->modify('-' . $index . ' days');
            $dates[] = $day->format('Y-m-d');
            $labels[] = $day->format('d/m');
        }
        $unavailable = [
            'labels' => $labels,
            'values' => array_fill(0, $periodDays, null),
            'total' => null,
            'coverage_started_at' => null,
            'complete' => false,
        ];
        if ($userId === '' || !$this->databaseTimezoneAligned()) return $unavailable;

        try {
            if (!$this->tableExists('partes') || !$this->tableExists('dashboard2_metric_coverage')) return $unavailable;
            $coverageQuery = $this->pdo->prepare(
                'SELECT coverage_started_at_utc FROM dashboard2_metric_coverage WHERE metric_key = :metric LIMIT 1'
            );
            $coverageQuery->execute([':metric' => 'pessoas_cadastradas']);
            $coverageRaw = $coverageQuery->fetchColumn();
            if (!is_string($coverageRaw) || trim($coverageRaw) === '') return $unavailable;

            $coverageUtc = self::strictUtcTimestamp($coverageRaw);
            $databaseNow = self::strictUtcTimestamp($this->pdo->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn());
            if ($coverageUtc === null || $databaseNow === null || $coverageUtc > $databaseNow
                || !self::clocksCompatible($databaseNow, new DateTimeImmutable('now', new DateTimeZone('UTC')), $timezone)
                || $databaseNow->setTimezone($timezone)->format('Y-m-d') !== $today->format('Y-m-d')) return $unavailable;
            $coverageLocal = $coverageUtc->setTimezone($timezone);
            $coverageDate = $coverageLocal->format('Y-m-d');
            $complete = $this->strictPeopleWindowIsComplete($coverageLocal, $periodDays, [$userId]);
            $until = $today->modify('+1 day')->format('Y-m-d 00:00:00');
            $statement = $this->pdo->prepare(
                'SELECT DATE(created_at) dia, COUNT(*) total, MAX(created_at > NOW(6)) futuro FROM partes '
                . 'WHERE criado_por = :user_id AND created_at >= :from_date AND created_at > :coverage_at AND created_at < :until '
                . 'GROUP BY DATE(created_at)'
            );
            $statement->execute([
                ':user_id' => $userId,
                ':from_date' => $dates[0] . ' 00:00:00',
                // created_at pode ter apenas segundos. A igualdade com o marco
                // não prova se o registro precede ou sucede a instrumentação.
                ':coverage_at' => $coverageLocal->format('Y-m-d H:i:s.u'),
                ':until' => $until,
            ]);

            // Só tratamos dias sem linha como zero quando a janela inteira está
            // coberta e todas as linhas relevantes têm autor e data verificáveis.
            // Antes disso, os valores continuam sendo apenas o mínimo identificado.
            $values = array_fill(0, $periodDays, $complete ? 0 : null);
            $seen = [];
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $day = (string) ($row['dia'] ?? '');
                $index = array_search($day, $dates, true);
                $count = $row['total'] ?? null;
                if ($index === false || $day < $coverageDate || isset($seen[$day])
                    || !(is_int($count) || (is_string($count) && ctype_digit($count))) || (int) $count <= 0
                    || (int) ($row['futuro'] ?? 1) !== 0) {
                    throw new RuntimeException('Série de pessoas cadastradas inconsistente.');
                }
                $seen[$day] = true;
                $values[$index] = (int) $count;
            }

            $coveredValues = array_values(array_filter($values, static fn (?int $value): bool => $value !== null));
            if ($coveredValues === []) return $unavailable;
            return [
                'labels' => $labels,
                'values' => $values,
                'total' => array_sum($coveredValues),
                'coverage_started_at' => $coverageLocal->format(DateTimeInterface::ATOM),
                'complete' => $complete,
                ...($complete ? [] : ['identified_partial' => true]),
            ];
        } catch (Throwable $e) {
            error_log('dashboard resumo [histórico de cadastro de pessoas]: falha interna.');
            return $unavailable;
        }
    }

    /** @return array{labels:list<string>, expedidas:list<?int>, recebidas:list<?int>} */
    private function strictPeriodLetters(int $periodDays): array
    {
        $outgoing = $this->strictDailyTableSeries('cartas_expedidas', $periodDays);
        $incoming = $this->strictDailyTableSeries('cartas_recebidas', $periodDays);
        $outgoingPrevious = $this->strictDailyTableSeries('cartas_expedidas', $periodDays, $periodDays);
        $incomingPrevious = $this->strictDailyTableSeries('cartas_recebidas', $periodDays, $periodDays);
        return [
            'labels' => $outgoing['labels'],
            'expedidas' => $outgoing['values'],
            'recebidas' => $incoming['values'],
            'previous_total' => $outgoingPrevious['total'] !== null && $incomingPrevious['total'] !== null
                ? $outgoingPrevious['total'] + $incomingPrevious['total'] : null,
        ];
    }

    /** User-authored registration counts; no inferred unit-average denominator. */
    private function strictPersonalMetrics(string $userId, int $periodDays): array
    {
        $labels = $this->strictDailyTableSeries('cartas_expedidas', $periodDays)['labels'];
        $unavailable = ['labels' => $labels, 'values' => array_fill(0, $periodDays, null), 'total' => null];
        $letters = $userId === '' ? $unavailable : $this->strictRecordedEventSeries('cartas_expedidas', $periodDays, $userId);
        $offices = $userId === '' ? $unavailable : $this->strictRecordedEventSeries('oficios_expedidos', $periodDays, $userId);
        $edicts = $userId === '' ? $unavailable : $this->strictRecordedEventSeries('editais_expedidos', $periodDays, $userId);
        $protection = $this->strictUserDailyTableSeries('cejusc_registros', $userId, $periodDays);
        $hearings = $this->strictUserDailyTableSeries('sala_audiencias_pauta', $userId, $periodDays);
        if ($userId === '') {
            $letters = $offices = $edicts = $protection = $hearings = $unavailable;
        }

        $metrics = [
            'cartas_expedidas' => $letters,
            'oficios_expedidos' => $offices,
            'editais_expedidos' => $edicts,
            'medidas_cejusc_cadastradas' => $protection,
            'guias_expedidas' => $userId === '' ? $unavailable : $this->strictGuideExpeditionSeries($periodDays, $userId),
            'pessoas_cadastradas' => $userId === '' ? $unavailable : $this->strictUserPeopleSeries($userId, $periodDays),
            'audiencias_cadastradas' => $hearings,
            'consultas_realizadas' => $userId === '' ? $unavailable : $this->strictRecordedEventSeries('consultas_realizadas', $periodDays, $userId),
        ];
        return [
            'periodo_dias' => $periodDays,
            'metricas' => $metrics,
            'comparativo_unidade' => $this->strictWorkComparisons($userId, $periodDays, $metrics),
        ];
    }

    /**
     * Percentage against the mean of at least three other active users with
     * compatible institution, sector, role and source coverage. Verified zero
     * activity is included in the mean; only the percentage leaves this service.
     * Partial sources and zero peer means are intentionally suppressed.
     *
     * @param array<string, array<string, mixed>> $personalMetrics
     * @return array<string, array{disponivel:bool, percentual?:int}>
     */
    private function strictWorkComparisons(string $userId, int $periodDays, array $personalMetrics): array
    {
        $keys = [
            'cartas_expedidas', 'oficios_expedidos', 'editais_expedidos',
            'medidas_cejusc_cadastradas', 'guias_expedidas', 'pessoas_cadastradas',
            'audiencias_cadastradas', 'consultas_realizadas',
        ];
        $unavailable = array_fill_keys($keys, ['disponivel' => false]);
        if ($userId === '' || !$this->strictDashboard2Metrics) return $unavailable;
        $peers = $this->strictComparisonPeers($userId);
        // A unidade decidiu não expor comparações com menos de três colegas
        // elegíveis; evita inferência individual a partir de grupos pequenos.
        if ($peers === null || count($peers) < 3) return $unavailable;

        $out = $unavailable;
        foreach ($keys as $key) {
            $own = $personalMetrics[$key] ?? null;
            if (!is_array($own) || !is_int($own['total'] ?? null) || $own['total'] < 0) continue;
            if (in_array($key, ['cartas_expedidas', 'oficios_expedidos', 'editais_expedidos', 'guias_expedidas', 'pessoas_cadastradas', 'consultas_realizadas'], true)
                && ($own['complete'] ?? false) !== true) continue;

            $peerTotals = $this->strictPeerMetricTotals($key, $periodDays, $peers, $userId);
            if ($peerTotals === null || count($peerTotals) !== count($peers)) continue;
            $participants = array_values(array_filter(
                $peerTotals,
                static fn ($total): bool => is_int($total) && $total >= 0
            ));
            // Inclui zero apenas quando a cobertura completa comprova ausência
            // de atividade; o tamanho do grupo nunca é devolvido ao cliente.
            if (count($participants) < 3) continue;
            $mean = array_sum($participants) / count($participants);
            if (!is_finite($mean) || $mean <= 0) continue;
            $percentage = (int) round((($own['total'] - $mean) / $mean) * 100, 0, PHP_ROUND_HALF_UP);
            $out[$key] = ['disponivel' => true, 'percentual' => $percentage];
        }
        return $out;
    }

    /** @return list<string>|null */
    private function strictComparisonPeers(string $userId): ?array
    {
        if (!$this->tableExists('usuarios') || !$this->tableExists('usuario_perfil')
            || !$this->tableExists('usuario_setor') || !$this->tableExists('setores')) return null;
        try {
            $query = $this->pdo->query(
                'SELECT u.id_usuario, u.instituicao, up.perfil, us.setor FROM usuarios u '
                . 'JOIN usuario_perfil up ON up.usuario = u.id_usuario '
                . 'JOIN usuario_setor us ON us.usuario = u.id_usuario '
                . 'JOIN setores s ON s.id_setor = us.setor AND COALESCE(s.ativo, 1) = 1 '
                . 'WHERE COALESCE(u.cadastro_ativo, 1) = 1 AND TRIM(COALESCE(up.perfil, \'\')) <> \'\''
            );
            $profilesByUser = [];
            $sectorsByUser = [];
            $institutionsByUser = [];
            while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
                $id = trim((string) ($row['id_usuario'] ?? ''));
                $profile = strtoupper(trim((string) ($row['perfil'] ?? '')));
                $sector = trim((string) ($row['setor'] ?? ''));
                $institution = trim((string) ($row['instituicao'] ?? ''));
                if ($id !== '' && $profile !== '' && $sector !== '' && $institution !== '') {
                    $profilesByUser[$id][$profile] = true;
                    $sectorsByUser[$id][$sector] = true;
                    $institutionsByUser[$id] = mb_strtolower($institution, 'UTF-8');
                }
            }
            $ownProfiles = array_keys($profilesByUser[$userId] ?? []);
            $ownSectors = array_keys($sectorsByUser[$userId] ?? []);
            $ownInstitution = $institutionsByUser[$userId] ?? '';
            if ($ownProfiles === [] || $ownSectors === [] || $ownInstitution === '') return null;
            sort($ownProfiles, SORT_STRING);
            sort($ownSectors, SORT_STRING);
            $peers = [];
            foreach ($profilesByUser as $id => $profileSet) {
                if (strcasecmp($id, $userId) === 0) continue;
                $candidate = array_keys($profileSet);
                $candidateSectors = array_keys($sectorsByUser[$id] ?? []);
                sort($candidate, SORT_STRING);
                sort($candidateSectors, SORT_STRING);
                if (array_intersect($candidate, $ownProfiles) !== [] && array_intersect($candidateSectors, $ownSectors) !== []
                    && ($institutionsByUser[$id] ?? '') === $ownInstitution) $peers[] = $id;
            }
            return $peers;
        } catch (Throwable $e) {
            error_log('dashboard resumo [comparativo de produtividade]: falha interna.');
            return null;
        }
    }

    /** @param list<string> $peerIds @return list<int>|null */
    private function strictPeerMetricTotals(string $metric, int $periodDays, array $peerIds, string $userId): ?array
    {
        if (in_array($metric, ['cartas_expedidas', 'oficios_expedidos', 'editais_expedidos', 'guias_expedidas'], true)) {
            return $this->strictPeerTaskEventTotals($metric, $periodDays, $peerIds);
        }
        if ($metric === 'pessoas_cadastradas') return $this->strictPeerPeopleTotals($periodDays, $peerIds, $userId);
        // Não compara consultas enquanto a série ainda não comprova cobertura.
        if ($metric === 'consultas_realizadas') return null;
        $tables = match ($metric) {
            'medidas_cejusc_cadastradas' => ['cejusc_registros'],
            'audiencias_cadastradas' => ['sala_audiencias_pauta'],
            default => [],
        };
        if ($tables === []) return null;
        $totals = array_fill_keys($peerIds, 0);
        foreach ($tables as $table) {
            $counts = $this->strictPeerCreatedRecordTotals($table, $periodDays, $peerIds, $userId);
            if ($counts === null) return null;
            foreach ($counts as $id => $count) $totals[$id] += $count;
        }
        return array_values($totals);
    }

    /** @param list<string> $peerIds @return list<int>|null */
    private function strictPeerTaskEventTotals(string $metric, int $periodDays, array $peerIds): ?array
    {
        $source = $this->strictOperationalEventDefinitions()[$metric] ?? null;
        if ($source === null || $peerIds === [] || !$this->tableExists('tarefa_movimentacoes') || !$this->tableExists('dashboard2_metric_coverage')) return null;
        $timezone = new DateTimeZone('America/Bahia');
        $today = new DateTimeImmutable('today', $timezone);
        $fromLocal = $today->modify('-' . ($periodDays - 1) . ' days');
        try {
            $coverage = $this->pdo->prepare('SELECT coverage_started_at_utc FROM dashboard2_metric_coverage WHERE metric_key = :metric LIMIT 1');
            $coverage->execute([':metric' => 'tarefa_movimentacoes']);
            $coverageUtc = self::strictUtcTimestamp($coverage->fetchColumn());
            $databaseNow = self::strictUtcTimestamp($this->pdo->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn());
            $utc = new DateTimeZone('UTC');
            if ($coverageUtc === null || $databaseNow === null || $coverageUtc->setTimezone($timezone) > $fromLocal
                || !self::clocksCompatible($databaseNow, new DateTimeImmutable('now', $utc), $timezone)) return null;
            $peerBindings = [];
            $marks = [];
            foreach ($peerIds as $index => $peerId) {
                $key = ':peer_' . $index;
                $marks[] = $key;
                $peerBindings[$key] = $peerId;
            }
            $marks = implode(',', $marks);
            $statement = $this->pdo->prepare(
                "SELECT usuario_id, COUNT(*) total, MAX(ocorrido_em_utc) ultimo FROM tarefa_movimentacoes "
                . "WHERE usuario_id IN ({$marks}) AND ocorrido_em_utc >= :from_utc AND ocorrido_em_utc < :until_utc "
                . "AND {$source['peer_conditions']} GROUP BY usuario_id"
            );
            $statement->execute($peerBindings + $source['bindings'] + [
                ':from_utc' => $fromLocal->setTimezone($utc)->format('Y-m-d H:i:s.u'),
                ':until_utc' => $today->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s.u'),
            ]);
            $totals = array_fill_keys($peerIds, 0);
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $id = (string) ($row['usuario_id'] ?? '');
                $count = $row['total'] ?? null;
                $lastEvent = self::strictUtcTimestamp($row['ultimo'] ?? null);
                if (!array_key_exists($id, $totals) || !(is_int($count) || (is_string($count) && ctype_digit($count)))
                    || $lastEvent === null || $lastEvent > $databaseNow) return null;
                $totals[$id] = (int) $count;
            }
            $after = self::strictUtcTimestamp($this->pdo->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn());
            if ($after === null || $after < $databaseNow
                || !self::clocksCompatible($after, new DateTimeImmutable('now', $utc), $timezone)
                || $after->setTimezone($timezone)->format('Y-m-d') !== $today->format('Y-m-d')) return null;
            return array_values($totals);
        } catch (Throwable $e) {
            error_log('dashboard resumo [comparativo por eventos operacionais]: falha interna.');
            return null;
        }
    }

    /** @param list<string> $peerIds @return array<string, int>|null */
    private function strictPeerCreatedRecordTotals(string $table, int $periodDays, array $peerIds, string $userId): ?array
    {
        $allowed = ['cartas_expedidas', 'oficios_cartorio', 'oficios_gabinete', 'editais', 'cejusc_registros', 'sala_audiencias_pauta', 'partes'];
        if (!in_array($table, $allowed, true) || !$this->databaseTimezoneAligned() || !$this->tableExists($table)) return null;
        $from = new DateTimeImmutable('today', new DateTimeZone('America/Bahia'));
        $from = $from->modify('-' . ($periodDays - 1) . ' days');
        $until = $from->modify('+' . $periodDays . ' days');
        try {
            $creator = $this->pdo->prepare(
                'SELECT COUNT(*) FROM information_schema.COLUMNS '
                . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND COLUMN_NAME = \'criado_por\''
            );
            $creator->execute([':table' => $table]);
            if ((int) $creator->fetchColumn() !== 1) return null;
            $unattributed = $this->pdo->prepare(
                "SELECT COUNT(*) FROM `{$table}` WHERE created_at >= ? AND created_at < ? "
                . "AND (criado_por IS NULL OR TRIM(CAST(criado_por AS CHAR)) = '')"
            );
            $unattributed->execute([$from->format('Y-m-d 00:00:00'), $until->format('Y-m-d 00:00:00')]);
            if ((int) $unattributed->fetchColumn() > 0) return null;
            $coverageIds = array_values(array_unique([...$peerIds, $userId]));
            $unknown = $this->pdo->prepare(
                "SELECT COUNT(*) FROM `{$table}` WHERE criado_por IN (" . implode(',', array_fill(0, count($coverageIds), '?')) . ') '
                . "AND (created_at IS NULL OR CAST(created_at AS CHAR) LIKE '0000-00-00%')"
            );
            $unknown->execute($coverageIds);
            if ((int) $unknown->fetchColumn() > 0) return null;
            $unknownUnattributed = $this->pdo->query(
                "SELECT COUNT(*) FROM `{$table}` WHERE (created_at IS NULL OR CAST(created_at AS CHAR) LIKE '0000-00-00%') "
                . "AND (criado_por IS NULL OR TRIM(CAST(criado_por AS CHAR)) = '')"
            );
            if ((int) $unknownUnattributed->fetchColumn() > 0) return null;

            $placeholders = implode(',', array_fill(0, count($peerIds), '?'));
            $statement = $this->pdo->prepare(
                "SELECT criado_por, COUNT(*) total FROM `{$table}` WHERE criado_por IN ({$placeholders}) "
                . 'AND created_at >= ? AND created_at < ? GROUP BY criado_por'
            );
            $statement->execute([...$peerIds, $from->format('Y-m-d 00:00:00'), $until->format('Y-m-d 00:00:00')]);
            $totals = array_fill_keys($peerIds, 0);
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $id = (string) ($row['criado_por'] ?? '');
                $count = $row['total'] ?? null;
                if (!array_key_exists($id, $totals) || !(is_int($count) || (is_string($count) && ctype_digit($count)))) return null;
                $totals[$id] = (int) $count;
            }
            return $totals;
        } catch (Throwable $e) {
            error_log('dashboard resumo [comparativo por cadastro]: falha interna.');
            return null;
        }
    }

    /** People comparison is available only for a fully covered and attributed window. */
    private function strictPeerPeopleTotals(int $periodDays, array $peerIds, string $userId): ?array
    {
        if (!$this->tableExists('dashboard2_metric_coverage')) return null;
        $timezone = new DateTimeZone('America/Bahia');
        try {
            $coverage = $this->pdo->prepare(
                'SELECT coverage_started_at_utc FROM dashboard2_metric_coverage WHERE metric_key = :metric LIMIT 1'
            );
            $coverage->execute([':metric' => 'pessoas_cadastradas']);
            $coverageUtc = self::strictUtcTimestamp($coverage->fetchColumn());
            $databaseNow = self::strictUtcTimestamp($this->pdo->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn());
            if ($coverageUtc === null || $databaseNow === null
                || !self::clocksCompatible($databaseNow, new DateTimeImmutable('now', new DateTimeZone('UTC')), $timezone)
                || !$this->strictPeopleWindowIsComplete($coverageUtc->setTimezone($timezone), $periodDays, [...$peerIds, $userId])) {
                return null;
            }
            $totals = $this->strictPeerCreatedRecordTotals('partes', $periodDays, $peerIds, $userId);
            return $totals === null ? null : array_values($totals);
        } catch (Throwable $e) {
            error_log('dashboard resumo [comparativo de pessoas]: falha interna.');
            return null;
        }
    }

    /**
     * A full window requires an instrumentation marker before its first Bahia
     * midnight, no unauthored/undated records that could belong to it, and no
     * future dates. The application has no delete route for the base party row.
     *
     * @param list<string> $coveredUserIds
     */
    private function strictPeopleWindowIsComplete(DateTimeImmutable $coverageLocal, int $periodDays, array $coveredUserIds): bool
    {
        if ($coveredUserIds === [] || !$this->databaseTimezoneAligned() || !$this->tableExists('partes')) return false;
        $timezone = new DateTimeZone('America/Bahia');
        $today = new DateTimeImmutable('today', $timezone);
        $fromLocal = $today->modify('-' . ($periodDays - 1) . ' days');
        $untilLocal = $today->modify('+1 day');
        if ($coverageLocal > $fromLocal) return false;

        try {
            $creatorColumn = $this->pdo->prepare(
                'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() '
                . 'AND TABLE_NAME = \'partes\' AND COLUMN_NAME = \'criado_por\''
            );
            $creatorColumn->execute();
            if ((int) $creatorColumn->fetchColumn() !== 1) return false;

            $from = $fromLocal->format('Y-m-d 00:00:00');
            $until = $untilLocal->format('Y-m-d 00:00:00');
            foreach (['criado_por IS NULL', "TRIM(CAST(criado_por AS CHAR)) = ''"] as $missingCreator) {
                $missing = $this->pdo->prepare(
                    "SELECT COUNT(*) FROM partes WHERE {$missingCreator} AND created_at >= ? AND created_at < ?"
                );
                $missing->execute([$from, $until]);
                if ((int) $missing->fetchColumn() > 0) return false;
            }

            $marks = implode(',', array_fill(0, count($coveredUserIds), '?'));
            $unknownDate = $this->pdo->prepare(
                "SELECT COUNT(*) FROM partes WHERE criado_por IN ({$marks}) "
                . "AND (created_at IS NULL OR CAST(created_at AS CHAR) LIKE '0000-00-00%')"
            );
            $unknownDate->execute($coveredUserIds);
            if ((int) $unknownDate->fetchColumn() > 0) return false;

            foreach (['criado_por IS NULL', "TRIM(CAST(criado_por AS CHAR)) = ''"] as $missingCreator) {
                $unknownUnattributed = $this->pdo->prepare(
                    "SELECT COUNT(*) FROM partes WHERE {$missingCreator} "
                    . "AND (created_at IS NULL OR CAST(created_at AS CHAR) LIKE '0000-00-00%')"
                );
                $unknownUnattributed->execute();
                if ((int) $unknownUnattributed->fetchColumn() > 0) return false;
            }

            $future = $this->pdo->prepare(
                "SELECT COUNT(*) FROM partes WHERE criado_por IN ({$marks}) "
                . 'AND created_at >= ? AND created_at < ? AND created_at > NOW(6)'
            );
            $future->execute([...$coveredUserIds, $from, $until]);
            if ((int) $future->fetchColumn() > 0) return false;

            $databaseNow = self::strictUtcTimestamp($this->pdo->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn());
            return $databaseNow !== null
                && self::clocksCompatible($databaseNow, new DateTimeImmutable('now', new DateTimeZone('UTC')), $timezone)
                && $databaseNow->setTimezone($timezone)->format('Y-m-d') === $today->format('Y-m-d');
        } catch (Throwable $e) {
            error_log('dashboard resumo [cobertura de pessoas]: falha interna.');
            return false;
        }
    }

    /** Strict personal attribution by creator and registration timestamp. */
    private function strictUserDailyTableSeries(string $table, string $userId, int $periodDays): array
    {
        $timezone = new DateTimeZone('America/Bahia');
        $today = new DateTimeImmutable('today', $timezone);
        $from = $today->modify('-' . ($periodDays - 1) . ' days');
        $dates = [];
        $labels = [];
        for ($index = 0; $index < $periodDays; $index++) {
            $date = $from->modify('+' . $index . ' days');
            $dates[] = $date->format('Y-m-d');
            $labels[] = $date->format('d/m');
        }
        $unavailable = ['labels' => $labels, 'values' => array_fill(0, $periodDays, null), 'total' => null];
        if ($userId === '' || !$this->databaseTimezoneAligned() || !$this->tableExists($table)) return $unavailable;

        try {
            $creatorColumn = $this->pdo->prepare(
                'SELECT COUNT(*) FROM information_schema.COLUMNS '
                . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND COLUMN_NAME = :column'
            );
            $creatorColumn->execute([':table' => $table, ':column' => 'criado_por']);
            if ((int) $creatorColumn->fetchColumn() !== 1) return $unavailable;

            // Rows without a creator inside the selected period make a personal
            // zero or total incomplete. Do not silently omit legacy/unattributed
            // records from the user's productivity series.
            $unattributed = $this->pdo->prepare(
                "SELECT COUNT(*) FROM `{$table}` WHERE created_at >= ? AND created_at < ? "
                . "AND (criado_por IS NULL OR TRIM(CAST(criado_por AS CHAR)) = '')"
            );
            $unattributed->execute([
                $from->format('Y-m-d 00:00:00'),
                $today->modify('+1 day')->format('Y-m-d 00:00:00'),
            ]);
            if ((int) $unattributed->fetchColumn() > 0) return $unavailable;

            // A row without both an owner and a usable timestamp could belong
            // to any user and to any selected date range. It must invalidate
            // the personal series rather than disappear from every user's sum.
            $unknownAttributionAndDate = $this->pdo->prepare(
                "SELECT COUNT(*) FROM `{$table}` WHERE (created_at IS NULL OR CAST(created_at AS CHAR) LIKE '0000-00-00%') "
                . "AND (criado_por IS NULL OR TRIM(CAST(criado_por AS CHAR)) = '')"
            );
            $unknownAttributionAndDate->execute();
            if ((int) $unknownAttributionAndDate->fetchColumn() > 0) return $unavailable;

            $statement = $this->pdo->prepare(
                "SELECT DATE(created_at) dia, COUNT(*) total FROM `{$table}` WHERE criado_por = ? "
                . "AND ((created_at >= ? AND created_at < ?) OR created_at IS NULL "
                . "OR CAST(created_at AS CHAR) LIKE '0000-00-00%') GROUP BY DATE(created_at)"
            );
            $statement->execute([
                $userId,
                $from->format('Y-m-d 00:00:00'),
                $today->modify('+1 day')->format('Y-m-d 00:00:00'),
            ]);
            $values = array_fill(0, $periodDays, 0);
            $seen = [];
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $day = (string) ($row['dia'] ?? '');
                $index = array_search($day, $dates, true);
                $count = $row['total'] ?? null;
                if ($index === false || isset($seen[$day])
                    || !(is_int($count) || (is_string($count) && ctype_digit($count))) || (int) $count < 0) {
                    return $unavailable;
                }
                $seen[$day] = true;
                $values[$index] = (int) $count;
            }
            return ['labels' => $labels, 'values' => $values, 'total' => array_sum($values)];
        } catch (Throwable $e) {
            error_log('dashboard resumo [produtividade individual ' . $table . ']: falha interna.');
            return $unavailable;
        }
    }

    private function mergeStrictDailySeries(array $first, array $second, int $periodDays): array
    {
        $unavailable = ['labels' => $first['labels'] ?? $second['labels'] ?? [], 'values' => array_fill(0, $periodDays, null), 'total' => null];
        if (!is_array($first['values'] ?? null) || !is_array($second['values'] ?? null)
            || count($first['values']) !== $periodDays || count($second['values']) !== $periodDays
            || ($first['labels'] ?? null) !== ($second['labels'] ?? null)
            || !is_int($first['total'] ?? null) || !is_int($second['total'] ?? null)) return $unavailable;
        $values = [];
        foreach ($first['values'] as $index => $value) {
            $other = $second['values'][$index] ?? null;
            if (!is_int($value) || $value < 0 || !is_int($other) || $other < 0) return $unavailable;
            $sum = $value + $other;
            if ($sum < 0 || $sum > PHP_INT_MAX) return $unavailable;
            $values[] = $sum;
        }
        $total = $first['total'] + $second['total'];
        if ($total < 0 || $total > PHP_INT_MAX || array_sum($values) !== $total) return $unavailable;
        return ['labels' => $first['labels'], 'values' => $values, 'total' => $total];
    }

    /** Percentual de partes com cumprimento concluído em audiências futuras ativas. */
    private function strictHearingReadiness(bool $authorized): array
    {
        $unavailable = ['disponivel' => false, 'escopo' => 'partes_audiencias_futuras', 'total_partes' => null, 'partes_cumpridas' => null, 'partes_nao_concluidas' => null, 'percentual_cumprido' => null];
        if (!$authorized) return $unavailable;
        $now = new DateTimeImmutable('now', new DateTimeZone('America/Bahia'));
        try {
            $stmt = $this->pdo->prepare("SELECT a.ativo AS audiencia_ativa, a.data_audiencia, a.hora_audiencia, a.status, p.ativo AS parte_ativa, p.cumprimento, COUNT(p.id_parte) AS partes FROM sala_audiencias_pauta a LEFT JOIN sala_audiencias_pauta_parte p ON p.pauta=a.id_pauta AND (p.ativo=1 OR p.ativo IS NULL) WHERE (a.ativo=1 OR a.ativo IS NULL) AND (a.data_audiencia>=? OR a.data_audiencia IS NULL OR CAST(a.data_audiencia AS CHAR) LIKE '0000%') GROUP BY a.ativo, a.data_audiencia, a.hora_audiencia, a.status, p.ativo, p.cumprimento");
            $stmt->execute([$now->format('Y-m-d')]);
            $total = 0;
            $completed = 0;
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $status = strtolower(trim((string) ($row['status'] ?? '')));
                if (in_array($status, ['cancelada', 'redesignada', 'adiada', 'finalizada', 'realizada'], true)) continue;
                $date = (string) ($row['data_audiencia'] ?? '');
                $time = (string) ($row['hora_audiencia'] ?? '');
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/D', $time)) return $unavailable;
                $dateTime = $date . ' ' . (strlen($time) === 5 ? $time . ':00' : $time);
                $scheduled = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $dateTime, $now->getTimezone());
                if (!$scheduled || $scheduled->format('Y-m-d H:i:s') !== $dateTime) return $unavailable;
                if ($scheduled <= $now) continue;
                if ((string) ($row['audiencia_ativa'] ?? '') !== '1') return $unavailable;
                // Em andamento só é permitido no dia designado, inclusive antes do horário previsto.
                if (!in_array($status, ['designada', 'agendada', 'em_andamento'], true) || ($status === 'em_andamento' && $date !== $now->format('Y-m-d'))) return $unavailable;
                $count = (int) $row['partes'];
                if ($count === 0) continue;
                if ((string) ($row['parte_ativa'] ?? '') !== '1') return $unavailable;
                $fulfilment = strtolower(trim((string) ($row['cumprimento'] ?? '')));
                if (!in_array($fulfilment, ['cumprido', 'pendente', 'nao_cumprido', 'parcial'], true)) return $unavailable;
                $total += $count;
                if ($fulfilment === 'cumprido') $completed += $count;
            }
            return ['disponivel' => true, 'escopo' => 'partes_audiencias_futuras', 'total_partes' => $total, 'partes_cumpridas' => $completed, 'partes_nao_concluidas' => $total - $completed, 'percentual_cumprido' => $total > 0 ? round(100 * $completed / $total, 1) : null];
        } catch (Throwable $e) {
            error_log('dashboard resumo [prontidão das audiências]: falha interna.');
            return $unavailable;
        }
    }

    /** Agenda semanal da Vara; detalhes exigem autorização específica. */
    private function strictAgendaWeek(bool $authorized): array
    {
        $timezone = new DateTimeZone('America/Bahia');
        $today = new DateTimeImmutable('today', $timezone);
        $days = [];
        $dates = [];
        for ($offset = 0; $offset < 7; $offset++) {
            $date = $today->modify('+' . $offset . ' days');
            $key = $date->format('Y-m-d');
            $dates[] = $key;
            $days[$key] = ['data' => $key, 'eventos' => []];
        }
        $unavailable = [
            'disponivel' => false,
            'escopo' => 'audiencias_ativas_na_unidade',
            'inicio' => $dates[0],
            'fim' => $dates[6],
            'total' => null,
            'dias' => array_values($days),
        ];
        if (!$authorized) return $unavailable;
        if (!$this->tableExists('sala_audiencias_pauta')) return $unavailable;

        try {
            $statement = $this->pdo->prepare(
                "SELECT `id_pauta`, `data_audiencia`, `hora_audiencia`, `tipo_audiencia`, `localizacao`, `status` "
                . "FROM `sala_audiencias_pauta` WHERE `ativo`=1 AND `data_audiencia` BETWEEN ? AND ? "
                . "AND LOWER(COALESCE(`status`,'')) NOT IN ('cancelada','cancelado') "
                . 'ORDER BY `data_audiencia`, `hora_audiencia`, `id_pauta`'
            );
            $statement->execute([$dates[0], $dates[6]]);
            $total = 0;
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
            $details = $this->agendaDetailsAuthorized ? (new DashboardAgendaDetalhes($this->pdo))->byPautaIds(array_column($rows, 'id_pauta')) : [];
            foreach ($rows as $row) {
                $date = (string) ($row['data_audiencia'] ?? '');
                $time = trim((string) ($row['hora_audiencia'] ?? ''));
                if (!isset($days[$date]) || !preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $time)) return $unavailable;
                $type = trim((string) ($row['tipo_audiencia'] ?? ''));
                $location = trim((string) ($row['localizacao'] ?? ''));
                $status = trim((string) ($row['status'] ?? ''));
                $event = [
                    'time' => substr($time, 0, 5),
                    'title' => $type !== '' ? $type : 'Audiência',
                    'detail' => $location !== '' ? $location : 'Local não informado',
                    'tag' => $status !== '' ? $status : 'Audiência',
                    'tone' => 'purple',
                ];
                if ($this->agendaDetailsAuthorized) {
                    $event += $details[(string) ($row['id_pauta'] ?? '')] ?? ['processo' => null, 'detalhes' => null];
                }
                $days[$date]['eventos'][] = $event;
                $total++;
            }
            return [
                'disponivel' => true,
                'escopo' => 'audiencias_ativas_na_unidade',
                'inicio' => $dates[0],
                'fim' => $dates[6],
                'total' => $total,
                'dias' => array_values($days),
            ];
        } catch (Throwable $e) {
            error_log('dashboard resumo [agenda semanal]: falha interna.');
            return $unavailable;
        }
    }

    /**
     * Exact daily registrations for the requested Bahia calendar window. Unknown
     * dates, an unavailable date column/table, or a mismatched database timezone
     * produce a null series instead of a misleading zero.
     *
     * @return array{labels:list<string>, values:list<?int>, total:?int}
     */
    private function strictDailyTableSeries(string $table, int $periodDays, int $windowOffsetDays = 0): array
    {
        $timezone = new DateTimeZone('America/Bahia');
        $today = new DateTimeImmutable('today', $timezone);
        $anchorDay = $today->modify('-' . max(0, $windowOffsetDays) . ' days');
        $from = $anchorDay->modify('-' . ($periodDays - 1) . ' days');
        $dates = [];
        $labels = [];
        for ($index = 0; $index < $periodDays; $index++) {
            $date = $from->modify('+' . $index . ' days');
            $dates[] = $date->format('Y-m-d');
            $labels[] = $date->format('d/m');
        }
        $unavailable = ['labels' => $labels, 'values' => array_fill(0, $periodDays, null), 'total' => null];
        if (!$this->databaseTimezoneAligned() || !$this->tableExists($table)) return $unavailable;

        try {
            $statement = $this->pdo->prepare(
                "SELECT DATE(created_at) dia, COUNT(*) total FROM `{$table}` "
                . 'WHERE (created_at >= ? AND created_at < ?) OR created_at IS NULL '
                . "OR CAST(created_at AS CHAR) LIKE '0000-00-00%' GROUP BY DATE(created_at)"
            );
            $statement->execute([
                $from->format('Y-m-d 00:00:00'),
                $anchorDay->modify('+1 day')->format('Y-m-d 00:00:00'),
            ]);
            $values = array_fill(0, $periodDays, 0);
            $seen = [];
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $day = (string) ($row['dia'] ?? '');
                $index = array_search($day, $dates, true);
                $count = $row['total'] ?? null;
                if ($index === false || isset($seen[$day])
                    || !(is_int($count) || (is_string($count) && ctype_digit($count))) || (int) $count < 0) {
                    return $unavailable;
                }
                $seen[$day] = true;
                $values[$index] = (int) $count;
            }
            return ['labels' => $labels, 'values' => $values, 'total' => array_sum($values)];
        } catch (Throwable $e) {
            error_log('dashboard resumo [série diária ' . $table . ']: falha interna.');
            return $unavailable;
        }
    }

    /** @return array{labels:list<string>, cartorio:list<?int>, gabinete:list<?int>, cartorio_total:?int, gabinete_total:?int, editais:list<?int>, editais_total:?int, audiencias:list<?int>, audiencias_total:?int, medidas:list<?int>, medidas_total:?int} */
    private function strictPeriodUnitRegistrations(int $periodDays): array
    {
        $sources = [
            'cartorio' => 'oficios_cartorio',
            'gabinete' => 'oficios_gabinete',
            'editais' => 'editais',
            'audiencias' => 'sala_audiencias_pauta',
            'medidas' => 'cejusc_registros',
        ];
        $series = [];
        foreach ($sources as $key => $table) {
            $series[$key] = $this->strictDailyTableSeries($table, $periodDays);
            $series[$key . '_previous'] = $this->strictDailyTableSeries($table, $periodDays, $periodDays);
        }
        $result = ['labels' => $series['cartorio']['labels']];
        foreach (array_keys($sources) as $key) {
            $result[$key] = $series[$key]['values'];
            $result[$key . '_total'] = $series[$key]['total'];
            $result[$key . '_previous_total'] = $series[$key . '_previous']['total'];
        }
        return $result;
    }

    /** Exact monthly CEJUSC registration buckets used by the approved six-month card chart. */
    private function strictMonthlyRegistrationSeries(string $table): array
    {
        $timezone = new DateTimeZone('America/Bahia');
        $currentMonth = (new DateTimeImmutable('first day of this month', $timezone))->setTime(0, 0);
        $firstMonth = $currentMonth->modify('-5 months');
        $months = [];
        $keys = [];
        $monthNames = ['Jan', 'Fev', 'Mar', 'Abr', 'Mai', 'Jun', 'Jul', 'Ago', 'Set', 'Out', 'Nov', 'Dez'];
        for ($index = 0; $index < 6; $index++) {
            $month = $firstMonth->modify('+' . $index . ' months');
            $keys[] = $month->format('Y-m');
            $months[] = $monthNames[(int) $month->format('n') - 1] . '/' . $month->format('y');
        }
        $unavailable = ['labels' => $months, 'values' => array_fill(0, 6, null), 'total' => null];
        if (!$this->databaseTimezoneAligned() || !$this->tableExists($table)) return $unavailable;

        try {
            $statement = $this->pdo->prepare("SELECT DATE_FORMAT(created_at, '%Y-%m') mes, COUNT(*) total FROM `{$table}` WHERE (created_at >= ? AND created_at < ?) OR created_at IS NULL OR CAST(created_at AS CHAR) LIKE '0000-00-00%' GROUP BY DATE_FORMAT(created_at, '%Y-%m')");
            $statement->execute([
                $firstMonth->format('Y-m-d H:i:s'),
                $currentMonth->modify('+1 month')->format('Y-m-d H:i:s'),
            ]);
            $values = array_fill(0, 6, 0);
            $seen = [];
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $monthKey = (string) ($row['mes'] ?? '');
                $monthIndex = array_search($monthKey, $keys, true);
                $count = $row['total'] ?? null;
                if ($monthIndex === false || isset($seen[$monthKey])
                    || !(is_int($count) || (is_string($count) && ctype_digit($count))) || (int) $count < 0) {
                    throw new RuntimeException('Série mensal de CEJUSC inválida.');
                }
                $seen[$monthKey] = true;
                $values[$monthIndex] = (int) $count;
            }
            return ['labels' => $months, 'values' => $values, 'total' => array_sum($values)];
        } catch (Throwable $e) {
            error_log('dashboard resumo [série mensal CEJUSC]: falha interna.');
            return $unavailable;
        }
    }

    /** Séries de cadastros agregados por data; rótulos seguem as decisões de produto. */
    private function strictUnitRegistrations(): array
    {
        $today = new DateTimeImmutable('today', new DateTimeZone('America/Bahia'));
        $days = [];
        $labels = [];
        for ($i = 29; $i >= 0; $i--) {
            $date = $today->modify('-' . $i . ' days');
            $days[] = $date->format('Y-m-d');
            $labels[] = $date->format('d/m');
        }
        $result = ['labels' => $labels, 'cartorio' => array_fill(0, 30, null), 'gabinete' => array_fill(0, 30, null), 'editais' => array_fill(0, 30, null), 'audiencias' => array_fill(0, 30, null), 'medidas' => array_fill(0, 30, null), 'totais' => ['cartorio' => null, 'gabinete' => null, 'editais' => null, 'audiencias' => null, 'medidas' => null]];
        if (!$this->databaseTimezoneAligned()) return $result;
        foreach (['cartorio' => 'oficios_cartorio', 'gabinete' => 'oficios_gabinete', 'editais' => 'editais', 'audiencias' => 'sala_audiencias_pauta', 'medidas' => 'cejusc_registros'] as $area => $table) {
            try {
                if (!$this->tableExists($table)) continue;
                // Incluir datas desconhecidas na mesma consulta evita declarar
                // uma série completa quando não se sabe a que período pertencem.
                $statement = $this->pdo->prepare("SELECT DATE(created_at) dia, COUNT(*) total FROM `{$table}` WHERE (created_at >= ? AND created_at < ?) OR created_at IS NULL OR CAST(created_at AS CHAR) LIKE '0000-00-00%' GROUP BY DATE(created_at)");
                $statement->execute([$days[0] . ' 00:00:00', $today->modify('+1 day')->format('Y-m-d') . ' 00:00:00']);
                $series = array_fill(0, 30, 0);
                $seen = [];
                foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $day = (string) ($row['dia'] ?? '');
                    $index = array_search($day, $days, true);
                    $count = $row['total'] ?? null;
                    if ($index === false || isset($seen[$day]) || !(is_int($count) || (is_string($count) && ctype_digit($count))) || (int) $count < 0) {
                        throw new RuntimeException('Série de ofícios inválida.');
                    }
                    $seen[$day] = true;
                    $series[$index] = (int) $count;
                }
                $result[$area] = $series;
                $result['totais'][$area] = array_sum($series);
            } catch (Throwable $e) {
                error_log('dashboard resumo [série cadastros ' . $area . ']: falha interna.');
            }
        }
        return $result;
    }

    private function databaseTimezoneAligned(): bool
    {
        try {
            $expectedOffset = (new DateTimeImmutable('now', new DateTimeZone('America/Bahia')))->format('P') . ':00';
            return $this->pdo->query('SELECT TIMEDIFF(NOW(), UTC_TIMESTAMP())')->fetchColumn() === $expectedOffset;
        } catch (Throwable $e) {
            error_log('dashboard resumo [fuso cadastros]: falha interna.');
            return false;
        }
    }

    /** @return array{0: ?string, 1: ?string} */
    private static function selectOldestQueue(?string $oldest, ?string $oldestLabel, string $candidateDate, string $candidateLabel): array
    {
        if ($oldest === null || $candidateDate < $oldest) {
            return [$candidateDate, $candidateLabel];
        }
        return [$oldest, $oldestLabel];
    }

    private function letterAlerts(?string $oldest,?string $label,?int $returns,?string $oldestReturns,?int $deadlines,?string $nearestDeadline,?int $mostOverdueExpedidaDays): array
    {
        $alerts=[];
        if($mostOverdueExpedidaDays!==null&&$mostOverdueExpedidaDays>0){
            $alerts[]=['key'=>'cumprimento_expedido_excedido','label'=>'Cartas Expedidas','detail'=>'com prazo de cumprimento excedido','value'=>$mostOverdueExpedidaDays,'unit'=>'days','color'=>'danger','priority'=>0,'date'=>'0000-01-01','order'=>0];
        }
        if($deadlines!==null&&$deadlines>0&&$nearestDeadline!==null){
            $alerts[]=['key'=>'prazos_proximos','label'=>'Prazos próximos','detail'=>'Cartas nos próximos 7 dias','value'=>$deadlines,'unit'=>'count','color'=>'warm','priority'=>0,'date'=>$nearestDeadline,'order'=>0];
        }
        if($oldest!==null){
            $days=max(0,(int)(new DateTimeImmutable($oldest))->setTime(0,0)->diff(new DateTimeImmutable('today'))->format('%r%a'));
            $alertLabel = 'Cartas Expedidas';
            $alertDetail = 'aguardando envio';
            $separator = ' aguardando ';
            $separatorPosition = $label !== null ? strpos($label, $separator) : false;
            if ($separatorPosition !== false) {
                $alertLabel = substr($label, 0, $separatorPosition);
                $alertDetail = 'aguardando ' . substr($label, $separatorPosition + strlen($separator));
            }
            $alerts[] = [
                'key' => 'fila_mais_antiga',
                'label' => $alertLabel,
                'detail' => $alertDetail,
                'value' => $days,
                'unit' => 'days',
                'color' => 'purple',
                'priority' => 1,
                'date' => $oldest,
                'order' => 1,
            ];
        }
        if($returns!==null&&$returns>0){
            $alerts[]=['key'=>'devolucoes_aguardando','label'=>'Devoluções aguardando','detail'=>'Cartas Recebidas','value'=>$returns,'unit'=>'count','color'=>'mint','priority'=>1,'date'=>$oldestReturns??'9999-12-31','order'=>2];
        }
        usort($alerts,static fn(array $a,array $b):int=>($a['priority']<=>$b['priority'])?:strcmp($a['date'],$b['date'])?:($a['order']<=>$b['order']));
        return array_map(static function(array $alert):array{unset($alert['priority'],$alert['date'],$alert['order']);return $alert;},$alerts);
    }

    private function queueCount(array $queues,string $key,string $type): ?int
    {
        foreach($queues as $queue){if(($queue['key']??'')===$key&&($queue['error']??false))return null;}
        foreach($queues as $queue){if(($queue['key']??'')===$key&&($queue['type']??'')===$type)return $queue['count']===null?null:(int)$queue['count'];}
        return 0;
    }

    /** Counts guides by business milestone; malformed states invalidate both totals. */
    private function strictGuidePendingCounts(): array
    {
        $unavailable = ['expedicao'=>null, 'envio'=>null, 'cobertura'=>null];
        try {
            if (!$this->tableExists('guias') || !$this->tableExists('guias_subtarefas')) return $unavailable;
            $query = $this->pdo->query("SELECT p.id AS guia_id,p.status AS guia_status,s.id AS step_id,s.tipo AS step_tipo,s.ordem AS step_ordem,s.status AS step_status FROM guias p LEFT JOIN guias_subtarefas s ON s.guia_id=p.id AND (s.ordem IN (3,7) OR s.tipo IN ('expedicao_guia','envio_guia')) WHERE LOWER(COALESCE(p.status,'')) <> 'cancelada' ORDER BY p.id");
            if ($query === false) return $unavailable;
            $totals = ['expedicao'=>0, 'envio'=>0]; $unknown = 0;
            $id = null; $status = null; $steps = [];
            $add = static function (?string $parentStatus, array $rows) use (&$totals, &$unknown): void {
                $state = Dashboard2GuiasPendencias::classify($parentStatus, $rows);
                if ($state === null) { $unknown++; return; }
                if ($state === 'aguardando_expedicao') $totals['expedicao']++;
                if ($state === 'aguardando_envio') $totals['envio']++;
            };
            while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
                $rowId = (string) ($row['guia_id'] ?? '');
                if ($rowId === '') return $unavailable;
                if ($id !== null && $rowId !== $id) {
                    $add($status, $steps);
                    $steps = [];
                }
                $id = $rowId; $status = isset($row['guia_status']) ? (string) $row['guia_status'] : null;
                if ($row['step_id'] !== null) $steps[] = ['id'=>$row['step_id'],'tipo'=>$row['step_tipo'],'ordem'=>$row['step_ordem'],'status'=>$row['step_status']];
            }
            if ($id !== null) $add($status, $steps);
            return [
                'expedicao'=>$unknown === 0 ? $totals['expedicao'] : null,
                'envio'=>$unknown === 0 ? $totals['envio'] : null,
                'cobertura'=>['completa'=>$unknown === 0, 'desconhecidas'=>$unknown, 'expedicao_minimo'=>$totals['expedicao'], 'envio_minimo'=>$totals['envio']],
            ];
        } catch (Throwable $e) {
            error_log('dashboard resumo [pendências de guias]: falha interna.');
            return $unavailable;
        }
    }

    /** Counts only active Cartório office subtasks whose parent office remains open. */
    private function strictOfficePendingCounts(): array
    {
        $unavailable = ['envio'=>null, 'juntada'=>null];
        try {
            if (!$this->tableExists('oficios_cartorio') || !$this->tableExists('oficios_cartorio_subtarefas')) return $unavailable;
            $statusColumn = $this->pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='oficios_cartorio' AND COLUMN_NAME='status'");
            $statusColumn->execute();
            if ((int) $statusColumn->fetchColumn() !== 1) return $unavailable;
            $query = $this->pdo->query("SELECT s.tipo,COUNT(DISTINCT s.id) total FROM oficios_cartorio_subtarefas s JOIN oficios_cartorio p ON p.id=s.oficio_cartorio_id WHERE s.status='em_andamento' AND s.tipo IN ('enviar_oficio','juntar_termo_envio') AND LOWER(REPLACE(TRIM(COALESCE(p.status,'')),'concluída','concluida')) NOT IN ('concluida','cancelada','finalizada') GROUP BY s.tipo");
            if ($query === false) return $unavailable;
            $counts = ['enviar_oficio'=>0, 'juntar_termo_envio'=>0];
            foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $type = (string) ($row['tipo'] ?? '');
                if (!array_key_exists($type, $counts)) return $unavailable;
                $counts[$type] = (int) ($row['total'] ?? 0);
            }
            return ['envio'=>$counts['enviar_oficio'], 'juntada'=>$counts['juntar_termo_envio']];
        } catch (Throwable $e) {
            error_log('dashboard resumo [pendências de ofícios]: falha interna.');
            return $unavailable;
        }
    }

    /** A data só é apresentada se todas as etapas atuais tiverem entrada comprovada. */
    private function tempoFilaEditaisPublicacao(?int $expectedCount): array
    {
        $unavailable = ['tempo_fila_dias' => null, 'tempo_fila_cobertura' => 'indisponivel'];
        if ($expectedCount === null || $expectedCount === 0 || $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') return $unavailable;
        try {
            $schema = $this->pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='editais_subtarefas' AND COLUMN_NAME='dashboard2_fila_entrada_utc'");
            $schema->execute();
            if ((int) $schema->fetchColumn() !== 1) return $unavailable;
            $query = $this->pdo->query("SELECT COUNT(*) total, COUNT(s.dashboard2_fila_entrada_utc) rastreadas, MIN(s.dashboard2_fila_entrada_utc) entrada, MAX(s.dashboard2_fila_entrada_utc) ultima FROM editais_subtarefas s JOIN editais p ON p.id=s.edital_id WHERE s.tipo='certificacao_publicacao' AND s.status='em_andamento' AND LOWER(COALESCE(p.status,'')) NOT IN ('concluída','concluida','cancelada','finalizada')");
            $row = $query->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row) || (int) $row['total'] !== $expectedCount || (int) $row['rastreadas'] !== $expectedCount) {
                return ['tempo_fila_dias' => null, 'tempo_fila_cobertura' => 'parcial'];
            }
            $entry = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', (string) $row['entrada'], new DateTimeZone('UTC'));
            $latest = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', (string) $row['ultima'], new DateTimeZone('UTC'));
            if (!$entry || !$latest || $entry->format('Y-m-d H:i:s') !== $row['entrada'] || $latest->format('Y-m-d H:i:s') !== $row['ultima'] || $latest->getTimestamp() > time()) return $unavailable;
            return ['tempo_fila_dias' => intdiv(time() - $entry->getTimestamp(), 86400), 'tempo_fila_cobertura' => 'completa'];
        } catch (Throwable $e) {
            error_log('dashboard resumo [tempo fila editais]: falha interna.');
            return $unavailable;
        }
    }

    /** Current assignee for every edital waiting for publication certification. */
    private function strictEditalPendingOwners(?int $expectedCount, string $userId): array
    {
        if ($expectedCount === null || $expectedCount === 0 || !$this->tableExists('editais_alocados')) return [];
        try {
            $query = $this->pdo->query(
                "SELECT p.id AS edital_id,a.usuario_id,u.nome,u.sobrenome "
                . "FROM editais p JOIN editais_subtarefas s ON s.edital_id=p.id "
                . "LEFT JOIN editais_alocados a ON a.edital_id=p.id "
                . "LEFT JOIN usuarios u ON u.id_usuario COLLATE utf8mb4_unicode_ci = a.usuario_id COLLATE utf8mb4_unicode_ci "
                . "WHERE s.tipo='certificacao_publicacao' AND s.status='em_andamento' "
                . "AND LOWER(REPLACE(TRIM(COALESCE(p.status,'')),'concluída','concluida')) NOT IN ('concluida','cancelada','finalizada') "
                . "ORDER BY p.id,a.created_at,a.id"
            );
            $byEdital = [];
            foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) $byEdital[(string)$row['edital_id']][] = $row;
            if (count($byEdital) !== $expectedCount) return [];
            $owners = [];
            foreach ($byEdital as $rows) {
                $assignee = null;
                foreach ($rows as $row) {
                    $id = trim((string)($row['usuario_id'] ?? ''));
                    $name = trim(trim((string)($row['nome'] ?? '')) . ' ' . trim((string)($row['sobrenome'] ?? '')));
                    if ($id !== '' && $name !== '') { $assignee = ['id'=>$id,'nome'=>$name]; break; }
                }
                if ($assignee === null) return [];
                $owners[$assignee['id']] = [
                    'nome'=>$assignee['nome'], 'proprio'=>trim($userId) !== '' && trim($userId) === $assignee['id'],
                    'vinculo'=>'alocacao_edital',
                ];
            }
            return array_values($owners);
        } catch (Throwable $e) {
            error_log('dashboard resumo [responsáveis por editais]: falha interna.');
            return [];
        }
    }

    private function tableExists(string $table): bool
    {
        $st=$this->pdo->prepare('SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?'); $st->execute([$table]); return (bool)$st->fetchColumn();
    }

    /** Captura estado anterior ao fluxo; o chamador só persiste após a conclusão bem-sucedida. */
    public static function statusAnterior(PDO $pdo, string $table, string $id): ?array
    {
        $allowed=['cartas_expedidas_subtarefas','cartas_recebidas_subtarefas','guias_subtarefas','editais_subtarefas','oficios_cartorio_subtarefas'];
        if (!in_array($table,$allowed,true) || trim($id)==='') return null;
        $st=$pdo->prepare("SELECT id,status FROM `{$table}` WHERE id=? LIMIT 1"); $st->execute([$id]); $row=$st->fetch(PDO::FETCH_ASSOC); return $row ?: null;
    }

    public static function registrarConclusao(PDO $pdo, ?array $before, string $module, string $area, string $userId): void
    {
        if (!$before || strtolower(trim((string)$before['status']))==='concluida' || strtolower(trim((string)$before['status']))==='concluída' || $userId==='') return;
        $st=$pdo->prepare("INSERT INTO dashboard_conclusoes (id,usuario_id,modulo,area,referencia_interna,concluido_em) VALUES (UUID(),?,?,?,?,NOW())");
        $st->execute([$userId,$module,$area,(string)$before['id']]);
    }
}
