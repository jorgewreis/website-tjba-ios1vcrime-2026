<?php
declare(strict_types=1);

require_once __DIR__ . '/../helpers/IdGenerator.php';
require_once __DIR__ . '/../helpers/GestaoExpedicoesHistoricoSchema.php';
require_once __DIR__ . '/../repositories/GestaoExpedicoesCatalogosRepository.php';
require_once __DIR__ . '/../access/ProfileNormalizer.php';

final class GestaoExpedicoesCatalogosForbidden extends RuntimeException
{
}

final class GestaoExpedicoesCatalogosService
{
    private const TABELA_VERBOS = 'gestao_expedicoes_verbos';
    private const TABELA_CATEGORIAS = 'gestao_expedicoes_categorias';
    private const TABELA_TIPOS_TAREFA = 'gestao_expedicoes_tipos_tarefa';
    private const TABELA_DESTINOS = 'gestao_expedicoes_destinos';
    private const TABELA_MEIOS = 'gestao_expedicoes_meios';
    private const MAX_NOME_VERBO = 80;

    private GestaoExpedicoesCatalogosRepository $repository;

    public function __construct(private PDO $connection)
    {
        $this->repository = new GestaoExpedicoesCatalogosRepository($connection);
    }

    /** @return list<array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}> */
    public function listarVerbos(): array
    {
        return $this->repository->listarVerbos();
    }

    /**
     * Tipos de expedição são as categorias administrativas do catálogo.
     *
     * @return list<array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}>
     */
    public function listarTiposExpedicao(): array
    {
        return $this->repository->listarCategorias();
    }

    public function listarTiposExpedicaoAtivos(): array
    {
        return $this->repository->listarCategoriasAtivas();
    }

    /** @return list<array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed,categoria_ids?:list<string>}> */
    public function listarTiposTarefa(): array
    {
        return $this->enriquecerTiposTarefa($this->repository->listarTiposTarefa());
    }

    /** @return list<array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed,categoria_ids?:list<string>}> */
    public function listarTiposTarefaAtivos(): array
    {
        return $this->enriquecerTiposTarefa($this->repository->listarTiposTarefaAtivos());
    }

    /** @return list<array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}> */
    public function listarTiposTarefaAtivosPorCategoria(string $categoriaId): array
    {
        $categoriaId = $this->validarIdCatalogo($categoriaId, 'ECA', 'categoria');

        return $this->repository->listarTiposTarefaAtivosPorCategoria($categoriaId);
    }

    /** @return list<array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}> */
    public function listarDestinos(): array
    {
        return $this->repository->listarDestinos();
    }

    /** @return list<array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}> */
    public function listarMeios(): array
    {
        return $this->repository->listarMeios();
    }

    /**
     * Retorna somente valores de catálogo selecionáveis. "Outro" é tratado
     * pelo formulário como valor específico, sem persistência nestas tabelas.
     *
     * @return array{
     *   tipos_expedicao:list<array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}>,
     *   tipos_tarefa:list<array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}>,
     *   destinos:list<array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}>,
     *   meios:list<array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}>
     * }
     */
    public function listarCatalogosAtivos(?string $categoriaId = null): array
    {
        $categoriaId = $categoriaId !== null ? trim($categoriaId) : '';
        $tiposTarefa = $categoriaId !== ''
            ? $this->listarTiposTarefaAtivosPorCategoria($categoriaId)
            : $this->listarTiposTarefaAtivos();

        return [
            'tipos_expedicao' => $this->listarTiposExpedicaoAtivos(),
            'tipos_tarefa' => $tiposTarefa,
            'destinos' => $this->repository->listarDestinosAtivos(),
            'meios' => $this->repository->listarMeiosAtivos(),
        ];
    }

    /** @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed} */
    public function criarVerbo(string $nome, string $atorId, array $effectiveProfiles): array
    {
        $nome = $this->normalizarNomeVerbo($nome);
        $atorId = $this->autorizarMutacao($atorId, $effectiveProfiles);

        return $this->emTransacao(function () use ($nome, $atorId): array {
            if ($this->repository->encontrarVerboPorNome($nome) !== null) {
                throw new InvalidArgumentException($this->mensagemJaExisteNome('verbo'));
            }
            $id = IdGenerator::generateUniquePrefixedId(
                $this->connection,
                self::TABELA_VERBOS,
                'id',
                'EGV'
            );

            try {
                $verbo = $this->repository->criarVerbo($id, $nome);
                $this->registrarAuditoriaCatalogo(
                    $atorId,
                    $id,
                    'verbo_criado',
                    null,
                    ['nome' => $verbo['nome'], 'ativo' => (int) $verbo['ativo']]
                );

                return $verbo;
            } catch (PDOException $exception) {
                if ($this->isViolacaoUnicidade($exception)) {
                    throw new InvalidArgumentException($this->mensagemJaExisteNome('verbo'), 0, $exception);
                }
                throw $exception;
            }
        });
    }

