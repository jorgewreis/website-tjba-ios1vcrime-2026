<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/services/GestaoExpedicoesService.php';
require_once __DIR__ . '/../../app/repositories/GestaoExpedicoesRepository.php';
require_once __DIR__ . '/../../app/repositories/ProcessoVaraRepository.php';

function sigiloGeCheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->sqliteCreateFunction('NOW', static fn (): string => '2026-12-02 10:00:00');

$pdo->exec('CREATE TABLE processos (
    id TEXT PRIMARY KEY, numero_processo TEXT, sigiloso INTEGER NOT NULL DEFAULT 0, nivel_sigilo INTEGER,
    vara_nome TEXT, vara_nome_datajud TEXT, orgao_municipio_ibge_datajud TEXT
)');
$pdo->exec('CREATE TABLE usuarios (id_usuario TEXT PRIMARY KEY)');
$pdo->exec('CREATE TABLE gestao_expedicoes_categorias (id TEXT PRIMARY KEY, ativo INTEGER)');
$pdo->exec('CREATE TABLE gestao_expedicoes_regras_tarefas (
    id TEXT PRIMARY KEY, categoria_id TEXT, nome TEXT, estrutura TEXT, titulo_tarefa_principal TEXT,
    estado_inicial_tarefa_principal TEXT NOT NULL DEFAULT "a_fazer", ativo INTEGER
)');
$pdo->exec('CREATE TABLE gestao_expedicoes_verbos (id TEXT PRIMARY KEY, nome TEXT, ativo INTEGER)');
$pdo->exec('CREATE TABLE gestao_expedicoes_tipos_tarefa (id TEXT PRIMARY KEY, nome TEXT, ativo INTEGER)');
$pdo->exec('CREATE TABLE gestao_expedicoes_destinos (id TEXT PRIMARY KEY, nome TEXT, ativo INTEGER)');
$pdo->exec('CREATE TABLE gestao_expedicoes_meios (id TEXT PRIMARY KEY, nome TEXT, ativo INTEGER)');
$pdo->exec('CREATE TABLE gestao_expedicoes_regra_etapas (
    id TEXT PRIMARY KEY, regra_id TEXT, ordem INTEGER, verbo_id TEXT, tipo_tarefa_id TEXT, destino_id TEXT, meio_id TEXT,
    area TEXT, prazo_dias INTEGER, prioridade_minima TEXT, alocacao_regra_id TEXT, responsavel_id TEXT, estado_inicial TEXT
)');
$pdo->exec('CREATE TABLE gestao_expedicoes (
    id TEXT PRIMARY KEY, processo_id TEXT, categoria_id TEXT, regra_id TEXT, situacao TEXT, prioridade TEXT,
    criado_por TEXT, iniciada_em TEXT, concluida_em TEXT, created_at TEXT, updated_at TEXT
)');
$pdo->exec('CREATE TABLE gestao_expedicoes_tarefas (
    id TEXT PRIMARY KEY, expedicao_id TEXT, regra_id TEXT, etapa_id TEXT, tarefa_pai_id TEXT, ordem INTEGER, natureza TEXT,
    titulo TEXT, verbo_id TEXT, tipo_tarefa_id TEXT, destino_id TEXT, meio_id TEXT, area TEXT, prazo_dias INTEGER,
    vencimento_em TEXT, prioridade_minima TEXT, prioridade TEXT, alocacao_regra_id TEXT, responsavel_id TEXT, status TEXT,
    iniciada_em TEXT, iniciada_por TEXT, concluida_em TEXT, concluida_por TEXT, cancelada_em TEXT, cancelada_por TEXT, created_at TEXT, updated_at TEXT
)');
$pdo->exec('CREATE TABLE gestao_expedicoes_historico (
    id TEXT PRIMARY KEY, ator_id TEXT, entidade_tipo TEXT, entidade_id TEXT, evento TEXT,
    estado_anterior TEXT, estado_novo TEXT, campos_anteriores TEXT, campos_novos TEXT, ocorrido_em TEXT
)');

$categoria = 'ECA-00000000000000000000000001';
$regra = 'EGR-00000000000000000000000001';
$ator = 'USR-00000000000000000000000001';
$sigiloso = 'PRC-00000000000000000000000005';
$sigilosoNulo = 'PRC-00000000000000000000000006';
$pdo->prepare('INSERT INTO usuarios VALUES (?)')->execute([$ator]);
$pdo->prepare('INSERT INTO gestao_expedicoes_categorias VALUES (?, 1)')->execute([$categoria]);
$pdo->prepare('INSERT INTO gestao_expedicoes_regras_tarefas (id, categoria_id, nome, estrutura, titulo_tarefa_principal, estado_inicial_tarefa_principal, ativo) VALUES (?,?,?,?,?,?,1)')
    ->execute([$regra, $categoria, 'Carta sigilosa', 'plana', null, 'a_fazer']);
