<?php
declare(strict_types=1);

final class GestaoExpedicoesRegrasRepository
{
    private const TABELA_REGRAS = 'gestao_expedicoes_regras_tarefas';
    private const TABELA_ETAPAS = 'gestao_expedicoes_regra_etapas';
    private const TABELA_TAREFAS = 'gestao_expedicoes_tarefas';
    private const TABELA_CATEGORIAS = 'gestao_expedicoes_categorias';
    private const TABELA_HISTORICO = 'gestao_expedicoes_historico';
    private const PERFIS_CARTORIO = ['SERVIDOR-CARTORIO', 'ESTAGIARIO-CARTORIO'];
    private const PERFIS_GABINETE = ['SERVIDOR-GABINETE', 'ESTAGIARIO-GABINETE'];
    private ?bool $possuiColunaEstadoInicialPai = null;

    public function __construct(private PDO $connection)
    {
    }

    private function temColunaEstadoInicialPai(): bool
    {
        if ($this->possuiColunaEstadoInicialPai !== null) {
            return $this->possuiColunaEstadoInicialPai;
        }
        $driver = (string) $this->connection->getAttribute(PDO::ATTR_DRIVER_NAME);
        try {
            if ($driver === 'sqlite') {
                $statement = $this->connection->query('PRAGMA table_info(`' . self::TABELA_REGRAS . '`)');
                $colunas = $statement === false ? [] : $statement->fetchAll(PDO::FETCH_ASSOC);
                foreach (is_array($colunas) ? $colunas : [] as $coluna) {
                    if ((string) ($coluna['name'] ?? '') === 'estado_inicial_tarefa_principal') {
                        return $this->possuiColunaEstadoInicialPai = true;
                    }
                }

                return $this->possuiColunaEstadoInicialPai = false;
            }
            $statement = $this->connection->query(
                "SHOW COLUMNS FROM `" . self::TABELA_REGRAS . "` LIKE 'estado_inicial_tarefa_principal'"
            );
            $this->possuiColunaEstadoInicialPai = $statement !== false && $statement->fetch(PDO::FETCH_ASSOC) !== false;
        } catch (PDOException) {
            $this->possuiColunaEstadoInicialPai = false;
        }

        return $this->possuiColunaEstadoInicialPai;
    }

    private function colunasSelectRegra(string $alias = ''): string
    {
        $prefixo = $alias === '' ? '' : $alias . '.';
        $colunaPai = $this->temColunaEstadoInicialPai()
            ? ', ' . $prefixo . '`estado_inicial_tarefa_principal`'
            : '';

        return $prefixo . '`id`, ' . $prefixo . '`categoria_id`, ' . $prefixo . '`nome`, '
            . $prefixo . '`estrutura`, ' . $prefixo . '`titulo_tarefa_principal`' . $colunaPai
            . ', ' . $prefixo . '`ativo`, ' . $prefixo . '`created_at`, ' . $prefixo . '`updated_at`';
    }

    /** @param array<string, mixed> $regra @return array<string, mixed> */
    private function normalizarRegistroRegra(array $regra): array
    {
        $estado = trim((string) ($regra['estado_inicial_tarefa_principal'] ?? ''));
        $regra['estado_inicial_tarefa_principal'] = $estado !== '' ? $estado : 'a_fazer';

        return $regra;
    }

