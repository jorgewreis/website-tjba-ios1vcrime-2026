<?php
declare(strict_types=1);

require_once __DIR__.'/../repositories/CartasExpedidasSubtarefasRepository.php';
require_once __DIR__.'/../repositories/CartasRecebidasSubtarefasRepository.php';
require_once __DIR__.'/../helpers/TaskMovementEventRecorder.php';

final class CartasReinicioService
{
    private const DEFINITIONS = [
        'expedidas' => ['parent' => 'cartas_expedidas', 'table' => 'cartas_expedidas_subtarefas', 'fk' => 'carta_expedida_id', 'first' => 'aguardando_envio', 'second' => 'aguardando_devolucao', 'status' => 'em_andamento', 'process_field' => 'processo_origem_id', 'alocados' => 'cartas_expedidas_alocados', 'alocado_fk' => 'carta_expedida_id', 'entity' => 'carta_expedida'],
        'recebidas' => ['parent' => 'cartas_recebidas', 'table' => 'cartas_recebidas_subtarefas', 'fk' => 'carta_recebida_id', 'first' => 'cumprimento', 'second' => 'devolucao', 'status' => 'aguardando cumprimento', 'process_field' => 'processo_origem_id', 'alocados' => 'cartas_recebidas_alocados', 'alocado_fk' => 'carta_recebida_id', 'entity' => 'carta_recebida'],
    ];

    public static function reiniciar(PDO $pdo, string $module, string $cartaId, string $userId): void
    {
        $meta = self::definition($module, $cartaId);
        if (trim($userId) === '') throw new InvalidArgumentException('Carta ou usuário inválido.');
        $ownsTransaction = !$pdo->inTransaction();
        $savepoint = $ownsTransaction ? null : 'carta_reinicio_' . bin2hex(random_bytes(8));

        try {
            if ($ownsTransaction && !$pdo->beginTransaction()) throw new RuntimeException('Não foi possível iniciar o reinício da carta.');
            if (!$ownsTransaction) $pdo->exec('SAVEPOINT ' . $savepoint);
            $lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
            $st = $pdo->prepare("SELECT id,status,`{$meta['process_field']}` AS process_id FROM `{$meta['parent']}` WHERE id=?" . $lock);
            $st->execute([$cartaId]);
            $carta = $st->fetch(PDO::FETCH_ASSOC);
            if (!$carta) throw new InvalidArgumentException('Carta não encontrada.');

            $status = mb_strtolower(trim((string) $carta['status']), 'UTF-8');
            if ($status === $meta['status'] || ($module === 'expedidas' && $status === 'aguardando envio')) {
                throw new InvalidArgumentException('A carta já está na etapa inicial.');
            }

            $repo = $module === 'expedidas' ? new CartasExpedidasSubtarefasRepository($pdo) : new CartasRecebidasSubtarefasRepository($pdo);
            $existing = $repo->findByCartaId($cartaId);
            $beforeByType = [];
            foreach ($existing as $stage) $beforeByType[(string) ($stage['tipo'] ?? '')] = $stage;
            foreach ([$meta['first'], $meta['second']] as $i => $type) {
                $matches = array_filter($existing, static fn(array $row): bool => ($row['tipo'] ?? '') === $type && (int) ($row['ordem'] ?? 0) === $i + 1);
                if (!$matches) $repo->create($cartaId, $type, $i + 1, $i === 0 ? 'em_andamento' : 'pendente', null);
            }

            $st = $pdo->prepare("SELECT id,tipo,ordem,status,dados_especificos,created_at,updated_at FROM `{$meta['table']}` WHERE `{$meta['fk']}`=? AND tipo IN (?,?) ORDER BY ordem,id FOR UPDATE");
            $st->execute([$cartaId, $meta['first'], $meta['second']]);
            $subtasks = $st->fetchAll(PDO::FETCH_ASSOC);
            if (count($subtasks) !== 2) throw new RuntimeException('Não foi possível preservar as etapas da carta.');

            $snapshot = json_encode(['version' => 1, 'subtasks' => $subtasks], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $historyId = self::uuid();
            $st = $pdo->prepare('INSERT INTO cartas_reinicio_historico (id,carta_id,modulo,reiniciada_por,dados_json,reiniciada_em) VALUES (?,?,?,?,?,NOW())');
            $st->execute([$historyId, $cartaId, $module, $userId, $snapshot]);

            $st = $pdo->prepare("UPDATE `{$meta['table']}` SET status=CASE WHEN tipo=? THEN 'em_andamento' ELSE 'pendente' END,dados_especificos=NULL,updated_at=NOW() WHERE `{$meta['fk']}`=? AND tipo IN (?,?)");
            $st->execute([$meta['first'], $cartaId, $meta['first'], $meta['second']]);
            $st = $pdo->prepare("UPDATE `{$meta['parent']}` SET status=?,atualizado_por=?,updated_at=NOW() WHERE id=?");
            $st->execute([$meta['status'], $userId, $cartaId]);
            $responsibleId = self::responsibleUserId($pdo, $meta, $cartaId);
            $processId = trim((string) ($carta['process_id'] ?? ''));
            $processId = $processId !== '' ? $processId : null;
            foreach ($subtasks as $stage) {
                $type = (string) ($stage['tipo'] ?? '');
                $beforeStatus = (string) ($beforeByType[$type]['status'] ?? '');
                if ($type === $meta['first']) {
                    if (strtolower(trim($beforeStatus)) !== 'em_andamento') {
                        self::recordMovement($pdo, $meta, $historyId, $cartaId, (string) ($stage['id'] ?? ''), 'stage_started', $type, $beforeStatus !== '' ? $beforeStatus : null, 'em_andamento', $userId, $responsibleId, $processId);
                    }
                } elseif ($beforeStatus !== '' && strtolower(trim($beforeStatus)) !== 'pendente') {
                    self::recordMovement($pdo, $meta, $historyId, $cartaId, (string) ($stage['id'] ?? ''), 'status_changed', $type, $beforeStatus, 'pendente', $userId, $responsibleId, $processId);
                }
            }
            if (strcasecmp(trim((string) ($carta['status'] ?? '')), trim($meta['status'])) !== 0) {
                self::recordMovement($pdo, $meta, $historyId, $cartaId, null, 'status_changed', 'cadastro', (string) ($carta['status'] ?? ''), $meta['status'], $userId, $responsibleId, $processId);
            }
            if ($ownsTransaction && !$pdo->commit()) throw new RuntimeException('Não foi possível confirmar o reinício da carta.');
            if (!$ownsTransaction) $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                if ($ownsTransaction) $pdo->rollBack();
                else {
                    $pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                    $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
                }
            }
            throw $e;
        }
    }

