<?php
declare(strict_types=1);

/** Resolve as duas filas operacionais sem depender da próxima etapa técnica. */
final class Dashboard2GuiasPendencias
{
    private const ORDERS = [1=>'detalhamento_informacoes',2=>'calculo_pena_multa',3=>'expedicao_guia',4=>'aguardando_assinatura',5=>'juntada_automatica',6=>'gerar_pdf',7=>'envio_guia',8=>'juntada_termo_envio'];

    /** @param list<array<string,mixed>> $steps */
    public static function classify(?string $parentStatus, array $steps): ?string
    {
        $status = mb_strtolower(trim((string) $parentStatus), 'UTF-8');
        if (in_array($status, ['concluída','concluida','cancelada','finalizada'], true)) return 'encerrada';
        if (!in_array($status, ['pendente','em_andamento','em andamento','a fazer'], true)) return null;
        $byOrder = [];
        foreach ($steps as $row) {
            $id = trim((string) ($row['id'] ?? ''));
            $order = $row['ordem'] ?? null;
            $type = (string) ($row['tipo'] ?? '');
            $stepStatus = (string) ($row['status'] ?? '');
            if ($id === '' || $order === null || !ctype_digit((string) $order)) return null;
            $order = (int) $order;
            if (!isset(self::ORDERS[$order]) || self::ORDERS[$order] !== $type || isset($byOrder[$order])) return null;
            if (!in_array($stepStatus, ['pendente','em_andamento','concluida','cancelada','pulada'], true)) return null;
            $byOrder[$order] = $stepStatus;
        }
        $expedition = $byOrder[3] ?? null;
        $sending = $byOrder[7] ?? null;
        if (!in_array($expedition, ['pendente','em_andamento','concluida'], true) || !in_array($sending, ['pendente','em_andamento','concluida'], true)) return null;
        // An unfinished earlier step and a completed later step cannot prove a coherent sequence.
        foreach ($byOrder as $earlier => $earlierStatus) {
            if (!in_array($earlierStatus, ['pendente','em_andamento'], true)) continue;
            foreach ($byOrder as $later => $laterStatus) if ($later > $earlier && $laterStatus === 'concluida') return null;
        }
        if ($expedition !== 'concluida') return $sending === 'concluida' ? null : 'aguardando_expedicao';
        return $sending === 'concluida' ? 'sem_pendencia' : 'aguardando_envio';
    }
}
