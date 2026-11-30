<?php
declare(strict_types=1);

/** Registra somente autor, categoria e instante da consulta, sem identificar a ficha. */
final class DashboardConsultaEventService
{
    public function __construct(private PDO $pdo) {}

    public function registrar(string $usuarioId, string $tipo, string $origem, string $nonce): void
    {
        if ($usuarioId === '' || strlen($usuarioId) > 64
            || !in_array($tipo, ['processo', 'parte', 'instituicao'], true)
            || !in_array($origem, ['visualizacao_ficha', 'busca_listagem'], true)
            || !preg_match('/^[a-f0-9]{48}$/D', $nonce)) {
            throw new InvalidArgumentException('Evento de consulta inválido.');
        }
        // Exige transação própria para que o início de cobertura nunca seja
        // gravado sem o evento que o originou.
        if ($this->pdo->inTransaction()) {
            throw new LogicException('Registro de consulta exige conexão sem transação ativa.');
        }
        $this->pdo->beginTransaction();
        try {
            $clock = $this->pdo->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
            if (!is_string($clock) || $clock === '') throw new RuntimeException('Relógio do banco indisponível.');
            $key = hash('sha256', $nonce);
            $event = $this->pdo->prepare('INSERT INTO dashboard2_consultas_eventos (evento_chave, usuario_id, tipo, evento_origem, ocorrido_em_utc) VALUES (?, ?, ?, ?, ?)');
            try {
                $event->execute([$key, $usuarioId, $tipo, $origem, $clock]);
            } catch (PDOException $e) {
                if (($e->errorInfo[0] ?? null) !== '23000' || (int) ($e->errorInfo[1] ?? 0) !== 1062) throw $e;
                $existing = $this->pdo->prepare('SELECT usuario_id, tipo, evento_origem, ocorrido_em_utc FROM dashboard2_consultas_eventos WHERE evento_chave = ? FOR UPDATE');
                $existing->execute([$key]);
                $record = $existing->fetch(PDO::FETCH_ASSOC);
                $coverageQuery = $this->pdo->prepare('SELECT coverage_started_at_utc FROM dashboard2_metric_coverage WHERE metric_key = ? FOR UPDATE');
                $coverageQuery->execute(['consultas_realizadas']);
                $existingCoverage = $coverageQuery->fetchColumn();
                if (!is_array($record) || $record['usuario_id'] !== $usuarioId || $record['tipo'] !== $tipo || $record['evento_origem'] !== $origem
                    || !is_string($existingCoverage) || $existingCoverage > $record['ocorrido_em_utc']) {
                    throw new RuntimeException('Chave de evento ou cobertura incompatível.');
                }
                $this->pdo->commit();
                return;
            }
            $coverageQuery = $this->pdo->prepare('SELECT coverage_started_at_utc FROM dashboard2_metric_coverage WHERE metric_key = ? FOR UPDATE');
            $coverageQuery->execute(['consultas_realizadas']);
            if ($coverageQuery->fetchColumn() === false) {
                $other = $this->pdo->prepare('SELECT 1 FROM dashboard2_consultas_eventos WHERE evento_chave <> ? LIMIT 1');
                $other->execute([$key]);
                if ($other->fetchColumn() !== false) throw new RuntimeException('Cobertura ausente para eventos existentes.');
            }
            // Chamadas concorrentes podem confirmar fora da ordem do relógio.
            $coverage = $this->pdo->prepare(
                'INSERT INTO dashboard2_metric_coverage (metric_key, coverage_started_at_utc) VALUES (?, ?) '
                . 'ON DUPLICATE KEY UPDATE coverage_started_at_utc = LEAST(coverage_started_at_utc, ?)'
            );
            $coverage->execute(['consultas_realizadas', $clock, $clock]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }
}
