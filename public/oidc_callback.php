<?php
declare(strict_types=1);

/**
 * Retorno do Fokus Cloud (REI-560). Confere state, troca o código com PKCE, valida o
 * id_token (assinatura, declarações, acr e amr) e só então vincula a conta pelo CPF.
 * Não cria contas: quem não estiver cadastrado na Vara é recusado.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../app/helpers/Conection.php';
require_once __DIR__ . '/../app/models/Usuario.php';
require_once __DIR__ . '/../app/helpers/EffectiveAccessProfiles.php';
require_once __DIR__ . '/../app/services/OidcClient.php';

header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');

const OIDC_JANELA_LOGIN_SEGUNDOS = 600;

/** Encerra com mensagem genérica; o motivo técnico fica só no log do servidor. */
function oidcFalhar(int $status, string $motivo, string $mensagem): never
{
    error_log('oidc_callback: ' . $motivo);
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="UTF-8"><title>Entrada</title></head><body>';
    echo '<p>' . htmlspecialchars($mensagem, ENT_QUOTES, 'UTF-8') . '</p>';
    echo '<p><a href="/index.php">Voltar à página de entrada</a></p></body></html>';
    exit;
}

if (envValue('OIDC_ENABLED', '') !== '1') {
    http_response_code(404);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    exit;
}

$pendente = $_SESSION['oidc_login'] ?? null;
unset($_SESSION['oidc_login']); // uso único, mesmo em caso de falha

if (!is_array($pendente) || (time() - (int) ($pendente['iniciado_em'] ?? 0)) > OIDC_JANELA_LOGIN_SEGUNDOS) {
    oidcFalhar(400, 'sessao_expirada_ou_ausente', 'O pedido de entrada expirou. Inicie a entrada novamente.');
}

if (isset($_GET['error'])) {
    oidcFalhar(403, 'emissor_recusou', 'A entrada pelo Fokus Cloud foi cancelada ou recusada.');
}

$state = $_GET['state'] ?? null;
$codigo = $_GET['code'] ?? null;
if (!is_string($state) || !hash_equals((string) $pendente['state'], $state)) {
    oidcFalhar(400, 'state_divergente', 'Não foi possível confirmar a origem do pedido. Tente novamente.');
}
if (!is_string($codigo) || $codigo === '' || strlen($codigo) > 128) {
    oidcFalhar(400, 'codigo_ausente', 'Não foi possível concluir a entrada. Tente novamente.');
}

try {
    $cliente = new OidcClient(
        (string) envValue('OIDC_ISSUER', ''),
        (string) envValue('OIDC_CLIENT_ID', ''),
        (string) envValue('OIDC_REDIRECT_URI', '')
    );
    $idToken = $cliente->trocarCodigo($codigo, (string) $pendente['verificador']);
    $claims = $cliente->validarIdToken($idToken, (string) $pendente['nonce']);
} catch (OidcException $erro) {
    oidcFalhar(502, 'validacao_falhou:' . $erro->motivo(), 'Não foi possível validar a sua identidade. Tente novamente.');
}

$cpf = (string) $claims['cpf'];
if (!Security::validarCPF($cpf)) {
    oidcFalhar(403, 'cpf_invalido', 'O CPF informado pelo Fokus Cloud não é válido.');
}

$usuario = new Usuario();
$resultado = $usuario->autenticarPorCpfOidc($cpf);
if (($resultado['success'] ?? false) !== true) {
    if (!empty($resultado['inactive'])) {
        oidcFalhar(403, 'cadastro_inativo', 'Seu cadastro está pendente de validação. Procure a diretoria ou o administrador do sistema.');
    }
    oidcFalhar(403, 'sem_vinculo', 'Sua conta do Fokus Cloud não está vinculada a um servidor desta Vara. Procure a chefia.');
}

$tokenSessao = Security::generateSecureToken();
$perfis = $resultado['perfis'] ?? [];
if (is_array($perfis)) {
    EffectiveAccessProfiles::applyDefaultOperacionalIfCumulative($perfis);
}

if (!$usuario->atualizarTokenOidc((string) $resultado['id_usuario'], $tokenSessao, TOKEN_EXPIRATION_HOURS)) {
    oidcFalhar(500, 'token_nao_persistido', 'Não foi possível iniciar a sua sessão. Tente novamente.');
}

session_regenerate_id(true);
Security::initializeAuthenticatedSession(
    (string) $resultado['id_usuario'],
    $resultado['perfil'],
    $tokenSessao,
    (string) ($resultado['nome'] ?? '')
);
$usuario->registrarUltimoAcesso((string) $resultado['id_usuario']);

// Trilha de auditoria mínima do vínculo: identificador interno, método e acr. Sem CPF, sem tokens.
$amr = is_array($claims['amr'] ?? null) ? implode(',', array_map('strval', $claims['amr'])) : '';
error_log(sprintf(
    'oidc_vinculo: usuario=%s acr=%s amr=%s',
    (string) $resultado['id_usuario'],
    (string) ($claims['acr'] ?? ''),
    $amr
));

header('Location: /home.php');
exit;
