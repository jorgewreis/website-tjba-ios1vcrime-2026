<?php
declare(strict_types=1);

final class GestaoExpedicoesCatalogosRepository
{
    private const TABELA_VERBOS = 'gestao_expedicoes_verbos';
    private const TABELA_CATEGORIAS = 'gestao_expedicoes_categorias';
    private const TABELA_TIPOS_TAREFA = 'gestao_expedicoes_tipos_tarefa';
    private const TABELA_DESTINOS = 'gestao_expedicoes_destinos';
    private const TABELA_MEIOS = 'gestao_expedicoes_meios';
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
    public function listarCategoriasAtivas(): array
    {
        return $this->listar(self::TABELA_CATEGORIAS, true);
    }

    /** @return list<array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}> */
    public function listarTiposTarefaAtivos(): array
    {
        return $this->listar(self::TABELA_TIPOS_TAREFA, true);
    }

    /** @return list<array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}> */
    public function listarDestinosAtivos(): array
    {
        return $this->listar(self::TABELA_DESTINOS, true);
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
        $statement = $this->connection->prepare(
            'SELECT `id`, `nome`, `ordem`, `ativo`, `created_at`, `updated_at`
             FROM `' . self::TABELA_VERBOS . '`
             WHERE LOWER(TRIM(`nome`)) = LOWER(:nome) LIMIT 1'
        );
        $statement->execute([':nome' => $nome]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed} */
    public function criarVerbo(string $id, string $nome): array
    {
        $ordem = $this->proximaOrdem(self::TABELA_VERBOS);
        $statement = $this->connection->prepare(
            'INSERT INTO `' . self::TABELA_VERBOS . '` (`id`, `nome`, `ordem`, `ativo`, `created_at`, `updated_at`)
             VALUES (:id, :nome, :ordem, 1, NOW(), NOW())'
        );
        $statement->bindValue(':id', $id);
        $statement->bindValue(':nome', $nome);
        $statement->bindValue(':ordem', $ordem, PDO::PARAM_INT);
        $statement->execute();

        return $this->encontrarVerboPorId($id)
            ?? throw new RuntimeException('Verbo recém-criado não encontrado.');
    }

    public function atualizarNomeVerbo(string $id, string $nome): void
    {
        $statement = $this->connection->prepare(
            'UPDATE `' . self::TABELA_VERBOS . '`
             SET `nome` = :nome, `updated_at` = NOW()
             WHERE `id` = :id'
        );
        $statement->execute([':id' => $id, ':nome' => $nome]);
        if ($statement->rowCount() !== 1) {
            throw new RuntimeException('Verbo não foi atualizado.');
        }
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
             FROM `' . $tabela . '`' . $where . ' ORDER BY `ordem` ASC, `nome` ASC, `id` ASC'
        );
        $rows = $statement === false ? [] : $statement->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    private function proximaOrdem(string $tabela): int
    {
        $statement = $this->connection->query('SELECT COALESCE(MAX(`ordem`), 0) + 1 FROM `' . $tabela . '`');

        return max(1, (int) ($statement === false ? 1 : $statement->fetchColumn()));
    }
}
