<?php
declare(strict_types=1);

require_once __DIR__ . '/../helpers/CnjValidator.php';
require_once __DIR__ . '/../DataJud/DataJudResponseMapper.php';
require_once __DIR__ . '/../DataJud/DataJudTribunalResolver.php';
require_once __DIR__ . '/../DataJud/DataJudUpstreamException.php';
require_once __DIR__ . '/../DataJud/DataJudRequestPacer.php';
require_once __DIR__ . '/../DataJud/DataJudLocalSigiloException.php';

final class DataJudAmbiguousResponseException extends RuntimeException {}

/**
 * Serviço para consulta ao DataJud (CNJ).
 * Mesma estrutura lógica de public/api/datajud/search-processo.php.
 */
final class DataJudService
{
    private array $config;
    private ?Closure $transport;

    public function __construct(array $config, ?Closure $transport = null)
    {
        $this->config = $config;
        $this->transport = $transport;
    }

    /**
     * Consulta processo por número (20 dígitos).
     *
     * @return array<string, mixed> payload com campos processuais; inclui sigilo_restrito e sigilo_mensagem quando aplicável
     */
    public function consultarFichaPublica(string $numero): array
    {
        return $this->buscar($numero, false, false, true);
    }

    /**
     * Consulta pública de múltiplos registros, exclusivamente para leitura.
     * Não escolhe registro nem fornece autorização para sincronização.
     *
     * @return array{estado: string, registros: list<array<string, mixed>>}
     */
    public function consultarRegistrosPublicos(string $numero): array
    {
        $numero = CnjValidator::digits20OrThrow($numero);
        $alias = DataJudTribunalResolver::resolveAliasFromDigits($numero);
        if ($alias === null) {
            throw new InvalidArgumentException('Tribunal do processo não suportado para consulta no DataJud.');
        }

        $limite = 10;
        $body = [
            'query' => ['bool' => ['should' => [
                ['match' => ['numeroProcesso' => $numero]],
                ['term' => ['numeroProcesso' => $numero]],
            ], 'minimum_should_match' => 1]],
            'size' => $limite,
            'track_total_hits' => true,
            '_source' => ['numeroProcesso', 'tribunal', 'nivelSigilo', 'grau', 'classe', 'classeProcessual',
                'orgaoJulgador', 'dataHoraUltimaAtualizacao', 'movimentos.codigo', 'movimentos.nome',
                'movimentos.dataHora', 'movimentos.data_hora', 'movimentos.orgaoJulgador'],
        ];
        $url = DataJudTribunalResolver::buildSearchUrl($this->getBaseUrl(), $alias);
        $exec = $this->executeElasticsearchSearch($url, $body);
        $http = $exec['http_code'] ?? 0;
        if (($exec['curl_error'] ?? '') !== '') throw new DataJudUpstreamException('transport');
        if ($http === 401 || $http === 403) throw new DataJudUpstreamException('authorization');
        if ($http === 429) {
            if (($exec['retry_after'] ?? null) === false) throw new DataJudUpstreamException('retry_unrepresentable');
            throw new DataJudUpstreamException('throttled', $exec['retry_after'] ?? 60);
        }
        if (!is_int($http) || $http < 200 || $http >= 300) throw new DataJudUpstreamException('unavailable');

        $dados = $exec['decoded'] ?? null;
        if (!is_array($dados) || !self::hasCompleteSearchMetadata($dados)
            || !is_array($dados['hits']['total'] ?? null)
            || ($dados['hits']['total']['relation'] ?? null) !== 'eq'
            || !is_int($dados['hits']['total']['value'] ?? null)
            || $dados['hits']['total']['value'] < 0 || $dados['hits']['total']['value'] > $limite
            || !is_array($dados['hits']['hits'] ?? null) || !array_is_list($dados['hits']['hits'])
            || count($dados['hits']['hits']) !== $dados['hits']['total']['value']) {
            throw new DataJudUpstreamException('incomplete');
        }
        if ($dados['hits']['hits'] === []) return ['estado' => 'indisponivel', 'registros' => []];

        $vistos = [];
        $registros = [];
        foreach ($dados['hits']['hits'] as $hit) {
            $src = is_array($hit) ? ($hit['_source'] ?? null) : null;
            $id = is_array($hit) ? ($hit['_id'] ?? null) : null;
            $tribunal = is_array($src) ? ($src['tribunal'] ?? null) : null;
            $grau = is_array($src) ? ($src['grau'] ?? null) : null;
            $orgao = is_array($src) ? ($src['orgaoJulgador']['nome'] ?? null) : null;
            if (!is_array($src) || !is_string($id) || trim($id) === '' || strlen($id) > 512 || isset($vistos[$id])
                || !is_string($src['numeroProcesso'] ?? null) || $src['numeroProcesso'] !== $numero
                || !is_string($tribunal) || strcasecmp(str_replace('-', '', trim($tribunal)), str_replace('-', '', $alias)) !== 0
                || !is_string($grau) || trim($grau) === '' || !is_string($orgao) || trim($orgao) === ''
                || !DataJudResponseMapper::isAusenciaSigiloExplicitamenteInformada($src['nivelSigilo'] ?? null)) {
                throw new DataJudUpstreamException('incomplete');
            }
            $vistos[$id] = true;
            $movimentos = $src['movimentos'] ?? null;
            if ($movimentos !== null && (!is_array($movimentos) || !array_is_list($movimentos) || count($movimentos) > 500)) {
                throw new DataJudUpstreamException('incomplete');
            }
            $movimentosFiltrados = [];
            foreach ($movimentos ?? [] as $movimento) {
                if (!is_array($movimento) || !is_string($movimento['nome'] ?? null) || trim($movimento['nome']) === '') {
                    throw new DataJudUpstreamException('incomplete');
                }
                $codigo = $movimento['codigo'] ?? null;
                if ($codigo !== null && !is_int($codigo) && !(is_string($codigo) && preg_match('/^[0-9]+$/D', $codigo))) {
                    throw new DataJudUpstreamException('incomplete');
                }
                $data = $movimento['dataHora'] ?? $movimento['data_hora'] ?? null;
                if ($data !== null && !is_string($data)) throw new DataJudUpstreamException('incomplete');
                $orgaoMovimento = $movimento['orgaoJulgador']['nomeOrgao'] ?? null;
                if ($orgaoMovimento !== null && !is_string($orgaoMovimento)) throw new DataJudUpstreamException('incomplete');
                $movimentosFiltrados[] = ['codigo' => $codigo, 'nome' => trim($movimento['nome']),
                    'data' => $data, 'orgao' => $orgaoMovimento];
            }
            $classe = DataJudResponseMapper::formatarClasse($src);
            $registros[] = [
                'identificador' => hash('sha256', $alias . ':' . $id),
                'tribunal' => trim($tribunal), 'grau' => trim($grau), 'orgao' => trim($orgao),
                'classe' => is_string($classe['descricao'] ?? null) ? $classe['descricao'] : null,
                'ultima_atualizacao' => is_string($src['dataHoraUltimaAtualizacao'] ?? null) ? $src['dataHoraUltimaAtualizacao'] : null,
                'movimentos_disponiveis' => $movimentos !== null, 'movimentos' => $movimentosFiltrados,
            ];
        }
        return ['estado' => 'disponivel', 'registros' => $registros];
    }

