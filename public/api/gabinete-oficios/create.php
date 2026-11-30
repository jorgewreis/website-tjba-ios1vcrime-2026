<?php
declare(strict_types=1);


require_once dirname(__DIR__, 3) . '/app/helpers/ApiErrorReporter.php';
ApiErrorReporter::register('public/api/gabinete-oficios/create.php');
header('Content-Type: application/json; charset=UTF-8');

$basePath = dirname(__DIR__, 3);
require_once $basePath . '/app/helpers/Conection.php';
require_once $basePath . '/app/helpers/BootstrapHelper.php';
require_once $basePath . '/app/helpers/ApiAccessGuard.php';
require_once $basePath . '/app/helpers/CnjValidator.php';
require_once $basePath . '/app/services/OficiosGabineteService.php';

ApiAccessGuard::requireAccess(['oficiosgabinete'], true);

$connection = Conection::getInstance()->getConnection();

$payload = file_get_contents('php://input') ?: '';
$parsed = json_decode($payload, true);
if (!is_array($parsed)) {
    $parsed = $_POST;
}

function assertCnjFormattedValue(array $input, string $key, string $fieldLabel): void
{
    if (!array_key_exists($key, $input)) {
        return;
    }
    $value = trim((string) ($input[$key] ?? ''));
    if ($value === '') {
        return;
    }
    if (!CnjValidator::isFormatted($value)) {
        throw new InvalidArgumentException($fieldLabel . ' deve ser enviado no formato CNJ completo (0000000-00.0000.0.00.0000).');
    }
    if (!CnjValidator::isValid($value)) {
        throw new InvalidArgumentException($fieldLabel . ' inválido. Verifique o dígito verificador e tente novamente.');
    }
}

try {
    assertCnjFormattedValue($parsed, 'numero_processo', 'Número do processo');

    $actorId = trim((string) ($_SESSION['id_usuario'] ?? ''));
    if ($actorId === '') {
        http_response_code(401);
        echo json_encode(['error' => 'Usuário não autenticado.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $parsed['criado_por'] = $actorId;

    $service = new OficiosGabineteService($connection);
    $newId = $service->create($parsed, $actorId);
    http_response_code(201);
    echo json_encode(['id' => $newId], JSON_UNESCAPED_UNICODE);
} catch (InvalidArgumentException $exception) {
    http_response_code(400);
    echo json_encode(['error' => $exception->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $exception) {
    http_response_code(500);
    echo json_encode(['error' => 'Erro ao registrar ofício: ' . ApiErrorReporter::genericMessage($exception, 'public/api/gabinete-oficios/create.php')], JSON_UNESCAPED_UNICODE);
}
