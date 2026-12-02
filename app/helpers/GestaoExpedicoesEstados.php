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
    public const SITUACOES_ABERTAS = ['planejada', 'a_fazer', 'em_andamento', 'pendente'];

    /** @var array<string, string> */
    public const SITUACOES = [
        'planejada' => 'Planejada',
        'a_fazer' => 'A fazer',
        'em_andamento' => 'Em andamento',
        'pendente' => 'Pendente',
        'concluida' => 'Concluída',
        'cancelada' => 'Cancelada',
    ];

    /** @var list<string> */
    public const ABERTOS = ['em_andamento', 'a_fazer', 'pendente', 'planejada', 'bloqueada'];

    /** @var list<string> */
    public const CONCLUIVEIS = ['planejada', 'a_fazer', 'pendente', 'em_andamento'];

    public static function rotuloInicial(string $estado): string
    {
        return self::INICIAIS[$estado] ?? 'Pendente';
    }

    public static function rotuloInicialPai(mixed $estado): string
    {
        $valor = is_string($estado) ? trim($estado) : '';

        return self::INICIAIS[$valor] ?? 'Em andamento';
    }

    public static function rotuloSituacao(string $situacao): string
    {
        return self::SITUACOES[$situacao] ?? $situacao;
    }

    public static function isSituacaoAberta(string $situacao): bool
    {
        return in_array($situacao, self::SITUACOES_ABERTAS, true);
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

    public static function normalizarInicialPai(mixed $estado): string
    {
        $valor = is_string($estado) ? trim($estado) : '';
        if ($valor === '') {
            return 'em_andamento';
        }
        if (!isset(self::INICIAIS[$valor])) {
            throw new InvalidArgumentException('Etapa inicial da tarefa pai inválida.');
        }

        return $valor;
    }

    /**
     * Uma tarefa pai só nasce concluída se todas as executáveis também nascerem concluídas;
     * do contrário ela ficaria concluída com trabalho aberto.
     *
     * @param list<array<string, mixed>> $etapas
     */
    public static function estadoInicialPaiEfetivo(string $estadoInicialPai, array $etapas): string
    {
        if ($estadoInicialPai !== 'concluida') {
            return $estadoInicialPai;
        }
        foreach ($etapas as $etapa) {
            if (self::normalizarInicial($etapa['estado_inicial'] ?? 'pendente') !== 'concluida') {
                return 'em_andamento';
            }
        }

        return 'concluida';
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

    public static function sqlInSituacoesAbertas(): string
    {
        return "'" . implode("', '", self::SITUACOES_ABERTAS) . "'";
    }
}
