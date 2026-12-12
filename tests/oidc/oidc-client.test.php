<?php

declare(strict_types=1);

// Testes do cliente OIDC do legado (REI-560), sem rede e sem banco.
// Uso: php tests/oidc/oidc-client.test.php

require_once dirname(__DIR__, 2) . '/app/services/OidcClient.php';

const EMISSOR = 'https://dev.fokuscloud.com.br';
const CLIENTE = 'fokus-vara-web';
const REDIRECT = 'https://dev.ios1vcrime.com.br/oidc_callback.php';
const NONCE = 'nonce-de-teste-0123456789abcdef';
const KID = 'chave-teste-2026-12';

final class OidcFalso extends OidcClient
{
    /** @param array<string,mixed> $jwks */
    public function __construct(private array $jwks)
    {
        parent::__construct(EMISSOR, CLIENTE, REDIRECT);
    }

    protected function carregarJwks(): array
    {
        return $this->jwks;
    }
}

function falhar(string $mensagem): never
{
    fwrite(STDERR, "FAIL $mensagem\n");
    exit(1);
}

function afirmar(bool $condicao, string $mensagem): void
{
    if (!$condicao) {
        falhar($mensagem);
    }
}

function b64u(string $bin): string
{
    return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
}

/** @return array{0:string,1:array<string,mixed>} */
function gerarChave(): array
{
    $recurso = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    afirmar($recurso !== false, 'não foi possível gerar chave RSA de teste');
    openssl_pkey_export($recurso, $privada);
    $detalhes = openssl_pkey_get_details($recurso);

    $jwk = [
        'kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256', 'kid' => KID,
        'n' => b64u($detalhes['rsa']['n']), 'e' => b64u($detalhes['rsa']['e']),
    ];

    return [$privada, ['keys' => [$jwk]]];
}

/** @param array<string,mixed> $claims */
function assinarJwt(string $privada, array $claims, array $cabecalho = []): string
{
    $h = b64u(json_encode($cabecalho + ['alg' => 'RS256', 'typ' => 'JWT', 'kid' => KID], JSON_THROW_ON_ERROR));
    $p = b64u(json_encode($claims, JSON_THROW_ON_ERROR));
    openssl_sign("$h.$p", $assinatura, $privada, OPENSSL_ALGO_SHA256);

    return "$h.$p." . b64u($assinatura);
}

/** @return array<string,mixed> */
function claimsValidas(array $sobrescrever = []): array
{
    $agora = time();
    $base = [
        'iss' => EMISSOR, 'sub' => '42', 'aud' => CLIENTE, 'iat' => $agora, 'exp' => $agora + 90,
        'auth_time' => $agora - 5, 'nonce' => NONCE, 'acr' => 'urn:fokus:loa:2',
        'amr' => ['pwd', 'otp'], 'cpf' => '52998224725',
    ];
    foreach ($sobrescrever as $chave => $valor) {
        if ($valor === null) {
            unset($base[$chave]);
        } else {
            $base[$chave] = $valor;
        }
    }

    return $base;
}

function rejeita(OidcClient $cliente, string $jwt, string $motivoEsperado, string $rotulo): void
{
    try {
        $cliente->validarIdToken($jwt, NONCE);
    } catch (OidcException $erro) {
        afirmar($erro->motivo() === $motivoEsperado, "$rotulo: motivo '{$erro->motivo()}', esperado '$motivoEsperado'");
        return;
    }
    falhar("$rotulo: deveria ter sido recusado ($motivoEsperado)");
}

// 1. PKCE: vetor da RFC 7636, apêndice B.
afirmar(
    OidcClient::desafioDoVerificador('dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk') === 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM',
    'desafio PKCE S256 diverge do vetor da RFC 7636'
);
afirmar(strlen(OidcClient::novoVerificador()) === 43, 'verificador PKCE deve ter 43 caracteres');
afirmar(strlen(OidcClient::novoSegredo()) === 64, 'state/nonce devem ter 64 caracteres');

