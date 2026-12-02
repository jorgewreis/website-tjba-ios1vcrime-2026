<?php
declare(strict_types=1);

require_once __DIR__ . '/../access/ProfileNormalizer.php';
require_once __DIR__ . '/../helpers/IdGenerator.php';
require_once __DIR__ . '/../helpers/GestaoExpedicoesHistoricoSchema.php';
require_once __DIR__ . '/../helpers/GestaoExpedicoesEstados.php';
require_once __DIR__ . '/../repositories/GestaoExpedicoesRegrasRepository.php';

final class GestaoExpedicoesRegrasForbidden extends RuntimeException
{
}

final class GestaoExpedicoesRegrasService
{
    private const TABELA_REGRAS = 'gestao_expedicoes_regras_tarefas';
    private const MAX_NOME_REGRA = 160;
    private const MAX_TITULO_AGRUPADOR = 255;

    private GestaoExpedicoesRegrasRepository $repository;

    public function __construct(private PDO $connection)
    {
        $this->repository = new GestaoExpedicoesRegrasRepository($connection);
    }

    /** @return list<array<string, mixed>> */
    public function listarRegrasPorCategoria(string $categoriaId, bool $somenteAtivas = false): array
    {
        return $this->repository->listarRegras($this->validarId($categoriaId, 'ECA', 'categoria'), $somenteAtivas);
    }

    /** @return list<array<string, mixed>> */
    public function listarRegrasAtivasSelecionaveis(string $categoriaId): array
    {
        $categoriaId = $this->validarId($categoriaId, 'ECA', 'categoria');
        if (!$this->repository->categoriaAtivaExiste($categoriaId)) {
            return [];
        }

        return $this->listarRegrasPorCategoria($categoriaId, true);
    }

    /** @return list<array<string, mixed>> */
    public function listarRegrasAtivas(): array
    {
        return $this->repository->listarRegras(null, true);
    }

    /** @return list<array{id:string,nome:string,areas:list<string>}> */
    public function listarTitularesDisponiveis(): array
    {
        return $this->repository->listarTitulares();
    }

    /** @return array<string, mixed>|null */
    public function consultarRegra(string $regraId): ?array
    {
        return $this->repository->encontrarRegraPorId($this->validarId($regraId, 'EGR', 'regra'));
    }

    /** @return array<string, mixed> */
    public function criarRegra(
        string $categoriaId,
        string $nome,
        string $estrutura,
        ?string $tituloTarefaPrincipal,
        mixed $ativo,
        string $atorId,
        array $effectiveProfiles,
        mixed $estadoInicialTarefaPrincipal = null
    ): array {
        $categoriaId = $this->validarId($categoriaId, 'ECA', 'categoria');
        $nome = $this->normalizarTexto($nome, self::MAX_NOME_REGRA, 'nome da regra');
        [$estrutura, $tituloTarefaPrincipal] = $this->normalizarEstruturaETitulo($estrutura, $tituloTarefaPrincipal);
        $estadoInicialPai = GestaoExpedicoesEstados::normalizarInicialPai($estadoInicialTarefaPrincipal);
        $ativo = $this->normalizarAtivo($ativo);
        $atorId = $this->autorizarMutacao($atorId, $effectiveProfiles);

        return $this->emTransacao(function () use ($categoriaId, $nome, $estrutura, $tituloTarefaPrincipal, $estadoInicialPai, $ativo, $atorId): array {
            if (!$this->repository->categoriaAtivaExiste($categoriaId)) {
                throw new InvalidArgumentException('Categoria ativa não encontrada.');
            }
            if ($this->repository->encontrarRegraPorCategoriaENome($categoriaId, $nome) !== null) {
                throw new InvalidArgumentException('Já existe uma regra com este nome para a categoria.');
            }

            try {
                $regra = $this->repository->criarRegra(
                    IdGenerator::generateUniquePrefixedId($this->connection, self::TABELA_REGRAS, 'id', 'EGR'),
                    $categoriaId,
                    $nome,
                    $estrutura,
                    $tituloTarefaPrincipal,
                    $ativo,
                    $estadoInicialPai
                );
            } catch (PDOException $exception) {
                if ($this->isViolacaoUnicidade($exception)) {
                    throw new InvalidArgumentException('Já existe uma regra com este nome para a categoria.', 0, $exception);
                }
                throw $exception;
            }

            $this->registrarAuditoria(
                $atorId,
                (string) $regra['id'],
                'regra_criada',
                null,
                $this->camposRegra($regra)
            );
            return $regra;
        });
    }

