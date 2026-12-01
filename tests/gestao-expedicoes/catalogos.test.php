<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/services/GestaoExpedicoesCatalogosService.php';

function rei417Check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->sqliteCreateFunction('NOW', static fn (): string => date('Y-m-d H:i:s'));
$pdo->exec('CREATE TABLE usuarios (id_usuario TEXT PRIMARY KEY)');
$pdo->exec('CREATE TABLE gestao_expedicoes_verbos (id TEXT PRIMARY KEY, nome TEXT NOT NULL, ordem INTEGER NOT NULL, ativo INTEGER NOT NULL, created_at TEXT, updated_at TEXT)');
$pdo->exec('CREATE TABLE gestao_expedicoes_categorias (id TEXT PRIMARY KEY, nome TEXT NOT NULL, ordem INTEGER NOT NULL, ativo INTEGER NOT NULL, created_at TEXT, updated_at TEXT)');
$pdo->exec('CREATE TABLE gestao_expedicoes_tipos_tarefa (id TEXT PRIMARY KEY, nome TEXT NOT NULL, ordem INTEGER NOT NULL, ativo INTEGER NOT NULL, created_at TEXT, updated_at TEXT)');
$pdo->exec('CREATE TABLE gestao_expedicoes_destinos (id TEXT PRIMARY KEY, nome TEXT NOT NULL, ordem INTEGER NOT NULL, ativo INTEGER NOT NULL, created_at TEXT, updated_at TEXT)');
$pdo->exec('CREATE TABLE gestao_expedicoes_meios (id TEXT PRIMARY KEY, nome TEXT NOT NULL, ordem INTEGER NOT NULL, ativo INTEGER NOT NULL, created_at TEXT, updated_at TEXT)');
$pdo->exec('CREATE TABLE gestao_expedicoes_historico (id TEXT PRIMARY KEY, ator_id TEXT NOT NULL, entidade_tipo TEXT NOT NULL, entidade_id TEXT NOT NULL, evento TEXT NOT NULL, estado_anterior TEXT NULL, estado_novo TEXT NULL, campos_anteriores TEXT NULL, campos_novos TEXT NULL, ocorrido_em TEXT NOT NULL)');
$pdo->exec("INSERT INTO usuarios VALUES ('USR-00000000000000000000000001')");
$pdo->exec("INSERT INTO gestao_expedicoes_verbos VALUES ('EGV-00000000000000000000000001', 'Assinar', 1, 1, NULL, NULL)");
$pdo->exec("INSERT INTO gestao_expedicoes_verbos VALUES ('EGV-00000000000000000000000002', 'Arquivado', 2, 0, NULL, NULL)");
$pdo->exec("INSERT INTO gestao_expedicoes_categorias VALUES ('ECA-00000000000000000000000001', 'Carta', 1, 1, NULL, NULL)");
$pdo->exec("INSERT INTO gestao_expedicoes_categorias VALUES ('ECA-00000000000000000000000002', 'Legado', 2, 0, NULL, NULL)");
$pdo->exec("INSERT INTO gestao_expedicoes_tipos_tarefa VALUES ('ETP-00000000000000000000000001', 'Mandado', 1, 1, NULL, NULL)");
$pdo->exec("INSERT INTO gestao_expedicoes_tipos_tarefa VALUES ('ETP-00000000000000000000000002', 'Obsoleto', 2, 0, NULL, NULL)");
$pdo->exec("INSERT INTO gestao_expedicoes_destinos VALUES ('EDT-00000000000000000000000001', 'VEP', 1, 1, NULL, NULL)");
$pdo->exec("INSERT INTO gestao_expedicoes_destinos VALUES ('EDT-00000000000000000000000002', 'Inativo', 2, 0, NULL, NULL)");
$pdo->exec("INSERT INTO gestao_expedicoes_meios VALUES ('EME-00000000000000000000000001', 'PJe', 1, 1, NULL, NULL)");
$pdo->exec("INSERT INTO gestao_expedicoes_meios VALUES ('EME-00000000000000000000000002', 'Antigo', 2, 0, NULL, NULL)");

$service = new GestaoExpedicoesCatalogosService($pdo);

$verbos = $service->listarVerbos();
rei417Check(array_column($verbos, 'nome') === ['Assinar', 'Arquivado'], 'consulta de verbos deve manter ativos e inativos ordenados');
rei417Check(array_column($verbos, 'ativo') === [1, 0], 'consulta de verbos deve expor o estado ativo');

