<?php
declare(strict_types=1);

/**
 * Persistência tipada da trilha operacional. Não armazena payload, nomes ou identificadores de processo oficiais.
 * Quem chama deve inserir dentro da mesma transação da mutação da tarefa.
 */
final class TaskMovementEventRepository
{
    private const ENTITIES = [
        'carta_expedida', 'carta_recebida', 'guia', 'oficio_cartorio',
        'oficio_gabinete', 'edital', 'audiencia', 'monitoramento_eletronico',
        'cejusc_registro',
    ];
    private const EVENTS = ['created', 'status_changed', 'stage_started', 'stage_completed', 'assigned', 'updated', 'cancelled', 'deleted'];

    public function record(PDO $pdo, array $event): void
    {
        if (!$pdo->inTransaction()) {
            throw new LogicException('Evento de tarefa deve compartilhar a transação da mutação.');
        }
        $allowedFields = [
            'entity_type', 'entity_id', 'subtask_id', 'event', 'stage', 'from', 'to',
            'user_id', 'responsible_user_id', 'previous_responsible_user_id', 'process_id',
            'allocation_source', 'allocation_rule', 'occurred_at_utc', 'idempotency_key',
        ];
        if (array_diff(array_keys($event), $allowedFields) !== []) {
            throw new InvalidArgumentException('Campo não permitido no evento operacional.');
        }
        $entityType = $this->requiredCode($event, 'entity_type', 32);
        if (!in_array($entityType, self::ENTITIES, true)) throw new InvalidArgumentException('Tipo de entidade inválido.');
        $eventType = $this->requiredCode($event, 'event', 24);
        if (!in_array($eventType, self::EVENTS, true)) throw new InvalidArgumentException('Tipo de evento inválido.');
        $entityId = $this->requiredOpaqueId($event, 'entity_id', 64);
        $subtaskId = $this->optionalOpaqueId($event, 'subtask_id', 64);
        $stage = $this->optionalCode($event, 'stage', 64);
        $before = $this->optionalCode($event, 'from', 48);
        $after = $this->optionalCode($event, 'to', 48);
        $userId = $this->requiredOpaqueId($event, 'user_id', 128);
        $responsibleId = $this->optionalOpaqueId($event, 'responsible_user_id', 128);
        $previousResponsibleId = $this->optionalOpaqueId($event, 'previous_responsible_user_id', 128);
        $processId = $this->optionalOpaqueId($event, 'process_id', 128);
        $allocationSource = $this->optionalCode($event, 'allocation_source', 16);
        $allocationRule = $this->optionalRuleCode($event['allocation_rule'] ?? null);
        if ($allocationSource !== null && !in_array($allocationSource, ['rule','manual','automatic'], true)) {
            throw new InvalidArgumentException('Origem de alocação inválida.');
        }
        if (($allocationSource === 'rule') !== ($allocationRule !== null)) {
            throw new InvalidArgumentException('A atribuição por regra precisa registrar o código da regra.');
        }
        if ($eventType !== 'assigned' && ($allocationSource !== null || $allocationRule !== null || $previousResponsibleId !== null)) {
            throw new InvalidArgumentException('Contexto de alocação só pode acompanhar eventos assigned.');
        }
        $key = $event['idempotency_key'] ?? null;
        if (!is_string($key) || !preg_match('/^[a-f0-9]{64}$/D', $key)) {
            throw new InvalidArgumentException('Chave de idempotência SHA-256 inválida.');
        }
        $occurred = $this->utcDateTime($event['occurred_at_utc'] ?? null);
        $expiryYear = (int)$occurred->format('Y') + 1;
        $expiryMonth = (int)$occurred->format('n');
        $expiryDay = (int)$occurred->format('j');
        $lastDayOfExpiryMonth = (int)$occurred->setDate($expiryYear, $expiryMonth, 1)->modify('last day of this month')->format('j');
        $expires = $occurred->setDate($expiryYear, $expiryMonth, min($expiryDay, $lastDayOfExpiryMonth));

        $this->assertReferenceExists($pdo, 'usuarios', 'id_usuario', $userId, 'Usuário ator');
        if ($responsibleId !== null) $this->assertReferenceExists($pdo, 'usuarios', 'id_usuario', $responsibleId, 'Usuário responsável');
        if ($previousResponsibleId !== null) $this->assertReferenceExists($pdo, 'usuarios', 'id_usuario', $previousResponsibleId, 'Responsável anterior');
        if ($processId !== null) $this->assertReferenceExists($pdo, 'processos', 'id', $processId, 'Processo');

        $values = [
            'entidade_tipo'=>$entityType, 'entidade_id'=>$entityId, 'subtarefa_id'=>$subtaskId,
            'evento'=>$eventType, 'etapa'=>$stage, 'status_anterior'=>$before, 'status_novo'=>$after,
            'usuario_id'=>$userId, 'responsavel_usuario_id'=>$responsibleId,
            'responsavel_anterior_usuario_id'=>$previousResponsibleId, 'processo_id'=>$processId,
            'origem_alocacao'=>$allocationSource, 'regra_alocacao'=>$allocationRule,
            'ocorrido_em_utc'=>$occurred->format('Y-m-d H:i:s.u'), 'expires_at_utc'=>$expires->format('Y-m-d H:i:s.u'),
            'chave_idempotencia'=>$key,
        ];
        $insert = $pdo->prepare('INSERT INTO tarefa_movimentacoes (entidade_tipo,entidade_id,subtarefa_id,evento,etapa,status_anterior,status_novo,usuario_id,responsavel_usuario_id,responsavel_anterior_usuario_id,processo_id,origem_alocacao,regra_alocacao,ocorrido_em_utc,expires_at_utc,chave_idempotencia) VALUES (:entidade_tipo,:entidade_id,:subtarefa_id,:evento,:etapa,:status_anterior,:status_novo,:usuario_id,:responsavel_usuario_id,:responsavel_anterior_usuario_id,:processo_id,:origem_alocacao,:regra_alocacao,:ocorrido_em_utc,:expires_at_utc,:chave_idempotencia)');
        try {
            $insert->execute($values);
        } catch (PDOException $exception) {
            if (!$this->isDuplicate($exception)) throw $exception;
            $select = $pdo->prepare('SELECT entidade_tipo,entidade_id,subtarefa_id,evento,etapa,status_anterior,status_novo,usuario_id,responsavel_usuario_id,responsavel_anterior_usuario_id,processo_id,origem_alocacao,regra_alocacao,ocorrido_em_utc,expires_at_utc FROM tarefa_movimentacoes WHERE chave_idempotencia=? FOR UPDATE');
            $select->execute([$key]);
            $existing = $select->fetch(PDO::FETCH_ASSOC);
            if (!$existing || !$this->sameEvent($existing, $values)) {
                throw new LogicException('Chave de idempotência já utilizada por outro evento.', 0, $exception);
            }
        }
    }

