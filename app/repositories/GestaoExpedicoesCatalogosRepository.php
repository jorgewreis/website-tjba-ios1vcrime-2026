<?php
declare(strict_types=1);

final class GestaoExpedicoesCatalogosRepository
{
    private const TABELA_VERBOS = 'gestao_expedicoes_verbos';
    private const TABELA_CATEGORIAS = 'gestao_expedicoes_categorias';
    private const TABELA_TIPOS_TAREFA = 'gestao_expedicoes_tipos_tarefa';
    private const TABELA_DESTINOS = 'gestao_expedicoes_destinos';
    private const TABELA_MEIOS = 'gestao_expedicoes_meios';
    private const TABELA_TIPOS_CATEGORIAS = 'gestao_expedicoes_tipos_tarefa_categorias';
    private const TABELA_HISTORICO = 'gestao_expedicoes_historico';

    public function __construct(private PDO $connection)
    {
    }

    /** @return list<array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}> */
    public function listarVerbos(): array
    {
        return $this->listar(self::TABELA_VERBOS, false);
    }

    /** @return list<array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}> */
    public function listarCategorias(): array
    {
        return $this->listar(self::TABELA_CATEGORIAS, false);
    }

    /** @return list<array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}> */
    public function listarCategoriasAtivas(): array
    {
        return $this->listar(self::TABELA_CATEGORIAS, true);
    }

    /** @return list<array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}> */
    public function listarTiposTarefa(): array
    {
        return $this->listar(self::TABELA_TIPOS_TAREFA, false);
    }

    /** @return list<array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}> */
    public function listarTiposTarefaAtivos(): array
    {
        return $this->listar(self::TABELA_TIPOS_TAREFA, true);
    }