    /** @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed} */
    public function atualizarVerbo(string $id, string $nome, string $atorId, array $effectiveProfiles): array
    {
        $id = trim($id);
        if (preg_match('/^EGV-[A-Z0-9]{26}$/', $id) !== 1) {
            throw new InvalidArgumentException($this->mensagemIdentificadorInvalido('verbo'));
        }
        $nome = $this->normalizarNomeVerbo($nome);
        $atorId = $this->autorizarMutacao($atorId, $effectiveProfiles);

        return $this->emTransacao(function () use ($id, $nome, $atorId): array {
            $anterior = $this->repository->encontrarVerboPorId($id);
            if ($anterior === null) {
                throw new InvalidArgumentException($this->mensagemNaoEncontrado('verbo'));
            }
            $existente = $this->repository->encontrarVerboPorNome($nome);
            if ($existente !== null && (string) $existente['id'] !== $id) {
                throw new InvalidArgumentException($this->mensagemJaExisteNome('verbo'));
            }
            if ((string) $anterior['nome'] === $nome) {
                return $anterior;
            }

            try {
                $this->repository->atualizarNomeVerbo($id, $nome);
            } catch (PDOException $exception) {
                if ($this->isViolacaoUnicidade($exception)) {
                    throw new InvalidArgumentException($this->mensagemJaExisteNome('verbo'), 0, $exception);
                }
                throw $exception;
            }
            $atual = $this->repository->encontrarVerboPorId($id)
                ?? throw new RuntimeException($this->mensagemPosOperacaoNaoEncontrado('verbo', 'atualizad'));
            $this->registrarAuditoriaCatalogo(
                $atorId,
                $id,
                'verbo_atualizado',
                ['nome' => (string) $anterior['nome']],
                ['nome' => (string) $atual['nome']]
            );

            return $atual;
        });
    }

    /** @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed} */
    public function desativarVerbo(string $id, string $atorId, array $effectiveProfiles): array
    {
        $id = $this->validarIdCatalogo($id, 'EGV', 'verbo');
        $atorId = $this->autorizarMutacao($atorId, $effectiveProfiles);

        return $this->emTransacao(function () use ($id, $atorId): array {
            $anterior = $this->repository->encontrarVerboPorId($id);
            if ($anterior === null) {
                throw new InvalidArgumentException($this->mensagemNaoEncontrado('verbo'));
            }
            if ((int) $anterior['ativo'] === 0) {
                return $anterior;
            }
            $this->repository->desativarVerbo($id);
            $atual = $this->repository->encontrarVerboPorId($id)
                ?? throw new RuntimeException($this->mensagemPosOperacaoNaoEncontrado('verbo', 'desativad'));
            $this->registrarAuditoriaCatalogo(
                $atorId,
                $id,
                'verbo_desativado',
                ['ativo' => 1],
                ['ativo' => 0]
            );

            return $atual;
        });
    }

    /**
     * @param list<string> $categoriaIds
     * @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed,categoria_ids:list<string>}
     */
    public function criarTipoTarefa(string $nome, string $atorId, array $effectiveProfiles, array $categoriaIds = []): array
    {
        $nome = $this->normalizarNomeTipo($nome);
        $categoriaIds = $this->normalizarCategoriaIdsTipoTarefa($categoriaIds);
        $atorId = $this->autorizarMutacao($atorId, $effectiveProfiles);

        return $this->emTransacao(function () use ($nome, $atorId, $categoriaIds): array {
            if ($this->repository->encontrarTipoTarefaPorNome($nome) !== null) {
                throw new InvalidArgumentException($this->mensagemJaExisteNome('tipo'));
            }
            $id = IdGenerator::generateUniquePrefixedId(
                $this->connection,
                self::TABELA_TIPOS_TAREFA,
                'id',
                'ETP'
            );
            try {
                $tipo = $this->repository->criarTipoTarefa($id, $nome);
                $this->repository->substituirCategoriasTipoTarefa($id, $categoriaIds);
                $tipo['categoria_ids'] = $categoriaIds;
                $camposNovos = ['nome' => $tipo['nome'], 'ativo' => (int) $tipo['ativo']];
                if ($categoriaIds !== []) {
                    $camposNovos['categoria_ids'] = $categoriaIds;
                }
                $this->registrarAuditoriaCatalogo(
                    $atorId,
                    $id,
                    'tipo_criado',
                    null,
                    $camposNovos
                );

                return $tipo;
            } catch (PDOException $exception) {
                if ($this->isViolacaoUnicidade($exception)) {
                    throw new InvalidArgumentException($this->mensagemJaExisteNome('tipo'), 0, $exception);
                }
                throw $exception;
            }
        });
    }

