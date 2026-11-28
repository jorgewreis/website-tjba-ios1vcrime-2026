<?php
declare(strict_types=1);

require_once __DIR__.'/../repositories/CartasExpedidasSubtarefasRepository.php';
require_once __DIR__.'/../repositories/CartasRecebidasSubtarefasRepository.php';

final class CartasReinicioService
{
    private const DEFINITIONS = [
        'expedidas' => ['parent' => 'cartas_expedidas', 'table' => 'cartas_expedidas_subtarefas', 'fk' => 'carta_expedida_id', 'first' => 'aguardando_envio', 'second' => 'aguardando_devolucao', 'status' => 'em_andamento'],
        'recebidas' => ['parent' => 'cartas_recebidas', 'table' => 'cartas_recebidas_subtarefas', 'fk' => 'carta_recebida_id', 'first' => 'cumprimento', 'second' => 'devolucao', 'status' => 'aguardando cumprimento'],
    ];

    public static function reiniciar(PDO $pdo, string $module, string $cartaId, string $userId): void
    {
        $meta = self::definition($module, $cartaId);
        if (trim($userId) === '') throw new InvalidArgumentException('Carta ou usuário inválido.');
        $ownsTransaction = !$pdo->inTransaction();

        try {
            if ($ownsTransaction && !$pdo->beginTransaction()) throw new RuntimeException('Não foi possível iniciar o reinício da carta.');
            $st = $pdo->prepare("SELECT id,status FROM `{$meta['parent']}` WHERE id=? FOR UPDATE");
            $st->execute([$cartaId]);
            $carta = $st->fetch(PDO::FETCH_ASSOC);
            if (!$carta) throw new InvalidArgumentException('Carta não encontrada.');

            $status = mb_strtolower(trim((string) $carta['status']), 'UTF-8');
            if ($status === $meta['status'] || ($module === 'expedidas' && $status === 'aguardando envio')) {
                throw new InvalidArgumentException('A carta já está na etapa inicial.');
            }

            $repo = $module === 'expedidas' ? new CartasExpedidasSubtarefasRepository($pdo) : new CartasRecebidasSubtarefasRepository($pdo);
            $existing = $repo->findByCartaId($cartaId);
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
            if ($ownsTransaction && !$pdo->commit()) throw new RuntimeException('Não foi possível confirmar o reinício da carta.');
        } catch (Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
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
