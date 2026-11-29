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
        foreach ($subtarefas as $subtarefa) {
            if (!is_array($subtarefa)) {
                continue;
            }
            $ordem = (int) ($subtarefa['ordem'] ?? 0);
            if (!CartasRecebidasSubtarefasRepository::isOrdemAtiva($ordem) || isset($porOrdem[$ordem])) {
                return self::inconsistente($statusRaw);
            }
            $tipoEsperado = $ordem === CartasRecebidasSubtarefasRepository::ORDEM_CUMPRIMENTO
                ? CartasRecebidasSubtarefasRepository::TIPO_CUMPRIMENTO
                : CartasRecebidasSubtarefasRepository::TIPO_DEVOLUCAO;
            if (trim((string) ($subtarefa['tipo'] ?? '')) !== $tipoEsperado) {
                return self::inconsistente($statusRaw);
            }
            $porOrdem[$ordem] = $subtarefa;
        }

        if (count($porOrdem) !== 2) {
            return self::inconsistente($statusRaw);
        }

        $cumprimento = $porOrdem[CartasRecebidasSubtarefasRepository::ORDEM_CUMPRIMENTO];
        $devolucao = $porOrdem[CartasRecebidasSubtarefasRepository::ORDEM_DEVOLUCAO];
        $statusCumprimento = self::normalizar((string) ($cumprimento['status'] ?? ''));
        $statusDevolucao = self::normalizar((string) ($devolucao['status'] ?? ''));

        if (in_array($status, ['concluida', 'concluída', 'finalizada'], true)) {
            if (self::estaConcluida($statusCumprimento) && self::estaConcluida($statusDevolucao)) {
                return ['grupo' => 'encerrada', 'etapa' => '', 'status' => 'Finalizada', 'inicio' => null, 'consistente' => true];
            }
            return self::inconsistente($statusRaw);
        }

        if ($status === self::normalizar(CartasRecebidasUiCopy::STATUS_AGUARDANDO_CUMPRIMENTO)
            && $statusCumprimento === 'em_andamento'
            && $statusDevolucao === 'pendente') {
            return [
                'grupo' => 'cumprimento',
                'etapa' => 'cumprimento',
                'status' => CartasRecebidasUiCopy::STATUS_AGUARDANDO_CUMPRIMENTO,
                'inicio' => self::timestamp($cumprimento['updated_at'] ?? $cumprimento['created_at'] ?? null),
                'consistente' => true,
            ];
        }

        $statusAguardandoDevolucao = self::normalizar(CartasRecebidasUiCopy::STATUS_AGUARDANDO_DEVOLUCAO);
        if (in_array($status, [$statusAguardandoDevolucao, 'em_andamento'], true)
            && self::estaConcluida($statusCumprimento)
            && $statusDevolucao === 'em_andamento') {
            return [
                'grupo' => 'devolucao',
                'etapa' => 'devolucao',
                'status' => CartasRecebidasUiCopy::STATUS_AGUARDANDO_DEVOLUCAO,
                'inicio' => self::timestamp($devolucao['updated_at'] ?? $devolucao['created_at'] ?? null),
                'consistente' => true,
            ];
        }

        return self::inconsistente($statusRaw);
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
