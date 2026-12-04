<?php
declare(strict_types=1);

/** Classificação somente leitura. Não completa nem escolhe arbitrariamente etapas legadas. */
final class CartasExpedidasEstadoFluxo
{
    public static function normalizar(string $value): string
    {
        return str_replace('concluída', 'concluida', mb_strtolower(trim($value), 'UTF-8'));
    }

    public static function classificar(array $rows, string $statusPrincipal = ''): array
    {
        $result = ['etapa'=>'indeterminada', 'diagnostico'=>null, 'subtarefa'=>null, 'envio_em'=>null, 'cobertura_cadastro'=>'indisponivel'];
        if (in_array(self::normalizar($statusPrincipal), ['concluida','cancelada','finalizada'], true)) {
            $result['etapa'] = 'encerrada';
            return $result;
        }
        $steps = ['cadastro_expedicao'=>[], 'aguardando_assinatura'=>[], 'aguardando_envio'=>[], 'juntada_termo_envio'=>[], 'aguardando_devolucao'=>[]];
        foreach ($rows as $row) {
            $type = mb_strtolower(trim((string) ($row['tipo'] ?? '')), 'UTF-8');
            if (isset($steps[$type])) {
                // Consumidores recebem o mesmo contrato canônico usado na classificação.
                $row['tipo'] = $type;
                $row['status'] = self::normalizar((string) ($row['status'] ?? ''));
                $steps[$type][] = $row;
            }
        }
        $cadastros = $steps['cadastro_expedicao']; $assinaturas = $steps['aguardando_assinatura']; $envios = $steps['aguardando_envio']; $termos = $steps['juntada_termo_envio']; $devolucoes = $steps['aguardando_devolucao'];
        if (count($cadastros) === 1) $result['cobertura_cadastro'] = 'etapa_presente';
        if (count($cadastros)>1 || count($assinaturas)>1 || count($envios)>1 || count($termos)>1 || count($devolucoes)>1) {
            $result['diagnostico']='etapas_duplicadas'; return $result;
        }
        $legacyDevolucao = $termos === [] && count($devolucoes) === 1 && (int) ($devolucoes[0]['ordem'] ?? 0) === 2;
        $newFlow = count($assinaturas) === 1;
        $expectedOrders = $newFlow
            ? ['cadastro_expedicao'=>0,'aguardando_assinatura'=>1,'aguardando_envio'=>2,'juntada_termo_envio'=>3,'aguardando_devolucao'=>4]
            : ['cadastro_expedicao'=>0,'aguardando_envio'=>1,'juntada_termo_envio'=>2,'aguardando_devolucao'=>3];
        foreach ($expectedOrders as $type=>$order) {
            foreach ($steps[$type] as $step) {
                $legacyOrder = $type === 'aguardando_devolucao' && $legacyDevolucao && (int) ($step['ordem'] ?? 0) === 2;
                if ((!$legacyOrder && (string)($step['ordem']??'') !== (string)$order) || !in_array(self::normalizar((string)($step['status']??'')), ['pendente','em_andamento','concluida'], true)) {
                    $result['diagnostico']='etapa_invalida'; return $result;
                }
            }
        }
        if (!$envios) { $result['diagnostico']='envio_ausente'; return $result; }
        $envio=$envios[0]; $termo=$termos[0]??null; $devolucao=$devolucoes[0]??null;
        $enviado=self::normalizar((string)$envio['status'])==='concluida';
        $termoConcluido=$termo!==null && self::normalizar((string)$termo['status'])==='concluida';
        $devolvido=$devolucao!==null && self::normalizar((string)$devolucao['status'])==='concluida';
        $result['envio_em']=$enviado ? ($envio['updated_at']??null) : null;
        if ($cadastros !== [] && $cadastros[0]['status'] !== 'concluida') {
            if (($newFlow && $assinaturas[0]['status'] !== 'pendente') || $envio['status'] !== 'pendente' || ($termo !== null && $termo['status'] !== 'pendente') || ($devolucao !== null && $devolucao['status'] !== 'pendente')) {
                $result['diagnostico']='sequencia_invalida'; return $result;
            }
            if ($devolucao === null) { $result['diagnostico']='devolucao_ausente'; }
            elseif (!$legacyDevolucao && $termo === null) { $result['diagnostico']='etapa_ausente'; }
            $result['etapa']='cadastro_expedicao'; $result['subtarefa']=$cadastros[0];
            return $result;
        }
        if ($newFlow && $assinaturas[0]['status'] !== 'concluida') {
            if ($envio['status'] !== 'pendente' || ($termo !== null && $termo['status'] !== 'pendente') || ($devolucao !== null && $devolucao['status'] !== 'pendente')) { $result['diagnostico']='sequencia_invalida'; return $result; }
            if ($devolucao === null) $result['diagnostico']='devolucao_ausente';
            elseif (!$legacyDevolucao && $termo === null) $result['diagnostico']='etapa_ausente';
            $result['etapa']='aguardando_assinatura'; $result['subtarefa']=$assinaturas[0];
            return $result;
        }
        if ((!$enviado && ($termoConcluido || $devolvido)) || (!$legacyDevolucao && !$termoConcluido && $devolvido)) { $result['diagnostico']='sequencia_invalida'; return $result; }
        if (!$enviado) {
            $result['etapa']='envio'; $result['subtarefa']=$envio;
            if ($devolucao===null) $result['diagnostico']='devolucao_ausente';
            elseif (!$legacyDevolucao && $termo===null) $result['diagnostico']='etapa_ausente';
        } elseif ($legacyDevolucao) {
            if (!$devolvido) { $result['etapa']='devolucao'; $result['subtarefa']=$devolucao; }
            else $result['etapa']='encerrada';
        } elseif ($termo===null) {
            $result['diagnostico']=$devolucao===null?'devolucao_ausente':'etapa_ausente';
        } elseif (!$termoConcluido) {
            $result['etapa']='juntada_termo_envio'; $result['subtarefa']=$termo;
            if ($devolucao===null) $result['diagnostico']='etapa_ausente';
        } elseif ($devolucao===null) {
            $result['diagnostico']='devolucao_ausente';
        } elseif (!$devolvido) {
            $result['etapa']='devolucao'; $result['subtarefa']=$devolucao;
        } else {
            $result['etapa']='encerrada';
        }
        return $result;
    }

