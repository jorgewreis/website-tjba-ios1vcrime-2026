<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/helpers/GestaoExpedicoesTempoFila.php';

function geTempoFilaIgual(string $esperado, string $obtido, string $rotulo): void
{
    if ($obtido !== $esperado) {
        throw new RuntimeException($rotulo . ': esperado "' . $esperado . '", obteve "' . $obtido . '"');
    }
}

geTempoFilaIgual('30s', GestaoExpedicoesTempoFila::formatarCompacto(30), 'segundos');
geTempoFilaIgual('42min', GestaoExpedicoesTempoFila::formatarCompacto(42 * 60), 'minutos');
geTempoFilaIgual('2h', GestaoExpedicoesTempoFila::formatarCompacto(2 * 3600), 'horas');
geTempoFilaIgual('4d', GestaoExpedicoesTempoFila::formatarCompacto(4 * 86400), 'dias');
geTempoFilaIgual('1mes', GestaoExpedicoesTempoFila::formatarCompacto(32 * 86400), 'mes singular');
geTempoFilaIgual('4meses', GestaoExpedicoesTempoFila::formatarCompacto(130 * 86400), 'meses plural');
geTempoFilaIgual('1ano', GestaoExpedicoesTempoFila::formatarCompacto(370 * 86400), 'ano singular');
geTempoFilaIgual('2anos', GestaoExpedicoesTempoFila::formatarCompacto(800 * 86400), 'anos plural');

geTempoFilaIgual('45min', GestaoExpedicoesTempoFila::desde('2026-12-01 09:15:00', new DateTimeImmutable('2026-12-01 10:00:00', new DateTimeZone('America/Bahia'))), 'desde referência');
geTempoFilaIgual('—', GestaoExpedicoesTempoFila::desde('', new DateTimeImmutable('2026-12-01 10:00:00', new DateTimeZone('America/Bahia'))), 'referência ausente');
geTempoFilaIgual('45min', GestaoExpedicoesTempoFila::desde('2026-12-01 09:15:00.000000', new DateTimeImmutable('2026-12-01 10:00:00', new DateTimeZone('America/Bahia'))), 'microssegundos MariaDB');

$nome = GestaoExpedicoesNomeExibicao::curto('Maria da Silva Souza Costa');
if ($nome !== 'Maria Costa') {
    throw new RuntimeException('Nome curto deve usar primeira e última palavra');
}
if (GestaoExpedicoesNomeExibicao::curto('João') !== 'João') {
    throw new RuntimeException('Nome único deve permanecer inteiro');
}

echo "PASS tempo na fila e nome curto (Gestão de Expedições)\n";