    public function searchProcesso(string $numero, bool $forSync = false, bool $includeSyncOrgao = false): array
    {
        return $this->buscar($numero, $forSync, $includeSyncOrgao, false);
    }

    private function buscar(string $numero, bool $forSync, bool $includeSyncOrgao, bool $apenasFichaPublica): array
    {
        $numero = CnjValidator::digits20OrThrow($numero);

        $baseUrl = $this->getBaseUrl();
        $resolvedAlias = DataJudTribunalResolver::resolveAliasFromDigits($numero);
        if ($resolvedAlias === null) {
            throw new InvalidArgumentException('Tribunal do processo não suportado para consulta no DataJud.');
        }

        $body = $this->buildElasticsearchBody($numero, $forSync, $includeSyncOrgao, $apenasFichaPublica);

        $attempts = [[$resolvedAlias, DataJudTribunalResolver::buildSearchUrl($baseUrl, $resolvedAlias)]];

        foreach ($attempts as [$aliasUsed, $url]) {
            $exec = $this->executeElasticsearchSearch($url, $body);
            $decoded = $exec['decoded'];
            $httpCode = $exec['http_code'];

            if ($exec['curl_error'] !== '') {
                $this->logDiagnostic('transport', $httpCode, null, $exec['curl_errno'] ?? null);
                throw new DataJudUpstreamException('transport');
            }

            if ($httpCode === 401 || $httpCode === 403) {
                throw new DataJudUpstreamException('authorization');
            }

            if ($httpCode === 429) {
                if (($exec['retry_after'] ?? null) === false) {
                    throw new DataJudUpstreamException('retry_unrepresentable');
                }
                throw new DataJudUpstreamException('throttled', $exec['retry_after'] ?? 60);
            }

            if ($httpCode >= 500) {
                throw new DataJudUpstreamException('unavailable');
            }

            if ($httpCode < 200 || $httpCode >= 300) {
                throw new RuntimeException('Não foi possível consultar o DataJud.');
            }

            // Mesmo com HTTP 200, o Elasticsearch pode reportar execução incompleta.
            if (is_array($decoded) && array_key_exists('timed_out', $decoded)
                && (!is_bool($decoded['timed_out']) || $decoded['timed_out'])) {
                $this->rejectIncomplete('search_timeout', $httpCode, $decoded);
            }
            if (is_array($decoded) && array_key_exists('terminated_early', $decoded)
                && $decoded['terminated_early'] !== false) {
                $this->rejectIncomplete('terminated_early', $httpCode, $decoded);
            }
            if (is_array($decoded) && array_key_exists('_shards', $decoded)) {
                $shards = $decoded['_shards'];
                if (!is_array($shards) || !isset($shards['failed']) || !is_int($shards['failed']) || $shards['failed'] !== 0) {
                    $this->rejectIncomplete('shard_failure', $httpCode, $decoded);
                }
            }
            if (!is_array($decoded) || !isset($decoded['hits']['hits']) || !is_array($decoded['hits']['hits']) || !array_is_list($decoded['hits']['hits'])) {
                throw new RuntimeException('Resposta inválida do DataJud. Tente novamente.');
            }

            // Sem total exato não é possível comprovar que o primeiro documento
            // representa o único resultado para esse CNJ.
            $total = $decoded['hits']['total'] ?? null;
            if (!is_array($total) || !isset($total['value'], $total['relation'])
                || !is_int($total['value']) || $total['value'] < 0 || $total['relation'] !== 'eq') {
                $this->rejectIncomplete('non_exact_total', $httpCode, $decoded);
            }
            if ($total['value'] > 1 || count($decoded['hits']['hits']) > 1) {
                throw new DataJudAmbiguousResponseException('Consulta DataJud ambígua; a sincronização automática foi recusada.');
            }
            if ($total['value'] !== count($decoded['hits']['hits'])) {
                $this->rejectIncomplete('hit_count_mismatch', $httpCode, $decoded);
            }

            $complete = self::hasCompleteSearchMetadata($decoded);
            if (!$complete && ($forSync || $apenasFichaPublica || $decoded['hits']['hits'] === [])) {
                $this->rejectIncomplete('incomplete_metadata', $httpCode, $decoded);
            }

            if ($decoded['hits']['hits'] === []) {
                continue;
            }

            $source = $decoded['hits']['hits'][0]['_source'] ?? null;
            if (!is_array($source) || !isset($source['numeroProcesso']) || !is_string($source['numeroProcesso'])
                || CnjValidator::onlyDigits($source['numeroProcesso']) !== $numero) {
                throw new RuntimeException('Resposta inválida do DataJud. Tente novamente.');
            }
            $nivelSigilo = $source['nivelSigilo'] ?? null;
            $redact = DataJudResponseMapper::isNivelSigiloRestrito($nivelSigilo);

            $payload = DataJudResponseMapper::mapSourceToPayload($source, $numero, $redact);
            $payload['resultado_unico_verificado'] = $complete;
            return $payload;
        }

        // 0 hits: na API pública isso ocorre com frequência em processos sigilosos (fora do índice público).
        return DataJudResponseMapper::mapEmptyPublicSearch($numero);
    }

