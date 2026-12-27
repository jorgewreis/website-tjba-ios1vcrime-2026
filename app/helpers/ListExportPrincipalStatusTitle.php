<?php
declare(strict_types=1);

require_once __DIR__ . '/../repositories/CartasExpedidasSubtarefasRepository.php';
require_once __DIR__ . '/CartasExpedidasUiCopy.php';
require_once __DIR__ . '/../repositories/GabineteMonitoramentoEletronicoSubtarefasRepository.php';

/**
 * Texto do atributo title do bloco de status da tarefa principal nas listas internas,
 * espelhando a lógica das views PHP correspondentes (para CSV/PDF).
 */
final class ListExportPrincipalStatusTitle
{
    public const MODULE_MONITORAMENTO_GABINETE = 'monitoramento_gabinete';
    public const MODULE_CARTAS_EXPEDIDAS = 'cartas_expedidas';

    /**
     * @param array<string, mixed> $row
     */
    public static function forRow(string $module, array $row): string
    {
        return match ($module) {
            self::MODULE_MONITORAMENTO_GABINETE => self::monitoramentoGabinete($row),
            self::MODULE_CARTAS_EXPEDIDAS => self::cartasExpedidas($row),
            default => '',
        };
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function subtarefasAll(array $row): array
    {
        $all = $row['SubtarefasAll'] ?? null;
        if (is_array($all)) {
            return $all;
        }
        $sub = $row['Subtarefas'] ?? null;

        return is_array($sub) ? $sub : [];
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function monitoramentoGabinete(array $row): string
    {
        $statusTarefa = (string) ($row['Status'] ?? '');
        $tarefaCancelada = ($statusTarefa === 'cancelada');
        $tarefaFinalizada = ($statusTarefa === 'finalizada');
        if ($tarefaCancelada) {
            return 'Cancelada';
        }
        if ($tarefaFinalizada) {
            return 'Finalizada';
        }

        $subtarefaLabels = [
            GabineteMonitoramentoEletronicoSubtarefasRepository::TIPO_INICIAR => 'Iniciar monitoramento',
            GabineteMonitoramentoEletronicoSubtarefasRepository::TIPO_ENCERRAR => 'Encerrar monitoramento',
        ];
        $mostrarBarraStatus = !$tarefaCancelada && !$tarefaFinalizada;

        $allSt = self::subtarefasAll($row);
        $currentSubtarefaTitle = '';
        foreach ($allSt as $s) {
            if (!is_array($s)) {
                continue;
            }
            if (trim((string) ($s['status'] ?? '')) === 'em_andamento') {
                $tipoS = (string) ($s['tipo'] ?? '');
                $currentSubtarefaTitle = $subtarefaLabels[$tipoS] ?? $tipoS;
                break;
            }
        }
        if ($currentSubtarefaTitle === '' && $statusTarefa === 'pendente') {
            $currentSubtarefaTitle = $subtarefaLabels[GabineteMonitoramentoEletronicoSubtarefasRepository::TIPO_INICIAR] ?? '';
        }

        if ($statusTarefa === 'pendente' && $mostrarBarraStatus) {
            return 'Iniciar e encerrar monitoramento';
        }

        return $currentSubtarefaTitle;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function cartasExpedidas(array $row): string
    {
        return CartasExpedidasUiCopy::resolverTituloTarefaListagem(
            (string) ($row['Status'] ?? ''),
            self::subtarefasAll($row)
        );
    }
}
