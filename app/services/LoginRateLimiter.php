<?php
declare(strict_types=1);

final class LoginRateLimiter
{
    private const TABLE = 'login_rate_limits';
    private const LOGIN_LOCK_TIMEOUT_SECONDS = 5;
    private const CPF_DIGITS = 11;
    private const IP_MAX_LENGTH = 45;
    /** Depois deste tempo sem tentativa e sem bloqueio ativo, a linha equivale a ausente (nível de bloqueio zerado). */
    private const ROW_EXPIRY_SECONDS = 86400;
    private const PURGE_BATCH_SIZE = 500;
    private const PURGE_ONE_IN = 100;
    /** Teto do atraso progressivo por CPF (fluxo de login); não nega acesso, apenas desacelera. */
    private const CPF_DELAY_MAX_SECONDS = 4;

    private PDO $pdo;
    private bool $storageChecked = false;
    private bool $storageReady = false;
    private string $scopePrefix;
    private ?int $ipMaxAttempts;

    /**
     * @param int|null $ipMaxAttempts Teto próprio só para o escopo de IP (ex.: NAT compartilhado);
     *                                null mantém LOGIN_RATE_LIMIT_MAX_ATTEMPTS. O escopo de CPF não muda.
     */
    public function __construct(PDO $pdo, string $scopePrefix = '', ?int $ipMaxAttempts = null)
    {
        if ($ipMaxAttempts !== null && $ipMaxAttempts < 1) {
            throw new InvalidArgumentException('Limite de IP do rate limit inválido.');
        }
        $this->ipMaxAttempts = $ipMaxAttempts;
        $this->pdo = $pdo;
        $scopePrefix = strtolower(trim($scopePrefix));
        if ($scopePrefix !== '' && !preg_match('/^[a-z][a-z0-9_]{0,15}$/', $scopePrefix)) {
            throw new InvalidArgumentException('Prefixo de escopo de rate limit inválido.');
        }
        $this->scopePrefix = $scopePrefix;
    }

    /**
     * Fluxo de login (sem prefixo de escopo): bloqueio duro por IP e por par CPF+IP;
     * o CPF sozinho nunca bloqueia, só gera `delaySeconds` progressivo, para que
     * tentativas de terceiros não neguem o acesso do titular. Fluxos com prefixo
     * (reset de senha, cadastro) mantêm o bloqueio por CPF e por IP.
     *
     * @return array{allowed:bool,message:?string,retryAfter:int,delaySeconds:int}
     */
    public function canAttempt(string $cpf, string $ip): array
    {
        if (!$this->ensureStorage()) {
            return $this->storageUnavailable();
        }

        $now = $this->databaseNow();
        $scopes = $this->buildScopes($cpf, $ip);
        $lockedUntil = $this->getMaximumLockedUntil($scopes, $now);
        if ($lockedUntil === null) {
            return [
                'allowed' => true,
                'message' => null,
                'retryAfter' => 0,
                'delaySeconds' => $this->progressiveDelaySeconds($scopes, $now),
            ];
        }

        $retryAfter = max(1, $lockedUntil->getTimestamp() - $now->getTimestamp());
        return [
            'allowed' => false,
            'message' => $this->buildLockedMessage($retryAfter),
            'retryAfter' => $retryAfter,
            'delaySeconds' => 0,
        ];
    }

    /**
     * @return array{allowed:bool,message:?string,retryAfter:int,delaySeconds:int}
     */
    public function registerFailure(string $cpf, string $ip): array
    {
        if (!$this->ensureStorage()) {
            return $this->storageUnavailable();
        }

        $scopes = $this->buildScopes($cpf, $ip);
        $retryAfter = 0;

        foreach ($scopes as $scope) {
            $retryAfter = max($retryAfter, $this->registerFailureForScope($scope['type'], $scope['value'], $scope['mode'] === 'count'));
        }

        $this->purgeExpiredOpportunistically();

        if ($retryAfter > 0) {
            return [
                'allowed' => false,
                'message' => $this->buildLockedMessage($retryAfter),
                'retryAfter' => $retryAfter,
                'delaySeconds' => 0,
            ];
        }

        return ['allowed' => true, 'message' => null, 'retryAfter' => 0, 'delaySeconds' => 0];
    }

