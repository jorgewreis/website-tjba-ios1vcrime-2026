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