    /** @return array<string, mixed> */
    public function atualizarRegra(
        string $regraId,
        string $nome,
        string $estrutura,
        ?string $tituloTarefaPrincipal,
        mixed $ativo,
        string $atorId,
        array $effectiveProfiles,
        mixed $estadoInicialTarefaPrincipal = null
    ): array {
        $regraId = $this->validarId($regraId, 'EGR', 'regra');
        $nome = $this->normalizarTexto($nome, self::MAX_NOME_REGRA, 'nome da regra');
        [$estrutura, $tituloTarefaPrincipal] = $this->normalizarEstruturaETitulo($estrutura, $tituloTarefaPrincipal);
        $ativo = $this->normalizarAtivo($ativo);
        $atorId = $this->autorizarMutacao($atorId, $effectiveProfiles);

        return $this->emTransacao(function () use ($regraId, $nome, $estrutura, $tituloTarefaPrincipal, $estadoInicialTarefaPrincipal, $ativo, $atorId): array {
            $anterior = $this->repository->encontrarRegraPorId($regraId);
            if ($anterior === null) {
                throw new InvalidArgumentException('Regra não encontrada.');
            }
            $estadoInicialPai = $estadoInicialTarefaPrincipal === null
                ? GestaoExpedicoesEstados::normalizarInicialPai($anterior['estado_inicial_tarefa_principal'] ?? null)
                : GestaoExpedicoesEstados::normalizarInicialPai($estadoInicialTarefaPrincipal);
            if ($ativo === 1 && (int) $anterior['ativo'] === 0) {
                $prontidao = $this->validarProntidaoRegra($regraId);
                if (!$prontidao['pronta']) {
                    throw new InvalidArgumentException(
                        $prontidao['falhas'] === []
                            ? 'Não é possível ativar regra sem etapas configuradas.'
                            : 'Não é possível ativar regra incompleta: ' . json_encode($prontidao['falhas'], JSON_UNESCAPED_UNICODE)
                    );
                }
            }
            $duplicada = $this->repository->encontrarRegraPorCategoriaENome((string) $anterior['categoria_id'], $nome);
            if ($duplicada !== null && (string) $duplicada['id'] !== $regraId) {
                throw new InvalidArgumentException('Já existe uma regra com este nome para a categoria.');
            }

            $camposAnteriores = $this->camposRegra($anterior);
            $camposNovos = [
                'nome' => $nome,
                'estrutura' => $estrutura,
                'titulo_tarefa_principal' => $tituloTarefaPrincipal,
                'estado_inicial_tarefa_principal' => $estadoInicialPai,
                'ativo' => $ativo,
            ];
            if ($camposAnteriores === $camposNovos) {
                return $anterior;
            }

            try {
                $this->repository->atualizarRegra($regraId, $nome, $estrutura, $tituloTarefaPrincipal, $ativo, $estadoInicialPai);
            } catch (PDOException $exception) {
                if ($this->isViolacaoUnicidade($exception)) {
                    throw new InvalidArgumentException('Já existe uma regra com este nome para a categoria.', 0, $exception);
                }
                throw $exception;
            }
            $atual = $this->repository->encontrarRegraPorId($regraId)
                ?? throw new RuntimeException('Regra atualizada não encontrada.');
            $this->registrarAuditoria($atorId, $regraId, 'regra_atualizada', $camposAnteriores, $this->camposRegra($atual));

            return $atual;
        });
    }

    /** @return array<string, mixed> */
    public function desativarRegra(string $regraId, string $atorId, array $effectiveProfiles): array
    {
        $regraId = $this->validarId($regraId, 'EGR', 'regra');
        $atorId = $this->autorizarMutacao($atorId, $effectiveProfiles);

        return $this->emTransacao(function () use ($regraId, $atorId): array {
            $anterior = $this->repository->encontrarRegraPorId($regraId);
            if ($anterior === null) {
                throw new InvalidArgumentException('Regra não encontrada.');
            }
            if ((int) $anterior['ativo'] === 0) {
                return $anterior;
            }
            $this->repository->desativarRegra($regraId);
            $atual = $this->repository->encontrarRegraPorId($regraId)
                ?? throw new RuntimeException('Regra desativada não encontrada.');
            $this->registrarAuditoria($atorId, $regraId, 'regra_desativada', ['ativo' => 1], ['ativo' => 0]);

            return $atual;
        });
    }

