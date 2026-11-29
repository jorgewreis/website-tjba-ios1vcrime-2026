<?php
declare(strict_types=1);

require_once __DIR__ . '/../helpers/IdGenerator.php';
require_once __DIR__ . '/../helpers/TextFormatter.php';
require_once __DIR__ . '/../helpers/ParteDocumentoHelper.php';
require_once __DIR__ . '/../helpers/ParteDocumentoLock.php';
require_once __DIR__ . '/PartesDocumentosRepository.php';
require_once __DIR__ . '/CpfIdentidadeRepository.php';
require_once __DIR__ . '/../../config/security.php';

final class PartesRepository
{
    /** Valores usados nos filtros de defensor (audiências) e ao sincronizar vínculo processo-parte. */
    public const PROFISSAO_ADVOGADO = 'Advogado';
    public const PROFISSAO_ADVOGADA = 'Advogada';
    public const PROFISSAO_DEFENSOR_PUBLICO = 'Defensor Público';
    public const PROFISSAO_DEFENSORA_PUBLICA = 'Defensora Pública';

    private const TABELA_PARTES_INSTITUICOES = 'partes_instituicoes';

    private PDO $connection;
    private string $table;
    private string $documentosTable;
    private ?bool $hasCreatedByColumnCache = null;

    public function __construct(PDO $connection, string $table = 'partes', string $documentosTable = 'partes_documentos')
    {
        $this->connection = $connection;
        $this->table = $table;
        $this->documentosTable = $documentosTable;
    }

    public function findById(string $id): ?array
    {
        $id = trim($id);
        if ($id === '') {
            return null;
        }

        $statement = $this->connection->prepare(
            sprintf('SELECT `id`, `cpf`, `nome_completo`, `sexo`, `data_nascimento`, `profissao`, `created_at`, `updated_at` FROM `%s` WHERE `id` = :id LIMIT 1', $this->table)
        );
        $statement->bindValue(':id', $id);
        $statement->execute();

        $result = $statement->fetch(PDO::FETCH_ASSOC);
        return $result === false ? null : $result;
    }

    /** Current locking read used by profession reconciliation inside an existing transaction. */
    public function findByIdForUpdate(string $id): ?array
    {
        $id = trim($id);
        if ($id === '') {
            return null;
        }
        $lockSuffix = $this->connection->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $statement = $this->connection->prepare(
            sprintf('SELECT `id`, `cpf`, `nome_completo`, `sexo`, `data_nascimento`, `profissao`, `created_at`, `updated_at` FROM `%s` WHERE `id` = :id LIMIT 1%s', $this->table, $lockSuffix)
        );
        $statement->execute([':id' => $id]);
        $result = $statement->fetch(PDO::FETCH_ASSOC);

        return $result === false ? null : $result;
    }

    public function findByCpf(string $cpf): ?array
    {
        $cpf = $this->normalizeCpf($cpf);
        if ($cpf === '') {
            return null;
        }

        $owner = (new CpfIdentidadeRepository($this->connection, $this->table, $this->documentosTable))->findOwner($cpf);
        return $owner === null ? null : $this->findById($owner);
    }

    private function findByCpfParaMutacao(string $cpf): ?array
    {
        ParteDocumentoLock::assertHeld($this->connection, 'CPF', $cpf);
        return $this->findByCpf($cpf);
    }

    public function findByNomeCompleto(string $nomeCompleto): ?array
    {
        $nomeCompleto = TextFormatter::formatProperName(trim($nomeCompleto), 255);
        if ($nomeCompleto === '') {
            return null;
        }

        $statement = $this->connection->prepare(
            sprintf('SELECT `id`, `cpf`, `nome_completo`, `sexo`, `data_nascimento`, `profissao`, `created_at`, `updated_at` FROM `%s` WHERE `nome_completo` = :nome_completo LIMIT 1', $this->table)
        );
        $statement->bindValue(':nome_completo', $nomeCompleto);
        $statement->execute();

        $result = $statement->fetch(PDO::FETCH_ASSOC);
        return $result === false ? null : $result;
    }

