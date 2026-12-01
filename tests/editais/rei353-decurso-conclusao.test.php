<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/services/EditaisService.php';

/**
 * REI-353: concluir a subtarefa de decurso não pode morrer em TypeError
 * e deve respeitar as validações de publicação e de prazo.
 */
function rei353Check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

date_default_timezone_set('America/Bahia');

$rei353Warnings = [];
set_error_handler(static function (int $severity, string $message) use (&$rei353Warnings): bool {
    if ((error_reporting() & $severity) === 0) {
        return false;
    }
    $rei353Warnings[] = $message;

    return true;
});

function rei353Pdo(): PDO
{
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->sqliteCreateFunction('NOW', static fn (): string => date('Y-m-d H:i:s'));
    $pdo->sqliteCreateCollation('utf8mb4_unicode_ci', static fn (string $left, string $right): int => strcmp($left, $right));
    $pdo->exec('CREATE TABLE processos (id TEXT PRIMARY KEY, classe_id TEXT, numero_processo TEXT)');
    $pdo->exec('CREATE TABLE classes (id TEXT PRIMARY KEY, nome TEXT, codigo TEXT)');
    $pdo->exec('CREATE TABLE editais (id TEXT PRIMARY KEY, processo_id TEXT, tipo_edital TEXT, prazo_dias INTEGER, data_publicacao TEXT, data_inicio_contagem TEXT, data_decurso_prazo TEXT, status TEXT, observacoes TEXT, updated_at TEXT)');
    $pdo->exec('CREATE TABLE editais_subtarefas (id TEXT PRIMARY KEY, edital_id TEXT, tipo TEXT, ordem INTEGER, status TEXT, dados_especificos TEXT, created_at TEXT, updated_at TEXT)');
    $pdo->exec('CREATE TABLE usuarios (id_usuario TEXT PRIMARY KEY, nome TEXT, sobrenome TEXT, email TEXT)');
    $pdo->exec("INSERT INTO usuarios VALUES ('user-1', 'Teste', 'Usuário', '')");
    $pdo->exec('CREATE TABLE tarefa_movimentacoes (id INTEGER PRIMARY KEY AUTOINCREMENT, entidade_tipo TEXT, entidade_id TEXT, subtarefa_id TEXT, evento TEXT, etapa TEXT, status_anterior TEXT, status_novo TEXT, usuario_id TEXT, responsavel_usuario_id TEXT, responsavel_anterior_usuario_id VARCHAR(128) NULL, processo_id TEXT, origem_alocacao VARCHAR(16) NULL, regra_alocacao VARCHAR(120) NULL, ocorrido_em_utc TEXT, expires_at_utc TEXT, chave_idempotencia TEXT UNIQUE)');
    $pdo->exec('CREATE TABLE editais_alocados (id TEXT PRIMARY KEY, edital_id TEXT, usuario_id TEXT, tipo TEXT, created_at TEXT)');
    $pdo->exec("INSERT INTO processos VALUES ('p1', NULL, '0001234-56.2026.8.05.0001')");

    return $pdo;
}

function rei353Dia(string $modificador): string
{
    return (new DateTimeImmutable('today'))->modify($modificador)->format('Y-m-d');
}

function rei353Semear(PDO $pdo, int $prazoDias, ?string $dataPublicacao, ?string $dataDecurso, string $statusPublicacao, string $statusDecurso = 'em_andamento'): void
{
    $insertEdital = $pdo->prepare('INSERT INTO editais VALUES (?, ?, ?, ?, ?, ?, ?, ?, NULL, NULL)');
    $insertEdital->execute(['e1', 'p1', 'Citação', $prazoDias, $dataPublicacao, $dataPublicacao, $dataDecurso, 'aguardando decurso']);
    $insertSub = $pdo->prepare('INSERT INTO editais_subtarefas VALUES (?, ?, ?, ?, ?, ?, NULL, NULL)');
    $insertSub->execute(['pub-1', 'e1', 'certificacao_publicacao', 1, $statusPublicacao, $dataPublicacao !== null ? json_encode(['data_publicacao' => $dataPublicacao]) : null]);
    $insertSub->execute(['dec-1', 'e1', 'certificacao_decurso_prazo', 2, $statusDecurso, null]);
}

