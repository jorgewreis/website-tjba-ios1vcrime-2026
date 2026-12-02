<?php
declare(strict_types=1);

final class GestaoExpedicoesEstados
{
    /** @var array<string, string> */
    public const INICIAIS = [
        'planejada' => 'Planejada',
        'a_fazer' => 'A fazer',
        'em_andamento' => 'Em andamento',
        'pendente' => 'Pendente',
        'concluida' => 'Concluída',
    ];

    /** @var list<string> */
    public const ABERTOS = ['em_andamento', 'a_fazer', 'pendente', 'planejada', 'bloqueada'];

    /** @var list<string> */
    public const CONCLUIVEIS = ['planejada', 'a_fazer', 'pendente', 'em_andamento'];

    public static function rotuloInicial(string $estado): string
    {
        return self::INICIAIS[$estado] ?? 'Pendente';
    }

    public static function normalizarInicial(mixed $estado): string
    {
        $valor = is_string($estado) ? trim($estado) : '';
        if ($valor === '') {
            return 'pendente';
        }
        if (!isset(self::INICIAIS[$valor])) {
            throw new InvalidArgumentException('Estado inicial inválido.');
        }

        return $valor;
    }

    public static function statusMaterializado(string $estadoInicial, bool $aguardaEtapaAnterior): string
    {
        if ($estadoInicial === 'concluida') {
            return 'concluida';
        }

        return $aguardaEtapaAnterior ? 'bloqueada' : $estadoInicial;
    }

    public static function statusLiberacao(string $estadoInicial): string
    {
        return $estadoInicial === 'concluida' ? 'pendente' : $estadoInicial;
    }

    public static function sqlInAbertos(): string
    {
        return "'" . implode("', '", self::ABERTOS) . "'";
    }
}