    public function clear(string $cpf, string $ip): void
    {
        if (!$this->ensureStorage()) {
            return;
        }

        $stmt = $this->pdo->prepare(
            'DELETE FROM ' . self::TABLE . ' WHERE scope_type = ? AND scope_value = ?'
        );

        foreach ($this->buildScopes($cpf, $ip) as $scope) {
            $stmt->execute([$scope['type'], $scope['value']]);
        }
    }

    /**
     * Remove linhas que já não afetam nenhuma decisão: sem bloqueio ativo e sem
     * tentativa há mais de 24 horas (prazo em que o nível de bloqueio zera).
     * Usa o relógio do banco, o mesmo que grava as datas.
     */
    public function purgeExpired(): int
    {
        if (!$this->ensureStorage()) {
            return 0;
        }

        $cutoff = $this->databaseNow()->modify('-' . self::ROW_EXPIRY_SECONDS . ' seconds')->format('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare(
            'DELETE FROM ' . self::TABLE . '
              WHERE last_attempt_at < ? AND (locked_until IS NULL OR locked_until < ?)
              LIMIT ' . self::PURGE_BATCH_SIZE
        );
        $stmt->execute([$cutoff, $cutoff]);

        return $stmt->rowCount();
    }

    private function purgeExpiredOpportunistically(): void
    {
        try {
            if (random_int(1, self::PURGE_ONE_IN) === 1) {
                $this->purgeExpired();
            }
        } catch (Throwable $e) {
            error_log('LoginRateLimiter: falha ao expirar linhas antigas: ' . get_class($e));
        }
    }

    public function isStorageAvailable(): bool
    {
        return $this->ensureStorage();
    }

    /**
     * Serialize the login admission, credential check, and result update for
     * both the normalized CPF and client IP scopes.
     *
     * The callback runs while MySQL named locks are held on this PDO session.
     * A timeout, unavailable table, unsupported driver, or release failure must
     * fail closed so the caller never authenticates outside the protected gate.
     *
     * @template T
     * @param callable():T $operation
     * @return T
     */
    public function withLoginAttemptLock(string $cpf, string $ip, callable $operation): mixed
    {
        if ($this->scopePrefix !== '') {
            throw new LogicException('A trava de admissão é exclusiva ao fluxo de login.');
        }
        if (!$this->ensureStorage()) {
            throw new RuntimeException('Armazenamento do rate limit indisponível.');
        }
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            throw new RuntimeException('A trava de admissão exige MySQL.');
        }

        $database = $this->pdo->query('SELECT DATABASE()')->fetchColumn();
        if (!is_string($database) || trim($database) === '') {
            throw new RuntimeException('Não foi possível identificar o banco da trava de admissão.');
        }

        $lockNames = [];
        foreach ($this->buildScopes($cpf, $ip) as $scope) {
            if ($scope['mode'] !== 'lock') {
                continue; // contador sem bloqueio: o FOR UPDATE da linha basta
            }
            // IPv6 hex digits are case-insensitive, as is the scope column's
            // documented collation. Equal IP scopes must share the same lock.
            $lockValue = $scope['type'] === 'ip' ? strtolower($scope['value']) : $scope['value'];
            $digest = hash('sha256', $database . "\0" . $scope['type'] . "\0" . $lockValue);
            // MySQL limits named locks to 64 bytes; keep the app prefix and a
            // collision-resistant 52-character suffix within that bound.
            $lockNames[] = 'fokus_login_' . substr($digest, 0, 52);
        }
        $lockNames = array_values(array_unique($lockNames));
        sort($lockNames, SORT_STRING);