    private static function hasCompleteSearchMetadata(array $decoded): bool
    {
        $s = $decoded['_shards'] ?? null;
        return ($decoded['timed_out'] ?? null) === false
            && (!array_key_exists('terminated_early', $decoded) || $decoded['terminated_early'] === false)
            && is_array($s)
            && is_int($s['total'] ?? null) && $s['total'] > 0
            && ($s['successful'] ?? null) === $s['total']
            && ($s['failed'] ?? null) === 0
            && is_int($s['skipped'] ?? null) && $s['skipped'] >= 0 && $s['skipped'] <= $s['total'];
    }

    private function rejectIncomplete(string $reason, int $httpCode, array $decoded): never
    {
        $this->logDiagnostic($reason, $httpCode, $decoded);
        throw new DataJudUpstreamException('incomplete');
    }

    // Somente diagnósticos agregados. Nunca registrar a consulta, URL, corpo ou cURL error.
    private function logDiagnostic(string $reason, int $httpCode, ?array $decoded, ?int $curlErrno = null): void
    {
        $count = static fn(mixed $v): ?int => is_int($v) && $v >= 0 ? $v : null;
        $details = ['reason' => $reason, 'http' => $httpCode];
        if ($curlErrno !== null) $details['curl_errno'] = $curlErrno;
        if ($decoded !== null) {
            $details['timed_out'] = is_bool($decoded['timed_out'] ?? null) ? $decoded['timed_out'] : null;
            $details['shards_total'] = $count($decoded['_shards']['total'] ?? null);
            $details['shards_failed'] = $count($decoded['_shards']['failed'] ?? null);
            $details['hits_exact'] = ($decoded['hits']['total']['relation'] ?? null) === 'eq';
            $details['hits_reported'] = $count($decoded['hits']['total']['value'] ?? null);
            $details['hits_returned'] = is_array($decoded['hits']['hits'] ?? null) ? count($decoded['hits']['hits']) : null;
        }
        error_log('DataJud: ' . json_encode($details));
    }

