<?php
declare(strict_types=1);

/**
 * Cliente OpenID Connect do site legado, com o Fokus Cloud como emissor único (REI-560).
 *
 * Fluxo: Authorization Code com PKCE (S256), sem segredo de cliente. Antes de aceitar
 * o id_token, valida-se a assinatura RS256 com a chave do JWKS identificada por `kid`,
 * além de iss, aud, exp, iat, nonce, sub, acr, amr e o formato do CPF. A sessão PHP só
 * é criada pelo chamador depois dessas verificações e do vínculo por CPF.
 *
 * Variáveis do ambiente (.env do servidor):
 *   OIDC_ENABLED        "1" liga o fluxo; qualquer outro valor deixa as rotas indisponíveis
 *   OIDC_ISSUER         origem HTTPS do Fokus Cloud, ex.: https://dev.fokuscloud.com.br
 *   OIDC_CLIENT_ID      identificador do cliente registrado no Cloud para este site
 *   OIDC_REDIRECT_URI   URL HTTPS exata de retorno (oidc_callback.php), igual à registrada no Cloud
 *
 * Esta classe não lê senhas, não acessa o banco e não registra tokens em log.
 */

final class OidcException extends RuntimeException
{
    public function __construct(private readonly string $motivo)
    {
        parent::__construct($motivo);
    }

    /** Código curto e sem dados sensíveis, usado em log e na mensagem ao usuário. */
    public function motivo(): string
    {
        return $this->motivo;
    }
}

class OidcClient
{
    public const ACR_PADRAO = 'urn:fokus:loa:2';

    private const TOLERANCIA_RELOGIO = 30;
    private const TIMEOUT_SEGUNDOS = 10;
    private const TAMANHO_MAXIMO_RESPOSTA = 65536;

    private string $issuer;
    private string $clientId;
    private string $redirectUri;
    private string $acrExigido;

    /** @var array<string,mixed>|null */
    private ?array $metadata = null;

    public function __construct(
        string $issuer,
        string $clientId,
        string $redirectUri,
        string $acrExigido = self::ACR_PADRAO
    ) {
        $issuer = rtrim($issuer, '/');
        if (!self::urlHttps($issuer) || !self::urlHttps($redirectUri) || $clientId === '' || $acrExigido === '') {
            throw new OidcException('configuracao_invalida');
        }

        $this->issuer = $issuer;
        $this->clientId = $clientId;
        $this->redirectUri = $redirectUri;
        $this->acrExigido = $acrExigido;
    }

    /* ======================================================
       Parâmetros de autorização (PKCE, state, nonce)
       ====================================================== */

    /** Verificador PKCE com 43 caracteres (32 bytes em base64url). */
    public static function novoVerificador(): string
    {
        return self::b64uEncode(random_bytes(32));
    }

    public static function desafioDoVerificador(string $verificador): string
    {
        return self::b64uEncode(hash('sha256', $verificador, true));
    }

    /** Valor aleatório para state e nonce (64 caracteres hexadecimais). */
    public static function novoSegredo(): string
    {
        return bin2hex(random_bytes(32));
    }