        $acquired = [];
        try {
            foreach ($lockNames as $lockName) {
                $statement = $this->pdo->prepare('SELECT GET_LOCK(?, ?)');
                $statement->execute([$lockName, self::LOGIN_LOCK_TIMEOUT_SECONDS]);
                $locked = $statement->fetchColumn();
                if ((int) $locked !== 1) {
                    throw new RuntimeException('Tempo esgotado ao serializar uma tentativa de login.');
                }
                $acquired[] = $lockName;
            }

            return $operation();
        } finally {
            $releaseFailure = null;
            foreach (array_reverse($acquired) as $lockName) {
                try {
                    $statement = $this->pdo->prepare('SELECT RELEASE_LOCK(?)');
                    $statement->execute([$lockName]);
                    if ((int) $statement->fetchColumn() !== 1) {
                        throw new RuntimeException('A sessão não confirmou a liberação da trava de login.');
                    }
                } catch (Throwable $exception) {
                    $releaseFailure ??= $exception;
                }
            }

            if ($releaseFailure !== null) {
                error_log('LoginRateLimiter: falha ao liberar trava de admissão: ' . get_class($releaseFailure));
                throw new RuntimeException('Não foi possível liberar a trava de admissão do login.', 0, $releaseFailure);
            }
        }
    }

    private function ensureStorage(): bool
    {
        if ($this->storageChecked) {
            return $this->storageReady;
        }

        $this->storageChecked = true;

        try {
            $this->pdo->query('SELECT scope_type, scope_value, attempt_count, lock_level, window_started_at, last_attempt_at, locked_until FROM ' . self::TABLE . ' LIMIT 0');

            $this->storageReady = true;
        } catch (Throwable $e) {
            error_log('LoginRateLimiter: armazenamento indisponivel; login bloqueado: ' . get_class($e));
            $this->storageReady = false;
        }

        return $this->storageReady;
    }

    /**
     * @param array<int,array{type:string,value:string,mode:string}> $scopes
     */
    private function getMaximumLockedUntil(array $scopes, DateTimeImmutable $now): ?DateTimeImmutable
    {
        $maxLockedUntil = null;

        foreach ($scopes as $scope) {
            if ($scope['mode'] !== 'lock') {
                continue; // escopo só de contagem nunca bloqueia (REI-752)
            }
            $row = $this->findScope($scope['type'], $scope['value']);
            if ($row === null) {
                continue;
            }

            $lockedUntil = $this->parseDatabaseDate((string) ($row['locked_until'] ?? ''));
            if ($lockedUntil === null || $lockedUntil <= $now) {
                continue;
            }

            if ($maxLockedUntil === null || $lockedUntil > $maxLockedUntil) {
                $maxLockedUntil = $lockedUntil;
            }
        }

        return $maxLockedUntil;
    }

    /**
     * Atraso (segundos) por falhas recentes no CPF, vindas de qualquer IP. Zero até
     * LOGIN_RATE_LIMIT_MAX_ATTEMPTS falhas na janela; depois 1, 2, 4... até o teto.
     *
     * @param array<int,array{type:string,value:string,mode:string}> $scopes
     */
    private function progressiveDelaySeconds(array $scopes, DateTimeImmutable $now): int
    {
        foreach ($scopes as $scope) {
            if ($scope['mode'] !== 'count') {
                continue;
            }
            $row = $this->findScope($scope['type'], $scope['value']);
            if ($row === null) {
                return 0;
            }
            $windowStartedAt = $this->parseDatabaseDate((string) ($row['window_started_at'] ?? ''));
            if ($windowStartedAt === null || ($now->getTimestamp() - $windowStartedAt->getTimestamp()) > LOGIN_RATE_LIMIT_WINDOW_SECONDS) {
                return 0;
            }
            $excess = (int) ($row['attempt_count'] ?? 0) - LOGIN_RATE_LIMIT_MAX_ATTEMPTS;
            if ($excess < 0) {
                return 0;
            }

            return min(self::CPF_DELAY_MAX_SECONDS, 2 ** min($excess, 10));
        }

        return 0;
    }

    private function registerFailureForScope(string $type, string $value, bool $countOnly = false): int
    {
        $this->pdo->beginTransaction();

        try {
            // Uma só fonte de tempo: o relógio do banco, lido uma vez por escopo e
            // usado tanto nas comparações quanto nas gravações.
            $now = $this->databaseNow();
            $nowText = $now->format('Y-m-d H:i:s');

            // O índice único resolve criações concorrentes. O lock explícito que
            // segue serializa todas as leituras e atualizações do mesmo escopo.
            $createStmt = $this->pdo->prepare(
                'INSERT IGNORE INTO ' . self::TABLE . ' (
                    id_rate_limit, scope_type, scope_value, attempt_count, lock_level,
                    window_started_at, last_attempt_at, locked_until, created_at, updated_at
                 ) VALUES (?, ?, ?, 1, 0, ?, ?, NULL, ?, ?)'
            );
            $createStmt->execute([$this->generateId('RLT'), $type, $value, $nowText, $nowText, $nowText, $nowText]);
            $created = $createStmt->rowCount() === 1;

            $row = $this->findScope($type, $value, true);
            if ($row === null) {
                throw new RuntimeException('Não foi possível obter o escopo do rate limit.');
            }

            if ($created) {
                $this->pdo->commit();
                return 0;
            }

            $windowStartedAt = $this->parseDatabaseDate((string) ($row['window_started_at'] ?? ''));
            $lastAttemptAt = $this->parseDatabaseDate((string) ($row['last_attempt_at'] ?? ''));
            $lockedUntil = $this->parseDatabaseDate((string) ($row['locked_until'] ?? ''));
            $attemptCount = (int) ($row['attempt_count'] ?? 0);
            $lockLevel = (int) ($row['lock_level'] ?? 0);

            if ($lastAttemptAt !== null && ($now->getTimestamp() - $lastAttemptAt->getTimestamp()) > self::ROW_EXPIRY_SECONDS) {
                $lockLevel = 0;
            }

            if ($lockedUntil !== null && $lockedUntil > $now) {
                $this->pdo->commit();
                return max(1, $lockedUntil->getTimestamp() - $now->getTimestamp());
            }

            $windowStartedText = $windowStartedAt === null ? $nowText : $windowStartedAt->format('Y-m-d H:i:s');
            if ($windowStartedAt === null || ($now->getTimestamp() - $windowStartedAt->getTimestamp()) > LOGIN_RATE_LIMIT_WINDOW_SECONDS) {
                $attemptCount = 0;
                $windowStartedText = $nowText;
            }

            $attemptCount++;

            $maxAttempts = ($this->ipMaxAttempts !== null && $type === $this->scopeType('ip'))
                ? $this->ipMaxAttempts
                : LOGIN_RATE_LIMIT_MAX_ATTEMPTS;
            if (!$countOnly && $attemptCount >= $maxAttempts) {
                $lockLevel++;
                $lockSeconds = min(
                    LOGIN_RATE_LIMIT_BASE_LOCK_SECONDS * (2 ** max(0, $lockLevel - 1)),
                    LOGIN_RATE_LIMIT_MAX_LOCK_SECONDS
                );
                $lockedUntilText = $now->modify('+' . $lockSeconds . ' seconds')->format('Y-m-d H:i:s');

                $stmt = $this->pdo->prepare(
                    'UPDATE ' . self::TABLE . '
                        SET attempt_count = 0,
                            lock_level = ?,
                            window_started_at = ?,
                            last_attempt_at = ?,
                            locked_until = ?,
                            updated_at = ?
                      WHERE scope_type = ? AND scope_value = ?'
                );
                $stmt->execute([$lockLevel, $nowText, $nowText, $lockedUntilText, $nowText, $type, $value]);

                $this->pdo->commit();
                return $lockSeconds;
            }

            $stmt = $this->pdo->prepare(
                'UPDATE ' . self::TABLE . '
                    SET attempt_count = ?,
                        lock_level = ?,
                        window_started_at = ?,
                        last_attempt_at = ?,
                        locked_until = NULL,
                        updated_at = ?
                  WHERE scope_type = ? AND scope_value = ?'
            );
            $stmt->execute([$attemptCount, $lockLevel, $windowStartedText, $nowText, $nowText, $type, $value]);

            $this->pdo->commit();
            return 0;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @return array<string,mixed>|null
     */
    private function findScope(string $type, string $value, bool $forUpdate = false): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT scope_type, scope_value, attempt_count, lock_level, window_started_at, last_attempt_at, locked_until
               FROM ' . self::TABLE . '
              WHERE scope_type = ? AND scope_value = ?
              LIMIT 1' . ($forUpdate ? ' FOR UPDATE' : '')
        );
        $stmt->execute([$type, $value]);

        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /**
     * O escopo de CPF só existe para CPF com exatamente 11 dígitos; qualquer outra
     * entrada (vazia, curta ou longa) não grava linha de CPF e fica sujeita apenas
     * ao escopo de IP. O IP é validado e canonizado antes de ser gravado.
     *
     * Login (sem prefixo): `ip` e `cpfip` (CPF+IP) bloqueiam; `cpf` só conta.
     * Demais fluxos: `<prefixo>_ip` e `<prefixo>_cpf` bloqueiam.
     *
     * @return array<int,array{type:string,value:string,mode:string}>
     */
    private function buildScopes(string $cpf, string $ip): array
    {
        $ipValue = $this->normalizeIpScope($ip);
        $scopes = [['type' => $this->scopeType('ip'), 'value' => $ipValue, 'mode' => 'lock']];

        $cpfValue = $this->normalizeCpfScope($cpf);
        if ($cpfValue === null) {
            return $scopes;
        }

        if ($this->scopePrefix === '') {
            $scopes[] = ['type' => 'cpfip', 'value' => $cpfValue . '@' . $ipValue, 'mode' => 'lock'];
            $scopes[] = ['type' => 'cpf', 'value' => $cpfValue, 'mode' => 'count'];
        } else {
            $scopes[] = ['type' => $this->scopeType('cpf'), 'value' => $cpfValue, 'mode' => 'lock'];
        }

        return $scopes;
    }

    private function scopeType(string $type): string
    {
        return $this->scopePrefix === '' ? $type : $this->scopePrefix . '_' . $type;
    }

    private function normalizeCpfScope(string $cpf): ?string
    {
        if (strlen($cpf) > 64) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $cpf) ?? '';
        return strlen($digits) === self::CPF_DIGITS ? $digits : null;
    }

    private function normalizeIpScope(string $ip): string
    {
        $ip = trim($ip);
        if ($ip === '' || strlen($ip) > self::IP_MAX_LENGTH || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return '0.0.0.0';
        }

        $packed = inet_pton($ip);
        $canonical = $packed === false ? false : inet_ntop($packed);

        return is_string($canonical) ? $canonical : '0.0.0.0';
    }

    private function databaseNow(): DateTimeImmutable
    {
        $value = $this->pdo->query('SELECT NOW()')->fetchColumn();
        $now = is_string($value) ? $this->parseDatabaseDate($value) : null;
        if ($now === null) {
            throw new RuntimeException('Relógio do banco indisponível para o rate limit.');
        }

        return $now;
    }

    /**
     * Datas do banco são "relógio de parede" sem fuso; todas passam por aqui em
     * UTC fixo para que somente diferenças entre elas tenham significado.
     */
    private function parseDatabaseDate(string $value): ?DateTimeImmutable
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
        return $date === false ? null : $date;
    }

    private function generateId(string $prefix): string
    {
        return $prefix . '-' . strtoupper(bin2hex(random_bytes(13)));
    }

    private function buildLockedMessage(int $retryAfter): string
    {
        $minutes = (int) ceil($retryAfter / 60);
        return 'Muitas tentativas de login. Tente novamente em ' . $minutes . ' minuto(s).';
    }

    /** @return array{allowed:bool,message:?string,retryAfter:int,delaySeconds:int} */
    private function storageUnavailable(): array
    {
        return [
            'allowed' => false,
            'message' => 'Login temporariamente indisponível. Tente novamente mais tarde.',
            'retryAfter' => 0,
            'delaySeconds' => 0,
        ];
    }
}
