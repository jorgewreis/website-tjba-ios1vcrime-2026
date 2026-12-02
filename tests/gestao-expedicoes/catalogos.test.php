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
$pdo->exec('CREATE TABLE gestao_expedicoes_tipos_tarefa_categorias (tipo_tarefa_id TEXT NOT NULL, categoria_id TEXT NOT NULL, created_at TEXT NOT NULL, PRIMARY KEY (tipo_tarefa_id, categoria_id))');
$pdo->exec("INSERT INTO gestao_expedicoes_categorias VALUES ('ECA-00000000000000000000000001', 'Carta', 1, 1, NULL, NULL)");
$pdo->exec("INSERT INTO gestao_expedicoes_categorias VALUES ('ECA-00000000000000000000000002', 'Legado', 2, 0, NULL, NULL)");
$pdo->exec("INSERT INTO gestao_expedicoes_tipos_tarefa VALUES ('ETP-00000000000000000000000001', 'Mandado', 1, 1, NULL, NULL)");
$pdo->exec("INSERT INTO gestao_expedicoes_tipos_tarefa VALUES ('ETP-00000000000000000000000002', 'Obsoleto', 2, 0, NULL, NULL)");
$pdo->exec("INSERT INTO gestao_expedicoes_destinos VALUES ('EDT-00000000000000000000000001', 'VEP', 1, 1, NULL, NULL)");
$pdo->exec("INSERT INTO gestao_expedicoes_destinos VALUES ('EDT-00000000000000000000000002', 'Inativo', 2, 0, NULL, NULL)");
$pdo->exec("INSERT INTO gestao_expedicoes_meios VALUES ('EME-00000000000000000000000001', 'PJe', 1, 1, NULL, NULL)");
$pdo->exec("INSERT INTO gestao_expedicoes_meios VALUES ('EME-00000000000000000000000002', 'Antigo', 2, 0, NULL, NULL)");

$service = new GestaoExpedicoesCatalogosService($pdo);
$ator = 'USR-00000000000000000000000001';
$admin = ['ADMIN'];
$operacional = ['SERVIDOR-CARTORIO'];

$verbos = $service->listarVerbos();
rei417Check(array_column($verbos, 'nome') === ['Arquivado', 'Assinar'], 'consulta de verbos deve manter ativos e inativos em ordem alfabética');
rei417Check(array_column($verbos, 'ativo') === [0, 1], 'consulta de verbos deve expor o estado ativo');

try {
    $service->criarVerbo('Proibido', $ator, $operacional);
    throw new RuntimeException('Perfil operacional criou verbo diretamente pelo serviço.');
} catch (GestaoExpedicoesCatalogosForbidden) {
}
rei417Check((int) $pdo->query('SELECT COUNT(*) FROM gestao_expedicoes_verbos')->fetchColumn() === 2, 'mutação negada não pode criar verbo');

$novo = $service->criarVerbo('  Comunicar  ', $ator, $admin);
rei417Check(preg_match('/^EGV-[A-F0-9]{26}$/', $novo['id']) === 1, 'novo verbo deve receber ID EGV padrão');
rei417Check($novo['nome'] === 'Comunicar' && (int) $novo['ordem'] === 3 && (int) $novo['ativo'] === 1, 'novo verbo deve ser normalizado e ativo ao fim do catálogo');

foreach (['', ' assinar '] as $nomeInvalido) {
    try {
        $service->criarVerbo($nomeInvalido, $ator, $admin);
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
    $ator,
    $admin
);
rei417Check($atualizado['nome'] === 'Assinar eletronicamente', 'alteração do verbo deve ser persistida');
$auditoria = $pdo->query("SELECT ator_id, entidade_tipo, entidade_id, evento, campos_anteriores, campos_novos FROM gestao_expedicoes_historico WHERE evento = 'verbo_atualizado'")->fetch(PDO::FETCH_ASSOC);
rei417Check($auditoria !== false, 'alteração do verbo deve registrar histórico');
rei417Check($auditoria['ator_id'] === $ator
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
        $ator,
        $admin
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
        $ator,
        $admin
    );
    throw new RuntimeException('Alteração para nome duplicado foi aceita.');
} catch (InvalidArgumentException) {
}
rei417Check((int) $pdo->query('SELECT COUNT(*) FROM gestao_expedicoes_historico')->fetchColumn() === 2, 'alteração recusada não pode auditar nem alterar o catálogo');

$tipoNovo = $service->criarTipoTarefa('  Ofício  ', $ator, ['CHEFIA']);
rei417Check(preg_match('/^ETP-[A-F0-9]{26}$/', $tipoNovo['id']) === 1 && $tipoNovo['nome'] === 'Ofício', 'criação de tipo deve persistir ID e nome normalizado');
$tipoAtualizado = $service->atualizarTipoTarefa($tipoNovo['id'], 'Ofício judicial', $ator, $admin);
rei417Check($tipoAtualizado['nome'] === 'Ofício judicial', 'alteração de tipo deve persistir');

