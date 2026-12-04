<?php
declare(strict_types=1);

/** Builds the WhatsApp copy for a protective-measure record. */
final class CejuscWhatsappMessage
{
    public static function fromListRow(array $row): string
    {
        $number = trim((string) ($row['numero_processo'] ?? ''));
        $defendant = mb_strtoupper(trim((string) ($row['nome_parte'] ?? '')), 'UTF-8');
        $issuedAt = self::formatIssuedAt((string) ($row['created_at'] ?? ''));

        return $number . ' - Mandado de Medida Protetiva em desfavor de *' . $defendant . '*'
            . ', expedido em ' . $issuedAt . ' encontra-se *aguardando assinatura* no BNMP';
    }

    private static function formatIssuedAt(string $value): string
    {
        $value = trim($value);
        if ($value === '') return 'data e hora não informadas';

        try {
            $timezone = new DateTimeZone('America/Bahia');
            return (new DateTimeImmutable($value, $timezone))
                ->setTimezone($timezone)
                ->format('d/m/Y à\s H:i');
        } catch (Throwable) {
            return 'data e hora não informadas';
        }
    }
}