    /** Uma linha por carta, compatível com ONLY_FULL_GROUP_BY. Mesmo contrato de classificar(). */
    public static function consultaEstados(bool $somenteAbertas = false, ?int $periodDays = null): string
    {
        if ($periodDays !== null && !in_array($periodDays, [7, 30, 90], true)) {
            throw new InvalidArgumentException('Período inválido para o fluxo de cartas expedidas.');
        }
        $status="REPLACE(LOWER(TRIM(COALESCE(s.status,''))),'concluída','concluida')";
        $type="LOWER(TRIM(s.tipo))";
        $invalid="SUM(CASE WHEN {$type} IN ('cadastro_expedicao','aguardando_assinatura','aguardando_envio','juntada_termo_envio','aguardando_devolucao') AND ({$status} NOT IN ('pendente','em_andamento','concluida') OR s.ordem IS NULL) THEN 1 ELSE 0 END)";
        $whereParts = [];
        if ($somenteAbertas) $whereParts[] = "REPLACE(LOWER(TRIM(COALESCE(p.status,''))),'concluída','concluida') NOT IN ('concluida','cancelada','finalizada')";
        if ($periodDays !== null) {
            $windowDays = $periodDays - 1;
            $whereParts[] = "((p.created_at >= DATE_SUB(CURDATE(), INTERVAL {$windowDays} DAY) AND p.created_at < DATE_ADD(CURDATE(), INTERVAL 1 DAY)) OR p.created_at IS NULL)";
        }
        $where = $whereParts === [] ? '' : 'WHERE ' . implode(' AND ', $whereParts);
        $createdAtSelect = $periodDays === null ? '' : ',p.created_at';
        $createdAtGroup = $periodDays === null ? '' : ',p.created_at';
        $aggregate="SELECT p.id,p.status,p.prazo_dias{$createdAtSelect},
            SUM(CASE WHEN {$type}='cadastro_expedicao' THEN 1 ELSE 0 END) cadastros,
            MAX(CASE WHEN {$type}='cadastro_expedicao' THEN {$status} END) cadastro_status,
            SUM(CASE WHEN {$type}='aguardando_assinatura' THEN 1 ELSE 0 END) assinaturas,
            MAX(CASE WHEN {$type}='aguardando_assinatura' THEN {$status} END) assinatura_status,
            MAX(CASE WHEN {$type}='aguardando_assinatura' THEN s.ordem END) assinatura_ordem,
            SUM(CASE WHEN {$type}='aguardando_envio' THEN 1 ELSE 0 END) envios,
            MAX(CASE WHEN {$type}='aguardando_envio' THEN s.ordem END) envio_ordem,
            SUM(CASE WHEN {$type}='juntada_termo_envio' THEN 1 ELSE 0 END) termos,
            MAX(CASE WHEN {$type}='juntada_termo_envio' THEN s.ordem END) termo_ordem,
            SUM(CASE WHEN {$type}='aguardando_devolucao' THEN 1 ELSE 0 END) devolucoes,
            MAX(CASE WHEN {$type}='aguardando_devolucao' THEN s.ordem END) devolucao_ordem,
            SUM(CASE WHEN {$type}='aguardando_devolucao' AND s.ordem=2 THEN 1 ELSE 0 END) devolucoes_legadas,
            {$invalid} invalidos,
            MAX(CASE WHEN {$type}='aguardando_envio' THEN {$status} END) envio_status,
            MAX(CASE WHEN {$type}='juntada_termo_envio' THEN {$status} END) termo_status,
            MAX(CASE WHEN {$type}='aguardando_devolucao' THEN {$status} END) devolucao_status,
            MAX(CASE WHEN {$type}='aguardando_devolucao' AND s.ordem=2 THEN {$status} END) devolucao_legada_status,
            MAX(CASE WHEN {$type}='aguardando_envio' THEN s.updated_at END) envio_em,
            MAX(CASE WHEN {$type}='juntada_termo_envio' THEN s.updated_at END) termo_em,
            MAX(CASE WHEN {$type}='aguardando_devolucao' THEN s.updated_at END) devolucao_em
            FROM cartas_expedidas p LEFT JOIN cartas_expedidas_subtarefas s ON s.carta_expedida_id=p.id
            {$where}
            GROUP BY p.id,p.status,p.prazo_dias{$createdAtGroup}";
        $closed="REPLACE(LOWER(TRIM(COALESCE(f.status,''))),'concluída','concluida') IN ('concluida','cancelada','finalizada')";
        $badOrder="(assinaturas=1 AND (assinatura_ordem<>1 OR envio_ordem<>2 OR termo_ordem<>3 OR devolucao_ordem<>4)) OR (assinaturas=0 AND ((cadastros=1 AND (envio_ordem<>1 OR (termos=1 AND termo_ordem<>2) OR (devolucoes=1 AND NOT (termos=0 AND devolucoes_legadas=1) AND devolucao_ordem<>3))) OR (cadastros=0 AND (envio_ordem NOT IN (1,2) OR (termos=1 AND termo_ordem NOT IN (2,3)) OR (devolucoes=1 AND devolucao_ordem NOT IN (2,3)))))";
        return "SELECT f.*,CURRENT_DATE hoje, CASE WHEN cadastros=1 THEN 'etapa_presente' ELSE 'indisponivel' END cobertura_cadastro,
            CASE WHEN {$closed} THEN 'encerrada'
              WHEN cadastros>1 OR assinaturas>1 OR envios>1 OR termos>1 OR devolucoes>1 OR invalidos>0 OR envios=0 OR {$badOrder} THEN 'indeterminada'
              WHEN cadastros=1 AND cadastro_status<>'concluida' AND (assinatura_status NOT IN ('pendente') AND assinaturas=1 OR envio_status<>'pendente' OR (termo_status IS NOT NULL AND termo_status<>'pendente') OR (devolucao_status IS NOT NULL AND devolucao_status<>'pendente')) THEN 'indeterminada'
              WHEN cadastros=1 AND cadastro_status<>'concluida' THEN 'cadastro_expedicao'
              WHEN assinaturas=1 AND assinatura_status<>'concluida' AND (envio_status<>'pendente' OR (termo_status IS NOT NULL AND termo_status<>'pendente') OR (devolucao_status IS NOT NULL AND devolucao_status<>'pendente')) THEN 'indeterminada'
              WHEN assinaturas=1 AND assinatura_status<>'concluida' THEN 'aguardando_assinatura'
              WHEN envio_status<>'concluida' AND (termo_status='concluida' OR devolucao_status='concluida') THEN 'indeterminada'
              WHEN termos=0 AND devolucoes=1 AND devolucoes_legadas=1 AND envio_status<>'concluida' THEN 'envio'
              WHEN termos=0 AND devolucoes=1 AND devolucoes_legadas=1 THEN CASE WHEN devolucao_legada_status='concluida' THEN 'encerrada' ELSE 'devolucao' END
              WHEN envio_status<>'concluida' THEN 'envio'
              WHEN termos=0 THEN 'indeterminada'
              WHEN termo_status<>'concluida' AND devolucao_status='concluida' THEN 'indeterminada'
              WHEN termo_status<>'concluida' THEN 'juntada_termo_envio'
              WHEN devolucoes=0 THEN 'indeterminada'
              WHEN devolucao_status<>'concluida' THEN 'devolucao'
              ELSE 'encerrada' END etapa,
            CASE WHEN {$closed} THEN NULL
              WHEN cadastros>1 OR assinaturas>1 OR envios>1 OR termos>1 OR devolucoes>1 THEN 'etapas_duplicadas'
              WHEN invalidos>0 THEN 'etapa_invalida'
              WHEN {$badOrder} THEN 'etapa_invalida'
              WHEN envios=0 THEN 'envio_ausente'
              WHEN cadastros=1 AND cadastro_status<>'concluida' AND ((assinatura_status IS NOT NULL AND assinatura_status<>'pendente') OR envio_status<>'pendente' OR (termo_status IS NOT NULL AND termo_status<>'pendente') OR (devolucao_status IS NOT NULL AND devolucao_status<>'pendente')) THEN 'sequencia_invalida'
              WHEN assinaturas=1 AND assinatura_status<>'concluida' AND (envio_status<>'pendente' OR (termo_status IS NOT NULL AND termo_status<>'pendente') OR (devolucao_status IS NOT NULL AND devolucao_status<>'pendente')) THEN 'sequencia_invalida'
              WHEN envio_status<>'concluida' AND (termo_status='concluida' OR devolucao_status='concluida') THEN 'sequencia_invalida'
              WHEN termos=0 AND devolucoes=1 AND devolucoes_legadas=1 THEN NULL
              WHEN devolucoes=0 THEN 'devolucao_ausente'
              WHEN termos=0 THEN 'etapa_ausente'
              WHEN termo_status<>'concluida' AND devolucao_status='concluida' THEN 'sequencia_invalida'
              ELSE NULL END diagnostico
            FROM ({$aggregate}) f";
    }

