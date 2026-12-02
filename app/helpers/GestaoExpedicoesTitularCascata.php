<?php
declare(strict_types=1);

/**
 * Resolve o titular efetivo das etapas executáveis por ordem, com herança em cascata.
 *
 * Regra: percorre as etapas na ordem definida na regra. Cada etapa com titular próprio
 * torna-se a nova âncora; etapas sem titular recebem o titular da âncora vigente
 * (ou null se ainda não houve âncora).
 */
final class GestaoExpedicoesTitularCascata
{
    public static function normalizarTitularId(mixed $responsavelId): ?string
    {
        $valor = trim((string) ($responsavelId ?? ''));
        return $valor === '' ? null : $valor;
    }

    /**
     * @param list<array<string,mixed>> $etapasOrdenadas
     * @return list<?string> titular efetivo por índice de etapa
     */
    public static function resolverPorOrdem(array $etapasOrdenadas): array
    {
        $ancora = null;
        $resultado = [];
        foreach ($etapasOrdenadas as $etapa) {
            $proprio = self::normalizarTitularId($etapa['responsavel_id'] ?? null);
            if ($proprio !== null) {
                $ancora = $proprio;
                $resultado[] = $proprio;
            } else {
                $resultado[] = $ancora;
            }
        }

        return $resultado;
    }
}