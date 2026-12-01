<?php
declare(strict_types=1);
require_once __DIR__ . '/../../app/services/GestaoExpedicoesService.php';

function fluxoCheck(bool $value, string $message): void { if (!$value) throw new RuntimeException($message); }
$pdo=new PDO('sqlite::memory:'); $pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION); $pdo->sqliteCreateFunction('NOW',fn()=>date('Y-m-d H:i:s'));
$pdo->exec('CREATE TABLE processos (id TEXT PRIMARY KEY)');
$pdo->exec('CREATE TABLE usuarios (id_usuario TEXT PRIMARY KEY)');
$pdo->exec('CREATE TABLE gestao_expedicoes_regras_tarefas (id TEXT PRIMARY KEY,categoria_id TEXT,ativo INTEGER)');
$pdo->exec('CREATE TABLE gestao_expedicoes_regra_etapas (id TEXT PRIMARY KEY,regra_id TEXT,ordem INTEGER,verbo_id TEXT,tipo_tarefa_id TEXT,destino_id TEXT,meio_id TEXT,area TEXT,prazo_dias INTEGER,prioridade_minima TEXT,alocacao_regra_id TEXT,estado_inicial TEXT)');
$pdo->exec('CREATE TABLE gestao_expedicoes (id TEXT PRIMARY KEY,processo_id TEXT,categoria_id TEXT,regra_id TEXT,situacao TEXT,prioridade TEXT,criado_por TEXT,iniciada_em TEXT,created_at TEXT,updated_at TEXT)');
$pdo->exec('CREATE TABLE gestao_expedicoes_tarefas (id TEXT PRIMARY KEY,expedicao_id TEXT,regra_id TEXT,etapa_id TEXT,tarefa_pai_id TEXT,ordem INTEGER,natureza TEXT,titulo TEXT,verbo_id TEXT,tipo_tarefa_id TEXT,destino_id TEXT,meio_id TEXT,area TEXT,prazo_dias INTEGER,prioridade_minima TEXT,prioridade TEXT,alocacao_regra_id TEXT,status TEXT,concluida_em TEXT,concluida_por TEXT,created_at TEXT,updated_at TEXT)');
$processo='PRC-00000000000000000000000001';$categoria='ECA-00000000000000000000000001';$regra='EGR-00000000000000000000000001';$ator='USR-00000000000000000000000001';
$pdo->prepare('INSERT INTO processos VALUES (?)')->execute([$processo]);$pdo->prepare('INSERT INTO usuarios VALUES (?)')->execute([$ator]);$pdo->prepare('INSERT INTO gestao_expedicoes_regras_tarefas VALUES (?,?,1)')->execute([$regra,$categoria]);$pdo->prepare('INSERT INTO gestao_expedicoes_regra_etapas VALUES (?,?,1,?,?,?,?,?,?,?,?,?)')->execute(['EET-00000000000000000000000001',$regra,'Verbo','Tipo','Destino','Meio','cartorio',null,'medio',null,'pendente']);$pdo->prepare('INSERT INTO gestao_expedicoes_regra_etapas VALUES (?,?,2,?,?,?,?,?,?,?,?,?)')->execute(['EET-00000000000000000000000002',$regra,'Verbo','Tipo','Destino','Meio','cartorio',1,'medio',null,'pendente']);
$nova=(new GestaoExpedicoesService($pdo))->criar($processo,$categoria,$regra,'medio',$ator);
fluxoCheck(str_starts_with($nova['id'],'GEX-') && $nova['situacao']==='em_andamento','REI-437/438 deve validar e criar expedição.');
fluxoCheck((int)$pdo->query('SELECT COUNT(*) FROM gestao_expedicoes_tarefas')->fetchColumn()===2,'REI-439 deve materializar tarefas na mesma transação.');
echo "REI-437/438: validação e criação transacional verificadas.\n";