    /**
     * @param list<string>|null $categoriaIds null mantém vínculos; lista (mesmo vazia) substitui.
     * @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed,categoria_ids:list<string>}
     */
    public function atualizarTipoTarefa(
        string $id,
        string $nome,
        string $atorId,
        array $effectiveProfiles,
        ?array $categoriaIds = null
    ): array {
        $id = $this->validarIdCatalogo($id, 'ETP', 'tipo');
        $nome = $this->normalizarNomeTipo($nome);
        if ($categoriaIds !== null) {
            $categoriaIds = $this->normalizarCategoriaIdsTipoTarefa($categoriaIds);
        }
        $atorId = $this->autorizarMutacao($atorId, $effectiveProfiles);

        return $this->emTransacao(function () use ($id, $nome, $atorId, $categoriaIds): array {
            $anterior = $this->repository->encontrarTipoTarefaPorId($id);
            if ($anterior === null) {
                throw new InvalidArgumentException($this->mensagemNaoEncontrado('tipo'));
            }
            $categoriasAnteriores = $this->repository->listarCategoriaIdsPorTipoTarefa($id);
            $existente = $this->repository->encontrarTipoTarefaPorNome($nome);
            if ($existente !== null && (string) $existente['id'] !== $id) {
                throw new InvalidArgumentException($this->mensagemJaExisteNome('tipo'));
            }
            $nomeAlterado = (string) $anterior['nome'] !== $nome;
            $categoriasAlteradas = $categoriaIds !== null && $categoriasAnteriores !== $categoriaIds;
            if (!$nomeAlterado && !$categoriasAlteradas) {
                $anterior['categoria_ids'] = $categoriasAnteriores;

                return $anterior;
            }
            if ($nomeAlterado) {
                try {
                    $this->repository->atualizarNomeTipoTarefa($id, $nome);
                } catch (PDOException $exception) {
                    if ($this->isViolacaoUnicidade($exception)) {
                        throw new InvalidArgumentException($this->mensagemJaExisteNome('tipo'), 0, $exception);
                    }
                    throw $exception;
                }
            }
            if ($categoriasAlteradas && $categoriaIds !== null) {
                $this->repository->substituirCategoriasTipoTarefa($id, $categoriaIds);
            }
            $atual = $this->repository->encontrarTipoTarefaPorId($id)
                ?? throw new RuntimeException($this->mensagemPosOperacaoNaoEncontrado('tipo', 'atualizad'));
            $atual['categoria_ids'] = $categoriaIds ?? $categoriasAnteriores;
            $camposAnteriores = [];
            $camposNovos = [];
            if ($nomeAlterado) {
                $camposAnteriores['nome'] = (string) $anterior['nome'];
                $camposNovos['nome'] = (string) $atual['nome'];
            }
            if ($categoriasAlteradas) {
                $camposAnteriores['categoria_ids'] = $categoriasAnteriores;
                $camposNovos['categoria_ids'] = $categoriaIds ?? [];
            }
            $this->registrarAuditoriaCatalogo(
                $atorId,
                $id,
                'tipo_atualizado',
                $camposAnteriores === [] ? null : $camposAnteriores,
                $camposNovos === [] ? null : $camposNovos
            );

            return $atual;
        });
    }

