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

        return self::INICIAIS[$valor] ?? 'A fazer';
    }

    public static function rotuloSituacao(string $situacao): string
    {
        return self::SITUACOES[$situacao] ?? $situacao;
    }

    /**
     * Ícone da coluna Etapa. A situação da expedição prevalece quando ela já
     * saiu de "a fazer" (em andamento, concluída ou cancelada), para a linha
     * não continuar com o ícone da próxima executável ainda não iniciada.
     */
    public static function statusIconeListagem(string $situacao, string $etapaStatus): string
    {
        if (in_array($situacao, ['em_andamento', 'concluida', 'cancelada'], true)) {
            return self::iconeListagemStatus($situacao);
        }
        $base = trim($etapaStatus) !== '' ? $etapaStatus : $situacao;

        return self::iconeListagemStatus($base);
    }

    /**
     * Titular da agrupadora: executável aberta de menor ordem; se não houver,
     * a última concluída que tenha responsável. Não devolve vazio para limpar
     * um titular já gravado.
     *
     * @param list<array<string, mixed>> $executaveis
     */
    public static function derivarResponsavelAgrupadora(array $executaveis): ?string
    {
        $aberto = null;
        $concluido = null;
        foreach ($executaveis as $tarefa) {
            $responsavel = trim((string) ($tarefa['responsavel_id'] ?? ''));
            if ($responsavel === '') {
                continue;
            }
            $status = (string) ($tarefa['status'] ?? '');
            if ($status === 'cancelada') {
                continue;
            }
            if ($status === 'concluida') {
                $concluido = $responsavel;
                continue;
            }
            if ($aberto === null) {
                $aberto = $responsavel;
            }
        }

        return $aberto ?? $concluido;
    }

    /** Ícone PNG da coluna Etapa na listagem operacional (`public/assets/icons/gestao-expedicoes/status/`). */
    public static function iconeListagemStatus(string $status): string
    {
        return match ($status) {
            'em_andamento' => 'status-em-andamento.png',
            'pendente' => 'status-pendente.png',
            'planejada', 'a_fazer', 'bloqueada' => 'status-planejado.png',
            'concluida' => 'status-concluido.png',
            'cancelada' => 'status-cancelado.png',
            default => 'status-planejado.png',
        };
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
            return 'a_fazer';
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
                return 'a_fazer';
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

    /**
     * Vencimento da agrupadora: maior prazo entre executáveis ainda em aberto (domínio GE / listagem).
     *
     * @param list<array<string, mixed>> $executaveis
     */
    public static function derivarVencimentoAgrupadora(array $executaveis): ?string
    {
        $maior = null;
        foreach ($executaveis as $tarefa) {
            $status = (string) ($tarefa['status'] ?? '');
            if (in_array($status, ['concluida', 'cancelada'], true)) {
                continue;
            }
            $vencimento = $tarefa['vencimento_em'] ?? null;
            if ($vencimento === null || trim((string) $vencimento) === '') {
                continue;
            }
            $vencimento = (string) $vencimento;
            if ($maior === null || strcmp($vencimento, $maior) > 0) {
                $maior = $vencimento;
            }
        }

        return $maior;
    }

    /**
     * Status da agrupadora em função das executáveis: em andamento quando há mistura ou etapa ativa.
     *
     * @param list<array<string, mixed>> $executaveis
     */
    public static function derivarStatusAgrupadora(array $executaveis, string $statusAtualPai): string
    {
        if ($executaveis === []) {
            return $statusAtualPai;
        }
        $abertas = 0;
        $concluidas = 0;
        $canceladas = 0;
        $emAndamento = false;
        foreach ($executaveis as $tarefa) {
            $status = (string) ($tarefa['status'] ?? '');
            if ($status === 'concluida') {
                $concluidas++;
                continue;
            }
            if ($status === 'cancelada') {
                $canceladas++;
                continue;
            }
            $abertas++;
            if ($status === 'em_andamento') {
                $emAndamento = true;
            }
        }
        if ($abertas === 0) {
            if ($concluidas > 0) {
                return 'concluida';
            }
            if ($canceladas > 0 && $canceladas === count($executaveis)) {
                return 'cancelada';
            }

            return $statusAtualPai;
        }
        if ($emAndamento || $concluidas > 0) {
            return 'em_andamento';
        }
        if (in_array($statusAtualPai, self::SITUACOES_ABERTAS, true)) {
            return $statusAtualPai;
        }

        return 'a_fazer';
    }

    public static function sqlInAbertos(): string
    {
        return "'" . implode("', '", self::ABERTOS) . "'";
    }

    public static function sqlInSituacoesAbertas(): string
    {
        return "'" . implode("', '", self::SITUACOES_ABERTAS) . "'";
    }

    /** Expedição com pelo menos uma executável ainda em aberto (exclui canceladas/concluídas). */
    public static function sqlCondicaoExecutavelAberta(string $expedicaoIdExpr = 'e.`id`'): string
    {
        return 'EXISTS (
            SELECT 1 FROM `gestao_expedicoes_tarefas` tv
            WHERE tv.`expedicao_id` = ' . $expedicaoIdExpr . '
              AND tv.`natureza` = \'executavel\'
              AND tv.`status` IN (' . self::sqlInAbertos() . ')
        )';
    }
}
