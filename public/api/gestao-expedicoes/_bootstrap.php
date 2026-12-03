<?php
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/app/helpers/ApiErrorReporter.php';
require_once dirname(__DIR__, 3) . '/app/helpers/ApiAccessGuard.php';
require_once dirname(__DIR__, 3) . '/app/helpers/GestaoExpedicoesHistoricoSchema.php';

function gestaoExpedicoesJson(int $status, array $payload): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) {
        http_response_code(500);
        $json = '{"error":"Não foi possível concluir a operação."}';
    }
    echo $json;
    exit;
}

function gestaoExpedicoesGuard(array $pages, bool $write): void
{
    require_once dirname(__DIR__, 3) . '/app/access/GestaoExpedicoesPages.php';
    if (!GestaoExpedicoesPages::enabled()) {
        gestaoExpedicoesJson(404, ['error' => 'Recurso não encontrado.']);
    }
    ApiAccessGuard::requireAccess($pages, $write);
    if ($write) {
        gestaoExpedicoesRequireCsrf();
    }
}

function gestaoExpedicoesRequireCsrf(): void
{
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
    if (!is_string($token) || trim($token) === '') {
        $body = gestaoExpedicoesParsedBody();
        $candidate = $body['csrf_token'] ?? null;
        $token = is_string($candidate) ? $candidate : null;
    }
    if (!is_string($token) || !Security::verifyCSRFToken(trim($token))) {
        gestaoExpedicoesJson(403, ['error' => 'Requisição inválida. Atualize a página e tente novamente.']);
    }
}

function gestaoExpedicoesRequireMethod(string $method): void
{
    $actual = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($actual !== strtoupper($method)) {
        header('Allow: ' . strtoupper($method));
        gestaoExpedicoesJson(405, ['error' => 'Método não permitido.']);
    }
}

function gestaoExpedicoesActorId(): string
{
    $id = trim((string) ($_SESSION['id_usuario'] ?? ''));
    if ($id === '' || preg_match('/^[A-Za-z0-9_-]{1,80}$/', $id) !== 1) {
        gestaoExpedicoesJson(401, ['error' => 'Sessão expirada ou não autenticada.']);
    }

    return $id;
}

/** @return list<string> */
function gestaoExpedicoesProfiles(string $actorId): array
{
    return UsuarioPerfisAutorizacao::perfisDoUsuario($actorId);
}

function gestaoExpedicoesConnection(): PDO
{
    require_once dirname(__DIR__, 3) . '/app/helpers/Conection.php';

    return Conection::getInstance()->getConnection();
}

/** @return array<string, mixed> */
function gestaoExpedicoesParsedBody(): array
{
    static $parsed = null;
    if (is_array($parsed)) {
        return $parsed;
    }
    $raw = file_get_contents('php://input');
    $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
    if (!is_array($decoded)) {
        $decoded = $_POST;
    }
    $parsed = is_array($decoded) ? $decoded : [];

    return $parsed;
}

function gestaoExpedicoesRequireId(string $value, string $prefix): string
{
    $value = strtoupper(trim($value));
    if (preg_match('/^' . preg_quote($prefix, '/') . '-[A-Z0-9]{26}$/', $value) !== 1) {
        gestaoExpedicoesJson(400, ['error' => 'Identificador inválido.']);
    }

    return $value;
}

function gestaoExpedicoesMutate(PDO $connection, callable $operation): mixed
{
    $ownsTransaction = !$connection->inTransaction();
    if ($ownsTransaction && !$connection->beginTransaction()) {
        throw new RuntimeException('Não foi possível iniciar a transação.');
    }
    try {
        $result = $operation();
        if ($ownsTransaction && !$connection->commit()) {
            throw new RuntimeException('Não foi possível confirmar a transação.');
        }

        return $result;
    } catch (Throwable $exception) {
        if ($ownsTransaction && $connection->inTransaction()) {
            $connection->rollBack();
        }
        throw $exception;
    }
}

function gestaoExpedicoesRun(callable $operation): void
{
    require_once dirname(__DIR__, 3) . '/app/services/GestaoExpedicoesCatalogosService.php';
    require_once dirname(__DIR__, 3) . '/app/services/GestaoExpedicoesRegrasService.php';
    require_once dirname(__DIR__, 3) . '/app/access/GestaoExpedicoesRecordAccess.php';
    try {
        $result = $operation();
        gestaoExpedicoesJson(200, ['data' => $result]);
    } catch (GestaoExpedicoesCatalogosForbidden | GestaoExpedicoesRegrasForbidden | GestaoExpedicoesRecordForbidden $exception) {
        gestaoExpedicoesJson(403, ['error' => 'Acesso negado.']);
    } catch (InvalidArgumentException $exception) {
        gestaoExpedicoesJson(400, ['error' => $exception->getMessage()]);
    } catch (PDOException $exception) {
        $code = (int) ($exception->errorInfo[1] ?? 0);
        if ($code === 1146) {
            gestaoExpedicoesJson(503, [
                'error' => GestaoExpedicoesHistoricoSchema::MENSAGEM_INDISPONIVEL,
            ]);
        }
        ApiErrorReporter::logUnexpected($exception, 'public/api/gestao-expedicoes');
        gestaoExpedicoesJson(500, ['error' => 'Não foi possível concluir a operação.']);
    } catch (RuntimeException $exception) {
        if ($exception->getMessage() === GestaoExpedicoesHistoricoSchema::MENSAGEM_INDISPONIVEL) {
            gestaoExpedicoesJson(503, ['error' => $exception->getMessage()]);
        }
        ApiErrorReporter::logUnexpected($exception, 'public/api/gestao-expedicoes');
        gestaoExpedicoesJson(500, ['error' => 'Não foi possível concluir a operação.']);
    } catch (Throwable $exception) {
        ApiErrorReporter::logUnexpected($exception, 'public/api/gestao-expedicoes');
        gestaoExpedicoesJson(500, ['error' => 'Não foi possível concluir a operação.']);
    }
}