function rei353Estado(PDO $pdo): array
{
    return [
        'edital' => $pdo->query("SELECT status, data_publicacao, data_decurso_prazo FROM editais WHERE id = 'e1'")->fetch(PDO::FETCH_ASSOC),
        'publicacao' => $pdo->query("SELECT status FROM editais_subtarefas WHERE id = 'pub-1'")->fetchColumn(),
        'decurso' => $pdo->query("SELECT status FROM editais_subtarefas WHERE id = 'dec-1'")->fetchColumn(),
        'eventos' => (int) $pdo->query('SELECT COUNT(*) FROM tarefa_movimentacoes')->fetchColumn(),
    ];
}

$pdo = rei353Pdo();
rei353Semear($pdo, 5, rei353Dia('-10 days'), rei353Dia('-1 day'), 'concluida');
$antes = rei353Estado($pdo);
try {
    $resultado = (new EditaisService($pdo))->concluirSubtarefa('dec-1', null, 'user-1');
} catch (TypeError $erro) {
    $avisos = $rei353Warnings === [] ? '' : ' Avisos: ' . implode(' | ', $rei353Warnings);
    throw new RuntimeException('TypeError ao concluir o decurso: ' . $erro->getMessage() . $avisos, 0, $erro);
}
rei353Check($rei353Warnings === [], 'conclusão do decurso emitiu aviso: ' . implode(' | ', $rei353Warnings));
rei353Check(($resultado['tarefa_principal_concluida'] ?? false) === true, 'decurso decorrido não concluiu a tarefa principal');
rei353Check(str_contains((string) ($resultado['tarefa_principal_mensagem'] ?? ''), '0001234-56.2026.8.05.0001'), 'mensagem da conclusão não identificou o processo');
$depois = rei353Estado($pdo);
rei353Check($depois['decurso'] === 'concluida', 'subtarefa de decurso não foi concluída');
rei353Check($depois['publicacao'] === 'concluida', 'conclusão do decurso alterou a publicação');
rei353Check($depois['edital']['status'] === 'concluída', 'edital não foi concluído após o decurso');
rei353Check($depois['eventos'] >= 1, 'conclusão do decurso não registrou movimentação');
rei353Check(!$pdo->inTransaction(), 'conclusão do decurso deixou transação aberta');

$pdo = rei353Pdo();
rei353Semear($pdo, 5, rei353Dia('-1 day'), rei353Dia('today'), 'concluida');
$antes = rei353Estado($pdo);
try {
    (new EditaisService($pdo))->concluirSubtarefa('dec-1', null, 'user-1');
    throw new RuntimeException('Decurso no próprio dia do vencimento foi aceito.');
} catch (InvalidArgumentException $erro) {
    rei353Check(str_contains($erro->getMessage(), 'ainda não decorreu'), 'rejeição inesperada do prazo: ' . $erro->getMessage());
}
rei353Check(rei353Estado($pdo) === $antes, 'prazo ainda não decorrido alterou o edital');
rei353Check(!$pdo->inTransaction(), 'rejeição do prazo deixou transação aberta');

$pdo = rei353Pdo();
rei353Semear($pdo, 5, rei353Dia('-10 days'), rei353Dia('-1 day'), 'em_andamento');
$antes = rei353Estado($pdo);
try {
    (new EditaisService($pdo))->concluirSubtarefa('dec-1', null, 'user-1');
    throw new RuntimeException('Decurso sem publicação concluída foi aceito.');
} catch (InvalidArgumentException $erro) {
    rei353Check(str_contains($erro->getMessage(), 'publicação'), 'rejeição inesperada da publicação: ' . $erro->getMessage());
}
rei353Check(rei353Estado($pdo) === $antes, 'publicação pendente alterou o edital');
rei353Check(!$pdo->inTransaction(), 'rejeição da publicação deixou transação aberta');

$pdo = rei353Pdo();
rei353Semear($pdo, 0, rei353Dia('-10 days'), rei353Dia('-1 day'), 'concluida');
$antes = rei353Estado($pdo);
try {
    (new EditaisService($pdo))->concluirSubtarefa('dec-1', null, 'user-1');
    throw new RuntimeException('Decurso sem prazo definido foi aceito.');
} catch (InvalidArgumentException $erro) {
    rei353Check(str_contains($erro->getMessage(), 'sem prazo'), 'rejeição inesperada do prazo ausente: ' . $erro->getMessage());
}
rei353Check(rei353Estado($pdo) === $antes, 'prazo ausente alterou o edital');

rei353Check($rei353Warnings === [], 'o fluxo de decurso emitiu aviso: ' . implode(' | ', $rei353Warnings));
echo "REI-353: conclusão do decurso, prazo vigente, publicação pendente e prazo ausente passaram em SQLite memória.\n";
