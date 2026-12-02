<?php

declare(strict_types=1);

require_once __DIR__ . '/../../app/services/GestaoExpedicoesService.php';
require_once __DIR__ . '/../../app/services/GestaoExpedicoesRegrasService.php';
require_once __DIR__ . '/../../app/repositories/GestaoExpedicoesRepository.php';

function filasGeCheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->sqliteCreateFunction('NOW', static fn (): string => '2026-12-02 12:00:00');
$pdo->sqliteCreateFunction('CONCAT_WS', static function (string $separator, mixed ...$values): string {
    return implode($separator, array_values(array_filter($values, static fn ($value): bool => $value !== null && trim((string) $value) !== '')));
}, -1);

$pdo->exec('CREATE TABLE usuarios (id_usuario TEXT PRIMARY KEY, nome TEXT, sobrenome TEXT)');
$pdo->exec('CREATE TABLE classes (id TEXT PRIMARY KEY, codigo TEXT, nome TEXT)');
$pdo->exec('CREATE TABLE processos (id TEXT PRIMARY KEY, numero_processo TEXT, id_setor_responsavel TEXT, classe_id TEXT)');
$pdo->exec('CREATE TABLE setores (id_setor TEXT PRIMARY KEY, nome TEXT, ativo INTEGER, codigo_area TEXT)');
$pdo->exec('CREATE TABLE usuario_setor (usuario TEXT, setor TEXT)');
$pdo->exec('CREATE TABLE gestao_expedicoes_verbos (id TEXT PRIMARY KEY, nome TEXT, ordem INTEGER, ativo INTEGER, created_at TEXT, updated_at TEXT)');
$pdo->exec('CREATE TABLE gestao_expedicoes_categorias (id TEXT PRIMARY KEY, nome TEXT, ordem INTEGER, ativo INTEGER, created_at TEXT, updated_at TEXT)');
$pdo->exec('CREATE TABLE gestao_expedicoes_tipos_tarefa (id TEXT PRIMARY KEY, nome TEXT, ordem INTEGER, ativo INTEGER, created_at TEXT, updated_at TEXT)');
$pdo->exec('CREATE TABLE gestao_expedicoes_destinos (id TEXT PRIMARY KEY, nome TEXT, ordem INTEGER, ativo INTEGER, created_at TEXT, updated_at TEXT)');
$pdo->exec('CREATE TABLE gestao_expedicoes_meios (id TEXT PRIMARY KEY, nome TEXT, ordem INTEGER, ativo INTEGER, created_at TEXT, updated_at TEXT)');
$pdo->exec('CREATE TABLE gestao_expedicoes_historico (id TEXT PRIMARY KEY, ator_id TEXT, entidade_tipo TEXT, entidade_id TEXT, evento TEXT, estado_anterior TEXT, estado_novo TEXT, campos_anteriores TEXT, campos_novos TEXT, ocorrido_em TEXT)');
$pdo->exec('CREATE TABLE gestao_expedicoes_regras_tarefas (id TEXT PRIMARY KEY, categoria_id TEXT, nome TEXT, estrutura TEXT, titulo_tarefa_principal TEXT, estado_inicial_tarefa_principal TEXT, ativo INTEGER, created_at TEXT, updated_at TEXT)');
$pdo->exec('CREATE TABLE gestao_expedicoes_regra_etapas (id TEXT PRIMARY KEY, regra_id TEXT, ordem INTEGER, prazo_dias INTEGER, alocacao_regra_id TEXT, responsavel_id TEXT, verbo_id TEXT, tipo_tarefa_id TEXT, destino_id TEXT, meio_id TEXT, estado_inicial TEXT, prioridade_minima TEXT, area TEXT, created_at TEXT, updated_at TEXT)');
$pdo->exec('CREATE TABLE gestao_expedicoes (id TEXT PRIMARY KEY, processo_id TEXT, categoria_id TEXT, regra_id TEXT, situacao TEXT, prioridade TEXT, criado_por TEXT, iniciada_em TEXT, concluida_em TEXT, cancelada_em TEXT, created_at TEXT, updated_at TEXT)');
$pdo->exec('CREATE TABLE gestao_expedicoes_tarefas (id TEXT PRIMARY KEY, expedicao_id TEXT, regra_id TEXT, etapa_id TEXT, tarefa_pai_id TEXT, ordem INTEGER, natureza TEXT, titulo TEXT, verbo_id TEXT, tipo_tarefa_id TEXT, destino_id TEXT, meio_id TEXT, area TEXT, prazo_dias INTEGER, vencimento_em TEXT, prioridade_minima TEXT, prioridade TEXT, alocacao_regra_id TEXT, responsavel_id TEXT, status TEXT, iniciada_em TEXT, iniciada_por TEXT, concluida_em TEXT, concluida_por TEXT, cancelada_em TEXT, cancelada_por TEXT, created_at TEXT, updated_at TEXT)');

