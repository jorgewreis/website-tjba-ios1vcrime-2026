<?php
declare(strict_types=1);
require_once __DIR__ . '/../helpers/IdGenerator.php';
require_once __DIR__ . '/../helpers/GestaoExpedicoesHistoricoSchema.php';
require_once __DIR__ . '/../helpers/GestaoExpedicoesEstados.php';
require_once __DIR__ . '/../helpers/GestaoExpedicoesTitularCascata.php';
require_once __DIR__ . '/../repositories/GestaoExpedicoesRepository.php';
require_once __DIR__ . '/GestaoExpedicoesTituloTarefa.php';

final class GestaoExpedicoesService
{
    private GestaoExpedicoesRepository $repository;
    public function __construct(private PDO $connection) {$this->repository=new GestaoExpedicoesRepository($connection);}

    /**
     * Prévia das tarefas e vencimentos estimados no cadastro, sem persistir.
     *
     * @return array{regra:array<string,mixed>,tarefas:list<array<string,mixed>>}
     */
    public function prever(string $categoriaId, string $regraId, ?DateTimeInterface $agora = null): array
    {
        foreach ([$categoriaId => 'ECA', $regraId => 'EGR'] as $id => $prefixo) {
            if (!preg_match('/^' . preg_quote($prefixo, '/') . '-[A-Z0-9]{26}$/', $id)) {
                throw new InvalidArgumentException('Referência inválida.');
            }
        }
        $regra = $this->repository->regraAtiva($regraId, $categoriaId);
        if ($regra === null) {
            throw new InvalidArgumentException('Regra ativa não encontrada para a categoria.');
        }
        $etapas = $this->repository->etapas($regraId);
        if ($etapas === []) {
            throw new InvalidArgumentException('Regra sem etapas configuradas.');
        }
        if (!$this->repository->componentesAtivos($regraId)) {
            throw new InvalidArgumentException('Regra possui componentes ausentes ou inativos.');
        }
        $inicio = DateTimeImmutable::createFromInterface($agora ?? new DateTimeImmutable('now'))
            ->setTimezone(new DateTimeZone('America/Bahia'));
        $estadoInicialPai = GestaoExpedicoesEstados::normalizarInicialPai($regra['estado_inicial_tarefa_principal'] ?? null);
        $regra['estado_inicial_tarefa_principal'] = $estadoInicialPai;
        $estadoPaiEfetivo = GestaoExpedicoesEstados::estadoInicialPaiEfetivo($estadoInicialPai, $etapas);
        $tarefas = [];
        if (($regra['estrutura'] ?? 'plana') === 'hierarquica') {
            $tarefas[] = [
                'natureza' => 'agrupadora',
                'titulo' => (string) ($regra['titulo_tarefa_principal'] ?? $regra['nome']),
                'prazo_dias' => null,
                'vencimento_em' => null,
                'estado_inicial' => $estadoPaiEfetivo,
            ];
        }
        $cursor = $inicio;
        foreach ($etapas as $index => $etapa) {
            $verbo = $this->repository->nomeComponente('gestao_expedicoes_verbos', $etapa['verbo_id']) ?? (string) $etapa['verbo_id'];
            $tipo = $this->repository->nomeComponente('gestao_expedicoes_tipos_tarefa', $etapa['tipo_tarefa_id']) ?? (string) $etapa['tipo_tarefa_id'];
            $destino = $this->repository->nomeComponente('gestao_expedicoes_destinos', $etapa['destino_id'] ?? null) ?? '';
            $meio = $this->repository->nomeComponente('gestao_expedicoes_meios', $etapa['meio_id']) ?? (string) $etapa['meio_id'];
            $prazo = $etapa['prazo_dias'] === null || $etapa['prazo_dias'] === '' ? null : (int) $etapa['prazo_dias'];
            $vencimento = $this->vencimento($prazo, $cursor);
            $tarefas[] = [
                'natureza' => 'executavel',
                'ordem' => $index + 1,
                'titulo' => GestaoExpedicoesTituloTarefa::compor(['verbo' => $verbo, 'tipo' => $tipo, 'destino' => $destino, 'meio' => $meio]),
                'prazo_dias' => $prazo,
                'vencimento_em' => $vencimento,
                'estado_inicial' => GestaoExpedicoesEstados::normalizarInicial($etapa['estado_inicial'] ?? 'pendente'),
                'area' => (string) ($etapa['area'] ?? 'cartorio'),
            ];
            if ($vencimento !== null) {
                $cursor = new DateTimeImmutable($vencimento, new DateTimeZone('America/Bahia'));
            }
        }
        if (($regra['estrutura'] ?? 'plana') === 'hierarquica' && $tarefas !== []) {
            $executaveisPrevisao = [];
            foreach ($tarefas as $item) {
                if (($item['natureza'] ?? '') !== 'executavel') {
                    continue;
                }
                $inicial = (string) ($item['estado_inicial'] ?? 'pendente');
                $executaveisPrevisao[] = [
                    'status' => $inicial === 'concluida' ? 'concluida' : 'pendente',
                    'vencimento_em' => $item['vencimento_em'] ?? null,
                ];
            }
            $tarefas[0]['vencimento_em'] = GestaoExpedicoesEstados::derivarVencimentoAgrupadora($executaveisPrevisao);
        }

        return ['regra' => $regra, 'tarefas' => $tarefas];
    }