    /** @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed} */
    public function desativarTipoTarefa(string $id, string $atorId, array $effectiveProfiles): array
    {
        $id = $this->validarIdCatalogo($id, 'ETP', 'tipo');
        $atorId = $this->autorizarMutacao($atorId, $effectiveProfiles);

        return $this->emTransacao(function () use ($id, $atorId): array {
            $anterior = $this->repository->encontrarTipoTarefaPorId($id);
            if ($anterior === null) {
                throw new InvalidArgumentException($this->mensagemNaoEncontrado('tipo'));
            }
            if ((int) $anterior['ativo'] === 0) {
                return $anterior;
            }
            $this->repository->desativarTipoTarefa($id);
            $atual = $this->repository->encontrarTipoTarefaPorId($id)
                ?? throw new RuntimeException($this->mensagemPosOperacaoNaoEncontrado('tipo', 'desativad'));
            $this->registrarAuditoriaCatalogo(
                $atorId,
                $id,
                'tipo_desativado',
                ['ativo' => 1],
                ['ativo' => 0]
            );

            return $atual;
        });
    }

    /** @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed} */
    public function criarCategoria(string $nome, string $atorId, array $effectiveProfiles): array
    {
        return $this->criarItemCatalogo(
            $nome,
            $atorId,
            $effectiveProfiles,
            self::TABELA_CATEGORIAS,
            'ECA',
            160,
            'tipo de expedição',
            'categoria_criada',
            fn (string $n) => $this->repository->encontrarCategoriaPorNome($n),
            fn (string $id, string $n) => $this->repository->criarCategoria($id, $n)
        );
    }

    /** @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed} */
    public function atualizarCategoria(string $id, string $nome, string $atorId, array $effectiveProfiles): array
    {
        return $this->atualizarItemCatalogo(
            $id,
            $nome,
            $atorId,
            $effectiveProfiles,
            'ECA',
            160,
            'tipo de expedição',
            'categoria_atualizada',
            fn (string $itemId) => $this->repository->encontrarCategoriaPorId($itemId),
            fn (string $n) => $this->repository->encontrarCategoriaPorNome($n),
            fn (string $itemId, string $n) => $this->repository->atualizarNomeCategoria($itemId, $n)
        );
    }

    /** @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed} */
    public function desativarCategoria(string $id, string $atorId, array $effectiveProfiles): array
    {
        return $this->desativarItemCatalogo(
            $id,
            $atorId,
            $effectiveProfiles,
            'ECA',
            'tipo de expedição',
            'categoria_desativada',
            fn (string $itemId) => $this->repository->encontrarCategoriaPorId($itemId),
            fn (string $itemId) => $this->repository->desativarCategoria($itemId)
        );
    }

    public function excluirCategoriaInativa(string $id, string $atorId, array $effectiveProfiles): void
    {
        $this->excluirItemInativo($id, $atorId, $effectiveProfiles, 'ECA', 'tipo de expedição', 'categoria_excluida', fn (string $itemId) => $this->repository->encontrarCategoriaPorId($itemId), fn (string $itemId) => $this->repository->excluirCategoria($itemId));
    }

    /** @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed} */
    public function criarDestino(string $nome, string $atorId, array $effectiveProfiles): array
    {
        $nome = $this->normalizarNomeOpcaoCatalogo($nome, 'destino');
        return $this->criarItemCatalogo(
            $nome,
            $atorId,
            $effectiveProfiles,
            self::TABELA_DESTINOS,
            'EDT',
            160,
            'destino',
            'destino_criado',
            fn (string $n) => $this->repository->encontrarDestinoPorNome($n),
            fn (string $id, string $n) => $this->repository->criarDestino($id, $n),
            false
        );
    }

    /** @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed} */
    public function atualizarDestino(string $id, string $nome, string $atorId, array $effectiveProfiles): array
    {
        $nome = $this->normalizarNomeOpcaoCatalogo($nome, 'destino');
        return $this->atualizarItemCatalogo(
            $id,
            $nome,
            $atorId,
            $effectiveProfiles,
            'EDT',
            160,
            'destino',
            'destino_atualizado',
            fn (string $itemId) => $this->repository->encontrarDestinoPorId($itemId),
            fn (string $n) => $this->repository->encontrarDestinoPorNome($n),
            fn (string $itemId, string $n) => $this->repository->atualizarNomeDestino($itemId, $n),
            false
        );
    }

    /** @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed} */
    public function desativarDestino(string $id, string $atorId, array $effectiveProfiles): array
    {
        return $this->desativarItemCatalogo(
            $id,
            $atorId,
            $effectiveProfiles,
            'EDT',
            'destino',
            'destino_desativado',
            fn (string $itemId) => $this->repository->encontrarDestinoPorId($itemId),
            fn (string $itemId) => $this->repository->desativarDestino($itemId)
        );
    }