$ator = 'USR-00000000000000000000000001';
$pdo->exec("INSERT INTO usuarios (id_usuario) VALUES ('{$ator}')");
$pdo->exec("INSERT INTO setores VALUES ('SET-CARTORIO', 'Cartório', 1, 'CARTORIO')");
$pdo->exec("INSERT INTO usuario_setor VALUES ('{$ator}', 'SET-CARTORIO')");
$pdo->exec("INSERT INTO classes VALUES ('CLA-00000000000000000000000001', '283', 'Ação Penal')");
$pdo->exec("INSERT INTO processos VALUES ('PRC-00000000000000000000000001', '0000000-00.0000.0.00.0001', 'SET-CARTORIO', 'CLA-00000000000000000000000001')");
$pdo->exec("INSERT INTO gestao_expedicoes_verbos VALUES ('EGV-00000000000000000000000001', 'Expedir', 1, 1, NULL, NULL)");
$pdo->exec("INSERT INTO gestao_expedicoes_tipos_tarefa VALUES ('ETP-00000000000000000000000001', 'Ofício', 1, 1, NULL, NULL)");
$pdo->exec("INSERT INTO gestao_expedicoes_destinos VALUES ('EDT-00000000000000000000000001', 'VEP', 1, 1, NULL, NULL)");
$pdo->exec("INSERT INTO gestao_expedicoes_meios VALUES ('EME-00000000000000000000000001', 'PJe', 1, 1, NULL, NULL)");
$pdo->exec("INSERT INTO gestao_expedicoes_categorias VALUES ('ECA-00000000000000000000000001', 'Carta', 1, 1, NULL, NULL)");

$regras = new GestaoExpedicoesRegrasService($pdo);
$regra = $regras->criarRegra('ECA-00000000000000000000000001', 'Fluxo plano', 'plana', null, 1, $ator, ['ADMIN']);
$regras->criarEtapa($regra['id'], [
    'verbo_id' => 'EGV-00000000000000000000000001',
    'tipo_tarefa_id' => 'ETP-00000000000000000000000001',
    'destino_id' => 'EDT-00000000000000000000000001',
    'meio_id' => 'EME-00000000000000000000000001',
    'estado_inicial' => 'pendente',
    'prioridade_minima' => 'medio',
    'area' => 'cartorio',
    'prazo_dias' => 1,
    'responsavel_id' => $ator,
], $ator, ['ADMIN']);
$regras->criarEtapa($regra['id'], [
    'verbo_id' => 'EGV-00000000000000000000000001',
    'tipo_tarefa_id' => 'ETP-00000000000000000000000001',
    'destino_id' => 'EDT-00000000000000000000000001',
    'meio_id' => 'EME-00000000000000000000000001',
    'estado_inicial' => 'pendente',
    'prioridade_minima' => 'medio',
    'area' => 'cartorio',
    'prazo_dias' => 2,
    'responsavel_id' => $ator,
], $ator, ['ADMIN']);

