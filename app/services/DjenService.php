<?php
declare(strict_types=1);

require_once __DIR__ . '/../helpers/CnjValidator.php';

final class DjenUpstreamException extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly ?int $retryAfter = null)
    {
        parent::__construct('Não foi possível concluir a consulta ao DJEN.');
    }
}

/** Consulta apenas publicações; não altera os dados locais do processo. */
final class DjenService
{
    private const URL = 'https://comunicaapi.pje.jus.br/api/v1/comunicacao';
    private const PAGE_SIZE = 50;
    private const MAX_PAGES = 10;

    public function __construct(private readonly ?Closure $transport = null) {}

    /** @return array{estado:string,publicacao?:array{classe:?string,codigo_classe:?string,orgao:?string,tribunal:?string,data:string}} */
    public function consultar(string $numero): array
    {
        $numero = CnjValidator::digits20OrThrow($numero);
        $count = null;
        $seen = [];
        $latest = null;
        $ambiguous = false;
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $result = $this->request($numero, $page);
            $status = $result['status'] ?? 0;
            if (($result['transport_error'] ?? false) === true) throw new DjenUpstreamException('transport');
            if ($status === 429) {
                if (($result['retry_after'] ?? null) === false) throw new DjenUpstreamException('retry_unrepresentable');
                // O Swagger do CNJ recomenda aguardar pelo menos um minuto após 429.
                throw new DjenUpstreamException('throttled', max(60, $result['retry_after'] ?? 60));
            }
            if ($status !== 200) throw new DjenUpstreamException('unavailable');
            $body = $result['body'] ?? null;
            if (!is_array($body) || !is_int($body['count'] ?? null) || $body['count'] < 0
                || !is_array($body['items'] ?? null) || !array_is_list($body['items'])) {
                throw new DjenUpstreamException('incomplete');
            }
            $count ??= $body['count'];
            if ($count !== $body['count'] || $count > self::PAGE_SIZE * self::MAX_PAGES
                || count($body['items']) !== min(self::PAGE_SIZE, max(0, $count - ($page - 1) * self::PAGE_SIZE))) {
                throw new DjenUpstreamException('incomplete');
            }
            foreach ($body['items'] as $item) {
                if (!is_array($item) || !is_string($item['numero_processo'] ?? null)
                    || CnjValidator::onlyDigits($item['numero_processo']) !== $numero
                    || (!is_int($item['id'] ?? null) && !is_string($item['id'] ?? null))
                    || trim((string) $item['id']) === '' || isset($seen[(string) $item['id']])) {
                    throw new DjenUpstreamException('incomplete');
                }
                $seen[(string) $item['id']] = true;
                if (!is_bool($item['ativo'] ?? null)) throw new DjenUpstreamException('incomplete');
                if ($item['ativo'] === false) continue;
                $date = $item['data_disponibilizacao'] ?? null;
                $parsed = is_string($date) ? DateTimeImmutable::createFromFormat('!Y-m-d', $date) : false;
                if (!$parsed || $parsed->format('Y-m-d') !== $date) throw new DjenUpstreamException('incomplete');
                $candidate = [
                    'classe' => self::cleanField($item['nomeClasse'] ?? null),
                    'codigo_classe' => self::codigoClasse($item['codigoClasse'] ?? null),
                    'orgao' => self::cleanField($item['nomeOrgao'] ?? null),
                    'tribunal' => self::cleanField($item['siglaTribunal'] ?? null),
                    'data' => $date,
                ];
                if ($latest === null || $date > $latest['data']) {
                    $latest = $candidate;
                    $ambiguous = false;
                } elseif ($date === $latest['data'] && $candidate !== $latest) {
                    // Mesma data sem horário não permite escolher a publicação mais recente.
                    $ambiguous = true;
                }
            }
            if (count($seen) === $count) break;
        }
        if ($count === null || count($seen) !== $count || $ambiguous) throw new DjenUpstreamException('incomplete');
        return $latest === null ? ['estado' => 'sem_publicacoes'] : ['estado' => 'encontrado', 'publicacao' => $latest];
    }

    private static function cleanField(mixed $value): ?string
    {
        if (!is_string($value)) return null;
        $value = trim($value);
        return $value === '' ? null : $value;
    }

    private static function codigoClasse(mixed $value): ?string
    {
        if (is_int($value)) $value = (string) $value;
        return is_string($value) && preg_match('/^[0-9]{1,20}$/D', trim($value)) ? trim($value) : null;
    }

    /** Segundos seguros para PHP e JSON/JavaScript; false sinaliza espera impossível de representar sem reduzi-la. */
    public static function retryAfter(?string $value, ?int $now = null): int|false|null
    {
        $value = trim($value ?? '');
        if (preg_match('/^[0-9]+$/D', $value) === 1) {
            $number = ltrim($value, '0');
            if ($number === '') return 0;
            $limit = (string) min(PHP_INT_MAX, 9007199254740991);
            if (strlen($number) > strlen($limit) || (strlen($number) === strlen($limit) && strcmp($number, $limit) > 0)) return false;
            return (int) $number;
        }
        if (preg_match('/^[A-Z][a-z]{2}, [0-9]{2} [A-Z][a-z]{2} [0-9]{4} [0-9]{2}:[0-9]{2}:[0-9]{2} GMT$/D', $value) !== 1) return null;
        $date = DateTimeImmutable::createFromFormat('!D, d M Y H:i:s T', $value);
        if (!$date || $date->format('D, d M Y H:i:s \\G\\M\\T') !== $value) return null;
        return max(0, $date->getTimestamp() - ($now ?? time()));
    }

    private function request(string $numero, int $page): array
    {
        if ($this->transport !== null) return ($this->transport)($numero, $page, self::PAGE_SIZE);
        $url = self::URL . '?' . http_build_query(['numeroProcesso' => $numero, 'pagina' => $page, 'itensPorPagina' => self::PAGE_SIZE], '', '&', PHP_QUERY_RFC3986);
        $retry = null;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$retry): int {
                if (stripos($line, 'Retry-After:') === 0) {
                    $retry = self::retryAfter(substr($line, 12));
                }
                return strlen($line);
            },
        ]);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_errno($ch) !== 0;
        curl_close($ch);
        return ['status' => $status, 'transport_error' => $error, 'retry_after' => $retry,
            'body' => is_string($raw) ? json_decode($raw, true) : null];
    }
}
