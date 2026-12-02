<?php
declare(strict_types=1);

/**
 * Referência e rótulo compacto do tempo de espera na fila operacional (Gestão de Expedições).
 */
final class GestaoExpedicoesTempoFila
{
    public static function timestampReferencia(?string $valor): ?int
    {
        $raw = is_string($valor) ? trim($valor) : '';
        if ($raw === '') {
            return null;
        }
        if (preg_match('/^(\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2})/', $raw, $partes) === 1) {
            $raw = str_replace('T', ' ', $partes[1]);
        }

        $fuso = new DateTimeZone('America/Bahia');
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $raw, $fuso);
        if ($date !== false && $date->format('Y-m-d H:i:s') === $raw) {
            return $date->getTimestamp();
        }

        try {
            return (new DateTimeImmutable($raw, $fuso))->getTimestamp();
        } catch (Throwable) {
            return null;
        }
    }

    public static function formatarCompacto(int $segundos): string
    {
        $total = max(0, $segundos);
        if ($total < 60) {
            return $total . 's';
        }
        $minutos = intdiv($total, 60);
        if ($minutos < 60) {
            return $minutos . 'min';
        }
        $horas = intdiv($minutos, 60);
        if ($horas < 24) {
            return $horas . 'h';
        }
        $dias = intdiv($horas, 24);
        if ($dias < 30) {
            return $dias . 'd';
        }
        if ($dias < 365) {
            $meses = intdiv($dias, 30);
            return $meses . ($meses === 1 ? 'mes' : 'meses');
        }
        $anos = intdiv($dias, 365);
        return $anos . ($anos === 1 ? 'ano' : 'anos');
    }

    public static function desde(?string $referencia, ?DateTimeImmutable $agora = null): string
    {
        $inicio = self::timestampReferencia($referencia);
        if ($inicio === null) {
            return '—';
        }
        $agora = $agora ?? new DateTimeImmutable('now', new DateTimeZone('America/Bahia'));

        return self::formatarCompacto($agora->getTimestamp() - $inicio);
    }
}

/**
 * Exibe no máximo primeiro e último nome (partes separadas por espaço).
 */
final class GestaoExpedicoesNomeExibicao
{
    public static function curto(string $nomeCompleto): string
    {
        $partes = preg_split('/\s+/u', trim($nomeCompleto), -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($partes) || $partes === []) {
            return '';
        }
        if (count($partes) === 1) {
            return $partes[0];
        }

        return $partes[0] . ' ' . $partes[count($partes) - 1];
    }
}