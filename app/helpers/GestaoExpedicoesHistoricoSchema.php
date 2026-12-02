<?php
declare(strict_types=1);

final class GestaoExpedicoesHistoricoSchema
{
    public const MENSAGEM_INDISPONIVEL = 'O cadastro da Gestão de Expedições ainda não está disponível neste banco. Tente novamente após a atualização do sistema.';

    public static function garantir(PDO $pdo): void
    {
        if (self::existe($pdo)) {
            return;
        }
        if ($pdo->inTransaction()) {
            throw new RuntimeException(self::MENSAGEM_INDISPONIVEL);
        }

        try {
            $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $pdo->exec(
                    'CREATE TABLE IF NOT EXISTS gestao_expedicoes_historico (
                        id TEXT PRIMARY KEY,
                        ator_id TEXT NOT NULL,
                        entidade_tipo TEXT NOT NULL,
                        entidade_id TEXT NOT NULL,
                        evento TEXT NOT NULL,
                        estado_anterior TEXT NULL,
                        estado_novo TEXT NULL,
                        campos_anteriores TEXT NULL,
                        campos_novos TEXT NULL,
                        ocorrido_em TEXT NOT NULL
                    )'
                );
            } else {
                $pdo->exec(
                    'CREATE TABLE IF NOT EXISTS `gestao_expedicoes_historico` (
                        `id` CHAR(30) NOT NULL PRIMARY KEY,
                        `ator_id` CHAR(30) NOT NULL,
                        `entidade_tipo` VARCHAR(40) NOT NULL,
                        `entidade_id` CHAR(30) NOT NULL,
                        `evento` VARCHAR(80) NOT NULL,
                        `estado_anterior` VARCHAR(80) NULL,
                        `estado_novo` VARCHAR(80) NULL,
                        `campos_anteriores` JSON NULL,
                        `campos_novos` JSON NULL,
                        `ocorrido_em` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        KEY `idx_gestao_expedicoes_historico_entidade` (`entidade_tipo`, `entidade_id`, `ocorrido_em`),
                        KEY `idx_gestao_expedicoes_historico_ator` (`ator_id`, `ocorrido_em`),
                        KEY `idx_gestao_expedicoes_historico_evento` (`evento`, `ocorrido_em`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
                );
            }
        } catch (PDOException $exception) {
            if (self::existe($pdo)) {
                return;
            }
            throw new RuntimeException(self::MENSAGEM_INDISPONIVEL, 0, $exception);
        }

        if (!self::existe($pdo)) {
            throw new RuntimeException(self::MENSAGEM_INDISPONIVEL);
        }
    }

    private static function existe(PDO $pdo): bool
    {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $statement = $pdo->query(
                "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'gestao_expedicoes_historico' LIMIT 1"
            );

            return $statement !== false && $statement->fetchColumn() !== false;
        }

        $statement = $pdo->prepare(
            'SELECT 1 FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :tabela LIMIT 1'
        );
        $statement->execute([':tabela' => 'gestao_expedicoes_historico']);

        return $statement->fetchColumn() !== false;
    }
}