// 2. URL de autorização: parâmetros exigidos pelo Cloud.
$url = (new class (EMISSOR, CLIENTE, REDIRECT) extends OidcClient {
    public function url(): string
    {
        return $this->urlAutorizacao(str_repeat('s', 64), NONCE, str_repeat('c', 43));
    }

    protected function metadata(): array
    {
        return ['authorization_endpoint' => EMISSOR . '/oauth/authorize'];
    }
})->url();
parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
afirmar($q['response_type'] === 'code' && $q['scope'] === 'openid' && $q['code_challenge_method'] === 'S256', 'parâmetros de autorização incompletos');
afirmar($q['redirect_uri'] === REDIRECT && $q['client_id'] === CLIENTE, 'redirect_uri/client_id divergentes');

// 3. Configuração: exige HTTPS.
try {
    new OidcClient('http://dev.fokuscloud.com.br', CLIENTE, REDIRECT);
    falhar('issuer HTTP deveria ser recusado');
} catch (OidcException $erro) {
    afirmar($erro->motivo() === 'configuracao_invalida', 'motivo de configuração inválido');
}

// 4. id_token válido é aceito e devolve as declarações.
[$privada, $jwks] = gerarChave();
$cliente = new OidcFalso($jwks);
$claims = $cliente->validarIdToken(assinarJwt($privada, claimsValidas()), NONCE);
afirmar($claims['cpf'] === '52998224725' && $claims['acr'] === 'urn:fokus:loa:2', 'token válido não retornou as declarações');

// 5. Recusas.
rejeita($cliente, assinarJwt($privada, claimsValidas(['iss' => 'https://outro.exemplo'])), 'iss', 'iss');
rejeita($cliente, assinarJwt($privada, claimsValidas(['aud' => 'outro-cliente'])), 'aud', 'aud');
rejeita($cliente, assinarJwt($privada, claimsValidas(['aud' => [CLIENTE, 'outro']])), 'aud', 'aud múltiplo sem azp');
rejeita($cliente, assinarJwt($privada, claimsValidas(['exp' => time() - 120])), 'expirado', 'expirado');
rejeita($cliente, assinarJwt($privada, claimsValidas(['iat' => time() + 600])), 'iat', 'iat futuro');
rejeita($cliente, assinarJwt($privada, claimsValidas(['nonce' => 'outro-nonce-0123456789abcdef'])), 'nonce', 'nonce');
rejeita($cliente, assinarJwt($privada, claimsValidas(['acr' => 'urn:fokus:loa:1'])), 'acr', 'acr insuficiente');
rejeita($cliente, assinarJwt($privada, claimsValidas(['amr' => ['pwd']])), 'amr', 'amr sem segundo fator');
rejeita($cliente, assinarJwt($privada, claimsValidas(['cpf' => '529.982.247-25'])), 'cpf', 'cpf com máscara');
rejeita($cliente, assinarJwt($privada, claimsValidas(['cpf' => null])), 'cpf', 'cpf ausente');
rejeita($cliente, assinarJwt($privada, claimsValidas(['auth_time' => null])), 'auth_time', 'auth_time ausente');
rejeita($cliente, assinarJwt($privada, claimsValidas(['sub' => ''])), 'sub', 'sub vazio');

// Assinatura adulterada: troca o payload mantendo a assinatura original.
$jwtOriginal = assinarJwt($privada, claimsValidas());
[$h, $p, $s] = explode('.', $jwtOriginal);
$payloadAdulterado = b64u(json_encode(claimsValidas(['cpf' => '11144477735']), JSON_THROW_ON_ERROR));
rejeita($cliente, "$h.$payloadAdulterado.$s", 'assinatura_invalida', 'payload adulterado');

// Algoritmo "none" e HS256 são recusados antes de qualquer verificação.
rejeita($cliente, assinarJwt($privada, claimsValidas(), ['alg' => 'none']), 'alg_nao_aceito', 'alg none');
rejeita($cliente, assinarJwt($privada, claimsValidas(), ['alg' => 'HS256']), 'alg_nao_aceito', 'alg HS256');

// kid desconhecido.
rejeita($cliente, assinarJwt($privada, claimsValidas(), ['kid' => 'outra']), 'chave_inexistente', 'kid desconhecido');

// Assinado por outra chave com o mesmo kid.
[$outraPrivada] = gerarChave();
rejeita($cliente, assinarJwt($outraPrivada, claimsValidas()), 'assinatura_invalida', 'chave de outro emissor');

// Formato inválido.
rejeita($cliente, 'abc.def', 'formato_jwt', 'formato');

fwrite(STDOUT, "OK oidc-client: todos os testes passaram\n");