    /** Status de apresentação/filtro derivado do mesmo estado, preservando terminais explícitos. */
    public static function expressaoStatus(string $alias = 'fluxo'): string
    {
        if (!preg_match('/^[a-z_]+$/i', $alias)) throw new InvalidArgumentException('Alias inválido.');
        return "CASE WHEN {$alias}.etapa IN ('cadastro_expedicao','aguardando_assinatura','envio') THEN 'em_andamento'
            WHEN {$alias}.etapa='juntada_termo_envio' THEN 'aguardando juntada do termo de envio'
            WHEN {$alias}.etapa='devolucao' THEN 'aguardando cumprimento'
            WHEN {$alias}.etapa='indeterminada' THEN 'indeterminada'
            WHEN LOWER(TRIM({$alias}.status)) IN ('cancelada','finalizada') THEN LOWER(TRIM({$alias}.status))
            ELSE 'concluída' END";
    }

    /** Agrega o snapshot da consulta sem confundir ausência de data com ausência de tarefa. */
    public static function resumir(array $rows, ?DateTimeImmutable $hoje = null): array
    {
        $hoje=($hoje??new DateTimeImmutable($rows[0]['hoje']??'today'))->setTime(0,0);
        $result=['cadastros'=>0,'assinaturas'=>0,'envios'=>0,'termos'=>0,'devolucoes'=>0,'envio_mais_antigo'=>null,'proximos'=>0,'proximo_vencimento'=>null,'vencidos'=>0,'vence_hoje'=>0,'proximas_48_horas'=>0,'apos_48_horas_ate_7_dias'=>0,'maior_atraso'=>null,'inconsistencias'=>0];
        $filaIndeterminada=false; $prazoIndeterminado=false; $antiguidadeIndeterminada=false;
        foreach ($rows as $row) {
            if (($row['diagnostico']??null)!==null) $result['inconsistencias']++;
            $etapa=$row['etapa'];
            if ($etapa==='indeterminada') { $filaIndeterminada=true; $prazoIndeterminado=true; continue; }
            if ($etapa==='cadastro_expedicao') $result['cadastros']++;
            if ($etapa==='aguardando_assinatura') $result['assinaturas']++;
            if ($etapa==='envio') {
                $result['envios']++;
                $date=$row['envio_em']??null;
                if (!$date) $antiguidadeIndeterminada=true;
                if ($date && ($result['envio_mais_antigo']===null || $date<$result['envio_mais_antigo'])) $result['envio_mais_antigo']=$date;
            }
            if ($etapa==='juntada_termo_envio') $result['termos']++;
            if ($etapa!=='devolucao') continue;
            $result['devolucoes']++;
            $days=(int)($row['prazo_dias']??0);
            if ($days<=0) continue;
            $date=substr((string)($row['envio_em']??''),0,10);
            $sent=DateTimeImmutable::createFromFormat('!Y-m-d',$date,$hoje->getTimezone());
            if (!$sent || $sent->format('Y-m-d')!==$date) { $prazoIndeterminado=true; continue; }
            $due=$sent->modify('+'.$days.' days');
            if ($due<$hoje) {
                $result['vencidos']++;
                $result['maior_atraso']=max($result['maior_atraso']??0,(int)$due->diff($hoje)->days);
            } elseif ($due<=$hoje->modify('+6 days')) {
                $result['proximos']++;
                if ($due == $hoje) {
                    $result['vence_hoje']++;
                } elseif ($due <= $hoje->modify('+2 days')) {
                    $result['proximas_48_horas']++;
                } else {
                    $result['apos_48_horas_ate_7_dias']++;
                }
                $iso=$due->format('Y-m-d');
                if ($result['proximo_vencimento']===null || $iso<$result['proximo_vencimento']) $result['proximo_vencimento']=$iso;
            }
        }
        if ($filaIndeterminada) foreach (['cadastros','assinaturas','envios','termos','devolucoes','envio_mais_antigo'] as $key) $result[$key]=null;
        if ($antiguidadeIndeterminada) $result['envio_mais_antigo']=null;
        if ($prazoIndeterminado) foreach (['proximos','proximo_vencimento','vencidos','vence_hoje','proximas_48_horas','apos_48_horas_ate_7_dias','maior_atraso'] as $key) $result[$key]=null;
        return $result;
    }
}
