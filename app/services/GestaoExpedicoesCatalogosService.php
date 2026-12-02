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

    /** @return list<array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}> */
    public function listarTiposTarefa(): array
    {
        return $this->repository->listarTiposTarefa();
    }

    /** @return list<array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed}> */
    public function listarTiposTarefaAtivos(): array
    {
        return $this->repository->listarTiposTarefaAtivos();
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
    public function listarCatalogosAtivos(): array
    {
        return [
            'tipos_expedicao' => $this->listarTiposExpedicaoAtivos(),
            'tipos_tarefa' => $this->listarTiposTarefaAtivos(),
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
                throw new InvalidArgumentException('Já existe um verbo com este nome.');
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
                    throw new InvalidArgumentException('Já existe um verbo com este nome.', 0, $exception);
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
            throw new InvalidArgumentException('Identificador de verbo inválido.');
        }
        $nome = $this->normalizarNomeVerbo($nome);
        $atorId = $this->autorizarMutacao($atorId, $effectiveProfiles);

        return $this->emTransacao(function () use ($id, $nome, $atorId): array {
            $anterior = $this->repository->encontrarVerboPorId($id);
            if ($anterior === null) {
                throw new InvalidArgumentException('Verbo não encontrado.');
            }
            $existente = $this->repository->encontrarVerboPorNome($nome);
            if ($existente !== null && (string) $existente['id'] !== $id) {
                throw new InvalidArgumentException('Já existe um verbo com este nome.');
            }
            if ((string) $anterior['nome'] === $nome) {
                return $anterior;
            }

            try {
                $this->repository->atualizarNomeVerbo($id, $nome);
            } catch (PDOException $exception) {
                if ($this->isViolacaoUnicidade($exception)) {
                    throw new InvalidArgumentException('Já existe um verbo com este nome.', 0, $exception);
                }
                throw $exception;
            }
            $atual = $this->repository->encontrarVerboPorId($id)
                ?? throw new RuntimeException('Verbo atualizado não encontrado.');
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
                throw new InvalidArgumentException('Verbo não encontrado.');
            }
            if ((int) $anterior['ativo'] === 0) {
                return $anterior;
            }
            $this->repository->desativarVerbo($id);
            $atual = $this->repository->encontrarVerboPorId($id)
                ?? throw new RuntimeException('Verbo desativado não encontrado.');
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

    /** @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed} */
    public function criarTipoTarefa(string $nome, string $atorId, array $effectiveProfiles): array
    {
        $nome = $this->normalizarNomeTipo($nome);
        $atorId = $this->autorizarMutacao($atorId, $effectiveProfiles);

        return $this->emTransacao(function () use ($nome, $atorId): array {
            if ($this->repository->encontrarTipoTarefaPorNome($nome) !== null) {
                throw new InvalidArgumentException('Já existe um tipo com este nome.');
            }
            $id = IdGenerator::generateUniquePrefixedId(
                $this->connection,
                self::TABELA_TIPOS_TAREFA,
                'id',
                'ETP'
            );
            try {
                $tipo = $this->repository->criarTipoTarefa($id, $nome);
                $this->registrarAuditoriaCatalogo(
                    $atorId,
                    $id,
                    'tipo_criado',
                    null,
                    ['nome' => $tipo['nome'], 'ativo' => (int) $tipo['ativo']]
                );

                return $tipo;
            } catch (PDOException $exception) {
                if ($this->isViolacaoUnicidade($exception)) {
                    throw new InvalidArgumentException('Já existe um tipo com este nome.', 0, $exception);
                }
                throw $exception;
            }
        });
    }

    /** @return array{id:string,nome:string,ordem:int,ativo:int,created_at:mixed,updated_at:mixed} */
    public function atualizarTipoTarefa(string $id, string $nome, string $atorId, array $effectiveProfiles): array
    {
        $id = $this->validarIdCatalogo($id, 'ETP', 'tipo');
        $nome = $this->normalizarNomeTipo($nome);
        $atorId = $this->autorizarMutacao($atorId, $effectiveProfiles);

        return $this->emTransacao(function () use ($id, $nome, $atorId): array {
            $anterior = $this->repository->encontrarTipoTarefaPorId($id);
            if ($anterior === null) {
                throw new InvalidArgumentException('Tipo não encontrado.');
            }
            $existente = $this->repository->encontrarTipoTarefaPorNome($nome);
            if ($existente !== null && (string) $existente['id'] !== $id) {
                throw new InvalidArgumentException('Já existe um tipo com este nome.');
            }
            if ((string) $anterior['nome'] === $nome) {
                return $anterior;
            }
            try {
                $this->repository->atualizarNomeTipoTarefa($id, $nome);
            } catch (PDOException $exception) {
                if ($this->isViolacaoUnicidade($exception)) {
                    throw new InvalidArgumentException('Já existe um tipo com este nome.', 0, $exception);
                }
                throw $exception;
            }
            $atual = $this->repository->encontrarTipoTarefaPorId($id)
                ?? throw new RuntimeException('Tipo atualizado não encontrado.');
            $this->registrarAuditoriaCatalogo(
                $atorId,
                $id,
                'tipo_atualizado',
                ['nome' => (string) $anterior['nome']],
                ['nome' => (string) $atual['nome']]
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
                throw new InvalidArgumentException('Tipo não encontrado.');
            }
            if ((int) $anterior['ativo'] === 0) {
                return $anterior;
            }
            $this->repository->desativarTipoTarefa($id);
            $atual = $this->repository->encontrarTipoTarefaPorId($id)
                ?? throw new RuntimeException('Tipo desativado não encontrado.');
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
                throw new InvalidArgumentException('Já existe um ' . $entidade . ' com este nome.');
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
                    throw new InvalidArgumentException('Já existe um ' . $entidade . ' com este nome.', 0, $exception);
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
                throw new InvalidArgumentException(ucfirst($entidade) . ' não encontrado.');
            }
            $existente = $encontrarPorNome($nome);
            if ($existente !== null && (string) $existente['id'] !== $id) {
                throw new InvalidArgumentException('Já existe um ' . $entidade . ' com este nome.');
            }
            if ((string) $anterior['nome'] === $nome) {
                return $anterior;
            }
            try {
                $atualizar($id, $nome);
            } catch (PDOException $exception) {
                if ($this->isViolacaoUnicidade($exception)) {
                    throw new InvalidArgumentException('Já existe um ' . $entidade . ' com este nome.', 0, $exception);
                }
                throw $exception;
            }
            $atual = $encontrarPorId($id)
                ?? throw new RuntimeException(ucfirst($entidade) . ' atualizado não encontrado.');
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
                throw new InvalidArgumentException(ucfirst($entidade) . ' não encontrado.');
            }
            if ((int) $anterior['ativo'] === 0) {
                return $anterior;
            }
            $desativar($id);
            $atual = $encontrarPorId($id)
                ?? throw new RuntimeException(ucfirst($entidade) . ' desativado não encontrado.');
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

    private function normalizarNomeVerbo(string $nome): string
    {
        return $this->normalizarNome($nome, self::MAX_NOME_VERBO, 'verbo');
    }

    private function normalizarNomeTipo(string $nome): string
    {
        return $this->normalizarNome($nome, 160, 'tipo');
    }

    private function normalizarNome(string $nome, int $limite, string $entidade): string
    {
        $nome = preg_replace('/\s+/u', ' ', trim($nome)) ?? '';
        if ($nome === '' || preg_match('//u', $nome) !== 1) {
            throw new InvalidArgumentException('Informe o nome do ' . $entidade . '.');
        }
        if (mb_strlen($nome, 'UTF-8') > $limite) {
            throw new InvalidArgumentException('O nome do ' . $entidade . ' deve ter no máximo ' . $limite . ' caracteres.');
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

    private function validarIdCatalogo(string $id, string $prefixo, string $entidade): string
    {
        $id = trim($id);
        if (preg_match('/^' . preg_quote($prefixo, '/') . '-[A-Z0-9]{26}$/', $id) !== 1) {
            throw new InvalidArgumentException('Identificador de ' . $entidade . ' inválido.');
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
