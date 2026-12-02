<?php
declare(strict_types=1);
require_once __DIR__ . '/../helpers/IdGenerator.php';
require_once __DIR__ . '/../helpers/GestaoExpedicoesHistoricoSchema.php';
require_once __DIR__ . '/../helpers/GestaoExpedicoesEstados.php';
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
        $tarefas = [];
        if (($regra['estrutura'] ?? 'plana') === 'hierarquica') {
            $tarefas[] = [
                'natureza' => 'agrupadora',
                'titulo' => (string) ($regra['titulo_tarefa_principal'] ?? $regra['nome']),
                'prazo_dias' => null,
                'vencimento_em' => null,
                'estado_inicial' => 'pendente',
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
            $this->repository->criarExpedicao([':id'=>$id,':processo_id'=>$processoId,':categoria_id'=>$categoriaId,':regra_id'=>$regraId,':situacao'=>'em_andamento',':prioridade'=>$prioridade,':criado_por'=>$atorId]);
            $tarefaPaiId=null;
            if (($regra['estrutura'] ?? 'plana') === 'hierarquica') {
                $tarefaPaiId=IdGenerator::generateUniquePrefixedId($this->connection,'gestao_expedicoes_tarefas','id','GET');
                $this->repository->criarTarefa([
                    ':id'=>$tarefaPaiId,':expedicao_id'=>$id,':regra_id'=>$regraId,':etapa_id'=>null,':tarefa_pai_id'=>null,':ordem'=>0,':natureza'=>'agrupadora',
                    ':titulo'=>(string)($regra['titulo_tarefa_principal'] ?? $regra['nome']),':verbo_id'=>null,':tipo_tarefa_id'=>null,':destino_id'=>null,':meio_id'=>null,':area'=>null,':prazo_dias'=>null,':prioridade_minima'=>null,':prioridade'=>$prioridade,':alocacao_regra_id'=>null,':responsavel_id'=>null,':status'=>'pendente',':concluida_em'=>null,':concluida_por'=>null
                ]);
            }
            $aguardaEtapaAnterior=false;
            foreach ($this->repository->etapas($regraId) as $index=>$etapa) {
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
                    ':verbo_id'=>$etapa['verbo_id'], ':tipo_tarefa_id'=>$etapa['tipo_tarefa_id'], ':destino_id'=>$destinoId===''?null:$destinoId, ':meio_id'=>$etapa['meio_id'], ':area'=>$etapa['area'], ':prazo_dias'=>$etapa['prazo_dias'], ':prioridade_minima'=>$etapa['prioridade_minima'], ':prioridade'=>$prioridade, ':alocacao_regra_id'=>null, ':responsavel_id'=>trim((string)($etapa['responsavel_id']??''))===''?null:trim((string)$etapa['responsavel_id']),
                    ':status'=>GestaoExpedicoesEstados::statusMaterializado($estadoInicial,$aguardaEtapaAnterior), ':concluida_em'=>$concluida?date('Y-m-d H:i:s'):null, ':concluida_por'=>$concluida?$atorId:null
                ]);
                $aguardaEtapaAnterior=!$concluida;
            }
            if ($this->repository->tarefasAbertas($id) === 0) {
                $this->repository->concluirExpedicao($id);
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
            $this->repository->concluirTarefa($tarefaId,$atorId);
            $proxima=$this->repository->proximaTarefa((string)$tarefa['expedicao_id'],(int)$tarefa['ordem']);
            if($proxima!==null)$this->repository->liberarTarefa((string)$proxima['id'],$this->vencimento($proxima['prazo_dias']===null?null:(int)$proxima['prazo_dias'],$agora),GestaoExpedicoesEstados::statusLiberacao((string)($proxima['estado_inicial']??'pendente')));
            if ($this->repository->tarefasAbertas((string)$tarefa['expedicao_id']) === 0) {
                $this->repository->concluirExpedicao((string)$tarefa['expedicao_id']);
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
    public function cancelarTarefa(string $tarefaId,string $atorId,?DateTimeInterface $agora=null): void
    {
        $tarefa=$this->repository->tarefa($tarefaId) ?? throw new InvalidArgumentException('Tarefa não encontrada.');
        if (in_array($tarefa['status'],['cancelada','concluida'],true)) return;
        GestaoExpedicoesHistoricoSchema::garantir($this->connection);
        $ownsTransaction = !$this->connection->inTransaction();
        if ($ownsTransaction && !$this->connection->beginTransaction()) {
            throw new RuntimeException('Não foi possível iniciar a transação da tarefa.');
        }
        try {$this->repository->cancelarTarefa($tarefaId,$atorId);$this->repository->registrarCancelamento((string)$tarefa['expedicao_id'],$atorId,$tarefaId);$proxima=$this->repository->proximaTarefa((string)$tarefa['expedicao_id'],(int)$tarefa['ordem']);if($proxima!==null)$this->repository->liberarTarefa((string)$proxima['id'],$this->vencimento($proxima['prazo_dias']===null?null:(int)$proxima['prazo_dias'],$agora),GestaoExpedicoesEstados::statusLiberacao((string)($proxima['estado_inicial']??'pendente')));if($this->repository->tarefasAbertas((string)$tarefa['expedicao_id'])===0)$this->repository->concluirExpedicao((string)$tarefa['expedicao_id']);if($ownsTransaction && !$this->connection->commit()){throw new RuntimeException('Não foi possível confirmar a transação da tarefa.');}} catch(Throwable $e){if($ownsTransaction && $this->connection->inTransaction()){$this->connection->rollBack();}throw $e;}
    }
    private function vencimento(?int $prazo,?DateTimeInterface $agora): ?string
    {
        if($prazo===null)return null;
        $inicio=DateTimeImmutable::createFromInterface($agora ?? new DateTimeImmutable('now'))->setTimezone(new DateTimeZone('America/Bahia'));
        return $inicio->modify('+'.$prazo.' days')->setTime(23,59)->format('Y-m-d H:i:s');
    }
}