    public function urlAutorizacao(string $state, string $nonce, string $desafioPkce): string
    {
        $endpoint = (string) $this->metadata()['authorization_endpoint'];

        return $endpoint . '?' . http_build_query([
            'response_type' => 'code',
            'client_id' => $this->clientId,
            'redirect_uri' => $this->redirectUri,
            'scope' => 'openid',
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => $desafioPkce,
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /* ======================================================
       Troca do código e validação do id_token
       ====================================================== */

    /** Troca o código pelo id_token. Retorna apenas o JWT, sem registrar a resposta. */
    public function trocarCodigo(string $codigo, string $verificador): string
    {
        $resposta = $this->http('POST', (string) $this->metadata()['token_endpoint'], [
            'grant_type' => 'authorization_code',
            'code' => $codigo,
            'client_id' => $this->clientId,
            'redirect_uri' => $this->redirectUri,
            'code_verifier' => $verificador,
        ]);

        $json = json_decode($resposta, true);
        if (!is_array($json) || !isset($json['id_token']) || !is_string($json['id_token']) || $json['id_token'] === '') {
            throw new OidcException('token_ausente');
        }

        return $json['id_token'];
    }

    /**
     * Valida assinatura e declarações do id_token. Retorna as declarações quando tudo confere.
     *
     * @return array<string,mixed>
     */
    public function validarIdToken(string $jwt, string $nonceEsperado): array
    {
        $partes = explode('.', $jwt);
        if (count($partes) !== 3) {
            throw new OidcException('formato_jwt');
        }
        [$cabecalho64, $payload64, $assinatura64] = $partes;

        $cabecalho = self::jsonB64($cabecalho64);
        if ($cabecalho === null) {
            throw new OidcException('cabecalho_invalido');
        }
        if (($cabecalho['alg'] ?? null) !== 'RS256') {
            throw new OidcException('alg_nao_aceito');
        }
        $kid = $cabecalho['kid'] ?? null;
        if (!is_string($kid) || $kid === '') {
            throw new OidcException('kid_ausente');
        }

        $chave = $this->chavePorKid($kid);
        $n = self::b64uDecode((string) $chave['n']);
        $e = self::b64uDecode((string) $chave['e']);
        if ($n === false || $e === false || $n === '' || $e === '') {
            throw new OidcException('chave_invalida');
        }

        $assinatura = self::b64uDecode($assinatura64);
        if ($assinatura === false || $assinatura === '') {
            throw new OidcException('assinatura_invalida');
        }
        $pem = self::pemRsa($n, $e);
        if (openssl_verify($cabecalho64 . '.' . $payload64, $assinatura, $pem, OPENSSL_ALGO_SHA256) !== 1) {
            throw new OidcException('assinatura_invalida');
        }

        $claims = self::jsonB64($payload64);
        if ($claims === null) {
            throw new OidcException('payload_invalido');
        }
        $this->validarDeclaracoes($claims, $nonceEsperado);

        return $claims;
    }

    /** @param array<string,mixed> $claims */
    private function validarDeclaracoes(array $claims, string $nonceEsperado): void
    {
        if (($claims['iss'] ?? null) !== $this->issuer) {
            throw new OidcException('iss');
        }

        $aud = $claims['aud'] ?? null;
        if (is_string($aud)) {
            $audOk = $aud === $this->clientId;
        } elseif (is_array($aud)) {
            $audOk = in_array($this->clientId, $aud, true)
                && (count($aud) === 1 || ($claims['azp'] ?? null) === $this->clientId);
        } else {
            $audOk = false;
        }
        if (!$audOk) {
            throw new OidcException('aud');
        }

        $agora = time();
        $exp = $claims['exp'] ?? null;
        if (!is_int($exp) || $agora > $exp + self::TOLERANCIA_RELOGIO) {
            throw new OidcException('expirado');
        }
        $iat = $claims['iat'] ?? null;
        if (!is_int($iat) || $iat > $agora + self::TOLERANCIA_RELOGIO) {
            throw new OidcException('iat');
        }

        $nonce = $claims['nonce'] ?? null;
        if ($nonceEsperado === '' || !is_string($nonce) || !hash_equals($nonceEsperado, $nonce)) {
            throw new OidcException('nonce');
        }

        $sub = $claims['sub'] ?? null;
        if (!is_string($sub) || $sub === '') {
            throw new OidcException('sub');
        }

        if (($claims['acr'] ?? null) !== $this->acrExigido) {
            throw new OidcException('acr');
        }

        $amr = $claims['amr'] ?? null;
        if (!is_array($amr) || !in_array('pwd', $amr, true)
            || !(in_array('otp', $amr, true) || in_array('mfa', $amr, true))) {
            throw new OidcException('amr');
        }

        if (!is_int($claims['auth_time'] ?? null)) {
            throw new OidcException('auth_time');
        }

        $cpf = $claims['cpf'] ?? null;
        if (!is_string($cpf) || preg_match('/^\d{11}$/', $cpf) !== 1) {
            throw new OidcException('cpf');
        }
    }

    /* ======================================================
       Metadados, JWKS e HTTP
       ====================================================== */

    /** @return array<string,mixed> */
    protected function metadata(): array
    {
        if ($this->metadata !== null) {
            return $this->metadata;
        }

        $json = json_decode($this->http('GET', $this->issuer . '/.well-known/openid-configuration'), true);
        if (!is_array($json) || ($json['issuer'] ?? null) !== $this->issuer) {
            throw new OidcException('discovery_invalida');
        }

        $host = (string) parse_url($this->issuer, PHP_URL_HOST);
        foreach (['authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $campo) {
            $url = $json[$campo] ?? null;
            if (!is_string($url) || !self::urlHttps($url) || strcasecmp((string) parse_url($url, PHP_URL_HOST), $host) !== 0) {
                throw new OidcException('discovery_' . $campo);
            }
        }

        return $this->metadata = $json;
    }

    /** Obtém o conjunto de chaves públicas do emissor. Testes podem substituí-lo. @return array<string,mixed> */
    protected function carregarJwks(): array
    {
        $jwks = json_decode($this->http('GET', (string) $this->metadata()['jwks_uri']), true);
        if (!is_array($jwks) || !isset($jwks['keys']) || !is_array($jwks['keys'])) {
            throw new OidcException('jwks_invalido');
        }

        return $jwks;
    }

    /** @return array<string,mixed> chave JWK RSA de assinatura com o kid informado */
    private function chavePorKid(string $kid): array
    {
        $jwks = $this->carregarJwks();

        foreach ($jwks['keys'] as $chave) {
            if (!is_array($chave)
                || ($chave['kid'] ?? null) !== $kid
                || ($chave['kty'] ?? null) !== 'RSA'
                || ($chave['alg'] ?? 'RS256') !== 'RS256'
                || ($chave['use'] ?? 'sig') !== 'sig'
                || !is_string($chave['n'] ?? null)
                || !is_string($chave['e'] ?? null)) {
                continue;
            }

            return $chave;
        }

        throw new OidcException('chave_inexistente');
    }

    /** @param array<string,string>|null $formulario */
    private function http(string $metodo, string $url, ?array $formulario = null): string
    {
        if (!self::urlHttps($url)) {
            throw new OidcException('url_nao_https');
        }

        $ch = curl_init($url);
        if ($ch === false) {
            throw new OidcException('curl_indisponivel');
        }

        $opcoes = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => self::TIMEOUT_SEGUNDOS,
            CURLOPT_TIMEOUT => self::TIMEOUT_SEGUNDOS,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ];
        if ($metodo === 'POST') {
            $opcoes[CURLOPT_POST] = true;
            $opcoes[CURLOPT_POSTFIELDS] = http_build_query($formulario ?? [], '', '&', PHP_QUERY_RFC3986);
            $opcoes[CURLOPT_HTTPHEADER][] = 'Content-Type: application/x-www-form-urlencoded';
        }
        curl_setopt_array($ch, $opcoes);

        $corpo = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if (!is_string($corpo) || $status !== 200 || strlen($corpo) > self::TAMANHO_MAXIMO_RESPOSTA) {
            throw new OidcException('http_' . $status);
        }

        return $corpo;
    }

    /* ======================================================
       Utilidades
       ====================================================== */

    private static function urlHttps(string $url): bool
    {
        $partes = parse_url($url);

        return is_array($partes)
            && strtolower((string) ($partes['scheme'] ?? '')) === 'https'
            && !empty($partes['host'])
            && !isset($partes['user'], $partes['pass']);
    }

    /** @return array<string,mixed>|null */
    private static function jsonB64(string $segmento): ?array
    {
        $bin = self::b64uDecode($segmento);
        if ($bin === false) {
            return null;
        }
        $json = json_decode($bin, true);

        return is_array($json) ? $json : null;
    }

    private static function b64uEncode(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    private static function b64uDecode(string $texto): string|false
    {
        $resto = strlen($texto) % 4;
        if ($resto !== 0) {
            $texto .= str_repeat('=', 4 - $resto);
        }

        return base64_decode(strtr($texto, '-_', '+/'), true);
    }

    /** Monta a chave pública RSA em PEM (SubjectPublicKeyInfo) a partir de n e e. */
    private static function pemRsa(string $n, string $e): string
    {
        $chaveRsa = self::der("\x30", self::derInteiro($n) . self::derInteiro($e));
        $algoritmo = self::der("\x30", self::der("\x06", "\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01") . "\x05\x00");
        $spki = self::der("\x30", $algoritmo . self::der("\x03", "\x00" . $chaveRsa));

        return "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode($spki), 64, "\n")
            . "-----END PUBLIC KEY-----\n";
    }

    private static function derInteiro(string $bytes): string
    {
        $bytes = ltrim($bytes, "\x00");
        if ($bytes === '') {
            $bytes = "\x00";
        }
        if ((ord($bytes[0]) & 0x80) !== 0) {
            $bytes = "\x00" . $bytes;
        }

        return self::der("\x02", $bytes);
    }

    private static function der(string $tag, string $conteudo): string
    {
        $tamanho = strlen($conteudo);
        if ($tamanho < 128) {
            $comprimento = chr($tamanho);
        } else {
            $bin = ltrim(pack('N', $tamanho), "\x00");
            $comprimento = chr(0x80 | strlen($bin)) . $bin;
        }

        return $tag . $comprimento . $conteudo;
    }
}
