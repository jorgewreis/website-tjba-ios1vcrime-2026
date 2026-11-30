<?php
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/app/helpers/ApiErrorReporter.php';
ApiErrorReporter::register('public/api/cartorio-oficios-v2/fluxos.php');
require_once dirname(__DIR__, 3) . '/app/helpers/ApiAccessGuard.php';
$write = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST';
ApiAccessGuard::requireAccess(['oficiosfluxos'], $write);

header('Content-Type: application/json; charset=UTF-8');
require_once dirname(__DIR__, 3) . '/app/helpers/Conection.php';
require_once dirname(__DIR__, 3) . '/app/helpers/UsuarioPerfisAutorizacao.php';
require_once dirname(__DIR__, 3) . '/app/repositories/OficiosCartorioFluxosRepository.php';

try {
    $repo = new OficiosCartorioFluxosRepository(Conection::getInstance()->getConnection());
    if (!$write) {
        echo json_encode(['excecoes' => $repo->excecoes()], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $profiles = UsuarioPerfisAutorizacao::perfisDoUsuario(trim((string) ($_SESSION['id_usuario'] ?? '')));
    if (count(array_intersect($profiles, ['ADMIN', 'DIRETORA', 'MAGISTRADA'])) === 0) {
        http_response_code(403);
        echo json_encode(['error' => 'Apenas admin, diretora ou magistrada podem configurar os fluxos.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $payload = json_decode(file_get_contents('php://input') ?: '', true);
    if (!is_array($payload) || !is_array($payload['excecoes'] ?? null)) {
        throw new InvalidArgumentException('Informe a lista de tipos excepcionais.');
    }
    $repo->salvarExcecoes(array_values(array_filter($payload['excecoes'], 'is_string')));
    echo json_encode(['saved' => true], JSON_UNESCAPED_UNICODE);
} catch (InvalidArgumentException $exception) {
    http_response_code(400);
    echo json_encode(['error' => $exception->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $exception) {
    http_response_code(500);
    echo json_encode(['error' => ApiErrorReporter::genericMessage($exception, 'public/api/cartorio-oficios-v2/fluxos.php')], JSON_UNESCAPED_UNICODE);
}
