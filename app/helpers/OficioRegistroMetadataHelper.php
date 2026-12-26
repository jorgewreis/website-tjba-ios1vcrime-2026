<?php
declare(strict_types=1);

/**
 * Quem está vendo a lista e formatação de datas do histórico dos registros.
 */
final class OficioRegistroMetadataHelper
{
    /**
     * @return array{usuario_id: string, perfis: list<string>}
     */
    public static function viewerContextFromSession(): array
    {
        $usuarioId = isset($_SESSION['id_usuario']) ? trim((string) $_SESSION['id_usuario']) : '';
        $perfis = [];
        if ($usuarioId !== '') {
            require_once __DIR__ . '/UsuarioPerfisAutorizacao.php';
            $perfis = UsuarioPerfisAutorizacao::perfisDoUsuario($usuarioId);
        }

        return [
            'usuario_id' => $usuarioId,
            'perfis' => $perfis,
        ];
    }

    public static function formatarDataHora(?string $mysqlDt): string
    {
        if ($mysqlDt === null || trim($mysqlDt) === '') {
            return '—';
        }
        $t = strtotime($mysqlDt);

        return $t !== false ? date('d/m/Y \à\s H:i:s', $t) : trim($mysqlDt);
    }

    /** Data sem hora (linha de atualização/cancelamento na listagem). */
    public static function formatarData(?string $mysqlDt): string
    {
        if ($mysqlDt === null || trim($mysqlDt) === '') {
            return '—';
        }
        $t = strtotime($mysqlDt);

        return $t !== false ? date('d/m/Y', $t) : trim($mysqlDt);
    }
}