    public function excluirRegraInativa(string $regraId, string $atorId, array $effectiveProfiles): void
    {
        $regraId = $this->validarId($regraId, 'EGR', 'regra');
        $atorId = $this->autorizarMutacao($atorId, $effectiveProfiles);
        $this->emTransacao(function () use ($regraId, $atorId): void {
            $regra = $this->repository->encontrarRegraPorId($regraId);
            if ($regra === null) {
                throw new InvalidArgumentException('Regra não encontrada.');
            }
            if ((int) $regra['ativo'] !== 0) {
                throw new InvalidArgumentException('Desative a regra antes de excluí-la.');
            }
            $this->repository->excluirRegraInativa($regraId);
            $this->registrarAuditoria($atorId, $regraId, 'regra_excluida', ['nome' => (string) $regra['nome'], 'ativo' => 0], null);
        });
    }

    /** @return array<string, mixed> */
    public function configurarAlocacaoEtapa(
        string $etapaId,
        ?string $responsavelId,
        string $atorId,
        array $effectiveProfiles
    ): array {
        $etapaId = $this->validarId($etapaId, 'EET', 'etapa');
        $responsavelId = $this->normalizarTitularId($responsavelId);
        $atorId = $this->autorizarMutacao($atorId, $effectiveProfiles);

        return $this->emTransacao(function () use ($etapaId, $responsavelId, $atorId): array {
            $anterior = $this->etapaExecutavel($etapaId);
            $area = (string) ($anterior['area'] ?? 'cartorio');
            if ($responsavelId !== null && !$this->repository->usuarioElegivelComoTitular($responsavelId, $area)) {
                throw new InvalidArgumentException('Titular inválido para a área da etapa.');
            }
            if ((string) ($anterior['responsavel_id'] ?? '') === (string) ($responsavelId ?? '')) {
                return $anterior;
            }
            $this->repository->atualizarTitularEtapa($etapaId, $responsavelId);
            $atual = $this->etapaExecutavel($etapaId);
            $this->registrarAuditoria(
                $atorId,
                $etapaId,
                'etapa_alocacao_configurada',
                ['responsavel_id' => $anterior['responsavel_id'] ?? null],
                ['responsavel_id' => $atual['responsavel_id'] ?? null]
            );

            return $atual;
        });
    }

    /** @return array<string, mixed> */
    public function configurarPrazoEtapa(
        string $etapaId,
        mixed $prazoDias,
        string $atorId,
        array $effectiveProfiles
    ): array {
        $etapaId = $this->validarId($etapaId, 'EET', 'etapa');
        $prazoDias = $this->normalizarPrazoDias($prazoDias);
        $atorId = $this->autorizarMutacao($atorId, $effectiveProfiles);

        return $this->emTransacao(function () use ($etapaId, $prazoDias, $atorId): array {
            $anterior = $this->etapaExecutavel($etapaId);
            if (($anterior['prazo_dias'] === null ? null : (int) $anterior['prazo_dias']) === $prazoDias) {
                return $anterior;
            }
            $this->repository->atualizarPrazoEtapa($etapaId, $prazoDias);
            $atual = $this->etapaExecutavel($etapaId);
            $this->registrarAuditoria(
                $atorId,
                $etapaId,
                'etapa_prazo_configurado',
                ['prazo_dias' => $anterior['prazo_dias'] === null ? null : (int) $anterior['prazo_dias']],
                ['prazo_dias' => $atual['prazo_dias'] === null ? null : (int) $atual['prazo_dias']]
            );

            return $atual;
        });
    }

    public function calcularVencimento(DateTimeInterface $inicio, int $prazoDias): DateTimeImmutable
    {
        if ($prazoDias < 1) {
            throw new InvalidArgumentException('O prazo deve ser um número inteiro positivo de dias corridos.');
        }

        return DateTimeImmutable::createFromInterface($inicio)->modify('+' . $prazoDias . ' days');
    }

