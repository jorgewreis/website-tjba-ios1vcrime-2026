<?php
declare(strict_types=1);

require_once __DIR__ . '/AccessEvaluator.php';
require_once __DIR__ . '/ProfileNormalizer.php';
require_once __DIR__ . '/AccessAreas.php';
require_once __DIR__ . '/../helpers/ProcessoSetorAuthorization.php';

final class GestaoExpedicoesRecordForbidden extends RuntimeException
{
}

/**
 * Autorização por processo e por área da tarefa.
 * O bypass de página de ADMIN/CHEFIA não dispensa a lotação do processo,
 * inclusive quando o processo é sigiloso.
 */
final class GestaoExpedicoesRecordAccess
{
    /**
     * @param list<string> $profiles
     * Escritas usam $bloquear=true dentro da transação da mutação, para a lotação
     * permanecer estável até o commit. Consultas permanecem sem bloqueio.
     */
    public static function assertProcesso(PDO $connection, string $userId, string $processoId, array $profiles, bool $bloquear = false): void
    {
        if (!AccessEvaluator::canAccessPage('gestaoexpedicoes', $profiles)) {
            throw new GestaoExpedicoesRecordForbidden('Acesso negado.');
        }
        if (!ProcessoSetorAuthorization::canAccessProcess($connection, $userId, $processoId, $bloquear)) {
            throw new GestaoExpedicoesRecordForbidden('Acesso negado.');
        }
    }

    /** @param list<string> $profiles */
    public static function assertExecucaoTarefa(
        PDO $connection,
        string $userId,
        string $processoId,
        ?string $areaTarefa,
        array $profiles,
        bool $bloquear = false
    ): void {
        self::assertProcesso($connection, $userId, $processoId, $profiles, $bloquear);
        $normalizados = ProfileNormalizer::normalize($profiles);
        if (ProfileNormalizer::isElevated($normalizados)) {
            return;
        }

        $area = strtolower(trim((string) $areaTarefa));
        $permitidas = [];
        if (ProfileNormalizer::hasCompositeForArea($normalizados, AccessAreas::CARTORIO)) {
            $permitidas[] = 'cartorio';
        }
        if (ProfileNormalizer::hasCompositeForArea($normalizados, AccessAreas::GABINETE)) {
            $permitidas[] = 'gabinete';
        }
        if ($area === '' || !in_array($area, $permitidas, true)) {
            throw new GestaoExpedicoesRecordForbidden('Acesso negado.');
        }
    }
}
