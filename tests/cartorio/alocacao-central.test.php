<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/services/CartorioAlocacaoRegrasService.php';

function allocationExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->sqliteCreateFunction('NOW', static fn (): string => date('Y-m-d H:i:s'));
$db->exec("CREATE TABLE usuarios (id_usuario TEXT PRIMARY KEY, nome TEXT, sobrenome TEXT, cadastro_ativo INTEGER);
CREATE TABLE usuario_perfil (usuario TEXT, perfil TEXT);
CREATE TABLE alocacoes_regras (id TEXT PRIMARY KEY, regra TEXT, descricao TEXT, usuario_id TEXT, usuario_atualiza_id TEXT, created_at TEXT, updated_at TEXT);
CREATE TABLE cartorio_alocacoes_regras_historico (id TEXT PRIMARY KEY, regra TEXT, usuario_anterior_id TEXT, usuario_novo_id TEXT, autor_id TEXT, acao TEXT, created_at TEXT);
INSERT INTO usuarios VALUES ('u-worker','Ana','Silva',1), ('u-chief','Bruna','Lima',1), ('u-inactive','Caio','Souza',0), ('u-student','Davi','Alves',1);
INSERT INTO usuario_perfil VALUES ('u-worker','SERVIDOR'), ('u-chief','CHEFIA'), ('u-inactive','SERVIDOR'), ('u-student','ESTUDANTE');");

$catalog = CartorioAlocacaoRegrasCatalogo::all();
allocationExpect(count($catalog) === 17, 'Catálogo central deve conter os 17 tipos operacionais atuais.');
allocationExpect(CartorioAlocacaoRegrasCatalogo::find('ALLOCATE-MEDIDAS-PROTETIVAS') !== null, 'Regra de Medidas Protetivas ausente.');
allocationExpect(CartorioAlocacaoRegrasCatalogo::find('ALLOCATE-EDITAIS-ENVIO-DJEN') === null, 'Não deve expor etapa legada sem consumidor ativo.');
allocationExpect(CartorioAlocacaoRegrasService::userCanManage(['ADMIN']), 'Admin deve poder gerir regras.');
allocationExpect(CartorioAlocacaoRegrasService::userCanManage(['CHEFIA']), 'Chefia deve poder gerir regras.');
allocationExpect(!CartorioAlocacaoRegrasService::userCanManage(['SERVIDOR-CARTORIO']), 'Servidor sem chefia não pode gerir regras.');

$dbWithoutRuleTable = new PDO('sqlite::memory:');
$dbWithoutRuleTable->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$serviceWithoutRuleTable = new CartorioAlocacaoRegrasService($dbWithoutRuleTable);
allocationExpect($serviceWithoutRuleTable->assignedUser('ALLOCATE-CARTAS-EXPEDIDAS-ENVIO') === null, 'Sem tabela de regras, tarefa não deve falhar nem receber alocação automática.');

$service = new CartorioAlocacaoRegrasService($db);
$eligible = $service->eligibleUsers();
allocationExpect(count($eligible) === 1 && $eligible[0]['id'] === 'u-worker', 'Elegibilidade deve excluir estudantes, inativos e perfis de chefia.');
$service->save('ALLOCATE-MEDIDAS-PROTETIVAS', 'u-worker', 'u-chief');
allocationExpect($service->assignedUser('ALLOCATE-MEDIDAS-PROTETIVAS') === 'u-worker', 'Regra não retornou servidor elegível.');
$assigned = null;
allocationExpect($service->assignToTask('ALLOCATE-MEDIDAS-PROTETIVAS', static function (string $id) use (&$assigned): void { $assigned = $id; }), 'Regra ativa não foi aplicada.');
allocationExpect($assigned === 'u-worker', 'Aplicação não recebeu o servidor configurado.');
$service->save('ALLOCATE-MEDIDAS-PROTETIVAS', 'u-worker', 'u-chief');
allocationExpect((int) $db->query('SELECT COUNT(*) FROM cartorio_alocacoes_regras_historico')->fetchColumn() === 1, 'Alteração sem mudança não deve duplicar histórico.');
$service->clear('ALLOCATE-MEDIDAS-PROTETIVAS', 'u-chief');
allocationExpect($service->assignedUser('ALLOCATE-MEDIDAS-PROTETIVAS') === null, 'Regra desativada ainda está ativa.');
allocationExpect((int) $db->query('SELECT COUNT(*) FROM cartorio_alocacoes_regras_historico')->fetchColumn() === 2, 'Histórico de configuração incompleto.');
try {
    $service->save('REGRA-ARBITRARIA', 'u-worker', 'u-chief');
    throw new RuntimeException('Regra fora do catálogo foi aceita.');
} catch (InvalidArgumentException) {
}
try {
    $service->save('ALLOCATE-MEDIDAS-PROTETIVAS', 'u-chief', 'u-chief');
    throw new RuntimeException('Usuário de chefia foi aceito como responsável automático.');
} catch (InvalidArgumentException) {
}

echo "PASS regras centralizadas: catálogo, permissões, elegibilidade, aplicação e histórico\n";
