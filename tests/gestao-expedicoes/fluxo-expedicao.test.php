<?php
declare(strict_types=1);
require_once __DIR__ . '/../../app/services/GestaoExpedicoesService.php';

function fluxoCheck(bool $value, string $message): void { if (!$value) throw new RuntimeException($message); }
$pdo=new PDO('sqlite::memory:'); $pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION); $pdo->sqliteCreateFunction('NOW',fn()=>date('Y-m-d H:i:s'));
$pdo->exec('CREATE TABLE processos (id TEXT PRIMARY KEY)');
$pdo->exec('CREATE TABLE usuarios (id_usuario TEXT PRIMARY KEY)');
$pdo->exec('CREATE TABLE gestao_expedicoes_regras_tarefas (id TEXT PRIMARY KEY,categoria_id TEXT,ativo INTEGER)');
$pdo->exec('CREATE TABLE gestao_expedicoes_verbos (id TEXT PRIMARY KEY,nome TEXT,ativo INTEGER)');
$pdo->exec('CREATE TABLE gestao_expedicoes_tipos_tarefa (id TEXT PRIMARY KEY,nome TEXT,ativo INTEGER)');
$pdo->exec('CREATE TABLE gestao_expedicoes_destinos (id TEXT PRIMARY KEY,nome TEXT,ativo INTEGER)');
$pdo->exec('CREATE TABLE gestao_expedicoes_meios (id TEXT PRIMARY KEY,nome TEXT,ativo INTEGER)');
$pdo->exec('CREATE TABLE gestao_expedicoes_regra_etapas (id TEXT PRIMARY KEY,regra_id TEXT,ordem INTEGER,verbo_id TEXT,tipo_tarefa_id TEXT,destino_id TEXT,meio_id TEXT,area TEXT,prazo_dias INTEGER,prioridade_minima TEXT,alocacao_regra_id TEXT,estado_inicial TEXT)');
$pdo->exec('CREATE TABLE gestao_expedicoes (id TEXT PRIMARY KEY,processo_id TEXT,categoria_id TEXT,regra_id TEXT,situacao TEXT,prioridade TEXT,criado_por TEXT,iniciada_em TEXT,concluida_em TEXT,created_at TEXT,updated_at TEXT)');
$pdo->exec('CREATE TABLE gestao_expedicoes_tarefas (id TEXT PRIMARY KEY,expedicao_id TEXT,regra_id TEXT,etapa_id TEXT,tarefa_pai_id TEXT,ordem INTEGER,natureza TEXT,titulo TEXT,verbo_id TEXT,tipo_tarefa_id TEXT,destino_id TEXT,meio_id TEXT,area TEXT,prazo_dias INTEGER,vencimento_em TEXT,prioridade_minima TEXT,prioridade TEXT,alocacao_regra_id TEXT,status TEXT,concluida_em TEXT,concluida_por TEXT,cancelada_em TEXT,cancelada_por TEXT,created_at TEXT,updated_at TEXT)');
$processo='PRC-00000000000000000000000001';$categoria='ECA-00000000000000000000000001';$regra='EGR-00000000000000000000000001';$ator='USR-00000000000000000000000001';
$pdo->prepare('INSERT INTO processos VALUES (?)')->execute([$processo]);$pdo->prepare('INSERT INTO usuarios VALUES (?)')->execute([$ator]);$pdo->prepare('INSERT INTO gestao_expedicoes_regras_tarefas VALUES (?,?,1)')->execute([$regra,$categoria]);$pdo->prepare('INSERT INTO gestao_expedicoes_regra_etapas VALUES (?,?,1,?,?,?,?,?,?,?,?,?)')->execute(['EET-00000000000000000000000001',$regra,'Verbo','Tipo','Destino','Meio','cartorio',null,'medio',null,'pendente']);$pdo->prepare('INSERT INTO gestao_expedicoes_regra_etapas VALUES (?,?,2,?,?,?,?,?,?,?,?,?)')->execute(['EET-00000000000000000000000002',$regra,'Verbo','Tipo','Destino','Meio','cartorio',1,'medio',null,'pendente']);
$pdo->exec("INSERT INTO gestao_expedicoes_verbos VALUES ('Verbo','Assinar',1)");
$pdo->exec("INSERT INTO gestao_expedicoes_tipos_tarefa VALUES ('Tipo','Ofício',1)");
$pdo->exec("INSERT INTO gestao_expedicoes_destinos VALUES ('Destino','Vara',1)");
$pdo->exec("INSERT INTO gestao_expedicoes_meios VALUES ('Meio','PJe',1)");
$nova=(new GestaoExpedicoesService($pdo))->criar($processo,$categoria,$regra,'medio',$ator);
fluxoCheck(str_starts_with($nova['id'],'GEX-') && $nova['situacao']==='em_andamento','REI-437/438 deve validar e criar expedição.');
fluxoCheck((int)$pdo->query('SELECT COUNT(*) FROM gestao_expedicoes_tarefas')->fetchColumn()===2,'REI-439 deve materializar tarefas na mesma transação.');
$tarefas=$pdo->query('SELECT id,status FROM gestao_expedicoes_tarefas ORDER BY ordem')->fetchAll(PDO::FETCH_ASSOC);
fluxoCheck($tarefas[0]['status']==='pendente' && $tarefas[1]['status']==='bloqueada','REI-444 deve iniciar tarefas em sequência.');
$service=new GestaoExpedicoesService($pdo);
$service->concluirTarefa($tarefas[0]['id'],$ator,new DateTimeImmutable('2026-12-04 10:00:00',new DateTimeZone('America/Bahia')));
$proxima=$pdo->query('SELECT status,vencimento_em FROM gestao_expedicoes_tarefas ORDER BY ordem')->fetchAll(PDO::FETCH_ASSOC);
fluxoCheck($proxima[1]['status']==='pendente' && str_ends_with((string)$proxima[1]['vencimento_em'],'23:59:00'),'REI-440/446 deve liberar a próxima tarefa e calcular vencimento.');
$service->concluirTarefa($tarefas[1]['id'],$ator);
fluxoCheck($pdo->query('SELECT situacao FROM gestao_expedicoes')->fetchColumn()==='concluida','REI-446 deve concluir a expedição ao resolver todas as tarefas.');
echo "REI-437/438: validação e criação transacional verificadas.\n";
