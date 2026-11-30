<?php
declare(strict_types=1);

require_once __DIR__ . '/../repositories/CartasRecebidasSubtarefasRepository.php';
require_once __DIR__ . '/CartasRecebidasUiCopy.php';

/** Resolve uma etapa confiável para apresentação na fila de cartas recebidas. */
final class CartasRecebidasFilaHelper
{
    /** @return array{grupo:string, etapa:string, status:string, inicio:?int, consistente:bool} */
    public static function resolver(array $carta, array $subtarefas): array
    {
        $statusRaw = trim((string) ($carta['Status'] ?? $carta['status'] ?? ''));
        $status = self::normalizar($statusRaw);
        if ($status === 'cancelada') {
            return ['grupo' => 'cancelada', 'etapa' => '', 'status' => 'Cancelada', 'inicio' => null, 'consistente' => true];
        }

        $porOrdem = [];
        $tipos = [
            CartasRecebidasSubtarefasRepository::ORDEM_CUMPRIMENTO => CartasRecebidasSubtarefasRepository::TIPO_CUMPRIMENTO,
            CartasRecebidasSubtarefasRepository::ORDEM_DEVOLUCAO => CartasRecebidasSubtarefasRepository::TIPO_DEVOLUCAO,
            CartasRecebidasSubtarefasRepository::ORDEM_JUNTADA_TERMO_DEVOLUCAO => CartasRecebidasSubtarefasRepository::TIPO_JUNTADA_TERMO_DEVOLUCAO,
            CartasRecebidasSubtarefasRepository::ORDEM_BAIXA => CartasRecebidasSubtarefasRepository::TIPO_BAIXA,
        ];
        foreach ($subtarefas as $subtarefa) {
            if (!is_array($subtarefa)) {
                continue;
            }
            $ordem = (int) ($subtarefa['ordem'] ?? 0);
            if (!CartasRecebidasSubtarefasRepository::isOrdemAtiva($ordem) || isset($porOrdem[$ordem])) {
                return self::inconsistente($statusRaw);
            }
            $tipoEsperado = $tipos[$ordem] ?? null;
            if (trim((string) ($subtarefa['tipo'] ?? '')) !== $tipoEsperado) {
                return self::inconsistente($statusRaw);
            }
            $porOrdem[$ordem] = $subtarefa;
        }

        if (count($porOrdem) < 2 || count($porOrdem) > count($tipos)) {
            return self::inconsistente($statusRaw);
        }
        for ($order = 1; $order <= count($porOrdem); $order++) {
            if (!isset($porOrdem[$order])) return self::inconsistente($statusRaw);
        }
        foreach ($porOrdem as $stage) {
            if (!in_array(self::normalizar((string) ($stage['status'] ?? '')), ['pendente','em_andamento','concluida','concluída'], true)) {
                return self::inconsistente($statusRaw);
            }
        }

        if (in_array($status, ['concluida', 'concluída', 'finalizada'], true)) {
            if (count(array_filter($porOrdem, static fn(array $stage): bool => self::estaConcluida(self::normalizar((string) ($stage['status'] ?? ''))))) === count($porOrdem)) {
                return ['grupo' => 'encerrada', 'etapa' => '', 'status' => 'Finalizada', 'inicio' => null, 'consistente' => true];
            }
            return self::inconsistente($statusRaw);
        }

        $active = [];
        foreach ($porOrdem as $order => $stage) {
            if (self::normalizar((string) ($stage['status'] ?? '')) === 'em_andamento') $active[$order] = $stage;
        }
        if (count($active) !== 1) return self::inconsistente($statusRaw);
        $activeOrder = (int) array_key_first($active);
        $activeStage = $active[$activeOrder];
        foreach ($porOrdem as $order => $stage) {
            $stageStatus = self::normalizar((string) ($stage['status'] ?? ''));
            if (($order < $activeOrder && !self::estaConcluida($stageStatus))
                || ($order > $activeOrder && $stageStatus !== 'pendente')) return self::inconsistente($statusRaw);
        }
        $tipo = $tipos[$activeOrder];
        $statusEsperado = match ($tipo) {
            CartasRecebidasSubtarefasRepository::TIPO_CUMPRIMENTO => CartasRecebidasUiCopy::STATUS_AGUARDANDO_CUMPRIMENTO,
            CartasRecebidasSubtarefasRepository::TIPO_DEVOLUCAO => CartasRecebidasUiCopy::STATUS_AGUARDANDO_DEVOLUCAO,
            CartasRecebidasSubtarefasRepository::TIPO_JUNTADA_TERMO_DEVOLUCAO => CartasRecebidasUiCopy::STATUS_AGUARDANDO_JUNTADA_TERMO,
            CartasRecebidasSubtarefasRepository::TIPO_BAIXA => CartasRecebidasUiCopy::STATUS_AGUARDANDO_BAIXA,
        };
        $legacyStatusMatches = $tipo === CartasRecebidasSubtarefasRepository::TIPO_DEVOLUCAO && $status === 'em_andamento';
        if ($status !== self::normalizar($statusEsperado) && !$legacyStatusMatches) return self::inconsistente($statusRaw);
        return [
            'grupo' => $tipo,
            'etapa' => $tipo,
            'status' => $statusEsperado,
            'inicio' => self::timestamp($activeStage['updated_at'] ?? $activeStage['created_at'] ?? null),
            'consistente' => true,
        ];
    }

    public static function formatarTempo(int $inicio, int $agora): string
    {
        $minutos = intdiv(max(0, $agora - $inicio), 60);
        if ($minutos === 0) return '<1min';
        if ($minutos < 60) return $minutos . 'min';
        $horas = intdiv($minutos, 60);
        if ($horas < 24) return $horas . 'h';
        $dias = intdiv($horas, 24);
        if ($dias < 30) return $dias . 'd';
        $meses = intdiv($dias, 30);
        return $meses . ($meses === 1 ? 'mês' : 'meses');
    }

    private static function inconsistente(string $status): array
    {
        return [
            'grupo' => 'conferir',
            'etapa' => '',
            'status' => 'Etapa a conferir',
            'inicio' => null,
            'consistente' => false,
        ];
    }

    private static function estaConcluida(string $status): bool
    {
        return in_array(self::normalizar($status), ['concluida', 'concluída'], true);
    }

    private static function normalizar(string $status): string
    {
        $status = trim($status);
        return function_exists('mb_strtolower') ? mb_strtolower($status, 'UTF-8') : strtolower($status);
    }

    private static function timestamp(mixed $value): ?int
    {
        $raw = is_string($value) ? trim($value) : '';
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $raw);
        if ($date === false || $date->format('Y-m-d H:i:s') !== $raw || $date->getTimestamp() <= 0) {
            return null;
        }
        return $date->getTimestamp();
    }
}
