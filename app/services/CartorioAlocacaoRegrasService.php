<?php
declare(strict_types=1);

require_once __DIR__ . '/../helpers/CartorioAlocacaoRegrasCatalogo.php';
require_once __DIR__ . '/../helpers/CartasExpedidasEnvioRegra.php';
require_once __DIR__ . '/../repositories/AlocacoesRegrasRepository.php';

final class CartorioAlocacaoRegrasService
{
    private AlocacoesRegrasRepository $rulesRepository;

    public function __construct(private PDO $connection)
    {
        $this->rulesRepository = new AlocacoesRegrasRepository($connection);
    }

    /** @return list<array{id:string,name:string}> */
    public function eligibleUsers(): array
    {
        $stmt = $this->connection->prepare("SELECT u.`id_usuario`, u.`nome`, u.`sobrenome`
            FROM `usuarios` u
            WHERE COALESCE(u.`cadastro_ativo`, 1) = 1
              AND EXISTS (SELECT 1 FROM `usuario_perfil` p WHERE p.`usuario` = u.`id_usuario` AND UPPER(p.`perfil`) <> 'ESTUDANTE')
              AND NOT EXISTS (SELECT 1 FROM `usuario_perfil` p WHERE p.`usuario` = u.`id_usuario` AND UPPER(p.`perfil`) IN ('CHEFIA', 'DIRETORA', 'MAGISTRADA'))
            ORDER BY u.`nome`, u.`sobrenome`, u.`id_usuario`");
        $stmt->execute();
        $users = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = trim((string) ($row['id_usuario'] ?? ''));
            $name = trim(trim((string) ($row['nome'] ?? '')) . ' ' . trim((string) ($row['sobrenome'] ?? '')));
            if ($id !== '' && $name !== '') {
                $users[] = ['id' => $id, 'name' => $name];
            }
        }
        return $users;
    }
    /** @return list<array<string,string>> */
    public function rules(): array
    {
        $usersById = [];
        foreach ($this->eligibleUsers() as $user) {
            $usersById[$user['id']] = $user['name'];
        }

        $rules = [];
        $rulesTableAvailable = $this->rulesTableAvailable();
        foreach (CartorioAlocacaoRegrasCatalogo::all() as $rule) {
            // As páginas de guias passaram ao Fokus Law; as regras ficam com os dados, fora da tela.
            if ($rule['module'] === 'guias') continue;
            $row = $rulesTableAvailable ? $this->rulesRepository->findByRegra($rule['code']) : null;
            $userId = trim((string) ($row['usuario_id'] ?? ''));
            $rule['assignedUserId'] = $userId;
            $rule['assignedUserName'] = $userId === ''
                ? ''
                : ($usersById[$userId] ?? $this->resolveUserName($userId) . ' (inativo ou inelegível)');
            $rules[] = $rule;
        }

        return $rules;
    }

    public function assignedUser(string $ruleCode): ?string
    {
        if (CartorioAlocacaoRegrasCatalogo::find($ruleCode) === null) {
            return null;
        }
        if (!$this->rulesTableAvailable()) {
            return null;
        }
        $row = $this->rulesRepository->findByRegra($ruleCode);
        $userId = trim((string) ($row['usuario_id'] ?? ''));
        if ($userId === '' || !in_array($userId, array_column($this->eligibleUsers(), 'id'), true)) {
            return null;
        }
        return $userId;
    }

    /** Persiste a atribuição vigente sem tocar nas atribuições manuais do registro. */
    public function assignToTask(string $ruleCode, callable $persist): bool
    {
        $userId = $this->assignedUser($ruleCode);
        if ($userId === null) {
            return false;
        }
        $persist($userId);
        return true;
    }
    /** @param list<string> $rawProfiles */
    public static function userCanManage(array $rawProfiles): bool
    {
        require_once __DIR__ . '/../access/ProfileNormalizer.php';
        $profiles = ProfileNormalizer::normalize($rawProfiles);
        return array_intersect($profiles, ['ADMIN', 'CHEFIA']) !== [];
    }

