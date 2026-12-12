<?php
declare(strict_types=1);

/** Catálogo de origem do número CNJ; não identifica a unidade de tramitação atual. */
final class OrigemCnjCatalogo
{
    /**
     * @return array{nome: string, tipo: string, fonte: string, fonte_url: string, data_referencia: string, carater: string}|null
     */
    public static function localizar(string $segmento, string $tribunal, string $unidade): ?array
    {
        if (preg_match('/^[1-9]$/D', $segmento) !== 1
            || preg_match('/^[0-9]{2}$/D', $tribunal) !== 1
            || preg_match('/^[0-9]{4}$/D', $unidade) !== 1) {
            return null;
        }

        $arquivo = dirname(__DIR__) . '/DataJud/catalogo-origem-cnj.php';
        if (!is_file($arquivo)) return null;
        $origens = require $arquivo;
        if (!is_array($origens)) return null;
        $origem = $origens[$segmento . ':' . $tribunal . ':' . $unidade] ?? null;
        if (!is_array($origem)) return null;
        foreach (['nome', 'tipo', 'fonte', 'fonte_url', 'data_referencia', 'carater'] as $campo) {
            if (!isset($origem[$campo]) || !is_string($origem[$campo]) || trim($origem[$campo]) === '') return null;
        }
        return $origem;
    }
}
