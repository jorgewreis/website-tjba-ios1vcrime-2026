<?php
declare(strict_types=1);

/** Dashboard 2 only: narrows legacy summary fields to metrics with a verified contract. */
final class Dashboard2Payload
{
    /** @param array<string, mixed> $summary @return array<string, mixed> */
    public static function fromResumo(array $summary, int $periodDays = 30): array
    {
        if (!in_array($periodDays, [7, 30, 90], true)) {
            throw new InvalidArgumentException('Período inválido.');
        }
        // The legacy count covers D0 through D+7 and uses SQL CURDATE(). The
        // Dashboard 2 seven-day card requires D0..D+6 in America/Bahia and a
        // matching detail list; until that source contract exists, fail closed.
        if (isset($summary['agenda']) && is_array($summary['agenda'])) {
            $summary['agenda']['audiencias_7d'] = null;
        }

        $summary['pendencias_cartorio'] = self::pendenciasCartorio($summary);
        $summary['periodo_dias'] = $periodDays;

        return $summary;
    }

    /**
     * Snapshot de filas do cartório, não um total de pendências da unidade.
     * NULL significa fonte indisponível ou insuficiente; zero só é derivado
     * de uma consulta completa. A contagem de guias em expedição representa
     * guias com status pendente/em andamento, conforme DashboardResumoService.
     *
     * @param array<string, mixed> $summary
     * @return array<string, mixed>
     */
    private static function pendenciasCartorio(array $summary): array
    {
        $definitions = [
            'cartas_expedidas_envio' => ['cartas_expedidas', 'aguardando_envio'],
            'cartas_recebidas_devolucao' => ['cartas_recebidas', 'devolucao'],
            'guias_expedicao' => ['guias', 'expedicao_guia'],
            'guias_envio' => ['guias', 'envio_guia'],
            'editais_publicacao' => ['editais', 'certificacao_publicacao'],
        ];
        $values = ['cartas_prazos_vencidos' => null] + array_fill_keys(array_keys($definitions), null);
        $sector = $summary['setor'] ?? null;
        if (!is_array($sector) || ($sector['conectado'] ?? null) !== true || !is_array($sector['filas'] ?? null)) {
            return ['disponivel' => false, 'escopo' => 'cartorio', 'itens' => $values];
        }

        $queues = $sector['filas'];
        $wellFormed = true;
        foreach ($queues as $queue) {
            if (!is_array($queue) || !is_string($queue['key'] ?? null)) {
                $wellFormed = false;
                break;
            }
        }
        if (!$wellFormed) {
            return ['disponivel' => false, 'escopo' => 'cartorio', 'itens' => $values];
        }

        $radar = $summary['geral']['radar_prazos_cartas'] ?? null;
        if (is_array($radar)
            && ($radar['disponivel'] ?? null) === true
            && ($radar['escopo'] ?? null) === 'cartas_expedidas_e_recebidas'
            && is_int($radar['vencidos'] ?? null)
            && $radar['vencidos'] >= 0) {
            $values['cartas_prazos_vencidos'] = $radar['vencidos'];
        }

        foreach ($definitions as $name => [$module, $type]) {
            $found = [];
            $moduleError = false;
            foreach ($queues as $queue) {
                if ($queue['key'] !== $module) continue;
                if (($queue['error'] ?? false) !== false) $moduleError = true;
                if (($queue['type'] ?? null) === $type) $found[] = $queue;
            }
            if ($moduleError || count($found) > 1) continue;
            if (count($found) === 1) {
                $count = $found[0]['count'] ?? null;
                if (is_int($count) && $count >= 0) $values[$name] = $count;
            } elseif ($name !== 'guias_expedicao' && ($summary['fila_parcial'] ?? null) === false) {
                $values[$name] = 0;
            }
        }

        return [
            'disponivel' => !in_array(null, $values, true),
            'escopo' => 'cartorio',
            'escopo_prazos' => 'cartas_expedidas_e_recebidas',
            'itens' => $values,
        ];
    }
}