    private function assertReferenceExists(PDO $pdo, string $table, string $column, string $id, string $label): void
    {
        // Table/column names are closed constants above, values are always bound.
        $statement = $pdo->prepare("SELECT 1 FROM `{$table}` WHERE `{$column}`=? LIMIT 1");
        $statement->execute([$id]);
        if ($statement->fetchColumn() === false) throw new InvalidArgumentException("{$label} relacionado não existe.");
    }

    private function sameEvent(array $existing, array $values): bool
    {
        foreach ($values as $field => $value) {
            if ($field === 'chave_idempotencia') continue;
            $stored = $existing[$field] ?? null;
            if (in_array($field, ['subtarefa_id','etapa','status_anterior','status_novo','responsavel_usuario_id','responsavel_anterior_usuario_id','processo_id','origem_alocacao','regra_alocacao'], true)
                && ($stored === '' || $stored === null) && $value === null) continue;
            if ((string)$stored !== (string)$value) return false;
        }
        return true;
    }

    private function isDuplicate(PDOException $exception): bool
    {
        return (string)$exception->getCode() === '23000' && (int)($exception->errorInfo[1] ?? 0) === 1062;
    }

    private function requiredCode(array $event, string $key, int $max): string
    {
        $value = $event[$key] ?? null;
        if (!is_string($value) || strlen($value) > $max || !preg_match('/^[a-z][a-z0-9_]*$/D', $value)) {
            throw new InvalidArgumentException("Código {$key} inválido.");
        }
        return $value;
    }

    private function optionalCode(array $event, string $key, int $max): ?string
    {
        if (!array_key_exists($key, $event) || $event[$key] === null || $event[$key] === '') return null;
        return $this->requiredCode($event, $key, $max);
    }

    private function optionalRuleCode(mixed $value): ?string
    {
        if ($value === null || $value === '') return null;
        if (!is_string($value) || trim($value) !== $value || strlen($value) > 120 || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]*$/D', $value)) {
            throw new InvalidArgumentException('Código de regra de alocação inválido.');
        }
        return $value;
    }

    private function requiredOpaqueId(array $event, string $key, int $max): string
    {
        $value = $event[$key] ?? null;
        if (!is_string($value) || trim($value) === '' || strlen($value) > $max || preg_match('/[\x00-\x1f\x7f]/', $value)) {
            throw new InvalidArgumentException("Identificador {$key} inválido.");
        }
        return $value;
    }

    private function optionalOpaqueId(array $event, string $key, int $max): ?string
    {
        if (!array_key_exists($key, $event) || $event[$key] === null || $event[$key] === '') return null;
        return $this->requiredOpaqueId($event, $key, $max);
    }

    private function utcDateTime(mixed $value): DateTimeImmutable
    {
        if (!is_string($value) || $value === '') throw new InvalidArgumentException('Instante UTC inválido.');
        try { $date = new DateTimeImmutable($value); } catch (Throwable $e) { throw new InvalidArgumentException('Instante UTC inválido.', 0, $e); }
        if ($date->getOffset() !== 0) throw new InvalidArgumentException('O instante deve ser UTC.');
        return $date->setTimezone(new DateTimeZone('UTC'));
    }
}