    public function excluirDestinoInativo(string $id, string $atorId, array $effectiveProfiles): void
    {
        $this->excluirItemInativo($id, $atorId, $effectiveProfiles, 'EDT', 'destino', 'destino_excluido', fn (string $itemId) => $this->repository->encontrarDestinoPorId($itemId), fn (string $itemId) => $this->repository->excluirDestino($itemId));
    }

    /** @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed} */
    public function criarMeio(string $nome, string $atorId, array $effectiveProfiles): array
    {
        $nome = $this->normalizarNomeOpcaoCatalogo($nome, 'meio');
        return $this->criarItemCatalogo(
            $nome,
            $atorId,
            $effectiveProfiles,
            self::TABELA_MEIOS,
            'EME',
            160,
            'meio',
            'meio_criado',
            fn (string $n) => $this->repository->encontrarMeioPorNome($n),
            fn (string $id, string $n) => $this->repository->criarMeio($id, $n),
            false
        );
    }

    /** @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed} */
    public function atualizarMeio(string $id, string $nome, string $atorId, array $effectiveProfiles): array
    {
        $nome = $this->normalizarNomeOpcaoCatalogo($nome, 'meio');
        return $this->atualizarItemCatalogo(
            $id,
            $nome,
            $atorId,
            $effectiveProfiles,
            'EME',
            160,
            'meio',
            'meio_atualizado',
            fn (string $itemId) => $this->repository->encontrarMeioPorId($itemId),
            fn (string $n) => $this->repository->encontrarMeioPorNome($n),
            fn (string $itemId, string $n) => $this->repository->atualizarNomeMeio($itemId, $n),
            false
        );
    }

    /** @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed} */
    public function desativarMeio(string $id, string $atorId, array $effectiveProfiles): array
    {
        return $this->desativarItemCatalogo(
            $id,
            $atorId,
            $effectiveProfiles,
            'EME',
            'meio',
            'meio_desativado',
            fn (string $itemId) => $this->repository->encontrarMeioPorId($itemId),
            fn (string $itemId) => $this->repository->desativarMeio($itemId)
        );
    }

    public function excluirMeioInativo(string $id, string $atorId, array $effectiveProfiles): void
    {
        $this->excluirItemInativo($id, $atorId, $effectiveProfiles, 'EME', 'sistema', 'meio_excluido', fn (string $itemId) => $this->repository->encontrarMeioPorId($itemId), fn (string $itemId) => $this->repository->excluirMeio($itemId));
    }

    public function excluirTipoTarefaInativo(string $id, string $atorId, array $effectiveProfiles): void
    {
        $id = $this->validarIdCatalogo($id, 'ETP', 'tipo');
        $atorId = $this->autorizarMutacao($atorId, $effectiveProfiles);
        $this->emTransacao(function () use ($id, $atorId): void {
            $anterior = $this->repository->encontrarTipoTarefaPorId($id);
            if ($anterior === null) {
                throw new InvalidArgumentException($this->mensagemNaoEncontrado('tipo'));
            }
            if ((int) $anterior['ativo'] !== 0) {
                throw new InvalidArgumentException('Desative o documento antes de excluí-lo.');
            }
            $this->repository->excluirTipoTarefa($id);
            $this->registrarAuditoriaCatalogo($atorId, $id, 'tipo_excluido', ['nome' => (string) $anterior['nome'], 'ativo' => 0], null);
        });
    }

    private function normalizarNomeOpcaoCatalogo(string $nome, string $entidade): string
    {
        $nome = $this->normalizarNome($nome, 160, $entidade);
        if (mb_strtolower($nome, 'UTF-8') === 'outro') {
            throw new InvalidArgumentException('Outro permanece opção da interface e não entra no catálogo.');
        }

        return $nome;
    }