$novo = $service->criarVerbo('  Comunicar  ');
rei417Check(preg_match('/^EGV-[A-F0-9]{26}$/', $novo['id']) === 1, 'novo verbo deve receber ID EGV padrão');
rei417Check($novo['nome'] === 'Comunicar' && (int) $novo['ordem'] === 3 && (int) $novo['ativo'] === 1, 'novo verbo deve ser normalizado e ativo ao fim do catálogo');

foreach (['', ' assinar '] as $nomeInvalido) {
    try {
        $service->criarVerbo($nomeInvalido);
        throw new RuntimeException('Criação inválida foi aceita: ' . $nomeInvalido);
    } catch (InvalidArgumentException) {
    }
}
rei417Check((int) $pdo->query('SELECT COUNT(*) FROM gestao_expedicoes_verbos')->fetchColumn() === 3, 'criações recusadas não podem persistir verbos');

$tipos = $service->listarTiposExpedicaoAtivos();
rei417Check(array_column($tipos, 'nome') === ['Carta'], 'somente categorias de expedição ativas podem ser selecionadas');

$catalogos = $service->listarCatalogosAtivos();
rei417Check(array_column($catalogos['tipos_tarefa'], 'nome') === ['Mandado'], 'somente tipos de tarefa ativos devem ser retornados');
rei417Check(array_column($catalogos['destinos'], 'nome') === ['VEP'], 'somente destinos ativos devem ser retornados');
rei417Check(array_column($catalogos['meios'], 'nome') === ['PJe'], 'somente meios ativos devem ser retornados');
rei417Check(!in_array('Outro', array_column($catalogos['destinos'], 'nome'), true), 'Outro é uma opção da interface, não um registro automático do catálogo');
rei417Check((int) $pdo->query("SELECT COUNT(*) FROM gestao_expedicoes_destinos WHERE nome = 'Outro'")->fetchColumn() === 0, 'a leitura não pode incluir Outro no catálogo');

$atualizado = $service->atualizarVerbo(
    'EGV-00000000000000000000000001',
    '  Assinar eletronicamente ',
    'USR-00000000000000000000000001'
);
rei417Check($atualizado['nome'] === 'Assinar eletronicamente', 'alteração do verbo deve ser persistida');
$auditoria = $pdo->query("SELECT ator_id, entidade_tipo, entidade_id, evento, campos_anteriores, campos_novos FROM gestao_expedicoes_historico")->fetch(PDO::FETCH_ASSOC);
rei417Check($auditoria !== false, 'alteração do verbo deve registrar histórico');
rei417Check($auditoria['ator_id'] === 'USR-00000000000000000000000001'
    && $auditoria['entidade_tipo'] === 'catalogo'
    && $auditoria['entidade_id'] === 'EGV-00000000000000000000000001'
    && $auditoria['evento'] === 'verbo_atualizado', 'evento de auditoria do verbo incorreto');
rei417Check(json_decode((string) $auditoria['campos_anteriores'], true) === ['nome' => 'Assinar']
    && json_decode((string) $auditoria['campos_novos'], true) === ['nome' => 'Assinar eletronicamente'], 'auditoria deve guardar somente o rótulo alterado');

$pdo->exec("CREATE TRIGGER bloquear_auditoria_verbo BEFORE INSERT ON gestao_expedicoes_historico BEGIN SELECT RAISE(ABORT, 'falha de auditoria'); END");
try {
    $service->atualizarVerbo(
        'EGV-00000000000000000000000001',
        'Assinar digitalmente',
        'USR-00000000000000000000000001'
    );
    throw new RuntimeException('Alteração sem auditoria foi aceita.');
} catch (PDOException $exception) {
    rei417Check(str_contains($exception->getMessage(), 'falha de auditoria'), 'falha de auditoria inesperada: ' . $exception->getMessage());
}
rei417Check(
    $pdo->query("SELECT nome FROM gestao_expedicoes_verbos WHERE id = 'EGV-00000000000000000000000001'")->fetchColumn() === 'Assinar eletronicamente',
    'falha de auditoria deve reverter a alteração do verbo'
);
$pdo->exec('DROP TRIGGER bloquear_auditoria_verbo');

try {
    $service->atualizarVerbo(
        'EGV-00000000000000000000000001',
        'Comunicar',
        'USR-00000000000000000000000001'
    );
    throw new RuntimeException('Alteração para nome duplicado foi aceita.');
} catch (InvalidArgumentException) {
}
rei417Check((int) $pdo->query('SELECT COUNT(*) FROM gestao_expedicoes_historico')->fetchColumn() === 1, 'alteração recusada não pode auditar nem alterar o catálogo');

echo "REI-417 a REI-421: catálogos de expedições validados em SQLite memória.\n";
