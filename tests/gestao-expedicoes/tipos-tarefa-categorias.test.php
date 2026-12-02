<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/services/GestaoExpedicoesCatalogosService.php';

function rei421Check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->sqliteCreateFunction('NOW', static fn (): string => date('Y-m-d H:i:s'));
$pdo->exec('CREATE TABLE usuarios (id_usuario TEXT PRIMARY KEY)');
$pdo->exec("INSERT INTO usuarios VALUES ('USR-00000000000000000000000001')");
$pdo->exec('CREATE TABLE gestao_expedicoes_categorias (id TEXT PRIMARY KEY, nome TEXT NOT NULL, ordem INTEGER NOT NULL, ativo INTEGER NOT NULL, created_at TEXT, updated_at TEXT)');
$pdo->exec('CREATE TABLE gestao_expedicoes_tipos_tarefa (id TEXT PRIMARY KEY, nome TEXT NOT NULL, ordem INTEGER NOT NULL, ativo INTEGER NOT NULL, created_at TEXT, updated_at TEXT)');
$pdo->exec('CREATE TABLE gestao_expedicoes_tipos_tarefa_categorias (tipo_tarefa_id TEXT NOT NULL, categoria_id TEXT NOT NULL, created_at TEXT NOT NULL, PRIMARY KEY (tipo_tarefa_id, categoria_id))');
$pdo->exec('CREATE TABLE gestao_expedicoes_historico (id TEXT PRIMARY KEY, ator_id TEXT NOT NULL, entidade_tipo TEXT NOT NULL, entidade_id TEXT NOT NULL, evento TEXT NOT NULL, estado_anterior TEXT NULL, estado_novo TEXT NULL, campos_anteriores TEXT NULL, campos_novos TEXT NULL, ocorrido_em TEXT NOT NULL)');
$pdo->exec("INSERT INTO gestao_expedicoes_categorias VALUES ('ECA-00000000000000000000000001', 'Carta', 2, 1, NULL, NULL)");
$pdo->exec("INSERT INTO gestao_expedicoes_categorias VALUES ('ECA-00000000000000000000000002', 'Mandado', 1, 1, NULL, NULL)");
$pdo->exec("INSERT INTO gestao_expedicoes_tipos_tarefa VALUES ('ETP-00000000000000000000000001', 'Ofício', 1, 1, NULL, NULL)");
$pdo->exec("INSERT INTO gestao_expedicoes_tipos_tarefa VALUES ('ETP-00000000000000000000000002', 'Certidão', 2, 1, NULL, NULL)");
$pdo->exec("INSERT INTO gestao_expedicoes_tipos_tarefa VALUES ('ETP-00000000000000000000000003', 'Alvará', 3, 1, NULL, NULL)");
$pdo->exec("INSERT INTO gestao_expedicoes_tipos_tarefa_categorias VALUES ('ETP-00000000000000000000000002', 'ECA-00000000000000000000000001', '2026-01-01 00:00:00')");

$service = new GestaoExpedicoesCatalogosService($pdo);
$ator = 'USR-00000000000000000000000001';
$admin = ['ADMIN'];

$categoriasAtivas = $service->listarTiposExpedicaoAtivos();
rei421Check(array_column($categoriasAtivas, 'nome') === ['Carta', 'Mandado'], 'categorias ativas devem vir em ordem alfabética');

$filtrados = $service->listarTiposTarefaAtivosPorCategoria('ECA-00000000000000000000000001');
rei421Check(array_column($filtrados, 'nome') === ['Alvará', 'Certidão', 'Ofício'], 'filtro por categoria inclui global e vinculados');

$filtradosMandado = $service->listarTiposTarefaAtivosPorCategoria('ECA-00000000000000000000000002');
rei421Check(array_column($filtradosMandado, 'nome') === ['Alvará', 'Ofício'], 'categoria sem vínculo específico lista só documentos globais');

$novo = $service->criarTipoTarefa('Intimação', $ator, $admin, ['ECA-00000000000000000000000002']);
rei421Check($novo['categoria_ids'] === ['ECA-00000000000000000000000002'], 'criação deve persistir vínculos');
$apenasMandado = $service->listarTiposTarefaAtivosPorCategoria('ECA-00000000000000000000000002');
rei421Check(in_array('Intimação', array_column($apenasMandado, 'nome'), true), 'documento vinculado deve aparecer na categoria');

$atualizado = $service->atualizarTipoTarefa(
    'ETP-00000000000000000000000001',
    'Ofício',
    $ator,
    $admin,
    ['ECA-00000000000000000000000001']
);
rei421Check($atualizado['categoria_ids'] === ['ECA-00000000000000000000000001'], 'alteração deve substituir vínculos');
$semVinculo = $service->atualizarTipoTarefa('ETP-00000000000000000000000001', 'Ofício', $ator, $admin, []);
rei421Check($semVinculo['categoria_ids'] === [], 'lista vazia remove vínculos e volta a ser global');

echo "REI-421: vínculo documento ↔ tipo de expedição validado em SQLite memória.\n";