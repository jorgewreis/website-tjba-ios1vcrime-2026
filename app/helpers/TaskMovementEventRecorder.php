<?php
declare(strict_types=1);

require_once __DIR__ . '/../repositories/TaskMovementEventRepository.php';

/** Registra somente códigos/IDs e exige transação + ator autenticado. */
final class TaskMovementEventRecorder
{
    private TaskMovementEventRepository $repository;

    public function __construct(?TaskMovementEventRepository $repository = null)
    {
        $this->repository = $repository ?? new TaskMovementEventRepository();
    }

    public function record(PDO $pdo, array $event): void
    {
        $allowed = ['entity_type','entity_id','subtask_id','event','stage','from','to','user_id','responsible_user_id','previous_responsible_user_id','process_id','allocation_source','allocation_rule','occurred_at_utc','idempotency_key'];
        if (array_diff(array_keys($event), $allowed) !== []) {
            throw new InvalidArgumentException('Campo não permitido no evento operacional.');
        }
        $actorId = trim((string) ($event['user_id'] ?? ''));
        if ($actorId === '') {
            throw new InvalidArgumentException('Usuário autenticado necessário para registrar a movimentação.');
        }
        if (!$pdo->inTransaction()) {
            throw new LogicException('Movimentação deve compartilhar a transação da tarefa.');
        }

        foreach (['entity_type','entity_id','event','user_id','idempotency_key'] as $key) {
            if (!isset($event[$key]) || !is_string($event[$key]) || trim($event[$key]) === '') {
                throw new InvalidArgumentException("Campo obrigatório ausente no evento: {$key}.");
            }
        }
        foreach (['entity_type','event','stage','from','to'] as $key) {
            if (isset($event[$key])) $event[$key] = $this->code((string) $event[$key]);
        }
        foreach (['entity_id','subtask_id','user_id','responsible_user_id','previous_responsible_user_id','process_id','allocation_source','allocation_rule'] as $key) {
            if (isset($event[$key])) $event[$key] = trim((string) $event[$key]);
        }
        if (!isset($event['occurred_at_utc'])) {
            $event['occurred_at_utc'] = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');
        }
        $this->repository->record($pdo, $event);
    }

    private function code(string $value): string
    {
        $value = strtolower(trim($value));
        if (function_exists('iconv')) {
            $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
            if (is_string($ascii)) $value = $ascii;
        }
        return trim((string) preg_replace('/[^a-z0-9]+/', '_', $value), '_');
    }
}
