<?php
declare(strict_types=1);

require_once __DIR__ . '/UsuarioPerfisAutorizacao.php';

/** Shared request handling for mirrored cartório deallocation endpoints. */
final class CartorioAlocacaoHttp
{
    public static function desalocar(PDO $connection, object $service, string $context): void
    {
        $rawPayload = file_get_contents('php://input') ?: '';
        $parsed = json_decode($rawPayload, true);
        if (!is_array($parsed)) {
            $parsed = $_POST;
        }
        $alocadoId = trim((string) ($parsed['alocado_id'] ?? ''));
        if ($alocadoId === '') {
            http_response_code(400);
            echo json_encode(['error' => 'alocado_id obrigatório.'], JSON_UNESCAPED_UNICODE);
            return;
        }
        $userId = trim((string) ($_SESSION['id_usuario'] ?? ''));
        if ($userId === '') {
            http_response_code(401);
            echo json_encode(['error' => 'Usuário não autenticado.'], JSON_UNESCAPED_UNICODE);
            return;
        }
        $perfisGestao = ['ADMIN', 'CHEFIA', 'DIRETORA', 'MAGISTRADA'];
        $isGestao = count(array_intersect(UsuarioPerfisAutorizacao::perfisDoUsuario($userId), $perfisGestao)) > 0;
        try {
            if (!$service->removeAlocado($alocadoId, $userId, $isGestao)) {
                http_response_code(404);
                echo json_encode(['error' => 'Alocação não encontrada ou indisponível para remoção.'], JSON_UNESCAPED_UNICODE);
                return;
            }
            echo json_encode(['deleted' => true], JSON_UNESCAPED_UNICODE);
        } catch (InvalidArgumentException $error) {
            http_response_code(400);
            echo json_encode(['error' => $error->getMessage()], JSON_UNESCAPED_UNICODE);
        } catch (Throwable $error) {
            http_response_code(500);
            echo json_encode(['error' => 'Erro ao remover alocação: ' . ApiErrorReporter::genericMessage($error, $context)], JSON_UNESCAPED_UNICODE);
        }
    }
}