    /** @param array<string,mixed> $dados @return array<string,mixed> */
    public function criarEtapa(string $regraId, array $dados, string $atorId, array $effectiveProfiles): array
    {
        $regraId = $this->validarId($regraId, 'EGR', 'regra');
        $atorId = $this->autorizarMutacao($atorId, $effectiveProfiles);
        return $this->emTransacao(function () use ($regraId, $dados, $atorId): array {
            if ($this->repository->encontrarRegraPorId($regraId) === null) throw new InvalidArgumentException('Regra não encontrada.');
            $etapas = $this->repository->listarEtapas($regraId);
            $id = IdGenerator::generateUniquePrefixedId($this->connection, 'gestao_expedicoes_regra_etapas', 'id', 'EET');
            $normalizada = $this->normalizarDadosEtapa($dados);
            $this->validarComponentesEtapa($normalizada);
            $nova = $this->repository->criarEtapa($normalizada + [':id'=>$id, ':regra_id'=>$regraId, ':ordem'=>count($etapas)+1]);
            $this->registrarAuditoria($atorId, $id, 'etapa_criada', null, ['ordem'=>(int)$nova['ordem']]);
            return $nova;
        });
    }

    /** @return list<array<string,mixed>> */
    public function reordenarEtapas(string $regraId, array $ids, string $atorId, array $effectiveProfiles): array
    {
        $regraId=$this->validarId($regraId,'EGR','regra'); $atorId=$this->autorizarMutacao($atorId,$effectiveProfiles);
        return $this->emTransacao(function() use($regraId,$ids,$atorId): array {
            $atuais=$this->repository->listarEtapas($regraId); $esperados=array_column($atuais,'id');
            if (count($ids)!==count($esperados) || array_diff($ids,$esperados)!==[] || count(array_unique($ids))!==count($ids)) throw new InvalidArgumentException('A sequência de etapas é inválida.');
            $this->aplicarOrdemEtapas($ids, $atuais);
            $this->registrarAuditoria($atorId,$regraId,'etapas_reordenadas',null,['etapas'=>$ids]);
            return $this->repository->listarEtapas($regraId);
        });
    }

    /** @return array<string,mixed> */
    public function excluirEtapa(string $etapaId,string $atorId,array $effectiveProfiles): array
    {
        $etapaId=$this->validarId($etapaId,'EET','etapa'); $atorId=$this->autorizarMutacao($atorId,$effectiveProfiles);
        return $this->emTransacao(function() use($etapaId,$atorId): array {
            $etapa=$this->etapaExecutavel($etapaId); $regraId=(string)$etapa['regra_id'];
            if ($this->repository->etapaPossuiTarefasVinculadas($etapaId)) {
                throw new InvalidArgumentException('Esta etapa já gerou tarefas em expedições e não pode ser removida.');
            }
            try {
                $this->repository->excluirEtapa($etapaId);
            } catch (PDOException $exception) {
                if ((int) ($exception->errorInfo[1] ?? 0) === 1451) {
                    throw new InvalidArgumentException('Esta etapa já gerou tarefas em expedições e não pode ser removida.');
                }
                throw $exception;
            }
            $restantes=$this->repository->listarEtapas($regraId);
            $this->aplicarOrdemEtapas(array_column($restantes, 'id'), $restantes);
            $this->registrarAuditoria($atorId,$etapaId,'etapa_excluida',['regra_id'=>$regraId],null);
            return ['id'=>$etapaId,'regra_id'=>$regraId];
        });
    }

    /** @return array<string,mixed> */
    public function validarProntidaoRegra(string $regraId): array
    {
        $regra=$this->consultarRegra($regraId); if($regra===null) throw new InvalidArgumentException('Regra não encontrada.');
        $falhas=[]; foreach($regra['etapas'] as $etapa){$ausentes=[]; foreach(['verbo_id'=>'verbo','tipo_tarefa_id'=>'tipo','destino_id'=>'destino','meio_id'=>'meio'] as $campo=>$nome){ $id=trim((string)($etapa[$campo]??'')); if($nome==='destino' && $id==='') continue; if($id==='' || $this->repository->componenteAtivo($nome,$id)===null)$ausentes[]=$nome;} if($ausentes!==[])$falhas[]=['id'=>$etapa['id'],'ordem'=>(int)$etapa['ordem'],'componentes'=>$ausentes];}
        return ['pronta'=>$falhas===[] && $regra['etapas']!==[],'falhas'=>$falhas];
    }

