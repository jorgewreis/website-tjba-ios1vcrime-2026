<?php
declare(strict_types=1);
require_once __DIR__ . '/_bootstrap.php';
ApiErrorReporter::register('public/api/gestao-expedicoes/list.php');
gestaoExpedicoesGuard(['gestaoexpedicoes'], false);
require_once dirname(__DIR__, 3) . '/app/access/GestaoExpedicoesScope.php';
header('Content-Type: application/json; charset=UTF-8');
require_once dirname(__DIR__, 3) . '/app/helpers/Conection.php';
try {
    $connection = Conection::getInstance()->getConnection();
    $page = max(1, (int) ($_GET['page'] ?? 1));
    $perPage = 15;
    $scope = GestaoExpedicoesScope::processPredicate($connection, trim((string) ($_SESSION['id_usuario'] ?? '')));
    $where = ['1=1', $scope['sql']];
    $params = $scope['params'];
    $situacao = trim((string) ($_GET['status'] ?? ''));
    if (in_array($situacao, ['em_andamento', 'concluida', 'cancelada'], true)) { $where[] = 'e.situacao = :situacao'; $params[':situacao'] = $situacao; }
    $tipo = trim((string) ($_GET['tipo'] ?? ''));
    if (preg_match('/^ECA-[A-Z0-9]{26}$/', $tipo)) { $where[] = 'e.categoria_id = :categoria'; $params[':categoria'] = $tipo; }
    elseif (preg_match('/^EGR-[A-Z0-9]{26}$/', $tipo)) { $where[] = 'e.regra_id = :regra'; $params[':regra'] = $tipo; }
    $processo = trim((string) ($_GET['processo'] ?? ''));
    if ($processo !== '') { $where[] = 'p.numero_processo LIKE :processo'; $params[':processo'] = '%' . $processo . '%'; }
    $dueDate = trim((string) ($_GET['vencimento'] ?? ''));
    $today = new DateTimeImmutable('today', new DateTimeZone('America/Bahia'));
    $todayStart = $today->format('Y-m-d 00:00:00');
    $tomorrowStart = $today->modify('+1 day')->format('Y-m-d 00:00:00');
    $nextWeekStart = $today->modify('+7 days')->format('Y-m-d 00:00:00');
    if ($dueDate === 'vencido') { $where[] = 'due.vencimento_em < :due_today'; $params[':due_today'] = $todayStart; }
    elseif ($dueDate === 'hoje') { $where[] = 'due.vencimento_em >= :due_start AND due.vencimento_em < :due_end'; $params[':due_start'] = $todayStart; $params[':due_end'] = $tomorrowStart; }
    elseif ($dueDate === 'proximos_7_dias') { $where[] = 'due.vencimento_em >= :due_start AND due.vencimento_em < :due_end'; $params[':due_start'] = $todayStart; $params[':due_end'] = $nextWeekStart; }
    elseif ($dueDate === 'sem_prazo') { $where[] = 'e.situacao = \'em_andamento\' AND due.vencimento_em IS NULL'; }
    elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dueDate)) { $where[] = 'due.vencimento_em >= :due_start AND due.vencimento_em < :due_end'; $params[':due_start'] = $dueDate . ' 00:00:00'; $params[':due_end'] = (new DateTimeImmutable($dueDate, new DateTimeZone('America/Bahia')))->modify('+1 day')->format('Y-m-d 00:00:00'); }
    $from = ' FROM gestao_expedicoes e JOIN processos p ON p.id=e.processo_id JOIN gestao_expedicoes_categorias c ON c.id=e.categoria_id JOIN gestao_expedicoes_regras_tarefas r ON r.id=e.regra_id LEFT JOIN (SELECT expedicao_id, MIN(vencimento_em) vencimento_em FROM gestao_expedicoes_tarefas WHERE natureza="executavel" AND status IN ("pendente","em_andamento") AND vencimento_em IS NOT NULL GROUP BY expedicao_id) due ON due.expedicao_id=e.id';
    $filterSql = ' WHERE ' . implode(' AND ', $where);
    $count = $connection->prepare('SELECT COUNT(*)' . $from . $filterSql);
    $count->execute($params);
    $total = (int) $count->fetchColumn();
    $sql = 'SELECT e.id, p.numero_processo, c.nome categoria_nome, r.nome regra_nome, e.situacao, e.prioridade, e.iniciada_em, due.vencimento_em, (SELECT COUNT(*) FROM gestao_expedicoes_tarefas t WHERE t.expedicao_id=e.id AND t.natureza="executavel") etapas_total, (SELECT COUNT(*) FROM gestao_expedicoes_tarefas t WHERE t.expedicao_id=e.id AND t.natureza="executavel" AND t.status="concluida") etapas_concluidas, (SELECT t.titulo FROM gestao_expedicoes_tarefas t WHERE t.expedicao_id=e.id AND t.natureza="executavel" AND t.status IN ("pendente","em_andamento") ORDER BY t.ordem LIMIT 1) etapa_atual, (SELECT t.id FROM gestao_expedicoes_tarefas t WHERE t.expedicao_id=e.id AND t.natureza="executavel" AND t.status IN ("pendente","em_andamento") ORDER BY t.ordem LIMIT 1) tarefa_ativa_id, (SELECT t.status FROM gestao_expedicoes_tarefas t WHERE t.expedicao_id=e.id AND t.natureza="executavel" AND t.status IN ("pendente","em_andamento") ORDER BY t.ordem LIMIT 1) status_etapa, (SELECT CONCAT_WS(" ", u.nome, u.sobrenome) FROM gestao_expedicoes_tarefas t JOIN usuarios u ON CONVERT(t.responsavel_id USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(u.id_usuario USING utf8mb4) COLLATE utf8mb4_unicode_ci WHERE t.expedicao_id=e.id AND t.natureza="executavel" AND t.status IN ("pendente","em_andamento") ORDER BY t.ordem LIMIT 1) responsavel_nome' . $from . $filterSql . ' ORDER BY e.iniciada_em DESC, e.id DESC LIMIT :limit OFFSET :offset';
    $query = $connection->prepare($sql);
    foreach ($params as $key => $value) { $query->bindValue($key, $value); }
    $query->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $query->bindValue(':offset', ($page - 1) * $perPage, PDO::PARAM_INT);
    $query->execute();
    echo json_encode(['data' => $query->fetchAll(PDO::FETCH_ASSOC), 'pagination' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'total_pages' => (int) ceil($total / $perPage)]], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    http_response_code(500);
    echo json_encode(['error' => ApiErrorReporter::genericMessage($exception, 'public/api/gestao-expedicoes/list.php')], JSON_UNESCAPED_UNICODE);
}