$pdo->exec("INSERT INTO gestao_expedicoes_verbos VALUES ('EGV-00000000000000000000000001', 'Expedir', 1)");
$pdo->exec("INSERT INTO gestao_expedicoes_tipos_tarefa VALUES ('EGT-00000000000000000000000001', 'Ofício', 1)");
$pdo->exec("INSERT INTO gestao_expedicoes_destinos VALUES ('EGD-00000000000000000000000001', 'Vara', 1)");
$pdo->exec("INSERT INTO gestao_expedicoes_meios VALUES ('EGM-00000000000000000000000001', 'PJe', 1)");
$pdo->prepare('INSERT INTO gestao_expedicoes_regra_etapas VALUES (?,?,1,?,?,?,?,?,?,?,?,?,?)')
    ->execute(['EET-00000000000000000000000001', $regra, 'EGV-00000000000000000000000001', 'EGT-00000000000000000000000001', 'EGD-00000000000000000000000001', 'EGM-00000000000000000000000001', 'cartorio', 2, 'medio', null, $ator, 'pendente']);
$pdo->prepare('INSERT INTO processos (id, numero_processo, sigiloso, nivel_sigilo, vara_nome_datajud) VALUES (?,?,?,?,?)')
    ->execute([$sigiloso, '0000001-11.2026.8.05.0001', 1, 5, 'Vara Criminal']);
$pdo->prepare('INSERT INTO processos (id, numero_processo, sigiloso, nivel_sigilo) VALUES (?,?,?,?)')
    ->execute([$sigilosoNulo, '0000002-22.2026.8.05.0001', 1, null]);

$service = new GestaoExpedicoesService($pdo);
$criada = $service->criar($sigiloso, $categoria, $regra, 'medio', $ator);
$criadaNula = $service->criar($sigilosoNulo, $categoria, $regra, 'alto', $ator);
sigiloGeCheck(str_starts_with((string) ($criada['id'] ?? ''), 'GEX-'), 'Criar expedição de processo sigiloso nível 5 deve persistir.');
sigiloGeCheck(str_starts_with((string) ($criadaNula['id'] ?? ''), 'GEX-'), 'Criar expedição de processo sigiloso com nível nulo deve persistir.');

$depois = $pdo->query('SELECT sigiloso, nivel_sigilo FROM processos WHERE id = ' . $pdo->quote($sigiloso))->fetch(PDO::FETCH_ASSOC);
$depoisNulo = $pdo->query('SELECT sigiloso, nivel_sigilo FROM processos WHERE id = ' . $pdo->quote($sigilosoNulo))->fetch(PDO::FETCH_ASSOC);
sigiloGeCheck(
    is_array($depois) && (int) $depois['sigiloso'] === 1 && (int) $depois['nivel_sigilo'] === 5
    && is_array($depoisNulo) && (int) $depoisNulo['sigiloso'] === 1 && $depoisNulo['nivel_sigilo'] === null,
    'O cadastro da expedição não pode alterar sigiloso nem nível de sigilo.'
);

$repo = new GestaoExpedicoesRepository($pdo);
$achado = $repo->encontrarProcessoPorNumero('0000001-11.2026.8.05.0001');
sigiloGeCheck(
    is_array($achado) && ($achado['id'] ?? '') === $sigiloso,
    'A busca por número deve localizar processo sigiloso.'
);

$avisos = [];
set_error_handler(static function (int $severity, string $message) use (&$avisos): bool {
    $avisos[] = $message;

    return true;
});
$vara = new ProcessoVaraRepository($pdo);
$vazio = $vara->dadosDataJudPorProcesso('PRC-INEXISTENTE000000000000');
restore_error_handler();
sigiloGeCheck(
    $avisos === [] && array_key_exists('nome', $vazio) && $vazio['nome'] === null && $vazio['municipio_ibge'] === null,
    'Consulta de vara sem linha não pode emitir aviso nem derrubar a localização.'
);

$api = (string) file_get_contents(dirname(__DIR__, 2) . '/public/api/gestao-expedicoes/processos.php');
$bootstrap = (string) file_get_contents(dirname(__DIR__, 2) . '/public/api/gestao-expedicoes/_bootstrap.php');
sigiloGeCheck(str_contains($api, 'catch (Throwable)'), 'A localização do processo deve tolerar falha no enriquecimento da vara.');
sigiloGeCheck(!str_contains($api, 'DataJudLocalSigilo') && !str_contains($api, 'datajud-sync'), 'A Gestão de Expedições não consulta a base pública do DataJud.');
sigiloGeCheck(str_contains($bootstrap, 'JSON_INVALID_UTF8_SUBSTITUTE'), 'A resposta JSON não pode sair vazia por texto inválido.');

echo "PASS cadastro de expedição em processo sigiloso\n";