    /**
     * @param callable(string):(?array) $encontrarPorNome
     * @param callable(string,string):array $criar
     * @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}
     */
    private function criarItemCatalogo(
        string $nome,
        string $atorId,
        array $effectiveProfiles,
        string $tabela,
        string $prefixo,
        int $limite,
        string $entidade,
        string $evento,
        callable $encontrarPorNome,
        callable $criar,
        bool $normalizar = true
    ): array {
        if ($normalizar) {
            $nome = $this->normalizarNome($nome, $limite, $entidade);
        }
        $atorId = $this->autorizarMutacao($atorId, $effectiveProfiles);

        return $this->emTransacao(function () use ($nome, $atorId, $tabela, $prefixo, $entidade, $evento, $encontrarPorNome, $criar): array {
            if ($encontrarPorNome($nome) !== null) {
                throw new InvalidArgumentException($this->mensagemJaExisteNome($entidade));
            }
            $id = IdGenerator::generateUniquePrefixedId($this->connection, $tabela, 'id', $prefixo);
            try {
                $item = $criar($id, $nome);
                $this->registrarAuditoriaCatalogo(
                    $atorId,
                    $id,
                    $evento,
                    null,
                    ['nome' => $item['nome'], 'ativo' => (int) $item['ativo']]
                );

                return $item;
            } catch (PDOException $exception) {
                if ($this->isViolacaoUnicidade($exception)) {
                    throw new InvalidArgumentException($this->mensagemJaExisteNome($entidade), 0, $exception);
                }
                throw $exception;
            }
        });
    }

    /**
     * @param callable(string):(?array) $encontrarPorId
     * @param callable(string):(?array) $encontrarPorNome
     * @param callable(string,string):void $atualizar
     * @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}
     */
    private function atualizarItemCatalogo(
        string $id,
        string $nome,
        string $atorId,
        array $effectiveProfiles,
        string $prefixo,
        int $limite,
        string $entidade,
        string $evento,
        callable $encontrarPorId,
        callable $encontrarPorNome,
        callable $atualizar,
        bool $normalizar = true
    ): array {
        $id = $this->validarIdCatalogo($id, $prefixo, $entidade);
        if ($normalizar) {
            $nome = $this->normalizarNome($nome, $limite, $entidade);
        }
        $atorId = $this->autorizarMutacao($atorId, $effectiveProfiles);

        return $this->emTransacao(function () use ($id, $nome, $atorId, $entidade, $evento, $encontrarPorId, $encontrarPorNome, $atualizar): array {
            $anterior = $encontrarPorId($id);
            if ($anterior === null) {
                throw new InvalidArgumentException($this->mensagemNaoEncontrado($entidade));
            }
            $existente = $encontrarPorNome($nome);
            if ($existente !== null && (string) $existente['id'] !== $id) {
                throw new InvalidArgumentException($this->mensagemJaExisteNome($entidade));
            }
            if ((string) $anterior['nome'] === $nome) {
                return $anterior;
            }
            try {
                $atualizar($id, $nome);
            } catch (PDOException $exception) {
                if ($this->isViolacaoUnicidade($exception)) {
                    throw new InvalidArgumentException($this->mensagemJaExisteNome($entidade), 0, $exception);
                }
                throw $exception;
            }
            $atual = $encontrarPorId($id)
                ?? throw new RuntimeException($this->mensagemPosOperacaoNaoEncontrado($entidade, 'atualizad'));
            $this->registrarAuditoriaCatalogo(
                $atorId,
                $id,
                $evento,
                ['nome' => (string) $anterior['nome']],
                ['nome' => (string) $atual['nome']]
            );

            return $atual;
        });
    }

    /**
     * @param callable(string):(?array) $encontrarPorId
     * @param callable(string):void $desativar
     * @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}
     */
    private function desativarItemCatalogo(
        string $id,
        string $atorId,
        array $effectiveProfiles,
        string $prefixo,
        string $entidade,
        string $evento,
        callable $encontrarPorId,
        callable $desativar
    ): array {
        $id = $this->validarIdCatalogo($id, $prefixo, $entidade);
        $atorId = $this->autorizarMutacao($atorId, $effectiveProfiles);

        return $this->emTransacao(function () use ($id, $atorId, $entidade, $evento, $encontrarPorId, $desativar): array {
            $anterior = $encontrarPorId($id);
            if ($anterior === null) {
                throw new InvalidArgumentException($this->mensagemNaoEncontrado($entidade));
            }
            if ((int) $anterior['ativo'] === 0) {
                return $anterior;
            }
            $desativar($id);
            $atual = $encontrarPorId($id)
                ?? throw new RuntimeException($this->mensagemPosOperacaoNaoEncontrado($entidade, 'desativad'));
            $this->registrarAuditoriaCatalogo(
                $atorId,
                $id,
                $evento,
                ['ativo' => 1],
                ['ativo' => 0]
            );

            return $atual;
        });
    }

