<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/access/GestaoExpedicoesRecordAccess.php';

function geRegistroCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function geRegistroNegado(callable $operation, string $message): void
{
    try {
        $operation();
    } catch (GestaoExpedicoesRecordForbidden) {
        return;
    } catch (Throwable $error) {
        throw new RuntimeException($message . ' gerou ' . $error::class, 0, $error);
    }
    throw new RuntimeException($message);
}

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    throw new RuntimeException('PDO SQLite é necessário para o teste sintético de acesso por registro.');
}

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE processos (id TEXT PRIMARY KEY, id_setor_responsavel TEXT NULL, sigiloso INTEGER NOT NULL DEFAULT 0)');
$pdo->exec('CREATE TABLE setores (id_setor TEXT PRIMARY KEY, nome TEXT NOT NULL, ativo INTEGER NOT NULL, codigo_area TEXT)');
$pdo->exec('CREATE TABLE usuario_setor (usuario TEXT, setor TEXT)');
$pdo->exec("INSERT INTO setores (id_setor, nome, ativo, codigo_area) VALUES
    ('SET-CARTORIO', 'Cartório sintético', 1, 'CARTORIO'),
    ('SET-GABINETE', 'Gabinete sintético', 1, 'GABINETE')");
$pdo->exec("INSERT INTO processos (id, id_setor_responsavel, sigiloso) VALUES
    ('PRC-PADRAO', NULL, 0),
    ('PRC-GABINETE', 'SET-GABINETE', 0),
    ('PRC-SIGILO', 'SET-GABINETE', 1)");
$pdo->exec("INSERT INTO usuario_setor (usuario, setor) VALUES
    ('USR-CARTORIO', 'SET-CARTORIO'),
    ('USR-GABINETE', 'SET-GABINETE'),
    ('USR-CHEFIA-SETOR', 'SET-GABINETE'),
    ('USR-MISTO', 'SET-CARTORIO'),
    ('USR-MISTO', 'SET-GABINETE')");

$cartorio = ['SERVIDOR-CARTORIO'];
$estagiarioGabinete = ['ESTAGIARIO-GABINETE'];
$admin = ['ADMIN'];
$chefia = ['CHEFIA'];
$audiencias = ['SERVIDOR-AUDIENCIAS'];

GestaoExpedicoesRecordAccess::assertProcesso($pdo, 'USR-CARTORIO', 'PRC-PADRAO', $cartorio);
geRegistroNegado(
    static fn () => GestaoExpedicoesRecordAccess::assertProcesso($pdo, 'USR-GABINETE', 'PRC-PADRAO', $estagiarioGabinete),
    'Gabinete não herda o processo padrão do Cartório'
);
geRegistroNegado(
    static fn () => GestaoExpedicoesRecordAccess::assertProcesso($pdo, 'USR-ADMIN', 'PRC-PADRAO', $admin),
    'ADMIN sem lotação não lê processo pela página'
);
GestaoExpedicoesRecordAccess::assertProcesso($pdo, 'USR-CHEFIA-SETOR', 'PRC-SIGILO', $chefia);
geRegistroNegado(
    static fn () => GestaoExpedicoesRecordAccess::assertProcesso($pdo, 'USR-CARTORIO', 'PRC-SIGILO', $cartorio),
    'Sigilo não abre o processo para outra lotação'
);
geRegistroNegado(
    static fn () => GestaoExpedicoesRecordAccess::assertProcesso($pdo, 'USR-ADMIN', 'PRC-SIGILO', $admin),
    'Perfil elevado não dispensa lotação em processo sigiloso'
);
GestaoExpedicoesRecordAccess::assertProcesso($pdo, 'USR-GABINETE', 'PRC-SIGILO', $estagiarioGabinete);
geRegistroNegado(
    static fn () => GestaoExpedicoesRecordAccess::assertProcesso($pdo, 'USR-GABINETE', 'PRC-SIGILO', $audiencias),
    'Audiências não consulta expedição mesmo na lotação'
);

GestaoExpedicoesRecordAccess::assertExecucaoTarefa($pdo, 'USR-CARTORIO', 'PRC-PADRAO', 'cartorio', $cartorio);
geRegistroNegado(
    static fn () => GestaoExpedicoesRecordAccess::assertExecucaoTarefa($pdo, 'USR-CARTORIO', 'PRC-PADRAO', 'gabinete', $cartorio),
    'Cartório não executa tarefa do Gabinete'
);
geRegistroNegado(
    static fn () => GestaoExpedicoesRecordAccess::assertExecucaoTarefa($pdo, 'USR-CARTORIO', 'PRC-PADRAO', null, $cartorio),
    'Tarefa sem área não é executável pelo perfil operacional'
);
GestaoExpedicoesRecordAccess::assertProcesso($pdo, 'USR-GABINETE', 'PRC-GABINETE', $estagiarioGabinete);
geRegistroNegado(
    static fn () => GestaoExpedicoesRecordAccess::assertExecucaoTarefa($pdo, 'USR-GABINETE', 'PRC-GABINETE', 'cartorio', $estagiarioGabinete),
    'Gabinete consulta a expedição, mas não executa tarefa do Cartório'
);
GestaoExpedicoesRecordAccess::assertExecucaoTarefa($pdo, 'USR-CHEFIA-SETOR', 'PRC-GABINETE', 'cartorio', $chefia);
GestaoExpedicoesRecordAccess::assertExecucaoTarefa($pdo, 'USR-CHEFIA-SETOR', 'PRC-SIGILO', 'gabinete', ['DIRETORA']);
GestaoExpedicoesRecordAccess::assertExecucaoTarefa($pdo, 'USR-MISTO', 'PRC-PADRAO', 'gabinete', ['ESTAGIARIO-CARTORIO', 'SERVIDOR-GABINETE']);
geRegistroNegado(
    static fn () => GestaoExpedicoesRecordAccess::assertExecucaoTarefa($pdo, 'USR-CHEFIA-FORA', 'PRC-GABINETE', 'gabinete', ['MAGISTRADA']),
    'Chefia fora da lotação não executa tarefa'
);

$pdo->beginTransaction();
GestaoExpedicoesRecordAccess::assertProcesso($pdo, 'USR-CARTORIO', 'PRC-PADRAO', $cartorio, true);
$pdo->commit();
try {
    GestaoExpedicoesRecordAccess::assertProcesso($pdo, 'USR-CARTORIO', 'PRC-PADRAO', $cartorio, true);
    throw new RuntimeException('Bloqueio de lotação sem transação foi aceito.');
} catch (LogicException) {
}
$historicoSql = (string) file_get_contents(dirname(__DIR__, 2) . '/app/repositories/GestaoExpedicoesRepository.php');
geRegistroCheck(str_contains($historicoSql, 'campos_anteriores, campos_novos'), 'O histórico deve devolver os campos alterados.');

echo "PASS acesso por registro da Gestão de Expedições (dados sintéticos)\n";
