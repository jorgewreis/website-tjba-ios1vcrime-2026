<?php
declare(strict_types=1);

/** Registra somente autor, categoria e instante da consulta, sem identificar a ficha. */
final class DashboardConsultaEventService
{
    public function __construct(private PDO $pdo) {}

    public function registrar(string $usuarioId, string $tipo, string $nonce): void
    {
        if ($usuarioId === '' || strlen($usuarioId) > 64
            || !in_array($tipo, ['processo', 'parte', 'instituicao'], true)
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
            $event = $this->pdo->prepare('INSERT INTO dashboard2_consultas_eventos (evento_chave, usuario_id, tipo, ocorrido_em_utc) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE id=id');
            $event->execute([$key, $usuarioId, $tipo, $clock]);
            $existing = $this->pdo->prepare('SELECT usuario_id, tipo FROM dashboard2_consultas_eventos WHERE evento_chave = ?');
            $existing->execute([$key]);
            $record = $existing->fetch(PDO::FETCH_ASSOC);
            if (!is_array($record) || $record['usuario_id'] !== $usuarioId || $record['tipo'] !== $tipo) {
                throw new RuntimeException('Chave de evento incompatível.');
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