    /** @param callable(string):(?array) $encontrarPorId @param callable(string):void $excluir */
    private function excluirItemInativo(string $id, string $atorId, array $effectiveProfiles, string $prefixo, string $entidade, string $evento, callable $encontrarPorId, callable $excluir): void
    {
        $id = $this->validarIdCatalogo($id, $prefixo, $entidade);
        $atorId = $this->autorizarMutacao($atorId, $effectiveProfiles);
        $this->emTransacao(function () use ($id, $atorId, $entidade, $evento, $encontrarPorId, $excluir): void {
            $anterior = $encontrarPorId($id);
            if ($anterior === null) {
                throw new InvalidArgumentException($this->mensagemNaoEncontrado($entidade));
            }
            if ((int) $anterior['ativo'] !== 0) {
                throw new InvalidArgumentException('Desative o cadastro antes de excluí-lo.');
            }
            $excluir($id);
            $this->registrarAuditoriaCatalogo($atorId, $id, $evento, ['nome' => (string) $anterior['nome'], 'ativo' => 0], null);
        });
    }

    private function normalizarNomeVerbo(string $nome): string
    {
        return $this->normalizarNome($nome, self::MAX_NOME_VERBO, 'verbo');
    }

    private function normalizarNomeTipo(string $nome): string
    {
        return $this->normalizarNome($nome, 160, 'tipo');
    }

    /**
     * @param list<array<string,mixed>> $tipos
     * @return list<array<string,mixed>>
     */
    private function enriquecerTiposTarefa(array $tipos): array
    {
        $enriquecidos = [];
        foreach ($tipos as $tipo) {
            if (!is_array($tipo) || !isset($tipo['id'])) {
                continue;
            }
            $tipo['categoria_ids'] = $this->repository->listarCategoriaIdsPorTipoTarefa((string) $tipo['id']);
            $enriquecidos[] = $tipo;
        }

        return $enriquecidos;
    }

    /**
     * @param list<mixed> $categoriaIds
     * @return list<string>
     */
    private function normalizarCategoriaIdsTipoTarefa(array $categoriaIds): array
    {
        $normalizados = [];
        foreach ($categoriaIds as $categoriaId) {
            $categoriaId = trim((string) $categoriaId);
            if ($categoriaId === '') {
                continue;
            }
            $categoriaId = $this->validarIdCatalogo($categoriaId, 'ECA', 'categoria');
            if ($this->repository->encontrarCategoriaPorId($categoriaId) === null) {
                throw new InvalidArgumentException('Tipo de expedição não encontrado.');
            }
            $normalizados[$categoriaId] = $categoriaId;
        }

        return array_values($normalizados);
    }

    private function normalizarNome(string $nome, int $limite, string $entidade): string
    {
        $nome = preg_replace('/\s+/u', ' ', trim($nome)) ?? '';
        if ($nome === '' || preg_match('//u', $nome) !== 1) {
            throw new InvalidArgumentException($this->mensagemInformeNome($entidade));
        }
        if (mb_strlen($nome, 'UTF-8') > $limite) {
            throw new InvalidArgumentException($this->mensagemNomeMaximo($entidade, $limite));
        }

        return $nome;
    }

    /** @param list<string> $effectiveProfiles */
    private function autorizarMutacao(string $atorId, array $effectiveProfiles): string
    {
        $atorId = trim($atorId);
        if ($atorId === '') {
            throw new InvalidArgumentException('Usuário autenticado necessário para alterar o catálogo.');
        }
        if (!ProfileNormalizer::isElevated(ProfileNormalizer::normalize($effectiveProfiles))) {
            throw new GestaoExpedicoesCatalogosForbidden('Acesso negado: somente ADMIN ou CHEFIA pode alterar catálogos.');
        }

        return $atorId;
    }

    private function rotuloCatalogo(string $entidade): string
    {
        return match ($entidade) {
            'verbo' => 'ação',
            'tipo' => 'documento',
            'meio' => 'sistema',
            default => $entidade,
        };
    }

    private function rotuloCatalogoFeminino(string $rotulo): bool
    {
        return $rotulo === 'ação' || $rotulo === 'categoria';
    }