$service = new GestaoExpedicoesService($pdo);
$repo = new GestaoExpedicoesRepository($pdo);
$agora = new DateTimeImmutable('2026-12-02 14:00:00', new DateTimeZone('America/Bahia'));

$ativa = $service->criar('PRC-00000000000000000000000001', 'ECA-00000000000000000000000001', $regra['id'], 'medio', $ator);
$filas = $repo->resumirFilasVisiveis($ator, $agora);
filasGeCheck(count($filas) === 1 && (int) ($filas[0]['processos_andamento'] ?? 0) === 0, 'Expedição ainda a fazer não entra no quantitativo Em andamento.');
$primeiraAtiva = (string) $pdo->query('SELECT id FROM gestao_expedicoes_tarefas WHERE expedicao_id = ' . $pdo->quote((string) $ativa['id']) . " AND natureza = 'executavel' ORDER BY ordem LIMIT 1")->fetchColumn();
$service->iniciarTarefa($primeiraAtiva, $ator);
$situacaoAtiva = (string) $pdo->query('SELECT situacao FROM gestao_expedicoes WHERE id = ' . $pdo->quote((string) $ativa['id']))->fetchColumn();
filasGeCheck($situacaoAtiva === 'em_andamento', 'Iniciar a filha deve sincronizar a situação mesmo sem tarefa agrupadora.');
$filas = $repo->resumirFilasVisiveis($ator, $agora);
filasGeCheck(count($filas) === 1 && (int) ($filas[0]['processos_andamento'] ?? 0) === 1, 'Deve contar uma expedição em andamento na fila.');

$cancelar = $service->criar('PRC-00000000000000000000000001', 'ECA-00000000000000000000000001', $regra['id'], 'medio', $ator);
$service->cancelarExpedicao((string) $cancelar['id'], $ator);
$filas = $repo->resumirFilasVisiveis($ator, $agora);
filasGeCheck(count($filas) === 1 && (int) ($filas[0]['processos_andamento'] ?? 0) === 1, 'Expedição cancelada não deve entrar em Filas por regra.');

$soCancelaTarefas = $service->criar('PRC-00000000000000000000000001', 'ECA-00000000000000000000000001', $regra['id'], 'medio', $ator);
$tarefas = $pdo->query("SELECT id FROM gestao_expedicoes_tarefas WHERE expedicao_id = " . $pdo->quote((string) $soCancelaTarefas['id']) . " AND natureza = 'executavel' ORDER BY ordem")->fetchAll(PDO::FETCH_COLUMN);
foreach ($tarefas as $tarefaId) {
    $service->cancelarTarefa((string) $tarefaId, $ator, $agora);
}
$situacao = (string) $pdo->query("SELECT situacao FROM gestao_expedicoes WHERE id = " . $pdo->quote((string) $soCancelaTarefas['id']))->fetchColumn();
filasGeCheck($situacao === 'cancelada', 'Cancelar todas as executáveis deve encerrar a expedição como cancelada.');

$filas = $repo->resumirFilasVisiveis($ator, $agora);
filasGeCheck(count($filas) === 1 && (int) ($filas[0]['processos_andamento'] ?? 0) === 1, 'Somente expedições com executável aberta permanecem na fila.');

$abertas = $repo->contarVisiveis($ator, ['situacao' => 'abertas']);
filasGeCheck($abertas === 1, 'Listagem abertas deve alinhar com filas (excluir canceladas).');

// Dado legado: situação aberta com executáveis todas canceladas não entra na agregação.
$pdo->exec("UPDATE gestao_expedicoes SET situacao = 'em_andamento' WHERE id = " . $pdo->quote((string) $soCancelaTarefas['id']));
$filasLegado = $repo->resumirFilasVisiveis($ator, $agora);
filasGeCheck(
    count($filasLegado) === 1 && (int) ($filasLegado[0]['processos_andamento'] ?? 0) === 1,
    'Mesmo com situação aberta inconsistente, filas ignoram expedição sem executável aberta.'
);

echo "PASS: filas por regra excluem canceladas e alinham com listagem abertas\n";