    /** @return list<array<string, mixed>> */
    public function listarRegras(?string $categoriaId, bool $somenteAtivas): array
    {
        $where = [];
        $params = [];
        if ($categoriaId !== null) {
            $where[] = 'r.`categoria_id` = :categoria_id';
            $params[':categoria_id'] = $categoriaId;
        }
        if ($somenteAtivas) {
            $where[] = 'r.`ativo` = 1';
        }

        $statement = $this->connection->prepare(
            'SELECT ' . $this->colunasSelectRegra('r') . '
             FROM `' . self::TABELA_REGRAS . '` r'
             . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where))
             . ' ORDER BY r.`nome` ASC, r.`id` ASC'
        );
        $statement->execute($params);
        $regras = $statement->fetchAll(PDO::FETCH_ASSOC);

        if (!is_array($regras) || $regras === []) {
            return [];
        }

        $etapas = $this->listarEtapasPorRegras(array_column($regras, 'id'));
        foreach ($regras as &$regra) {
            $regra = $this->normalizarRegistroRegra($regra);
            $regra['etapas'] = $etapas[(string) $regra['id']] ?? [];
        }
        unset($regra);

        return $regras;
    }

    /** @return array<string, mixed>|null */
    public function encontrarRegraPorId(string $id): ?array
    {
        $statement = $this->connection->prepare(
            'SELECT ' . $this->colunasSelectRegra() . '
             FROM `' . self::TABELA_REGRAS . '` WHERE `id` = :id LIMIT 1'
        );
        $statement->execute([':id' => $id]);
        $regra = $statement->fetch(PDO::FETCH_ASSOC);
        if ($regra === false) {
            return null;
        }

        $regra = $this->normalizarRegistroRegra($regra);
        $regra['etapas'] = $this->listarEtapasDaRegra($id);
        return $regra;
    }

    /** @return array<string, mixed>|null */
    public function encontrarRegraPorCategoriaENome(string $categoriaId, string $nome): ?array
    {
        $statement = $this->connection->prepare(
            'SELECT ' . $this->colunasSelectRegra() . '
             FROM `' . self::TABELA_REGRAS . '`
             WHERE `categoria_id` = :categoria_id AND LOWER(TRIM(`nome`)) = LOWER(:nome) LIMIT 1'
        );
        $statement->execute([':categoria_id' => $categoriaId, ':nome' => $nome]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->normalizarRegistroRegra($row);
    }

    public function categoriaAtivaExiste(string $id): bool
    {
        $statement = $this->connection->prepare(
            'SELECT 1 FROM `' . self::TABELA_CATEGORIAS . '` WHERE `id` = :id AND `ativo` = 1 LIMIT 1'
        );
        $statement->execute([':id' => $id]);

        return $statement->fetchColumn() !== false;
    }

    /** @return array<string, mixed> */
    public function criarRegra(
        string $id,
        string $categoriaId,
        string $nome,
        string $estrutura,
        ?string $tituloTarefaPrincipal,
        int $ativo,
        string $estadoInicialTarefaPrincipal = 'a_fazer'
    ): array {
        if ($this->temColunaEstadoInicialPai()) {
            $statement = $this->connection->prepare(
                'INSERT INTO `' . self::TABELA_REGRAS . '`
                 (`id`, `categoria_id`, `nome`, `estrutura`, `titulo_tarefa_principal`, `estado_inicial_tarefa_principal`, `ativo`, `created_at`, `updated_at`)
                 VALUES (:id, :categoria_id, :nome, :estrutura, :titulo_tarefa_principal, :estado_inicial_tarefa_principal, :ativo, NOW(), NOW())'
            );
            $statement->execute([
                ':id' => $id,
                ':categoria_id' => $categoriaId,
                ':nome' => $nome,
                ':estrutura' => $estrutura,
                ':titulo_tarefa_principal' => $tituloTarefaPrincipal,
                ':estado_inicial_tarefa_principal' => $estadoInicialTarefaPrincipal,
                ':ativo' => $ativo,
            ]);
        } else {
            if ($estadoInicialTarefaPrincipal !== 'a_fazer') {
                throw new RuntimeException('Estrutura do banco pendente de migração para configurar a etapa inicial da tarefa agrupadora.');
            }
            $statement = $this->connection->prepare(
                'INSERT INTO `' . self::TABELA_REGRAS . '`
                 (`id`, `categoria_id`, `nome`, `estrutura`, `titulo_tarefa_principal`, `ativo`, `created_at`, `updated_at`)
                 VALUES (:id, :categoria_id, :nome, :estrutura, :titulo_tarefa_principal, :ativo, NOW(), NOW())'
            );
            $statement->execute([
                ':id' => $id,
                ':categoria_id' => $categoriaId,
                ':nome' => $nome,
                ':estrutura' => $estrutura,
                ':titulo_tarefa_principal' => $tituloTarefaPrincipal,
                ':ativo' => $ativo,
            ]);
        }

        return $this->encontrarRegraPorId($id)
            ?? throw new RuntimeException('Regra recém-criada não encontrada.');
    }

    public function atualizarRegra(
        string $id,
        string $nome,
        string $estrutura,
        ?string $tituloTarefaPrincipal,
        int $ativo,
        string $estadoInicialTarefaPrincipal = 'a_fazer'
    ): void {
        if ($this->temColunaEstadoInicialPai()) {
            $statement = $this->connection->prepare(
                'UPDATE `' . self::TABELA_REGRAS . '`
                 SET `nome` = :nome, `estrutura` = :estrutura, `titulo_tarefa_principal` = :titulo_tarefa_principal,
                     `estado_inicial_tarefa_principal` = :estado_inicial_tarefa_principal,
                     `ativo` = :ativo, `updated_at` = NOW()
                 WHERE `id` = :id'
            );
            $statement->execute([
                ':id' => $id,
                ':nome' => $nome,
                ':estrutura' => $estrutura,
                ':titulo_tarefa_principal' => $tituloTarefaPrincipal,
                ':estado_inicial_tarefa_principal' => $estadoInicialTarefaPrincipal,
                ':ativo' => $ativo,
            ]);
        } else {
            if ($estadoInicialTarefaPrincipal !== 'a_fazer') {
                throw new RuntimeException('Estrutura do banco pendente de migração para configurar a etapa inicial da tarefa agrupadora.');
            }
            $statement = $this->connection->prepare(
                'UPDATE `' . self::TABELA_REGRAS . '`
                 SET `nome` = :nome, `estrutura` = :estrutura, `titulo_tarefa_principal` = :titulo_tarefa_principal,
                     `ativo` = :ativo, `updated_at` = NOW()
                 WHERE `id` = :id'
            );
            $statement->execute([
                ':id' => $id,
                ':nome' => $nome,
                ':estrutura' => $estrutura,
                ':titulo_tarefa_principal' => $tituloTarefaPrincipal,
                ':ativo' => $ativo,
            ]);
        }
        if ($statement->rowCount() !== 1) {
            throw new RuntimeException('Regra não foi atualizada.');
        }
    }

    public function desativarRegra(string $id): void
    {
        $statement = $this->connection->prepare(
            'UPDATE `' . self::TABELA_REGRAS . '`
             SET `ativo` = 0, `updated_at` = NOW() WHERE `id` = :id AND `ativo` = 1'
        );
        $statement->execute([':id' => $id]);
        if ($statement->rowCount() !== 1) {
            throw new RuntimeException('Regra não foi desativada.');
        }
    }

    public function excluirRegraInativa(string $id): void
    {
        $regra = $this->encontrarRegraPorId($id);
        $nome = $regra['nome'] ?? null;
        $this->connection->prepare(
            'UPDATE `gestao_expedicoes_tarefas` SET `etapa_id` = NULL WHERE `regra_id` = :id'
        )->execute([':id' => $id]);
        $this->connection->prepare(
            'UPDATE `gestao_expedicoes_tarefas` SET `regra_nome_snapshot` = COALESCE(`regra_nome_snapshot`, :nome), `regra_id` = NULL WHERE `regra_id` = :id'
        )->execute([':id' => $id, ':nome' => $nome]);
        $this->connection->prepare(
            'UPDATE `gestao_expedicoes` SET `regra_nome_snapshot` = COALESCE(`regra_nome_snapshot`, :nome), `regra_id` = NULL WHERE `regra_id` = :id'
        )->execute([':id' => $id, ':nome' => $nome]);
        $this->connection->prepare(
            'DELETE FROM `' . self::TABELA_ETAPAS . '` WHERE `regra_id` = :id'
        )->execute([':id' => $id]);
        $statement = $this->connection->prepare(
            'DELETE FROM `' . self::TABELA_REGRAS . '` WHERE `id` = :id AND `ativo` = 0'
        );
        $statement->execute([':id' => $id]);
        if ($statement->rowCount() !== 1) {
            throw new RuntimeException('Regra inativa não foi excluída.');
        }
    }

    /** @return array<string, mixed>|null */
    public function encontrarEtapaPorId(string $id): ?array
    {
        $statement = $this->connection->prepare(
            'SELECT `id`, `regra_id`, `ordem`, `prazo_dias`, `alocacao_regra_id`, `responsavel_id`, `verbo_id`, `tipo_tarefa_id`,
                    `destino_id`, `meio_id`, `estado_inicial`, `prioridade_minima`, `area`
             FROM `' . self::TABELA_ETAPAS . '` WHERE `id` = :id LIMIT 1'
        );
        $statement->execute([':id' => $id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /**
     * @return list<array{id:string,nome:string,areas:list<string>}>
     */
    public function listarTitulares(): array
    {
        $nomeSql = $this->sqlNomeUsuario('u');
        $sql = 'SELECT u.`id_usuario` AS `id`, ' . $nomeSql . ' AS `nome`,
                       GROUP_CONCAT(DISTINCT UPPER(p.`perfil`)) AS `perfis`
                FROM `usuarios` u
                INNER JOIN `usuario_perfil` p ON p.`usuario` = u.`id_usuario`
                WHERE ' . $this->sqlUsuarioAtivo('u') . '
                  AND UPPER(p.`perfil`) IN (' . $this->sqlPerfilIn(array_merge(self::PERFIS_CARTORIO, self::PERFIS_GABINETE)) . ')
                GROUP BY u.`id_usuario`
                ORDER BY `nome` ASC, u.`id_usuario` ASC';
        try {
            $statement = $this->connection->query($sql);
            $rows = $statement === false ? [] : $statement->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException) {
            return $this->listarTitularesSemPerfil();
        }

        $out = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $id = trim((string) ($row['id'] ?? ''));
            if ($id === '') {
                continue;
            }
            $out[] = [
                'id' => $id,
                'nome' => $this->nomeExibido((string) ($row['nome'] ?? ''), $id),
                'areas' => $this->areasDosPerfis((string) ($row['perfis'] ?? '')),
            ];
        }

        return $out;
    }

    public function usuarioElegivelComoTitular(string $usuarioId, string $area): bool
    {
        $usuarioId = trim($usuarioId);
        $area = $area === 'gabinete' ? 'gabinete' : 'cartorio';
        $perfis = $area === 'gabinete' ? self::PERFIS_GABINETE : self::PERFIS_CARTORIO;
        $sql = 'SELECT 1 FROM `usuarios` u
                INNER JOIN `usuario_perfil` p ON p.`usuario` = u.`id_usuario`
                WHERE u.`id_usuario` = :id AND ' . $this->sqlUsuarioAtivo('u') . '
                  AND UPPER(p.`perfil`) IN (' . $this->sqlPerfilIn($perfis) . ')
                LIMIT 1';
        try {
            $statement = $this->connection->prepare($sql);
            $statement->execute([':id' => $usuarioId]);
            if ($statement->fetchColumn() !== false) {
                return true;
            }
        } catch (PDOException) {
            $statement = $this->connection->prepare('SELECT 1 FROM `usuarios` WHERE `id_usuario` = :id LIMIT 1');
            $statement->execute([':id' => $usuarioId]);

            return $statement->fetchColumn() !== false;
        }

        return false;
    }

    /** @return array{id:string,nome:string}|null */
    public function encontrarUsuario(string $usuarioId): ?array
    {
        $usuarioId = trim($usuarioId);
        if ($usuarioId === '') {
            return null;
        }
        try {
            $statement = $this->connection->prepare(
                'SELECT u.`id_usuario` AS `id`, ' . $this->sqlNomeUsuario('u') . ' AS `nome`
                 FROM `usuarios` u WHERE u.`id_usuario` = :id LIMIT 1'
            );
            $statement->execute([':id' => $usuarioId]);
            $row = $statement->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException) {
            $statement = $this->connection->prepare('SELECT `id_usuario` AS `id` FROM `usuarios` WHERE `id_usuario` = :id LIMIT 1');
            $statement->execute([':id' => $usuarioId]);
            $row = $statement->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                $row['nome'] = $usuarioId;
            }
        }
        if (!is_array($row)) {
            return null;
        }

        return [
            'id' => (string) $row['id'],
            'nome' => $this->nomeExibido((string) ($row['nome'] ?? ''), (string) $row['id']),
        ];
    }

    /** @return array<string,mixed>|null */
    public function componenteAtivo(string $tipo, string $id): ?array
    {
        $tabelas = ['verbo'=>'gestao_expedicoes_verbos', 'tipo'=>'gestao_expedicoes_tipos_tarefa', 'destino'=>'gestao_expedicoes_destinos', 'meio'=>'gestao_expedicoes_meios'];
        if (!isset($tabelas[$tipo])) throw new InvalidArgumentException('Tipo de componente inválido.');
        $statement=$this->connection->prepare('SELECT `id`,`nome`,`ativo` FROM `'.$tabelas[$tipo].'` WHERE `id`=:id AND `ativo`=1 LIMIT 1');
        $statement->execute([':id'=>$id]); $row=$statement->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    public function atualizarTitularEtapa(string $etapaId, ?string $responsavelId): void
    {
        $statement = $this->connection->prepare(
            'UPDATE `' . self::TABELA_ETAPAS . '`
             SET `responsavel_id` = :responsavel_id, `updated_at` = NOW() WHERE `id` = :id'
        );
        $statement->execute([':id' => $etapaId, ':responsavel_id' => $responsavelId]);
        if ($statement->rowCount() !== 1) {
            throw new RuntimeException('Titular da etapa não foi atualizado.');
        }
    }

    public function atualizarPrazoEtapa(string $etapaId, ?int $prazoDias): void
    {
        $statement = $this->connection->prepare(
            'UPDATE `' . self::TABELA_ETAPAS . '`
             SET `prazo_dias` = :prazo_dias, `updated_at` = NOW() WHERE `id` = :id'
        );
        $statement->execute([':id' => $etapaId, ':prazo_dias' => $prazoDias]);
        if ($statement->rowCount() !== 1) {
            throw new RuntimeException('Prazo da etapa não foi atualizado.');
        }
    }

    /** @return list<array<string,mixed>> */
    public function listarEtapas(string $regraId): array
    {
        return $this->listarEtapasDaRegra($regraId);
    }

    /** @param array<string,mixed> $dados */
    public function criarEtapa(array $dados): array
    {
        $sql = 'INSERT INTO `' . self::TABELA_ETAPAS . '` (`id`,`regra_id`,`ordem`,`prazo_dias`,`alocacao_regra_id`,`responsavel_id`,`verbo_id`,`tipo_tarefa_id`,`destino_id`,`meio_id`,`estado_inicial`,`prioridade_minima`,`area`,`created_at`,`updated_at`) VALUES (:id,:regra_id,:ordem,:prazo_dias,:alocacao_regra_id,:responsavel_id,:verbo_id,:tipo_tarefa_id,:destino_id,:meio_id,:estado_inicial,:prioridade_minima,:area,NOW(),NOW())';
        $this->connection->prepare($sql)->execute($dados);
        return $this->encontrarEtapaPorId((string)$dados[':id']) ?? throw new RuntimeException('Etapa recém-criada não encontrada.');
    }

    /** @param array<string,mixed> $dados */
    public function atualizarEtapa(string $id, array $dados): void
    {
        $dados[':id'] = $id;
        $this->connection->prepare('UPDATE `' . self::TABELA_ETAPAS . '` SET `prazo_dias`=:prazo_dias,`alocacao_regra_id`=:alocacao_regra_id,`responsavel_id`=:responsavel_id,`verbo_id`=:verbo_id,`tipo_tarefa_id`=:tipo_tarefa_id,`destino_id`=:destino_id,`meio_id`=:meio_id,`estado_inicial`=:estado_inicial,`prioridade_minima`=:prioridade_minima,`area`=:area,`updated_at`=NOW() WHERE `id`=:id')->execute($dados);
    }

    public function excluirEtapa(string $id): void
    {
        $this->connection->prepare('DELETE FROM `' . self::TABELA_ETAPAS . '` WHERE `id`=:id')->execute([':id'=>$id]);
    }

    public function etapaPossuiTarefasVinculadas(string $etapaId): bool
    {
        try {
            $statement = $this->connection->prepare(
                'SELECT 1 FROM `' . self::TABELA_TAREFAS . '` WHERE `etapa_id` = :etapa_id LIMIT 1'
            );
            $statement->execute([':etapa_id' => $etapaId]);

            return $statement->fetchColumn() !== false;
        } catch (PDOException) {
            return false;
        }
    }

    public function definirOrdemEtapa(string $id, int $ordem): void
    {
        $this->connection->prepare('UPDATE `' . self::TABELA_ETAPAS . '` SET `ordem`=:ordem, `updated_at`=NOW() WHERE `id`=:id')->execute([':id'=>$id, ':ordem'=>$ordem]);
    }

    public function registrarHistorico(
        string $id,
        string $atorId,
        string $entidadeId,
        string $evento,
        ?string $camposAnteriores,
        ?string $camposNovos
    ): void {
        $statement = $this->connection->prepare(
            'INSERT INTO `' . self::TABELA_HISTORICO . '`
             (`id`, `ator_id`, `entidade_tipo`, `entidade_id`, `evento`, `estado_anterior`, `estado_novo`, `campos_anteriores`, `campos_novos`, `ocorrido_em`)
             VALUES (:id, :ator_id, :entidade_tipo, :entidade_id, :evento, NULL, NULL, :campos_anteriores, :campos_novos, NOW())'
        );
        $statement->execute([
            ':id' => $id,
            ':ator_id' => $atorId,
            ':entidade_tipo' => 'regra',
            ':entidade_id' => $entidadeId,
            ':evento' => $evento,
            ':campos_anteriores' => $camposAnteriores,
            ':campos_novos' => $camposNovos,
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function listarEtapasDaRegra(string $regraId): array
    {
        return $this->listarEtapasPorRegras([$regraId])[$regraId] ?? [];
    }

    /** @param list<string> $regrasIds @return array<string, list<array<string, mixed>>> */
    private function listarEtapasPorRegras(array $regrasIds): array
    {
        if ($regrasIds === []) {
            return [];
        }

        $placeholders = [];
        $params = [];
        foreach (array_values($regrasIds) as $index => $id) {
            $placeholder = ':regra_' . $index;
            $placeholders[] = $placeholder;
            $params[$placeholder] = $id;
        }
        $statement = $this->connection->prepare(
            'SELECT `id`, `regra_id`, `ordem`, `prazo_dias`, `alocacao_regra_id`, `responsavel_id`, `verbo_id`, `tipo_tarefa_id`,
                    `destino_id`, `meio_id`, `estado_inicial`, `prioridade_minima`, `area`
             FROM `' . self::TABELA_ETAPAS . '`
             WHERE `regra_id` IN (' . implode(', ', $placeholders) . ')
             ORDER BY `regra_id` ASC, `ordem` ASC, `id` ASC'
        );
        $statement->execute($params);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        $emUso = $this->etapasComTarefasVinculadas(array_column(is_array($rows) ? $rows : [], 'id'));
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $row['em_uso'] = isset($emUso[(string) ($row['id'] ?? '')]);
            $out[(string) $row['regra_id']][] = $row;
        }

        return $out;
    }

    /** @param list<mixed> $etapasIds @return array<string, bool> */
    private function etapasComTarefasVinculadas(array $etapasIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('strval', $etapasIds), static fn (string $v): bool => $v !== '')));
        if ($ids === []) {
            return [];
        }
        $placeholders = [];
        $params = [];
        foreach ($ids as $index => $id) {
            $ph = ':etapa_' . $index;
            $placeholders[] = $ph;
            $params[$ph] = $id;
        }
        try {
            $statement = $this->connection->prepare(
                'SELECT DISTINCT `etapa_id` FROM `' . self::TABELA_TAREFAS . '`
                 WHERE `etapa_id` IN (' . implode(', ', $placeholders) . ')'
            );
            $statement->execute($params);
            $found = $statement->fetchAll(PDO::FETCH_COLUMN);
        } catch (PDOException) {
            return [];
        }

        $mapa = [];
        foreach (is_array($found) ? $found : [] as $id) {
            $mapa[(string) $id] = true;
        }

        return $mapa;
    }

    /** @return list<array{id:string,nome:string,areas:list<string>}> */
    private function listarTitularesSemPerfil(): array
    {
        try {
            $statement = $this->connection->query(
                'SELECT `id_usuario` AS `id`, ' . $this->sqlNomeUsuario('') . ' AS `nome` FROM `usuarios` ORDER BY `nome` ASC, `id_usuario` ASC'
            );
        } catch (PDOException) {
            $statement = $this->connection->query('SELECT `id_usuario` AS `id` FROM `usuarios` ORDER BY `id_usuario` ASC');
        }
        $rows = $statement === false ? [] : $statement->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $id = trim((string) ($row['id'] ?? ''));
            if ($id === '') {
                continue;
            }
            $out[] = [
                'id' => $id,
                'nome' => $this->nomeExibido((string) ($row['nome'] ?? ''), $id),
                'areas' => ['cartorio', 'gabinete'],
            ];
        }

        return $out;
    }

    private function sqlNomeUsuario(string $alias): string
    {
        $prefixo = $alias === '' ? '' : $alias . '.';
        if ((string) $this->connection->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            return 'TRIM(TRIM(COALESCE(' . $prefixo . '`nome`, \'\')) || \' \' || TRIM(COALESCE(' . $prefixo . '`sobrenome`, \'\')))';
        }

        return 'TRIM(CONCAT_WS(\' \', NULLIF(TRIM(' . $prefixo . '`nome`), \'\'), NULLIF(TRIM(' . $prefixo . '`sobrenome`), \'\')))';
    }

    private function sqlUsuarioAtivo(string $alias): string
    {
        return 'COALESCE(' . $alias . '.`cadastro_ativo`, 1) = 1';
    }

    /** @param list<string> $perfis */
    private function sqlPerfilIn(array $perfis): string
    {
        $quoted = [];
        foreach ($perfis as $perfil) {
            $quoted[] = $this->connection->quote($perfil);
        }

        return implode(', ', $quoted);
    }

    /** @return list<string> */
    private function areasDosPerfis(string $perfisConcat): array
    {
        $areas = [];
        $tokens = preg_split('/[^A-Z0-9-]+/i', strtoupper($perfisConcat)) ?: [];
        foreach ($tokens as $token) {
            if (in_array($token, self::PERFIS_CARTORIO, true)) {
                $areas['cartorio'] = 'cartorio';
            }
            if (in_array($token, self::PERFIS_GABINETE, true)) {
                $areas['gabinete'] = 'gabinete';
            }
        }

        return array_values($areas);
    }

    private function nomeExibido(string $nome, string $id): string
    {
        $nome = trim($nome);

        return $nome === '' ? $id : $nome;
    }
}