    private static function responsibleUserId(PDO $pdo, array $meta, string $cartaId): ?string
    {
        $statement = $pdo->prepare("SELECT usuario_id FROM `{$meta['alocados']}` WHERE `{$meta['alocado_fk']}`=? ORDER BY created_at,id LIMIT 1");
        $statement->execute([$cartaId]);
        $id = trim((string) ($statement->fetchColumn() ?: ''));
        return $id !== '' ? $id : null;
    }

    private static function recordMovement(PDO $pdo, array $meta, string $operationId, string $entityId, ?string $subtaskId, string $event, ?string $stage, ?string $from, ?string $to, string $actorId, ?string $responsibleId, ?string $processId): void
    {
        $occurredAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\\TH:i:s.u\\Z');
        $key = hash('sha256', implode('|', [$operationId, $meta['entity'], $entityId, $subtaskId ?? '', $event, $stage ?? '', $from ?? '', $to ?? '', $actorId]));
        (new TaskMovementEventRecorder())->record($pdo, [
            'entity_type' => $meta['entity'], 'entity_id' => $entityId, 'subtask_id' => $subtaskId,
            'event' => $event, 'stage' => $stage, 'from' => $from, 'to' => $to,
            'user_id' => $actorId, 'responsible_user_id' => $responsibleId,
            'process_id' => $processId, 'occurred_at_utc' => $occurredAt, 'idempotency_key' => $key,
        ]);
    }

    /** @return list<array<string,mixed>> */
    public static function historico(PDO $pdo, string $module, string $cartaId): array
    {
        self::definition($module, $cartaId);
        $st = $pdo->prepare("SELECT h.id,h.modulo,COALESCE(NULLIF(TRIM(CONCAT_WS(' ',NULLIF(TRIM(u.nome),''),NULLIF(TRIM(u.sobrenome),''))),''),'Usuário indisponível') AS reiniciada_por_nome,h.dados_json,h.reiniciada_em FROM cartas_reinicio_historico h LEFT JOIN usuarios u ON u.id_usuario=h.reiniciada_por WHERE h.carta_id=? AND h.modulo=? ORDER BY h.reiniciada_em DESC,h.id DESC");
        $st->execute([$cartaId, $module]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $decoded = json_decode((string) $row['dados_json'], true, 512, JSON_THROW_ON_ERROR);
            $row['dados'] = $decoded;
            unset($row['dados_json']);
        }
        unset($row);
        return $rows;
    }

    public static function excluirHistorico(PDO $pdo, string $module, string $cartaId): void
    {
        self::definition($module, $cartaId);
        $st = $pdo->prepare('DELETE FROM cartas_reinicio_historico WHERE carta_id=? AND modulo=?');
        $st->execute([$cartaId, $module]);
    }

    private static function definition(string $module, string $cartaId): array
    {
        if (!isset(self::DEFINITIONS[$module]) || trim($cartaId) === '') throw new InvalidArgumentException('Carta ou módulo inválido.');
        return self::DEFINITIONS[$module];
    }

    private static function uuid(): string
    {
        $hex = bin2hex(random_bytes(16));
        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20);
    }
}
