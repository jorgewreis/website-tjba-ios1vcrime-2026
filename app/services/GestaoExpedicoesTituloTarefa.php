<?php
declare(strict_types=1);

final class GestaoExpedicoesTituloTarefa
{
    /**
     * Compõe o título que será copiado para a tarefa materializada.
     * Alterações posteriores nos catálogos ou na regra não devem recalcular
     * esse texto já persistido.
     *
     * @param array{verbo?:string|null,tipo?:string|null,destino?:string|null,destino_outro?:string|null,meio?:string|null,meio_outro?:string|null} $componentes
     */
    public static function compor(array $componentes): string
    {
        $destino = self::texto($componentes['destino_outro'] ?? null) ?? self::texto($componentes['destino'] ?? null);
        $meio = self::texto($componentes['meio_outro'] ?? null) ?? self::texto($componentes['meio'] ?? null);
        $partes = [
            self::texto($componentes['verbo'] ?? null),
            self::texto($componentes['tipo'] ?? null),
            $destino,
            $meio,
        ];
        $partes = array_values(array_filter($partes, static fn (?string $parte): bool => $parte !== null));

        if ($partes === []) {
            throw new InvalidArgumentException('Informe ao menos um componente para o título da tarefa.');
        }

        return implode(' — ', $partes);
    }

    private static function texto(?string $valor): ?string
    {
        if ($valor === null) {
            return null;
        }
        $valor = preg_replace('/\s+/u', ' ', trim($valor)) ?? '';
        return $valor === '' ? null : $valor;
    }
}