    public function save(string $ruleCode, string $userId, string $actorId): void
    {
        $rule = CartorioAlocacaoRegrasCatalogo::find($ruleCode);
        $userId = trim($userId);
        $actorId = trim($actorId);
        if ($rule === null || $userId === '' || $actorId === '') {
            throw new InvalidArgumentException('Regra e servidor são obrigatórios.');
        }
        if (!$this->rulesTableAvailable()) {
            throw new RuntimeException('A tabela de regras ainda não está disponível. Execute a migração do Cartório.');
        }
        if (!in_array($userId, array_column($this->eligibleUsers(), 'id'), true)) {
            throw new InvalidArgumentException('Selecione um servidor interno ativo e elegível.');
        }

        $this->connection->beginTransaction();
        try {
            $before = $this->rulesRepository->findByRegra($ruleCode);
            $oldUserId = trim((string) ($before['usuario_id'] ?? ''));
            if ($oldUserId !== $userId) {
                $this->recordChange($ruleCode, $oldUserId !== '' ? $oldUserId : null, $userId, $actorId, 'save');
                $this->rulesRepository->save($ruleCode, $rule['description'], $userId, $actorId);
            }
            $this->connection->commit();
        } catch (Throwable $error) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $error;
        }
    }

    public function clear(string $ruleCode, string $actorId): void
    {
        $rule = CartorioAlocacaoRegrasCatalogo::find($ruleCode);
        $actorId = trim($actorId);
        if ($rule === null || $actorId === '') {
            throw new InvalidArgumentException('Regra inválida.');
        }
        if (!$this->rulesTableAvailable()) {
            throw new RuntimeException('A tabela de regras ainda não está disponível. Execute a migração do Cartório.');
        }

        $this->connection->beginTransaction();
        try {
            $before = $this->rulesRepository->findByRegra($ruleCode);
            $oldUserId = trim((string) ($before['usuario_id'] ?? ''));
            if ($before !== null) {
                $this->recordChange($ruleCode, $oldUserId !== '' ? $oldUserId : null, null, $actorId, 'clear');
                $this->rulesRepository->clearAllocation($ruleCode, $actorId);
            }
            $this->connection->commit();
        } catch (Throwable $error) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $error;
        }
    }

    private function resolveUserName(string $userId): string
    {
        $stmt = $this->connection->prepare('SELECT `nome`, `sobrenome` FROM `usuarios` WHERE `id_usuario` = :id LIMIT 1');
        $stmt->execute([':id' => $userId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($user === false) {
            return 'Usuário não encontrado';
        }
        return trim(trim((string) ($user['nome'] ?? '')) . ' ' . trim((string) ($user['sobrenome'] ?? '')));
    }

    private function rulesTableAvailable(): bool
    {
        try {
            $this->connection->query('SELECT 1 FROM `alocacoes_regras` LIMIT 0');
            return true;
        } catch (PDOException $error) {
            $details = strtolower(implode(' ', array_map('strval', $error->errorInfo ?? [])) . ' ' . $error->getMessage());
            if (str_contains($details, '1146') || str_contains($details, 'no such table')) {
                return false;
            }
            throw $error;
        }
    }

    private function recordChange(string $ruleCode, ?string $oldUserId, ?string $newUserId, string $actorId, string $action): void
    {
        require_once __DIR__ . '/../helpers/IdGenerator.php';
        $id = IdGenerator::generateUniquePrefixedId($this->connection, 'cartorio_alocacoes_regras_historico', 'id', 'ALH', 30);
        $stmt = $this->connection->prepare(
            'INSERT INTO `cartorio_alocacoes_regras_historico` (`id`, `regra`, `usuario_anterior_id`, `usuario_novo_id`, `autor_id`, `acao`, `created_at`) '
            . 'VALUES (:id, :regra, :anterior, :novo, :autor, :acao, UTC_TIMESTAMP())'
        );
        $stmt->execute([
            ':id' => $id,
            ':regra' => $ruleCode,
            ':anterior' => $oldUserId,
            ':novo' => $newUserId,
            ':autor' => $actorId,
            ':acao' => $action,
        ]);
    }
}