    private function getBaseUrl(): string
    {
        if (!empty($this->config['base_url'])) {
            return rtrim((string) $this->config['base_url'], '/');
        }
        if (!empty($this->config['endpoint'])) {
            $ep = (string) $this->config['endpoint'];
            if (preg_match('#^(https?://[^/]+)#', $ep, $m)) {
                return rtrim($m[1], '/');
            }
        }

        return 'https://api-publica.datajud.cnj.jus.br';
    }

    /**
     * @return array{query: array<string, mixed>, size: int, track_total_hits: bool, _source: list<string>}
     */
    private function buildElasticsearchBody(string $numero, bool $forSync, bool $includeSyncOrgao, bool $apenasFichaPublica): array
    {
        return [
            'query' => [
                'bool' => [
                    'should' => [
                        ['match' => ['numeroProcesso' => $numero]],
                        ['term' => ['numeroProcesso' => $numero]],
                    ],
                    'minimum_should_match' => 1,
                ],
            ],
            'size' => 2,
            'track_total_hits' => true,
            // A ficha e a sincronização só requisitam os campos que utilizam.
            '_source' => $forSync ? array_merge(['numeroProcesso', 'nivelSigilo', 'classe', 'classeProcessual', 'assuntos'],
                $includeSyncOrgao ? ['orgaoJulgador.nome', 'orgaoJulgador.codigoMunicipioIBGE'] : []) : ($apenasFichaPublica ? [
                'numeroProcesso', 'nivelSigilo', 'classe', 'classeProcessual', 'assuntos', 'grau',
                'orgaoJulgador.nome', 'movimentos.nome', 'movimentos.dataHora', 'movimentos.data_hora',
            ] : [
                'numeroProcesso', 'tribunal', 'classe', 'classeProcessual', 'assuntos',
                'prioridade', 'polo', 'poloAtivo', 'poloPassivo', 'movimentos',
                'orgaoJulgador', 'nivelSigilo', 'grau', 'formato', 'sistema',
                'dataAjuizamento', 'dataHoraUltimaAtualizacao', 'id',
            ]),
        ];
    }

    /**
     * @return array{curl_error: string, curl_errno?: int, http_code: int, decoded: mixed, raw: string, retry_after?: int|false|null}
     */
    private function executeElasticsearchSearch(string $url, array $body): array
    {
        if ($this->transport !== null) {
            return ($this->transport)($url, $body);
        }
        $pacer = DataJudRequestPacer::connect();
        $token = $pacer->acquire();
        $result = null;
        try {
            $result = $this->sendToElastic($url, $body);
        } finally {
            $limited = ($result['http_code'] ?? 0) === 429;
            $bodyResult = $result['decoded'] ?? null;
            $healthy = ($result['http_code'] ?? 0) === 200 && ($result['curl_error'] ?? '') === ''
                && is_array($bodyResult) && self::hasCompleteSearchMetadata($bodyResult)
                && ($bodyResult['hits']['total']['relation'] ?? null) === 'eq'
                && is_array($bodyResult['hits']['hits'] ?? null) && array_is_list($bodyResult['hits']['hits'])
                && ($bodyResult['hits']['total']['value'] ?? null) === count($bodyResult['hits']['hits']);
            $wait = $pacer->finish($token, $limited, $result['retry_after'] ?? null, $healthy);
        }
        if ($limited) $result['retry_after'] = $wait;
        return $result;
    }

    private function sendToElastic(string $url, array $body): array
    {
        $timeout = max(5, min(60, (int) ($this->config['timeout'] ?? 60)));
        $connectTimeout = max(2, min(15, (int) ($this->config['connect_timeout'] ?? 10)));

        $ch = curl_init($url);
        $retryAfterHeader = null;
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: APIKey ' . $this->config['api_key'],
            ],
            CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => $connectTimeout,
            CURLOPT_FAILONERROR => false,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$retryAfterHeader): int {
                if (preg_match('/^HTTP\//i', $line)) $retryAfterHeader = null;
                if (stripos($line, 'Retry-After:') === 0) $retryAfterHeader = trim(substr($line, 12));
                return strlen($line);
            },
        ]);

        $raw = curl_exec($ch);
        $curlErr = curl_error($ch);
        $curlErrno = curl_errno($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $decoded = null;
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
        }

        return [
            'curl_error' => is_string($curlErr) ? $curlErr : '',
            'curl_errno' => $curlErrno,
            'http_code' => $httpCode,
            'retry_after' => $httpCode === 429 ? DataJudRequestPacer::retryAfter($retryAfterHeader) : null,
            'decoded' => $decoded,
            'raw' => is_string($raw) ? $raw : '',
        ];
    }
}