    private function capitalizarRotulo(string $rotulo): string
    {
        return mb_strtoupper(mb_substr($rotulo, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($rotulo, 1, null, 'UTF-8');
    }

    private function mensagemJaExisteNome(string $entidade): string
    {
        $rotulo = $this->rotuloCatalogo($entidade);

        return 'Já existe ' . ($this->rotuloCatalogoFeminino($rotulo) ? 'uma ' : 'um ') . $rotulo . ' com este nome.';
    }

    private function mensagemInformeNome(string $entidade): string
    {
        $rotulo = $this->rotuloCatalogo($entidade);

        return 'Informe o nome ' . ($this->rotuloCatalogoFeminino($rotulo) ? 'da ' : 'do ') . $rotulo . '.';
    }

    private function mensagemNomeMaximo(string $entidade, int $limite): string
    {
        $rotulo = $this->rotuloCatalogo($entidade);

        return 'O nome ' . ($this->rotuloCatalogoFeminino($rotulo) ? 'da ' : 'do ') . $rotulo . ' deve ter no máximo ' . $limite . ' caracteres.';
    }

    private function mensagemNaoEncontrado(string $entidade): string
    {
        $rotulo = $this->rotuloCatalogo($entidade);
        $sufixo = $this->rotuloCatalogoFeminino($rotulo) ? 'a' : 'o';

        return $this->capitalizarRotulo($rotulo) . ' não encontrad' . $sufixo . '.';
    }

    private function mensagemPosOperacaoNaoEncontrado(string $entidade, string $operacao): string
    {
        $rotulo = $this->rotuloCatalogo($entidade);
        $sufixo = $this->rotuloCatalogoFeminino($rotulo) ? 'a' : 'o';

        return $this->capitalizarRotulo($rotulo) . ' ' . $operacao . $sufixo . ' não encontrad' . $sufixo . '.';
    }

    private function mensagemIdentificadorInvalido(string $entidade): string
    {
        return 'Identificador de ' . $this->rotuloCatalogo($entidade) . ' inválido.';
    }

    private function validarIdCatalogo(string $id, string $prefixo, string $entidade): string
    {
        $id = trim($id);
        if (preg_match('/^' . preg_quote($prefixo, '/') . '-[A-Z0-9]{26}$/', $id) !== 1) {
            throw new InvalidArgumentException($this->mensagemIdentificadorInvalido($entidade));
        }

        return $id;
    }

    /** @param array<string, scalar>|null $camposAnteriores @param array<string, scalar>|null $camposNovos */
    private function registrarAuditoriaCatalogo(
        string $atorId,
        string $entidadeId,
        string $evento,
        ?array $camposAnteriores,
        ?array $camposNovos
    ): void {
        GestaoExpedicoesHistoricoSchema::garantir($this->connection);
        $this->repository->registrarHistorico(
            IdGenerator::generateUniquePrefixedId(
                $this->connection,
                'gestao_expedicoes_historico',
                'id',
                'GEH'
            ),
            $atorId,
            $entidadeId,
            $evento,
            $camposAnteriores === null ? null : json_encode($camposAnteriores, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            $camposNovos === null ? null : json_encode($camposNovos, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
        );
    }

    private function isViolacaoUnicidade(PDOException $exception): bool
    {
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);
        if ($driverCode === 1062) {
            return true;
        }
        $message = strtolower($exception->getMessage());

        return str_contains($message, 'duplicate') || str_contains($message, 'unique constraint');
    }

    private function emTransacao(callable $operation): mixed
    {
        GestaoExpedicoesHistoricoSchema::garantir($this->connection);
        $ownsTransaction = !$this->connection->inTransaction();
        $savepoint = $ownsTransaction ? null : 'gestao_expedicoes_catalogos_' . bin2hex(random_bytes(8));
        if ($ownsTransaction) {
            if (!$this->connection->beginTransaction()) {
                throw new RuntimeException('Não foi possível iniciar a transação do catálogo.');
            }
        } else {
            $this->connection->exec('SAVEPOINT ' . $savepoint);
        }

        try {
            $result = $operation();
            if ($ownsTransaction) {
                if (!$this->connection->commit()) {
                    throw new RuntimeException('Não foi possível confirmar a transação do catálogo.');
                }
            } else {
                $this->connection->exec('RELEASE SAVEPOINT ' . $savepoint);
            }

            return $result;
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->connection->inTransaction()) {
                $this->connection->rollBack();
            } elseif (!$ownsTransaction && $this->connection->inTransaction()) {
                $this->connection->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                $this->connection->exec('RELEASE SAVEPOINT ' . $savepoint);
            }
            throw $exception;
        }
    }
}
