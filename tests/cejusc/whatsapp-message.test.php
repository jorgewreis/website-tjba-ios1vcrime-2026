<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/helpers/CejuscWhatsappMessage.php';

function expectWhatsappMessage(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$previousTimezone = date_default_timezone_get();
date_default_timezone_set('America/Bahia');
try {
    $message = CejuscWhatsappMessage::fromListRow([
        'numero_processo' => '0001234-56.2026.8.05.0103',
        'nome_parte' => 'Réu de Exemplo',
        'created_at' => '2026-12-04 09:35:42',
    ]);
    expectWhatsappMessage(
        $message === '0001234-56.2026.8.05.0103 - Mandado de Medida Protetiva em desfavor de *RÉU DE EXEMPLO*, expedido em 04/12/2026 às 09:35 encontra-se *aguardando assinatura* no BNMP',
        'Mensagem deve identificar processo, réu, data e hora de criação do registro.'
    );

    $withoutTimestamp = CejuscWhatsappMessage::fromListRow([
        'numero_processo' => 'processo', 'nome_parte' => 'Réu', 'created_at' => '',
    ]);
    expectWhatsappMessage(str_contains($withoutTimestamp, 'data e hora não informadas'), 'Timestamp ausente deve ser explícito.');
} finally {
    date_default_timezone_set($previousTimezone);
}

echo "Texto WhatsApp de medida protetiva: OK\n";
