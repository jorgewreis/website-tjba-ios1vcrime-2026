<?php
declare(strict_types=1);

/** Resolve as duas filas operacionais sem depender da próxima etapa técnica. */
final class Dashboard2GuiasPendencias
{
    /** @param list<array<string,mixed>> $steps */
    public static function classify(?string $parentStatus, array $steps): ?string
    {
        $status = mb_strtolower(trim((string) $parentStatus), 'UTF-8');
        if ($status === 'cancelada') return 'encerrada';
        $finished = in_array($status, ['concluída','concluida','finalizada'], true);
        if (!$finished && !in_array($status, ['pendente','em_andamento','em andamento','a fazer'], true)) return null;
        $markers = [];
        foreach ($steps as $row) {
            $order = $row['ordem'] ?? null;
            $type = (string) ($row['tipo'] ?? '');
            $isMarker = in_array($type, ['expedicao_guia','envio_guia'], true)
                || ($order !== null && ctype_digit((string) $order) && in_array((int) $order, [3,7], true));
            if (!$isMarker) continue;
            $id = trim((string) ($row['id'] ?? ''));
            $stepStatus = (string) ($row['status'] ?? '');
            if ($id === '' || $order === null || !ctype_digit((string) $order)) return null;
            $order = (int) $order;
            if (($order !== 3 || $type !== 'expedicao_guia') && ($order !== 7 || $type !== 'envio_guia')) return null;
            if (isset($markers[$order]) || !in_array($stepStatus, ['pendente','em_andamento','concluida'], true)) return null;
            $markers[$order] = $stepStatus;
        }
        $expedition = $markers[3] ?? null;
        $sending = $markers[7] ?? null;
        if (!in_array($expedition, ['pendente','em_andamento','concluida'], true) || !in_array($sending, ['pendente','em_andamento','concluida'], true)) return null;
        if ($finished) return $expedition === 'concluida' && $sending === 'concluida' ? 'encerrada' : null;
        if ($expedition !== 'concluida') return $sending === 'concluida' ? null : 'aguardando_expedicao';
        return $sending === 'concluida' ? 'sem_pendencia' : 'aguardando_envio';
    }
}
