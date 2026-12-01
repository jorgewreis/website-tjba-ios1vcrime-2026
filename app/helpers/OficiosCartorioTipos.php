<?php
declare(strict_types=1);

/** Catálogo fixo usado pela nova interface de Ofícios do Cartório. */
final class OficiosCartorioTipos
{
    public static function todos(): array
    {
        return [
            'Solicitação' => [
                'Ofício Solicitando Reativação do CPF',
                'Ofício Solicitando Suspensão do CPF',
                'Ofício Solicitando Agendamento de Audiência',
            ],
            'Encaminhamento' => [
                'Ofício Encaminhando Decisão de Medida Protetiva',
                'Ofício Encaminhando Decisão Interlocutória',
                'Ofício Encaminhando Documentos',
                'Ofício Encaminhando Sentença',
                'Ofício Encaminhando Informação',
            ],
            'Informando' => [
                'Ofício Informando Baixa ao Cedep',
                'Ofício Informando Condenação ao CEDEP',
            ],
            'Requisitando' => [
                'Ofício Requisitando Policial para Audiência',
                'Ofício Requisitando Preso para Audiência',
                'Ofício Requisitando Servidor para Audiência',
                'Ofício Requisitando Informações',
            ],
            'Administrativos' => [
                'Ofício Solicitando Férias',
                'Ofício Solicitando Licença Prêmio',
                'Ofício Solicitando Reembolso',
                'Ofício Solicitando Afastamento',
                'Ofício Diversos',
            ],
        ];
    }

    public static function lista(): array
    {
        return array_merge(...array_values(self::todos()));
    }

    public static function administrativos(): array
    {
        return self::todos()['Administrativos'];
    }

    public static function fluxoLabel(string $fluxo): string
    {
        return $fluxo === 'cartorio' ? 'Envio e juntada (exceção)' : 'CCM (padrão)';
    }
}