$pdo->exec('CREATE TABLE gestao_expedicoes_regra_etapas (id TEXT PRIMARY KEY, tipo_tarefa_id TEXT NOT NULL)');
$pdo->prepare('INSERT INTO gestao_expedicoes_regra_etapas VALUES (?, ?)')->execute(['EET-00000000000000000000000001', $tipoNovo['id']]);
$tipoInativo = $service->desativarTipoTarefa($tipoNovo['id'], $ator, $admin);
rei417Check((int) $tipoInativo['ativo'] === 0, 'desativação de tipo deve persistir ativo=0');
rei417Check(
    $pdo->query("SELECT tipo_tarefa_id FROM gestao_expedicoes_regra_etapas WHERE id = 'EET-00000000000000000000000001'")->fetchColumn() === $tipoNovo['id'],
    'desativação não pode apagar referências históricas ao tipo'
);
rei417Check(
    !in_array($tipoNovo['id'], array_column($service->listarTiposTarefaAtivos(), 'id'), true),
    'tipo inativo não pode ser selecionável em novas regras'
);

try {
    $service->desativarVerbo('EGV-00000000000000000000000001', $ator, $operacional);
    throw new RuntimeException('Perfil operacional desativou verbo diretamente pelo serviço.');
} catch (GestaoExpedicoesCatalogosForbidden) {
}
rei417Check(
    (int) $pdo->query("SELECT ativo FROM gestao_expedicoes_verbos WHERE id = 'EGV-00000000000000000000000001'")->fetchColumn() === 1,
    'mutação negada não pode alterar o verbo'
);

$verboInativo = $service->desativarVerbo('EGV-00000000000000000000000001', $ator, ['CHEFIA']);
rei417Check((int) $verboInativo['ativo'] === 0, 'desativação de verbo deve persistir ativo=0');
rei417Check(
    !in_array('EGV-00000000000000000000000001', array_column(array_filter($service->listarVerbos(), static fn (array $verbo): bool => (int) $verbo['ativo'] === 1), 'id'), true),
    'verbo inativo não pode ser selecionável em novas regras'
);
rei417Check((int) $pdo->query("SELECT COUNT(*) FROM gestao_expedicoes_historico WHERE evento IN ('tipo_criado', 'tipo_atualizado', 'tipo_desativado', 'verbo_desativado')")->fetchColumn() === 4, 'mutações de tipos e desativações devem ser auditadas');

$categoriaNova = $service->criarCategoria('  Expedição de carta sintética  ', $ator, $admin);
rei417Check(preg_match('/^ECA-[A-F0-9]{26}$/', $categoriaNova['id']) === 1, 'categoria deve receber prefixo ECA');
rei417Check($categoriaNova['nome'] === 'Expedição de carta sintética', 'categoria deve normalizar o nome');
$pdo->exec('DROP TABLE gestao_expedicoes_historico');
$destinoNovo = $service->criarDestino('Vara sintética', $ator, $admin);
rei417Check(preg_match('/^EDT-[A-F0-9]{26}$/', $destinoNovo['id']) === 1, 'destino deve receber prefixo EDT');
rei417Check(
    (int) $pdo->query("SELECT COUNT(*) FROM gestao_expedicoes_historico WHERE evento = 'destino_criado'")->fetchColumn() === 1,
    'cadastro de destino deve recriar o histórico se a tabela ainda não existia'
);
$destinoAtualizado = $service->atualizarDestino($destinoNovo['id'], 'Vara atualizada', $ator, $admin);
rei417Check($destinoAtualizado['nome'] === 'Vara atualizada', 'alteração de destino deve persistir sem depender de migração prévia do histórico');
try {
    $service->criarDestino('Outro', $ator, $admin);
    throw new RuntimeException('Outro foi persistido no catálogo de destinos.');
} catch (InvalidArgumentException) {
}
rei417Check((int) $pdo->query("SELECT COUNT(*) FROM gestao_expedicoes_destinos WHERE nome = 'Outro'")->fetchColumn() === 0, 'Outro não pode ser cadastrado como destino');
$meioNovo = $service->criarMeio('Malote sintético', $ator, ['CHEFIA']);
rei417Check($meioNovo['nome'] === 'Malote sintético', 'meio sintético deve persistir');
$service->desativarCategoria($categoriaNova['id'], $ator, $admin);
rei417Check(!in_array($categoriaNova['id'], array_column($service->listarTiposExpedicaoAtivos(), 'id'), true), 'categoria inativa não pode ser selecionável');

$pdo->exec('PRAGMA foreign_keys = ON');
$pdo->exec('DROP TABLE gestao_expedicoes_historico');
$pdo->exec('CREATE TABLE gestao_expedicoes_historico (
    id TEXT PRIMARY KEY,
    ator_id TEXT NOT NULL,
    entidade_tipo TEXT NOT NULL,
    entidade_id TEXT NOT NULL,
    evento TEXT NOT NULL,
    estado_anterior TEXT NULL,
    estado_novo TEXT NULL,
    campos_anteriores TEXT NULL,
    campos_novos TEXT NULL,
    ocorrido_em TEXT NOT NULL,
    FOREIGN KEY (ator_id) REFERENCES usuarios(id_usuario)
)');
try {
    $service->criarDestino('Destino com ator ausente', 'USR-00000000000000000000000099', $admin);
    throw new RuntimeException('Cadastro com ator ausente no histórico foi aceito.');
} catch (InvalidArgumentException $exception) {
    if (str_contains($exception->getMessage(), 'Já existe')) {
        throw new RuntimeException('Falha de FK do histórico não pode ser tratada como nome duplicado.');
    }
    throw $exception;
} catch (PDOException) {
}
rei417Check(
    (int) $pdo->query("SELECT COUNT(*) FROM gestao_expedicoes_destinos WHERE nome = 'Destino com ator ausente'")->fetchColumn() === 0,
    'falha de auditoria por FK deve reverter o destino'
);

echo "REI-417 a REI-426: catálogos de expedições validados em SQLite memória.\n";
