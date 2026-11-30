<?php
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/app/helpers/ApiErrorReporter.php';
ApiErrorReporter::register('public/api/cartorio-editais/delete.php');
require_once dirname(__DIR__, 3) . '/app/helpers/ApiAccessGuard.php';
ApiAccessGuard::requireAccess(['editaisedit'], true);


$basePath = dirname(__DIR__, 3);
require_once $basePath . '/app/helpers/Conection.php';
require_once $basePath . '/app/helpers/BootstrapHelper.php';
require_once $basePath . '/app/helpers/ApiJsonResponse.php';
require_once $basePath . '/app/services/EditaisService.php';
require_once $basePath . '/app/helpers/DeleteAuthorization.php';

if (!bootstrapRequireTrustedPostRequest()) {
    ApiJsonResponse::send(['error' => 'Requisição inválida.'], 403);
    exit;
}

$connection = Conection::getInstance()->getConnection();

$userId = $_SESSION['id_usuario'] ?? null;
$podeExcluir = DeleteAuthorization::usuarioPodeExcluir(
    $userId !== null ? trim((string) $userId) : null
);

if (!$podeExcluir) {
    ApiJsonResponse::send(['error' => 'Seu perfil não tem permissão para excluir. Apenas admin, chefia, diretora ou magistrada.'], 403);
    exit;
}

$parsed = ApiJsonResponse::readJsonPayload();

$id = trim((string) ($parsed['id'] ?? $_GET['id'] ?? ''));
$actorId = trim((string) ($userId ?? ''));
if ($actorId === '') {
    ApiJsonResponse::send(['error' => 'Usuário não autenticado.'], 401);
    exit;
}
if ($id === '') {
    ApiJsonResponse::send(['error' => 'Identificador obrigatório para exclusão.'], 400);
    exit;
}

try {
    $service = new EditaisService($connection);
    $resultado = $service->delete($id, $actorId);
    ApiJsonResponse::send(is_array($resultado) ? $resultado : ['deleted' => (bool) $resultado], 200);
} catch (\InvalidArgumentException $exception) {
    ApiJsonResponse::send(['error' => $exception->getMessage()], 400);
} catch (\Throwable $exception) {
    ApiErrorReporter::logUnexpected($exception, 'public/api/cartorio-editais/delete.php');
    ApiJsonResponse::send(['error' => 'Erro ao excluir edital.'], 500);
}