    /** @return array<string,mixed> */
    public function criar(string $processoId,string $categoriaId,string $regraId,string $prioridade,string $atorId): array
    {
        foreach ([$processoId=>'PRC',$categoriaId=>'ECA',$regraId=>'EGR'] as $id=>$prefixo) if (!preg_match('/^'.preg_quote($prefixo,'/').'-[A-Z0-9]{26}$/',$id)) throw new InvalidArgumentException('Referência inválida.');
        if (!$this->repository->processoExiste($processoId)) throw new InvalidArgumentException('Processo não encontrado.');
        $regra=$this->repository->regraAtiva($regraId,$categoriaId); if($regra===null) throw new InvalidArgumentException('Regra ativa não encontrada para a categoria.');
        if($this->repository->etapas($regraId)===[]) throw new InvalidArgumentException('Regra sem etapas configuradas.');
        if(!$this->repository->componentesAtivos($regraId)) throw new InvalidArgumentException('Regra possui componentes ausentes ou inativos.');
        $id=IdGenerator::generateUniquePrefixedId($this->connection,'gestao_expedicoes','id','GEX');
        $ownsTransaction = !$this->connection->inTransaction();
        if ($ownsTransaction && !$this->connection->beginTransaction()) {
            throw new RuntimeException('Não foi possível iniciar a transação da expedição.');
        }
        try {
            $etapasRegra = $this->repository->etapas($regraId);
            $estadoInicialPai = GestaoExpedicoesEstados::estadoInicialPaiEfetivo(
                GestaoExpedicoesEstados::normalizarInicialPai($regra['estado_inicial_tarefa_principal'] ?? null),
                $etapasRegra
            );
            $paiConcluida = $estadoInicialPai === 'concluida';
            $this->repository->criarExpedicao([
                ':id' => $id,
                ':processo_id' => $processoId,
                ':categoria_id' => $categoriaId,
                ':regra_id' => $regraId,
                ':situacao' => $estadoInicialPai,
                ':prioridade' => $prioridade,
                ':criado_por' => $atorId,
                ':concluida_em' => $paiConcluida ? date('Y-m-d H:i:s') : null,
            ]);
            $titularesEfetivos = GestaoExpedicoesTitularCascata::resolverPorOrdem($etapasRegra);
            $titularAgrupadora = null;
            foreach ($titularesEfetivos as $titularEtapa) {
                if (is_string($titularEtapa) && $titularEtapa !== '') {
                    $titularAgrupadora = $titularEtapa;
                    break;
                }
            }
            $tarefaPaiId=null;
            if (($regra['estrutura'] ?? 'plana') === 'hierarquica') {
                $tarefaPaiId=IdGenerator::generateUniquePrefixedId($this->connection,'gestao_expedicoes_tarefas','id','GET');
                $this->repository->criarTarefa([
                    ':id'=>$tarefaPaiId,':expedicao_id'=>$id,':regra_id'=>$regraId,':etapa_id'=>null,':tarefa_pai_id'=>null,':ordem'=>0,':natureza'=>'agrupadora',
                    ':titulo'=>(string)($regra['titulo_tarefa_principal'] ?? $regra['nome']),':verbo_id'=>null,':tipo_tarefa_id'=>null,':destino_id'=>null,':meio_id'=>null,':area'=>null,':prazo_dias'=>null,':prioridade_minima'=>null,':prioridade'=>$prioridade,':alocacao_regra_id'=>null,':responsavel_id'=>$titularAgrupadora,':status'=>$estadoInicialPai,':concluida_em'=>$paiConcluida?date('Y-m-d H:i:s'):null,':concluida_por'=>$paiConcluida?$atorId:null
                ]);
            }
            $aguardaEtapaAnterior=false;
            foreach ($etapasRegra as $index=>$etapa) {
                $estadoInicial=GestaoExpedicoesEstados::normalizarInicial($etapa['estado_inicial'] ?? 'pendente');
                $concluida=$estadoInicial==='concluida';
                $verbo=$this->repository->nomeComponente('gestao_expedicoes_verbos',$etapa['verbo_id']) ?? (string)$etapa['verbo_id'];
                $tipo=$this->repository->nomeComponente('gestao_expedicoes_tipos_tarefa',$etapa['tipo_tarefa_id']) ?? (string)$etapa['tipo_tarefa_id'];
                $destino=$this->repository->nomeComponente('gestao_expedicoes_destinos',$etapa['destino_id'] ?? null) ?? '';
                $meio=$this->repository->nomeComponente('gestao_expedicoes_meios',$etapa['meio_id']) ?? (string)$etapa['meio_id'];
                $destinoId=trim((string)($etapa['destino_id'] ?? ''));
                $this->repository->criarTarefa([
                    ':id'=>IdGenerator::generateUniquePrefixedId($this->connection,'gestao_expedicoes_tarefas','id','GET'), ':expedicao_id'=>$id, ':regra_id'=>$regraId, ':etapa_id'=>$etapa['id'], ':tarefa_pai_id'=>$tarefaPaiId, ':ordem'=>$index+1, ':natureza'=>'executavel',
                    ':titulo'=>GestaoExpedicoesTituloTarefa::compor(['verbo'=>$verbo,'tipo'=>$tipo,'destino'=>$destino,'meio'=>$meio]),
                    ':verbo_id'=>$etapa['verbo_id'], ':tipo_tarefa_id'=>$etapa['tipo_tarefa_id'], ':destino_id'=>$destinoId===''?null:$destinoId, ':meio_id'=>$etapa['meio_id'], ':area'=>$etapa['area'], ':prazo_dias'=>$etapa['prazo_dias'], ':prioridade_minima'=>$etapa['prioridade_minima'], ':prioridade'=>$prioridade, ':alocacao_regra_id'=>null, ':responsavel_id'=>$titularesEfetivos[$index] ?? null,
                    ':status'=>GestaoExpedicoesEstados::statusMaterializado($estadoInicial,$aguardaEtapaAnterior), ':concluida_em'=>$concluida?date('Y-m-d H:i:s'):null, ':concluida_por'=>$concluida?$atorId:null
                ]);
                $aguardaEtapaAnterior=!$concluida;
            }
            if ($this->repository->tarefasAbertas($id) === 0) {
                $this->preservarTitularAgrupadora($id);
                $this->repository->concluirExpedicao($id);
            } else {
                $this->sincronizarAgrupadoraExpedicao($id);
            }
            $criada = $this->repository->expedicao($id) ?? throw new RuntimeException('Expedição criada não encontrada.');
            if ($ownsTransaction && !$this->connection->commit()) {
                throw new RuntimeException('Não foi possível confirmar a transação da expedição.');
            }
            return $criada;
        } catch(Throwable $e){
            if ($ownsTransaction && $this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $e;
        }
    }

    public function concluirTarefa(string $tarefaId,string $atorId,?DateTimeInterface $agora=null): void
    {
        $tarefa=$this->repository->tarefa($tarefaId) ?? throw new InvalidArgumentException('Tarefa não encontrada.');
        if (!in_array($tarefa['status'],GestaoExpedicoesEstados::CONCLUIVEIS,true)) {
            if ($tarefa['status']==='concluida') return;
            throw new InvalidArgumentException('A tarefa não está elegível para conclusão.');
        }
        $ownsTransaction = !$this->connection->inTransaction();
        if ($ownsTransaction && !$this->connection->beginTransaction()) {
            throw new RuntimeException('Não foi possível iniciar a transação da tarefa.');
        }
        try {
            $this->assumirSeNecessario($tarefa, $atorId, 'tarefa_concluida');
            $this->repository->concluirTarefa($tarefaId,$atorId);
            GestaoExpedicoesHistoricoSchema::garantir($this->connection);
            $this->repository->registrarEvento($atorId,'tarefa',$tarefaId,'tarefa_concluida',['status'=>(string)$tarefa['status']],['status'=>'concluida'],(string)$tarefa['status'],'concluida');
            $proxima=$this->repository->proximaTarefa((string)$tarefa['expedicao_id'],(int)$tarefa['ordem']);
            if($proxima!==null)$this->repository->liberarTarefa((string)$proxima['id'],$this->vencimento($proxima['prazo_dias']===null?null:(int)$proxima['prazo_dias'],$agora),GestaoExpedicoesEstados::statusLiberacao((string)($proxima['estado_inicial']??'pendente')));
            if ($this->repository->tarefasAbertas((string)$tarefa['expedicao_id']) === 0) {
                $this->preservarTitularAgrupadora((string) $tarefa['expedicao_id']);
                $this->repository->concluirExpedicao((string)$tarefa['expedicao_id']);
            } else {
                $this->sincronizarAgrupadoraExpedicao((string) $tarefa['expedicao_id']);
            }
            if ($ownsTransaction && !$this->connection->commit()) {
                throw new RuntimeException('Não foi possível confirmar a transação da tarefa.');
            }
        } catch(Throwable $e){
            if ($ownsTransaction && $this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $e;
        }
    }
    public function iniciarTarefa(string $tarefaId, string $atorId): void
    {
        $tarefa = $this->repository->tarefa($tarefaId) ?? throw new InvalidArgumentException('Tarefa não encontrada.');
        if ((string) ($tarefa['natureza'] ?? '') !== 'executavel') {
            throw new InvalidArgumentException('Somente tarefas executáveis podem ser iniciadas.');
        }
        $status = (string) $tarefa['status'];
        if ($status === 'em_andamento') {
            return;
        }
        if (!in_array($status, ['pendente', 'planejada', 'a_fazer'], true)) {
            throw new InvalidArgumentException('A tarefa não está elegível para início.');
        }
        $ownsTransaction = !$this->connection->inTransaction();
        if ($ownsTransaction && !$this->connection->beginTransaction()) {
            throw new RuntimeException('Não foi possível iniciar a transação da tarefa.');
        }
        try {
            GestaoExpedicoesHistoricoSchema::garantir($this->connection);
            $this->assumirSeNecessario($tarefa, $atorId, 'tarefa_iniciada');
            $this->repository->iniciarTarefa($tarefaId, $atorId);
            $this->repository->registrarEvento($atorId, 'tarefa', $tarefaId, 'tarefa_iniciada', ['status' => $status], ['status' => 'em_andamento'], $status, 'em_andamento');
            $this->sincronizarAgrupadoraExpedicao((string) $tarefa['expedicao_id']);
            if ($ownsTransaction && !$this->connection->commit()) {
                throw new RuntimeException('Não foi possível confirmar a transação da tarefa.');
            }
        } catch (Throwable $e) {
            if ($ownsTransaction && $this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $e;
        }
    }
    /**
     * Executa ação HTTP mantendo autorização por setor e mutação sob a mesma transação.
     */
    public function executarTarefaParaUsuario(string $tarefaId, string $acao, string $atorId): void
    {
        if (!in_array($acao, ['iniciar', 'concluir'], true)) {
            throw new InvalidArgumentException('Ação de tarefa inválida.');
        }
        if ($this->connection->inTransaction()) {
            throw new LogicException('A ação de tarefa requer uma transação própria.');
        }
        $this->connection->beginTransaction();
        try {
            $tarefa = $this->repository->tarefa($tarefaId) ?? throw new InvalidArgumentException('Tarefa não encontrada.');
            $expedicao = $this->repository->expedicao((string) $tarefa['expedicao_id']) ?? throw new InvalidArgumentException('Expedição não encontrada.');
            if (!ProcessoSetorAuthorization::canAccessProcess($this->connection, $atorId, (string) $expedicao['processo_id'], true)) {
                throw new InvalidArgumentException('Expedição indisponível para esta ação.');
            }
            if ($acao === 'iniciar') {
                $this->iniciarTarefa($tarefaId, $atorId);
            } else {
                $this->concluirTarefa($tarefaId, $atorId);
            }
            $this->connection->commit();
        } catch (Throwable $exception) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }
    }

    public function cancelarExpedicao(string $expedicaoId, string $atorId): void
    {
        $expedicao = $this->repository->expedicao($expedicaoId) ?? throw new InvalidArgumentException('Expedição não encontrada.');
        $situacaoAtual = (string) $expedicao['situacao'];
        if ($situacaoAtual === 'cancelada') {
            return;
        }
        if (!GestaoExpedicoesEstados::isSituacaoAberta($situacaoAtual)) {
            throw new InvalidArgumentException('Somente expedição em aberto pode ser cancelada.');
        }
        GestaoExpedicoesHistoricoSchema::garantir($this->connection);
        $ownsTransaction = !$this->connection->inTransaction();
        if ($ownsTransaction && !$this->connection->beginTransaction()) {
            throw new RuntimeException('Não foi possível iniciar a transação da expedição.');
        }
        try {
            $this->repository->cancelarTarefasAbertas($expedicaoId, $atorId);
            $this->repository->cancelarExpedicao($expedicaoId);
            $this->repository->registrarEvento($atorId, 'expedicao', $expedicaoId, 'expedicao_cancelada', ['situacao' => $situacaoAtual], ['situacao' => 'cancelada'], $situacaoAtual, 'cancelada');
            if ($ownsTransaction && !$this->connection->commit()) {
                throw new RuntimeException('Não foi possível confirmar a transação da expedição.');
            }
        } catch (Throwable $e) {
            if ($ownsTransaction && $this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $e;
        }
    }

    /** @return array<string,mixed> */
    public function detalhar(string $expedicaoId): array
    {
        $expedicao = $this->repository->expedicao($expedicaoId);
        if ($expedicao === null) {
            throw new InvalidArgumentException('Expedição não encontrada.');
        }
        $processo = $this->repository->processoPorId((string) $expedicao['processo_id']) ?? [
            'id' => (string) $expedicao['processo_id'],
            'numero_processo' => '',
            'classe_nome' => '',
        ];
        $tarefas = $this->repository->listarTarefas($expedicaoId);
        $historico = [];
        try {
            GestaoExpedicoesHistoricoSchema::garantir($this->connection);
            $historico = $this->repository->listarHistoricoExpedicao($expedicaoId);
        } catch (Throwable) {
            $historico = [];
        }

        return [
            'expedicao' => $expedicao,
            'processo' => $processo,
            'tarefas' => $tarefas,
            'historico' => $historico,
        ];
    }

    /** @param array<string,mixed> $tarefa */
    private function assumirSeNecessario(array $tarefa, string $atorId, string $evento): void
    {
        $atual = trim((string) ($tarefa['responsavel_id'] ?? ''));
        if ($atual === $atorId) {
            return;
        }
        $this->repository->atribuirResponsavel((string) $tarefa['id'], $atorId);
        GestaoExpedicoesHistoricoSchema::garantir($this->connection);
        $this->repository->registrarEvento(
            $atorId,
            'tarefa',
            (string) $tarefa['id'],
            $atual === '' ? 'tarefa_alocada' : 'tarefa_assumida',
            ['responsavel_id' => $atual === '' ? null : $atual],
            ['responsavel_id' => $atorId, 'origem' => $evento]
        );
    }

    public function cancelarTarefa(string $tarefaId,string $atorId,?DateTimeInterface $agora=null): void
    {
        $tarefa=$this->repository->tarefa($tarefaId) ?? throw new InvalidArgumentException('Tarefa não encontrada.');
        if ((string) ($tarefa['natureza'] ?? '') !== 'executavel') {
            throw new InvalidArgumentException('Somente tarefas executáveis podem ser canceladas.');
        }
        if (in_array($tarefa['status'],['cancelada','concluida'],true)) return;
        GestaoExpedicoesHistoricoSchema::garantir($this->connection);
        $ownsTransaction = !$this->connection->inTransaction();
        if ($ownsTransaction && !$this->connection->beginTransaction()) {
            throw new RuntimeException('Não foi possível iniciar a transação da tarefa.');
        }
        try {
            $this->repository->cancelarTarefa($tarefaId, $atorId);
            $this->repository->registrarCancelamento((string) $tarefa['expedicao_id'], $atorId, $tarefaId);
            $proxima = $this->repository->proximaTarefa((string) $tarefa['expedicao_id'], (int) $tarefa['ordem']);
            if ($proxima !== null) {
                $this->repository->liberarTarefa(
                    (string) $proxima['id'],
                    $this->vencimento($proxima['prazo_dias'] === null ? null : (int) $proxima['prazo_dias'], $agora),
                    GestaoExpedicoesEstados::statusLiberacao((string) ($proxima['estado_inicial'] ?? 'pendente'))
                );
            }
            $expedicaoId = (string) $tarefa['expedicao_id'];
            if ($this->repository->tarefasAbertas($expedicaoId) === 0) {
                if ($this->repository->executaveisConcluidas($expedicaoId) > 0) {
                    $this->preservarTitularAgrupadora($expedicaoId);
                    $this->repository->concluirExpedicao($expedicaoId);
                } else {
                    $this->repository->cancelarTarefasAbertas($expedicaoId, $atorId);
                    $this->repository->cancelarExpedicao($expedicaoId);
                }
            } else {
                $this->sincronizarAgrupadoraExpedicao($expedicaoId);
            }
            if ($ownsTransaction && !$this->connection->commit()) {
                throw new RuntimeException('Não foi possível confirmar a transação da tarefa.');
            }
        } catch (Throwable $e) {
            if ($ownsTransaction && $this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $e;
        }
    }
    private function sincronizarAgrupadoraExpedicao(string $expedicaoId): void
    {
        $executaveis = $this->repository->listarTarefasExecutaveis($expedicaoId);
        $agrupadora = $this->repository->tarefaAgrupadoraPorExpedicao($expedicaoId);
        if ($agrupadora !== null) {
            $statusAtual = (string) ($agrupadora['status'] ?? 'a_fazer');
        } else {
            $expedicao = $this->repository->expedicao($expedicaoId);
            $statusAtual = (string) ($expedicao['situacao'] ?? 'a_fazer');
        }
        $status = GestaoExpedicoesEstados::derivarStatusAgrupadora($executaveis, $statusAtual);
        $vencimento = GestaoExpedicoesEstados::derivarVencimentoAgrupadora($executaveis);
        $responsavel = GestaoExpedicoesEstados::derivarResponsavelAgrupadora($executaveis);
        if ($agrupadora !== null) {
            $this->repository->atualizarAgrupadoraDerivada((string) $agrupadora['id'], $status, $vencimento, $responsavel);
        }
        if ($status === 'cancelada') {
            $this->repository->cancelarExpedicao($expedicaoId);
        } elseif ($status !== 'concluida' && GestaoExpedicoesEstados::isSituacaoAberta($status)) {
            $this->repository->atualizarSituacaoExpedicaoAberta($expedicaoId, $status);
        }
    }

    private function preservarTitularAgrupadora(string $expedicaoId): void
    {
        $agrupadora = $this->repository->tarefaAgrupadoraPorExpedicao($expedicaoId);
        if ($agrupadora === null) {
            return;
        }
        $responsavel = GestaoExpedicoesEstados::derivarResponsavelAgrupadora(
            $this->repository->listarTarefasExecutaveis($expedicaoId)
        );
        if ($responsavel === null) {
            return;
        }
        $this->repository->definirResponsavelAgrupadora((string) $agrupadora['id'], $responsavel);
    }
    private function vencimento(?int $prazo,?DateTimeInterface $agora): ?string
    {
        if($prazo===null)return null;
        $inicio=DateTimeImmutable::createFromInterface($agora ?? new DateTimeImmutable('now'))->setTimezone(new DateTimeZone('America/Bahia'));
        return $inicio->modify('+'.$prazo.' days')->setTime(23,59)->format('Y-m-d H:i:s');
    }
}