    /**
     * Documentos ativos pertinentes à categoria: sem vínculo (global) ou vinculados à categoria.
     *
     * @return list<array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}>
     */
    public function listarTiposTarefaAtivosPorCategoria(string $categoriaId): array
    {
        $statement = $this->connection->prepare(
            'SELECT t.`id`, t.`nome`, t.`ordem`, t.`ativo`, t.`created_at`, t.`updated_at`
             FROM `' . self::TABELA_TIPOS_TAREFA . '` t
             WHERE t.`ativo` = 1
               AND (
                    NOT EXISTS (
                        SELECT 1 FROM `' . self::TABELA_TIPOS_CATEGORIAS . '` l
                        WHERE l.`tipo_tarefa_id` = t.`id`
                    )
                    OR EXISTS (
                        SELECT 1 FROM `' . self::TABELA_TIPOS_CATEGORIAS . '` l
                        WHERE l.`tipo_tarefa_id` = t.`id` AND l.`categoria_id` = :categoria_id
                    )
               )
             ORDER BY t.`nome` ASC, t.`id` ASC'
        );
        $statement->execute([':categoria_id' => $categoriaId]);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /** @return list<string> */
    public function listarCategoriaIdsPorTipoTarefa(string $tipoTarefaId): array
    {
        if (!$this->tabelaTiposCategoriasExiste()) {
            return [];
        }
        $statement = $this->connection->prepare(
            'SELECT l.`categoria_id`
             FROM `' . self::TABELA_TIPOS_CATEGORIAS . '` l
             WHERE l.`tipo_tarefa_id` = :tipo_tarefa_id
             ORDER BY l.`categoria_id` ASC'
        );
        $statement->execute([':tipo_tarefa_id' => $tipoTarefaId]);
        $rows = $statement->fetchAll(PDO::FETCH_COLUMN);

        return is_array($rows) ? array_map('strval', $rows) : [];
    }

    /** @param list<string> $categoriaIds */
    public function substituirCategoriasTipoTarefa(string $tipoTarefaId, array $categoriaIds): void
    {
        if (!$this->tabelaTiposCategoriasExiste()) {
            return;
        }
        $this->connection->prepare(
            'DELETE FROM `' . self::TABELA_TIPOS_CATEGORIAS . '` WHERE `tipo_tarefa_id` = :tipo_tarefa_id'
        )->execute([':tipo_tarefa_id' => $tipoTarefaId]);
        if ($categoriaIds === []) {
            return;
        }
        $insert = $this->connection->prepare(
            'INSERT INTO `' . self::TABELA_TIPOS_CATEGORIAS . '` (`tipo_tarefa_id`, `categoria_id`, `created_at`)
             VALUES (:tipo_tarefa_id, :categoria_id, NOW())'
        );
        foreach ($categoriaIds as $categoriaId) {
            $insert->execute([
                ':tipo_tarefa_id' => $tipoTarefaId,
                ':categoria_id' => $categoriaId,
            ]);
        }
    }

    /** @return list<array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}> */
    public function listarDestinos(): array
    {
        return $this->listar(self::TABELA_DESTINOS, false);
    }

    /** @return list<array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}> */
    public function listarDestinosAtivos(): array
    {
        return $this->listar(self::TABELA_DESTINOS, true);
    }

    /** @return list<array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}> */
    public function listarMeios(): array
    {
        return $this->listar(self::TABELA_MEIOS, false);
    }

    /** @return list<array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}> */
    public function listarMeiosAtivos(): array
    {
        return $this->listar(self::TABELA_MEIOS, true);
    }

    /** @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}|null */
    public function encontrarVerboPorId(string $id): ?array
    {
        $statement = $this->connection->prepare(
            'SELECT `id`, `nome`, `ordem`, `ativo`, `created_at`, `updated_at`
             FROM `' . self::TABELA_VERBOS . '` WHERE `id` = :id LIMIT 1'
        );
        $statement->execute([':id' => $id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}|null */
    public function encontrarVerboPorNome(string $nome): ?array
    {
        return $this->encontrarPorNome(self::TABELA_VERBOS, $nome);
    }

    /** @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed} */
    public function criarVerbo(string $id, string $nome): array
    {
        return $this->criar(self::TABELA_VERBOS, $id, $nome, 'Ação recém-criada não encontrada.');
    }

    public function atualizarNomeVerbo(string $id, string $nome): void
    {
        $this->atualizarNome(self::TABELA_VERBOS, $id, $nome, 'Ação não foi atualizada.');
    }

    /** @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}|null */
    public function encontrarTipoTarefaPorId(string $id): ?array
    {
        return $this->encontrarPorId(self::TABELA_TIPOS_TAREFA, $id);
    }

    /** @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}|null */
    public function encontrarTipoTarefaPorNome(string $nome): ?array
    {
        return $this->encontrarPorNome(self::TABELA_TIPOS_TAREFA, $nome);
    }

    /** @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed} */
    public function criarTipoTarefa(string $id, string $nome): array
    {
        return $this->criar(self::TABELA_TIPOS_TAREFA, $id, $nome, 'Documento recém-criado não encontrado.');
    }

    public function atualizarNomeTipoTarefa(string $id, string $nome): void
    {
        $this->atualizarNome(self::TABELA_TIPOS_TAREFA, $id, $nome, 'Documento não foi atualizado.');
    }

    public function desativarVerbo(string $id): void
    {
        $this->desativar(self::TABELA_VERBOS, $id, 'Ação não foi desativada.');
    }

    public function desativarTipoTarefa(string $id): void
    {
        $this->desativar(self::TABELA_TIPOS_TAREFA, $id, 'Documento não foi desativado.');
    }

    /** @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}|null */
    public function encontrarCategoriaPorId(string $id): ?array
    {
        return $this->encontrarPorId(self::TABELA_CATEGORIAS, $id);
    }

    /** @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}|null */
    public function encontrarCategoriaPorNome(string $nome): ?array
    {
        return $this->encontrarPorNome(self::TABELA_CATEGORIAS, $nome);
    }

    /** @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed} */
    public function criarCategoria(string $id, string $nome): array
    {
        return $this->criar(self::TABELA_CATEGORIAS, $id, $nome, 'Tipo de expedição recém-criado não encontrado.');
    }

    public function atualizarNomeCategoria(string $id, string $nome): void
    {
        $this->atualizarNome(self::TABELA_CATEGORIAS, $id, $nome, 'Tipo de expedição não foi atualizado.');
    }

    public function desativarCategoria(string $id): void
    {
        $this->desativar(self::TABELA_CATEGORIAS, $id, 'Tipo de expedição não foi desativado.');
    }

    /** @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}|null */
    public function encontrarDestinoPorId(string $id): ?array
    {
        return $this->encontrarPorId(self::TABELA_DESTINOS, $id);
    }

    /** @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}|null */
    public function encontrarDestinoPorNome(string $nome): ?array
    {
        return $this->encontrarPorNome(self::TABELA_DESTINOS, $nome);
    }

    /** @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed} */
    public function criarDestino(string $id, string $nome): array
    {
        return $this->criar(self::TABELA_DESTINOS, $id, $nome, 'Destino recém-criado não encontrado.');
    }

    public function atualizarNomeDestino(string $id, string $nome): void
    {
        $this->atualizarNome(self::TABELA_DESTINOS, $id, $nome, 'Destino não foi atualizado.');
    }

    public function desativarDestino(string $id): void
    {
        $this->desativar(self::TABELA_DESTINOS, $id, 'Destino não foi desativado.');
    }

    /** @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}|null */
    public function encontrarMeioPorId(string $id): ?array
    {
        return $this->encontrarPorId(self::TABELA_MEIOS, $id);
    }

    /** @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}|null */
    public function encontrarMeioPorNome(string $nome): ?array
    {
        return $this->encontrarPorNome(self::TABELA_MEIOS, $nome);
    }

    /** @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed} */
    public function criarMeio(string $id, string $nome): array
    {
        return $this->criar(self::TABELA_MEIOS, $id, $nome, 'Sistema recém-criado não encontrado.');
    }

    public function atualizarNomeMeio(string $id, string $nome): void
    {
        $this->atualizarNome(self::TABELA_MEIOS, $id, $nome, 'Sistema não foi atualizado.');
    }

    public function desativarMeio(string $id): void
    {
        $this->desativar(self::TABELA_MEIOS, $id, 'Sistema não foi desativado.');
    }

    public function excluirTipoTarefa(string $id): void
    {
        $this->desvincularEExcluir(self::TABELA_TIPOS_TAREFA, $id, 'tipo_tarefa_id');
    }

    public function excluirCategoria(string $id): void
    {
        $this->desvincularEExcluir(self::TABELA_CATEGORIAS, $id, 'categoria_id');
    }

    public function excluirDestino(string $id): void
    {
        $this->desvincularEExcluir(self::TABELA_DESTINOS, $id, 'destino_id');
    }

    public function excluirMeio(string $id): void
    {
        $this->desvincularEExcluir(self::TABELA_MEIOS, $id, 'meio_id');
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
            ':entidade_tipo' => 'catalogo',
            ':entidade_id' => $entidadeId,
            ':evento' => $evento,
            ':campos_anteriores' => $camposAnteriores,
            ':campos_novos' => $camposNovos,
        ]);
    }

    /** @return list<array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}> */
    private function listar(string $tabela, bool $somenteAtivos): array
    {
        $where = $somenteAtivos ? ' WHERE `ativo` = 1' : '';
        $statement = $this->connection->query(
            'SELECT `id`, `nome`, `ordem`, `ativo`, `created_at`, `updated_at`
             FROM `' . $tabela . '`' . $where . ' ORDER BY `nome` ASC, `id` ASC'
        );
        $rows = $statement === false ? [] : $statement->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    private function proximaOrdem(string $tabela): int
    {
        $statement = $this->connection->query('SELECT COALESCE(MAX(`ordem`), 0) + 1 FROM `' . $tabela . '`');

        return max(1, (int) ($statement === false ? 1 : $statement->fetchColumn()));
    }

    /** @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}|null */
    private function encontrarPorId(string $tabela, string $id): ?array
    {
        $statement = $this->connection->prepare(
            'SELECT `id`, `nome`, `ordem`, `ativo`, `created_at`, `updated_at`
             FROM `' . $tabela . '` WHERE `id` = :id LIMIT 1'
        );
        $statement->execute([':id' => $id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}|null */
    private function encontrarPorNome(string $tabela, string $nome): ?array
    {
        $statement = $this->connection->prepare(
            'SELECT `id`, `nome`, `ordem`, `ativo`, `created_at`, `updated_at`
             FROM `' . $tabela . '`
             WHERE LOWER(TRIM(`nome`)) = LOWER(:nome) LIMIT 1'
        );
        $statement->execute([':nome' => $nome]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed} */
    private function criar(string $tabela, string $id, string $nome, string $notFoundMessage): array
    {
        $ordem = $this->proximaOrdem($tabela);
        $statement = $this->connection->prepare(
            'INSERT INTO `' . $tabela . '` (`id`, `nome`, `ordem`, `ativo`, `created_at`, `updated_at`)
             VALUES (:id, :nome, :ordem, 1, NOW(), NOW())'
        );
        $statement->bindValue(':id', $id);
        $statement->bindValue(':nome', $nome);
        $statement->bindValue(':ordem', $ordem, PDO::PARAM_INT);
        $statement->execute();

        return $this->encontrarPorId($tabela, $id)
            ?? throw new RuntimeException($notFoundMessage);
    }

    private function atualizarNome(string $tabela, string $id, string $nome, string $errorMessage): void
    {
        $statement = $this->connection->prepare(
            'UPDATE `' . $tabela . '`
             SET `nome` = :nome, `updated_at` = NOW()
             WHERE `id` = :id'
        );
        $statement->execute([':id' => $id, ':nome' => $nome]);
        $atual = $this->encontrarPorId($tabela, $id);
        if ($atual === null || (string) $atual['nome'] !== $nome) {
            throw new RuntimeException($errorMessage);
        }
    }

    private function tabelaTiposCategoriasExiste(): bool
    {
        $driver = (string) $this->connection->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $statement = $this->connection->query(
                "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'gestao_expedicoes_tipos_tarefa_categorias' LIMIT 1"
            );

            return $statement !== false && $statement->fetchColumn() !== false;
        }
        try {
            $statement = $this->connection->query(
                'SELECT 1 FROM `' . self::TABELA_TIPOS_CATEGORIAS . '` LIMIT 1'
            );

            return $statement !== false;
        } catch (PDOException) {
            return false;
        }
    }

    private function desativar(string $tabela, string $id, string $errorMessage): void
    {
        $statement = $this->connection->prepare(
            'UPDATE `' . $tabela . '`
             SET `ativo` = 0, `updated_at` = NOW()
             WHERE `id` = :id AND `ativo` = 1'
        );
        $statement->execute([':id' => $id]);
        $atual = $this->encontrarPorId($tabela, $id);
        if ($atual === null || (int) $atual['ativo'] !== 0) {
            throw new RuntimeException($errorMessage);
        }
    }

    private function desvincularEExcluir(string $tabela, string $id, string $colunaReferencia): void
    {
        if ($tabela === self::TABELA_CATEGORIAS) {
            $this->connection->prepare(
                'DELETE FROM `' . self::TABELA_TIPOS_CATEGORIAS . '` WHERE `categoria_id` = :id'
            )->execute([':id' => $id]);
        }
        if ($tabela === self::TABELA_TIPOS_TAREFA) {
            $this->connection->prepare(
                'DELETE FROM `' . self::TABELA_TIPOS_CATEGORIAS . '` WHERE `tipo_tarefa_id` = :id'
            )->execute([':id' => $id]);
        }

        $this->connection->prepare(
            'UPDATE `gestao_expedicoes_regra_etapas` SET `' . $colunaReferencia . '` = NULL WHERE `' . $colunaReferencia . '` = :id'
        )->execute([':id' => $id]);
        $snapshotColumn = match ($colunaReferencia) {
            'tipo_tarefa_id' => 'tipo_tarefa_nome_snapshot',
            'destino_id' => 'destino_nome_snapshot',
            'meio_id' => 'meio_nome_snapshot',
            default => null,
        };
        $nome = null;
        if ($snapshotColumn !== null) {
            $row = $this->encontrarPorId($tabela, $id);
            $nome = $row['nome'] ?? null;
        }
        $this->connection->prepare(
            'UPDATE `gestao_expedicoes_tarefas` SET `' . $colunaReferencia . '` = NULL'
            . ($snapshotColumn === null ? '' : ', `' . $snapshotColumn . '` = COALESCE(`' . $snapshotColumn . '`, :nome)')
            . ' WHERE `' . $colunaReferencia . '` = :id'
        )->execute([':id' => $id, ':nome' => $nome]);
        if ($tabela === self::TABELA_CATEGORIAS) {
            $categoria = $this->encontrarCategoriaPorId($id);
            $this->connection->prepare(
                'UPDATE `gestao_expedicoes` SET `categoria_nome_snapshot` = COALESCE(`categoria_nome_snapshot`, :nome), `categoria_id` = NULL WHERE `categoria_id` = :id'
            )->execute([':id' => $id, ':nome' => $categoria['nome'] ?? null]);
        }

        $statement = $this->connection->prepare(
            'DELETE FROM `' . $tabela . '` WHERE `id` = :id AND `ativo` = 0'
        );
        $statement->execute([':id' => $id]);
        if ($statement->rowCount() !== 1) {
            throw new RuntimeException('Cadastro inativo não foi excluído.');
        }
    }
}
