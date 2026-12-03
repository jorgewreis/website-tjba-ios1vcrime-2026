<?php
declare(strict_types=1);

/**
 * Chaves de página da Gestão de Expedições (frame.php?page=).
 * Operação: Cartório e Gabinete. Administração: somente ADMIN/CHEFIA.
 */
final class GestaoExpedicoesPages
{
    /** @var array<string, string> */
    public const OPERATIONAL = [
        'gestaoexpedicoes' => 'gestao-expedicoes-shell.php',
        'gestaoexpedicoescreate' => 'gestao-expedicoes-shell.php',
        'gestaoexpedicoesdetalhe' => 'gestao-expedicoes-shell.php',
    ];

    /** @var array<string, string> */
    public const ADMINISTRATIVE = [
        'gestaoexpedicoesverbos' => 'gestao-expedicoes-shell.php',
        'gestaoexpedicoescategorias' => 'gestao-expedicoes-shell.php',
        'gestaoexpedicoestipos' => 'gestao-expedicoes-shell.php',
        'gestaoexpedicoesdestinos' => 'gestao-expedicoes-shell.php',
        'gestaoexpedicoesmeios' => 'gestao-expedicoes-shell.php',
        'gestaoexpedicoesregras' => 'gestao-expedicoes-shell.php',
        'gestaoexpedicoesregrasetapas' => 'gestao-expedicoes-shell.php',
    ];

    /**
     * REI-543: o módulo está desativado antes da retirada. Para reativar,
     * defina GESTAO_EXPEDICOES_ENABLED=1 no .env.
     */
    public static function enabled(): bool
    {
        $raw = function_exists('envValue')
            ? envValue('GESTAO_EXPEDICOES_ENABLED', '0')
            : getenv('GESTAO_EXPEDICOES_ENABLED');

        return in_array(strtolower(trim((string) $raw)), ['1', 'true', 'yes', 'on'], true);
    }

    /** @return array<string, string> */
    public static function viewPaths(): array
    {
        return self::OPERATIONAL + self::ADMINISTRATIVE;
    }

    /** @return list<string> */
    public static function operationalKeys(): array
    {
        return array_keys(self::OPERATIONAL);
    }

    /** @return list<string> */
    public static function administrativeKeys(): array
    {
        return array_keys(self::ADMINISTRATIVE);
    }

    /** @return list<string> */
    public static function allKeys(): array
    {
        return array_keys(self::viewPaths());
    }
}