    /** @return array<string,mixed> */
    public function obterSnapshotConfiguracao(string $regraId): array
    {
        $regra=$this->consultarRegra($regraId); if($regra===null) throw new InvalidArgumentException('Regra não encontrada.');
        return json_decode(json_encode($regra, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @param array<string,mixed> $dados @return array<string,mixed> */
    private function normalizarDadosEtapa(array $dados): array
    {
        $campos=['prazo_dias','alocacao_regra_id','responsavel_id','verbo_id','tipo_tarefa_id','destino_id','meio_id','estado_inicial','prioridade_minima','area']; $out=[];
        foreach($campos as $campo){
            $valor=$dados[$campo]??null;
            if(is_string($valor)){
                $valor=trim($valor);
                $valor=$valor===''?null:$valor;
            }
            $out[':'.$campo]=$valor;
        }
        $out[':estado_inicial']=GestaoExpedicoesEstados::normalizarInicial($out[':estado_inicial']??null);
        $out[':alocacao_regra_id']=null;
        $area=strtolower(trim((string)($out[':area']??'cartorio')));
        $out[':area']=$area==='gabinete'?'gabinete':'cartorio';
        $titular=$this->normalizarTitularId($out[':responsavel_id']??null);
        if($titular!==null && !$this->repository->usuarioElegivelComoTitular($titular,(string)$out[':area'])){
            throw new InvalidArgumentException('Titular inválido para a área da etapa.');
        }
        $out[':responsavel_id']=$titular;
        return $out;
    }

    /** @param array<string,mixed> $dados */
    private function validarComponentesEtapa(array $dados): void
    {
        $rotulos=['verbo'=>'ação','tipo'=>'documento','destino'=>'destino','meio'=>'sistema'];
        $falhas=[]; foreach(['verbo_id'=>'verbo','tipo_tarefa_id'=>'tipo','destino_id'=>'destino','meio_id'=>'meio'] as $campo=>$tipo) {
            $id=trim((string)($dados[':'.$campo]??''));
            if($tipo==='destino' && $id==='') continue;
            if($id==='' || $this->repository->componenteAtivo($tipo,$id)===null)$falhas[]=$rotulos[$tipo]??$tipo;
        }
        if($falhas!==[]) throw new InvalidArgumentException('Componentes ausentes ou inativos: '.implode(', ',$falhas).'.');
    }

    /** @return array<string, mixed> */
    private function etapaExecutavel(string $etapaId): array
    {
        $etapa = $this->repository->encontrarEtapaPorId($etapaId);
        if ($etapa === null) {
            throw new InvalidArgumentException('Etapa executável não encontrada.');
        }
        if (trim((string) ($etapa['regra_id'] ?? '')) === '') {
            throw new InvalidArgumentException('Tarefa agrupadora não recebe configuração independente.');
        }

        return $etapa;
    }

    private function normalizarPrazoDias(mixed $prazoDias): ?int
    {
        if ($prazoDias === null || (is_string($prazoDias) && trim($prazoDias) === '')) {
            return null;
        }
        if (is_int($prazoDias)) {
            $valor = $prazoDias;
        } elseif (is_string($prazoDias) && preg_match('/^[1-9][0-9]*$/', trim($prazoDias)) === 1) {
            $valor = (int) trim($prazoDias);
        } else {
            throw new InvalidArgumentException('O prazo deve ser um número inteiro positivo de dias corridos.');
        }
        if ($valor < 1) {
            throw new InvalidArgumentException('O prazo deve ser um número inteiro positivo de dias corridos.');
        }

        return $valor;
    }

    /** @return array{string, ?string} */
    private function normalizarEstruturaETitulo(string $estrutura, ?string $titulo): array
    {
        $estrutura = strtolower(trim($estrutura));
        if (!in_array($estrutura, ['plana', 'hierarquica'], true)) {
            throw new InvalidArgumentException('Estrutura da regra inválida.');
        }
        $titulo = $titulo === null || trim($titulo) === ''
            ? null
            : $this->normalizarTexto($titulo, self::MAX_TITULO_AGRUPADOR, 'título da tarefa agrupadora');
        if ($estrutura === 'hierarquica' && $titulo === null) {
            throw new InvalidArgumentException('Informe o título da tarefa agrupadora para a estrutura hierárquica.');
        }
        if ($estrutura === 'plana') {
            $titulo = null;
        }

        return [$estrutura, $titulo];
    }

    private function normalizarAtivo(mixed $ativo): int
    {
        if ($ativo === true || $ativo === 1 || $ativo === '1') {
            return 1;
        }
        if ($ativo === false || $ativo === 0 || $ativo === '0') {
            return 0;
        }
        throw new InvalidArgumentException('Estado da regra inválido.');
    }

    private function normalizarTexto(string $valor, int $limite, string $campo): string
    {
        $valor = preg_replace('/\s+/u', ' ', trim($valor)) ?? '';
        if ($valor === '' || preg_match('//u', $valor) !== 1) {
            throw new InvalidArgumentException('Informe ' . $campo . '.');
        }
        if (mb_strlen($valor, 'UTF-8') > $limite) {
            throw new InvalidArgumentException(ucfirst($campo) . ' deve ter no máximo ' . $limite . ' caracteres.');
        }

        return $valor;
    }

    private function normalizarTitularId(mixed $valor): ?string
    {
        if ($valor === null || (is_string($valor) && trim($valor) === '')) {
            return null;
        }
        $id = trim((string) $valor);
        if (preg_match('/^[A-Za-z0-9_-]{1,80}$/', $id) !== 1) {
            throw new InvalidArgumentException('Identificador de titular inválido.');
        }

        return $id;
    }

    private function validarId(string $id, string $prefixo, string $entidade): string
    {
        $id = trim($id);
        if (preg_match('/^' . preg_quote($prefixo, '/') . '-[A-Z0-9]{26}$/', $id) !== 1) {
            throw new InvalidArgumentException('Identificador de ' . $entidade . ' inválido.');
        }

        return $id;
    }

    private function autorizarMutacao(string $atorId, array $effectiveProfiles): string
    {
        $atorId = trim($atorId);
        if ($atorId === '') {
            throw new InvalidArgumentException('Usuário autenticado necessário para alterar regras.');
        }
        if (!ProfileNormalizer::isElevated(ProfileNormalizer::normalize($effectiveProfiles))) {
            throw new GestaoExpedicoesRegrasForbidden('Acesso negado: somente ADMIN ou CHEFIA pode alterar regras.');
        }

        return $atorId;
    }

    /** @return array<string, scalar|null> */
    private function camposRegra(array $regra): array
    {
        return [
            'nome' => (string) $regra['nome'],
            'estrutura' => (string) $regra['estrutura'],
            'titulo_tarefa_principal' => $regra['titulo_tarefa_principal'] === null ? null : (string) $regra['titulo_tarefa_principal'],
            'estado_inicial_tarefa_principal' => GestaoExpedicoesEstados::normalizarInicialPai($regra['estado_inicial_tarefa_principal'] ?? null),
            'ativo' => (int) $regra['ativo'],
        ];
    }

    /** @param array<string, scalar|null>|null $camposAnteriores @param array<string, scalar|null>|null $camposNovos */
    private function registrarAuditoria(
        string $atorId,
        string $entidadeId,
        string $evento,
        ?array $camposAnteriores,
        ?array $camposNovos
    ): void {
        GestaoExpedicoesHistoricoSchema::garantir($this->connection);
        $this->repository->registrarHistorico(
            IdGenerator::generateUniquePrefixedId($this->connection, 'gestao_expedicoes_historico', 'id', 'GEH'),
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

    /**
     * Reatribui 1..n sem valores negativos: `ordem` é INT UNSIGNED no MariaDB.
     *
     * @param list<string> $idsEmOrdem
     * @param list<array<string,mixed>> $etapasAtuais
     */
    private function aplicarOrdemEtapas(array $idsEmOrdem, array $etapasAtuais): void
    {
        if ($idsEmOrdem === []) {
            return;
        }
        $max = count($idsEmOrdem);
        foreach ($etapasAtuais as $item) {
            $max = max($max, (int) ($item['ordem'] ?? 0));
        }
        $base = $max + 1;
        foreach ($idsEmOrdem as $i => $id) {
            $this->repository->definirOrdemEtapa((string) $id, $base + $i);
        }
        foreach ($idsEmOrdem as $i => $id) {
            $this->repository->definirOrdemEtapa((string) $id, $i + 1);
        }
    }

    private function emTransacao(callable $operation): mixed
    {
        GestaoExpedicoesHistoricoSchema::garantir($this->connection);
        $ownsTransaction = !$this->connection->inTransaction();
        $savepoint = $ownsTransaction ? null : 'gestao_expedicoes_regras_' . bin2hex(random_bytes(8));
        if ($ownsTransaction) {
            if (!$this->connection->beginTransaction()) {
                throw new RuntimeException('Não foi possível iniciar a transação da regra.');
            }
        } else {
            $this->connection->exec('SAVEPOINT ' . $savepoint);
        }

        try {
            $result = $operation();
            if ($ownsTransaction) {
                if (!$this->connection->commit()) {
                    throw new RuntimeException('Não foi possível confirmar a transação da regra.');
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