    /** @return list<array<string, mixed>> */
    public function fetchList(array $filters, int $limit, int $offset): array
    {
        [$whereClause, $params, $joinClause] = $this->buildListFilter($filters);

        $sql = sprintf(
            'SELECT p.`id`, p.`cpf`, p.`nome_completo`, p.`sexo`, p.`data_nascimento`, p.`profissao`, p.`created_at`, p.`updated_at` FROM `%s` p %s %s ORDER BY p.`nome_completo` ASC LIMIT :limit OFFSET :offset',
            $this->table,
            $joinClause,
            $whereClause ? 'WHERE ' . $whereClause : ''
        );
        $statement = $this->connection->prepare($sql);
        foreach ($params as $name => $value) {
            $statement->bindValue($name, $value);
        }
        $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
        $statement->bindValue(':offset', $offset, PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    public function count(array $filters): int
    {
        [$whereClause, $params, $joinClause] = $this->buildListFilter($filters);
        $sql = sprintf('SELECT COUNT(DISTINCT p.`id`) AS total FROM `%s` p %s %s', $this->table, $joinClause, $whereClause ? 'WHERE ' . $whereClause : '');
        $statement = $this->connection->prepare($sql);
        foreach ($params as $name => $value) {
            $statement->bindValue($name, $value);
        }
        $statement->execute();

        return (int) $statement->fetchColumn();
    }

    /**
     * Profissões distintas já usadas em `partes` ou em vínculos ativos com instituições.
     *
     * @return list<string>
     */
    public function listProfissoesDistintas(): array
    {
        $sql = sprintf(
            '(SELECT DISTINCT TRIM(`profissao`) AS `p` FROM `%s` WHERE `profissao` IS NOT NULL AND TRIM(`profissao`) != \'\')
             UNION
             (SELECT DISTINCT TRIM(`profissao`) AS `p` FROM `%s` WHERE `profissao` IS NOT NULL AND TRIM(`profissao`) != \'\' AND `ativo` = 1)
             ORDER BY `p` ASC',
            $this->table,
            self::TABELA_PARTES_INSTITUICOES
        );
        $statement = $this->connection->query($sql);
        if ($statement === false) {
            return [];
        }
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $row) {
            $p = trim((string) ($row['p'] ?? ''));
            if ($p !== '' && !in_array($p, $out, true)) {
                $out[] = $p;
            }
        }

        return $out;
    }

    /**
     * Lista pessoas cadastradas com a profissão indicada (ex.: Advogado, Defensor Público).
     *
     * @return list<array<string, mixed>>
     */
    public function listByProfissao(string $profissao, int $limit = 500): array
    {
        return $this->listByProfissoes([$profissao], $limit);
    }

    /**
     * Lista pessoas cujo campo `profissao` coincide com uma das variações (ex.: Advogado e Advogada).
     *
     * @param list<string> $profissoes
     * @param bool $incluirProfissaoVinculoInstituicao Se true, inclui também quem só informou a profissão no vínculo `partes_instituicoes` (cadastro por instituição).
     * @return list<array<string, mixed>>
     */
    public function listByProfissoes(array $profissoes, int $limit = 500, bool $incluirProfissaoVinculoInstituicao = false): array
    {
        $vals = [];
        foreach ($profissoes as $p) {
            $t = trim((string) $p);
            if ($t !== '' && !in_array($t, $vals, true)) {
                $vals[] = $t;
            }
        }
        $vals = $this->expandSinonimosProfissaoParaFiltro($vals);
        if ($vals === []) {
            return [];
        }
        $limit = max(1, min(2000, $limit));
        $placeholders = [];
        foreach ($vals as $i => $_) {
            $placeholders[] = ':p' . $i;
        }
        $inList = implode(', ', $placeholders);

        if ($incluirProfissaoVinculoInstituicao) {
            $placeholdersV = [];
            foreach ($vals as $i => $_) {
                $placeholdersV[] = ':pv' . $i;
            }
            $inListV = implode(', ', $placeholdersV);
            $statement = $this->connection->prepare(
                sprintf(
                    'SELECT DISTINCT `id`, `cpf`, `nome_completo`, `sexo`, `data_nascimento`, `profissao`, `created_at`, `updated_at` FROM (
                        SELECT `id`, `cpf`, `nome_completo`, `sexo`, `data_nascimento`, `profissao`, `created_at`, `updated_at` FROM `%s` WHERE `profissao` IN (%s)
                        UNION
                        SELECT p.`id`, p.`cpf`, p.`nome_completo`, p.`sexo`, p.`data_nascimento`, p.`profissao`, p.`created_at`, p.`updated_at`
                        FROM `%s` p
                        INNER JOIN `%s` pi ON pi.`parte_id` = p.`id` AND pi.`ativo` = 1
                        WHERE pi.`profissao` IN (%s)
                    ) AS u
                    ORDER BY `nome_completo` ASC
                    LIMIT :lim',
                    $this->table,
                    $inList,
                    $this->table,
                    self::TABELA_PARTES_INSTITUICOES,
                    $inListV
                )
            );
        } else {
            $statement = $this->connection->prepare(
                sprintf(
                    'SELECT `id`, `cpf`, `nome_completo`, `sexo`, `data_nascimento`, `profissao`, `created_at`, `updated_at` FROM `%s` WHERE `profissao` IN (%s) ORDER BY `nome_completo` ASC LIMIT :lim',
                    $this->table,
                    $inList
                )
            );
        }
        foreach ($vals as $i => $v) {
            $statement->bindValue(':p' . $i, $v);
            if ($incluirProfissaoVinculoInstituicao) {
                $statement->bindValue(':pv' . $i, $v);
            }
        }
        $statement->bindValue(':lim', $limit, PDO::PARAM_INT);
        $statement->execute();
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        return $rows === false ? [] : $rows;
    }

    /**
     * Inclui grafias comuns no cadastro livre (sem acento, etc.) para o filtro IN (...).
     *
     * @param list<string> $vals
     * @return list<string>
     */
    private function expandSinonimosProfissaoParaFiltro(array $vals): array
    {
        $extra = [];
        foreach ($vals as $v) {
            if ($v === self::PROFISSAO_DEFENSORA_PUBLICA) {
                $extra[] = 'Defensora Publica';
            }
            if ($v === self::PROFISSAO_DEFENSOR_PUBLICO) {
                $extra[] = 'Defensor Publico';
            }
        }
        $merged = array_merge($vals, $extra);
        $out = [];
        foreach ($merged as $s) {
            $s = trim((string) $s);
            if ($s !== '' && !in_array($s, $out, true)) {
                $out[] = $s;
            }
        }

        return $out;
    }

    /**
     * Quando a parte é vinculada ao processo como advogado ou defensor público, grava a profissão em `partes`.
     */
    public function syncProfissaoFromTipoProcessoParte(string $parteId, string $tipoParte): void
    {
        $parteId = trim($parteId);
        if ($parteId === '') {
            return;
        }
        $tipo = strtolower(trim($tipoParte));
        if ($tipo === 'advogado') {
            $this->update($parteId, ['profissao' => self::PROFISSAO_ADVOGADO]);
        } elseif ($tipo === 'defensor_publico') {
            $this->update($parteId, ['profissao' => self::PROFISSAO_DEFENSOR_PUBLICO]);
        }
    }

    /** @return array{0: string, 1: array<string, mixed>, 2: string} */
    private function buildListFilter(array $filters): array
    {
        $conditions = [];
        $params = [];
        $joinClause = '';

        $nome = trim((string) ($filters['nome'] ?? ''));
        if ($nome !== '') {
            $conditions[] = 'p.`nome_completo` LIKE :nome';
            $params[':nome'] = '%' . $nome . '%';
        }

        $cpf = $this->normalizeCpf((string) ($filters['cpf'] ?? ''));
        if ($cpf !== '') {
            $conditions[] = '(p.`cpf` = :cpf_filtro OR EXISTS (
                SELECT 1 FROM `' . str_replace('`', '``', $this->documentosTable) . '` pd
                WHERE pd.`parte_id` = p.`id` AND pd.`tipo` = \'CPF\' AND pd.`numero` = :cpf_filtro
            ))';
            $params[':cpf_filtro'] = $cpf;
        }

        $instituicaoId = trim((string) ($filters['instituicao_id'] ?? ''));
        if ($instituicaoId !== '') {
            $joinClause = ' INNER JOIN `partes_instituicoes` pi ON pi.`parte_id` = p.`id` AND pi.`instituicao_id` = :instituicao_id ';
            if (!empty($filters['somente_instituicoes_ativas'])) {
                $joinClause .= ' INNER JOIN `instituicoes_publicas` inst ON inst.`id` = pi.`instituicao_id` AND inst.`ativo` = 1 ';
                $conditions[] = 'pi.`ativo` = 1';
                $conditions[] = '(pi.`setor_id` IS NULL OR EXISTS (SELECT 1 FROM `instituicoes_setores` setor WHERE setor.`id` = pi.`setor_id` AND setor.`instituicao_id` = pi.`instituicao_id` AND setor.`ativo` = 1))';
            }
            $params[':instituicao_id'] = $instituicaoId;
        }

        $where = $conditions === [] ? '' : implode(' AND ', $conditions);
        return [$where, $params, $joinClause];
    }

    public function insert(array $row, ?string $actorId = null): string
    {
        $nomeCompleto = TextFormatter::formatProperName((string) ($row['nome_completo'] ?? ''), 255);
        if ($nomeCompleto === '') {
            throw new InvalidArgumentException('Nome completo é obrigatório para cadastrar a parte.');
        }

        $cpf = $this->normalizeCpf((string) ($row['cpf'] ?? ''));
        $sexo = trim((string) ($row['sexo'] ?? ''));
        $dataNascimento = trim((string) ($row['data_nascimento'] ?? ''));

        if ($cpf !== '' && !Security::validarCPF($cpf)) {
            throw new InvalidArgumentException('CPF inválido. Verifique os dígitos.');
        }

        return ParteDocumentoLock::run($this->connection, 'CPF', $cpf, function () use ($row, $nomeCompleto, $cpf, $sexo, $dataNascimento, $actorId): string {
            $ownsTransaction = !$this->connection->inTransaction();
            if ($ownsTransaction && !$this->connection->beginTransaction()) {
                throw new RuntimeException('Não foi possível iniciar o cadastro da parte.');
            }
            try {
                if ($cpf !== '') {
                    ParteDocumentoLock::requireTransactionalTables($this->connection, [$this->table, $this->documentosTable]);
                }
                if ($cpf !== '' && $this->findByCpfParaMutacao($cpf) !== null) {
                    throw new InvalidArgumentException('Já existe pessoa cadastrada com este CPF.');
                }
                $id = trim((string) ($row['id'] ?? ''));
                if ($id === '') {
                    $id = IdGenerator::generateUniquePrefixedId($this->connection, $this->table, 'id', 'PRT', 30);
                }

                $profissao = trim((string) ($row['profissao'] ?? ''));
                if ($profissao !== '') {
                    $profissao = function_exists('mb_substr') ? mb_substr($profissao, 0, 120, 'UTF-8') : substr($profissao, 0, 120);
                } else {
                    $profissao = null;
                }

                $includeCreator = $this->hasCreatedByColumn();
                $creator = trim((string) $actorId);
                if ($creator === '' || strlen($creator) > 30) $creator = null;
                $coverageStartedAtUtc = null;
                if ($includeCreator && $creator !== null) {
                    $coverageStartedAtUtc = $this->connection->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
                    if (!is_string($coverageStartedAtUtc) || trim($coverageStartedAtUtc) === '') {
                        throw new RuntimeException('Não foi possível iniciar a cobertura de autoria de pessoas.');
                    }
                }
                $sql = sprintf(
                    'INSERT INTO `%s` (`id`, `cpf`, `nome_completo`, `sexo`, `data_nascimento`, `profissao`%s, `created_at`, `updated_at`) VALUES (:id, :cpf, :nome_completo, :sexo, :data_nascimento, :profissao%s, NOW(), NOW())',
                    $this->table,
                    $includeCreator ? ', `criado_por`' : '',
                    $includeCreator ? ', :criado_por' : ''
                );
                $statement = $this->connection->prepare($sql);
                $statement->bindValue(':id', $id);
                $statement->bindValue(':cpf', $cpf === '' ? null : $cpf);
                $statement->bindValue(':nome_completo', $nomeCompleto);
                $statement->bindValue(':sexo', $sexo === '' ? null : $sexo);
                $statement->bindValue(':data_nascimento', $dataNascimento === '' ? null : $dataNascimento);
                $statement->bindValue(':profissao', $profissao);
                if ($includeCreator) {
                    $statement->bindValue(':criado_por', $creator, $creator === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
                }
                $statement->execute();

                // Start an honest personal-history window with the first
                // authenticated creation. Older global parties are not backfilled.
                if ($coverageStartedAtUtc !== null) {
                    $coverage = $this->connection->prepare(
                        "INSERT IGNORE INTO dashboard2_metric_coverage (metric_key, coverage_started_at_utc) "
                        . "VALUES ('pessoas_cadastradas', :coverage_started_at_utc)"
                    );
                    $coverage->execute([':coverage_started_at_utc' => $coverageStartedAtUtc]);
                }

                if ($cpf !== '') {
                    $this->garantirDocumentoCpf($id, $cpf);
                }

                if ($ownsTransaction) {
                    ParteDocumentoLock::commit($this->connection, 'cadastro da parte');
                }
                return $id;
            } catch (Throwable $error) {
                if ($ownsTransaction && $this->connection->inTransaction()) {
                    try {
                        if (!$this->connection->rollBack()) {
                            throw new RuntimeException('Rollback do cadastro da parte retornou false.');
                        }
                    } catch (Throwable $rollbackError) {
                        ParteDocumentoLock::markConnectionUnsafe($this->connection);
                        throw new RuntimeException('Falha ao reverter cadastro da parte; estado da conexão incerto.', 0, $error);
                    }
                }
                throw $error;
            }
        });
    }

    private function hasCreatedByColumn(): bool
    {
        if ($this->hasCreatedByColumnCache !== null) return $this->hasCreatedByColumnCache;
        if (preg_match('/^[A-Za-z0-9_]+$/D', $this->table) !== 1) return $this->hasCreatedByColumnCache = false;
        try {
            if ($this->connection->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                $columns = $this->connection->query('PRAGMA table_info(`' . $this->table . '`)')->fetchAll(PDO::FETCH_ASSOC);
                foreach ($columns as $column) {
                    if (($column['name'] ?? null) === 'criado_por') return $this->hasCreatedByColumnCache = true;
                }
                return $this->hasCreatedByColumnCache = false;
            }
            $statement = $this->connection->prepare(
                'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND COLUMN_NAME = :column LIMIT 1'
            );
            $statement->execute([':table' => $this->table, ':column' => 'criado_por']);
            return $this->hasCreatedByColumnCache = (bool) $statement->fetchColumn();
        } catch (Throwable) {
            error_log('partes: não foi possível confirmar o schema de autoria; registro será salvo sem atribuição.');
            return $this->hasCreatedByColumnCache = false;
        }
    }

    /** Atualiza a coluna legada `partes.cpf` a partir dos documentos dentro de uma transação. */
    public function setCpfLegado(string $parteId, ?string $cpf, ?string $cpfAnterior): void
    {
        $parteId = trim($parteId);
        if ($parteId === '') {
            return;
        }
        if (!$this->connection->inTransaction()) {
            throw new LogicException('A sincronização do CPF legado exige transação com a parte bloqueada.');
        }
        ParteDocumentoLock::requireTransactionalTables($this->connection, [$this->table, $this->documentosTable]);
        $cpfNorm = $cpf !== null && trim($cpf) !== '' ? $this->normalizeCpf($cpf) : null;
        if ($cpfNorm !== null) ParteDocumentoHelper::validarNumero('CPF', $cpfNorm);
        $selectCurrentCpf = sprintf('SELECT `cpf` FROM `%s` WHERE `id` = :id LIMIT 1', $this->table);
        if ($this->connection->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $selectCurrentCpf .= ' FOR UPDATE';
        }
        $currentCpfStatement = $this->connection->prepare($selectCurrentCpf);
        $currentCpfStatement->execute([':id' => $parteId]);
        $currentCpf = $currentCpfStatement->fetchColumn();
        $currentCpfNorm = $currentCpf === false || $currentCpf === null
            ? null
            : $this->normalizeCpf((string) $currentCpf);
        if ($currentCpfNorm === '') {
            $currentCpfNorm = null;
        }
        $esperado = $cpfAnterior !== null ? $this->normalizeCpf($cpfAnterior) : '';
        $esperado = $esperado === '' ? null : $esperado;
        if ($currentCpf === false || $currentCpfNorm !== $esperado) {
            throw new RuntimeException('CPF da pessoa alterado durante a operação.');
        }
        if ($currentCpfNorm === $cpfNorm) {
            return;
        }
        if ($currentCpfNorm !== null) {
            ParteDocumentoLock::assertHeld($this->connection, 'CPF', $currentCpfNorm);
        }
        if ($cpfNorm === null) {
            $documentos = new PartesDocumentosRepository($this->connection, $this->documentosTable, $this->table);
            foreach ($documentos->findByParteId($parteId) as $documento) {
                if (ParteDocumentoHelper::normalizarTipo((string) ($documento['tipo'] ?? '')) === 'CPF') {
                    throw new InvalidArgumentException('CPF documental ainda presente; não é possível limpar o CPF legado.');
                }
            }
        } else {
            ParteDocumentoLock::assertHeld($this->connection, 'CPF', $cpfNorm);
            $documentos = new PartesDocumentosRepository($this->connection, $this->documentosTable, $this->table);
            $cpfs = [];
            foreach ($documentos->findByParteId($parteId) as $documento) {
                if (ParteDocumentoHelper::normalizarTipo((string) ($documento['tipo'] ?? '')) === 'CPF') $cpfs[] = $documento;
            }
            if (count($cpfs) !== 1 || ParteDocumentoHelper::normalizarNumero('CPF', (string) ($cpfs[0]['numero'] ?? '')) !== $cpfNorm) {
                throw new InvalidArgumentException('CPF documental ausente, divergente ou ambíguo; cadastro requer reconciliação.');
            }
            $proprietario = (new CpfIdentidadeRepository($this->connection, $this->table, $this->documentosTable))->findOwner($cpfNorm);
            if ($proprietario !== $parteId) {
                throw new InvalidArgumentException('CPF pertence a outra pessoa; cadastro requer reconciliação.');
            }
        }

        ParteDocumentoLock::run($this->connection, 'CPF', $cpfNorm ?? '', function () use ($parteId, $cpfNorm): void {
            $statement = $this->connection->prepare(
                sprintf('UPDATE `%s` SET `cpf` = :cpf, `updated_at` = NOW() WHERE `id` = :id LIMIT 1', $this->table)
            );
            $statement->bindValue(':id', $parteId);
            if ($cpfNorm === null) {
                $statement->bindValue(':cpf', null, PDO::PARAM_NULL);
            } else {
                $statement->bindValue(':cpf', $cpfNorm);
            }
            $statement->execute();
        });
    }

    public function update(string $id, array $payload): bool
    {
        $id = trim($id);
        if (array_key_exists('cpf', $payload)) {
            throw new InvalidArgumentException('CPF deve ser alterado pela operação de documentos para manter o cadastro sincronizado.');
        }
        return $this->updateInterno($id, $payload);
    }

    private function updateInterno(string $id, array $payload): bool
    {
        $id = trim($id);
        $allowed = ['nome_completo', 'sexo', 'data_nascimento', 'profissao'];
        $set = [];
        $params = [':id' => $id];

        foreach ($allowed as $column) {
            if (!array_key_exists($column, $payload)) {
                continue;
            }
            $value = $payload[$column];
            if ($column === 'nome_completo') {
                $value = TextFormatter::formatProperName((string) $value, 255);
            } elseif ($column === 'profissao') {
                $value = trim((string) $value);
                if ($value === '') {
                    $value = null;
                } else {
                    $value = function_exists('mb_substr') ? mb_substr($value, 0, 120, 'UTF-8') : substr($value, 0, 120);
                }
            } else {
                $value = trim((string) $value);
                if (in_array($column, ['sexo', 'data_nascimento'], true)) {
                    $value = $value === '' ? null : $value;
                }
            }
            $set[] = sprintf('`%s` = :%s', $column, $column);
            $params[':' . $column] = $value;
        }

        if (empty($set)) {
            return false;
        }

        $set[] = '`updated_at` = NOW()';
        $statement = $this->connection->prepare(
            sprintf('UPDATE `%s` SET %s WHERE `id` = :id LIMIT 1', $this->table, implode(', ', $set))
        );
        foreach ($params as $key => $value) {
            $statement->bindValue($key, $value);
        }
        $statement->execute();

        return $statement->rowCount() > 0;
    }

    public function ensureParte(string $cpf, string $nomeCompleto, string $sexo, string $dataNascimento, ?string $actorId = null): string
    {
        $cpf = $this->normalizeCpf($cpf);
        $nomeCompleto = TextFormatter::formatProperName($nomeCompleto, 255);
        $sexo = trim($sexo);
        $dataNascimento = trim($dataNascimento);

        if ($cpf === '' || $nomeCompleto === '' || $sexo === '' || $dataNascimento === '') {
            throw new InvalidArgumentException('CPF, nome completo, sexo e data de nascimento são obrigatórios.');
        }

        return ParteDocumentoLock::run($this->connection, 'CPF', $cpf, function () use ($cpf, $nomeCompleto, $sexo, $dataNascimento, $actorId): string {
            $existing = $this->findByCpfParaMutacao($cpf);
            if ($existing !== null) {
                $this->update((string) $existing['id'], [
                    'nome_completo' => $nomeCompleto,
                    'sexo' => $sexo,
                    'data_nascimento' => $dataNascimento,
                ]);
                return (string) $existing['id'];
            }

            return $this->insert([
                'cpf' => $cpf,
                'nome_completo' => $nomeCompleto,
                'sexo' => $sexo,
                'data_nascimento' => $dataNascimento,
            ], $actorId);
        });
    }

    /**
     * Garante uma parte por nome e opcionalmente CPF (para Cejusc/Guias).
     * Se CPF informado: busca por CPF; se não achar, insere com nome e CPF.
     * Se só nome: busca por nome_completo exato; se não achar, insere só com nome.
     */
    public function ensureParteByNomeOuCpf(string $nomeCompleto, ?string $cpf = null, ?string $profissao = null, ?string $actorId = null): string
    {
        $nomeCompleto = TextFormatter::formatProperName(trim($nomeCompleto), 255);
        if ($nomeCompleto === '') {
            throw new InvalidArgumentException('Nome completo é obrigatório.');
        }

        $profRaw = $profissao !== null && trim($profissao) !== '' ? trim($profissao) : '';
        $profissaoNorm = $profRaw === '' ? null : (function_exists('mb_substr') ? mb_substr($profRaw, 0, 120, 'UTF-8') : substr($profRaw, 0, 120));

        $cpfNormalized = $cpf !== null && $cpf !== '' ? $this->normalizeCpf($cpf) : '';
        if ($cpfNormalized !== '') {
            if (!Security::validarCPF($cpfNormalized)) {
                throw new InvalidArgumentException('CPF inválido. Verifique os dígitos.');
            }
            return ParteDocumentoLock::run($this->connection, 'CPF', $cpfNormalized, function () use ($nomeCompleto, $profissaoNorm, $cpfNormalized, $actorId): string {
                $existing = $this->findByCpfParaMutacao($cpfNormalized);
                if ($existing !== null) {
                    $up = ['nome_completo' => $nomeCompleto];
                    if ($profissaoNorm !== null) {
                        $up['profissao'] = $profissaoNorm;
                    }
                    $this->update((string) $existing['id'], $up);
                    return (string) $existing['id'];
                }
                return $this->insert([
                    'nome_completo' => $nomeCompleto,
                    'cpf' => $cpfNormalized,
                    'sexo' => null,
                    'data_nascimento' => null,
                    'profissao' => $profissaoNorm,
                ], $actorId);
            });
        }

        $existing = $this->findByNomeCompleto($nomeCompleto);
        if ($existing !== null) {
            if ($profissaoNorm !== null) {
                $this->update((string) $existing['id'], ['profissao' => $profissaoNorm]);
            }
            return (string) $existing['id'];
        }
        return $this->insert([
            'nome_completo' => $nomeCompleto,
            'cpf' => null,
            'sexo' => null,
            'data_nascimento' => null,
            'profissao' => $profissaoNorm,
        ], $actorId);
    }

    private function garantirDocumentoCpf(string $parteId, string $cpf): void
    {
        $cpf = $this->normalizeCpf($cpf);
        if ($cpf === '') {
            return;
        }
        $documentosRepo = new PartesDocumentosRepository($this->connection, $this->documentosTable, $this->table);
        $existentes = $documentosRepo->findByParteId($parteId);
        foreach ($existentes as $doc) {
            if (ParteDocumentoHelper::normalizarTipo((string) ($doc['tipo'] ?? '')) === 'CPF') {
                return;
            }
        }
        $documentosRepo->insert([
            'parte_id' => $parteId,
            'tipo' => 'CPF',
            'numero' => $cpf,
        ]);
    }

    private function normalizeCpf(string $cpf): string
    {
        return preg_replace('/\D+/', '', trim($cpf)) ?? '';
    }
}
