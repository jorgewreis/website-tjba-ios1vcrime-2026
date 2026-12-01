<?php
declare(strict_types=1);

final class GestaoExpedicoesRepository
{
    public function __construct(private PDO $connection) {}

    public function processoExiste(string $id): bool
    {
        $s=$this->connection->prepare('SELECT 1 FROM processos WHERE id=:id LIMIT 1'); $s->execute([':id'=>$id]); return $s->fetchColumn()!==false;
    }
    /** @return array<string,mixed>|null */
    public function regraAtiva(string $id,string $categoriaId): ?array
    {
        $s=$this->connection->prepare('SELECT * FROM gestao_expedicoes_regras_tarefas WHERE id=:id AND categoria_id=:categoria AND ativo=1 LIMIT 1');
        $s->execute([':id'=>$id,':categoria'=>$categoriaId]); $r=$s->fetch(PDO::FETCH_ASSOC); return $r===false?null:$r;
    }
    /** @return list<array<string,mixed>> */
    public function etapas(string $regraId): array
    {
        $s=$this->connection->prepare('SELECT * FROM gestao_expedicoes_regra_etapas WHERE regra_id=:id ORDER BY ordem,id'); $s->execute([':id'=>$regraId]); return $s->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
    public function nomeComponente(string $tabela, ?string $id): ?string
    {
        if ($id === null || $id === '') return null;
        $permitidas=['gestao_expedicoes_verbos','gestao_expedicoes_tipos_tarefa','gestao_expedicoes_destinos','gestao_expedicoes_meios'];
        if (!in_array($tabela,$permitidas,true)) throw new InvalidArgumentException('Catálogo inválido.');
        $s=$this->connection->prepare('SELECT nome FROM `'.$tabela.'` WHERE id=:id LIMIT 1');
        $s->execute([':id'=>$id]); $nome=$s->fetchColumn();
        return $nome===false?null:(string)$nome;
    }
    public function componentesAtivos(string $regraId): bool
    {
        $sql="SELECT COUNT(*) FROM gestao_expedicoes_regra_etapas e
            LEFT JOIN gestao_expedicoes_verbos v ON v.id=e.verbo_id AND v.ativo=1
            LEFT JOIN gestao_expedicoes_tipos_tarefa t ON t.id=e.tipo_tarefa_id AND t.ativo=1
            LEFT JOIN gestao_expedicoes_destinos d ON d.id=e.destino_id AND d.ativo=1
            LEFT JOIN gestao_expedicoes_meios m ON m.id=e.meio_id AND m.ativo=1
            WHERE e.regra_id=:id AND (v.id IS NULL OR t.id IS NULL OR d.id IS NULL OR m.id IS NULL)";
        $s=$this->connection->prepare($sql);$s->execute([':id'=>$regraId]);return (int)$s->fetchColumn()===0;
    }
    public function criarExpedicao(array $d): void
    {
        $this->connection->prepare('INSERT INTO gestao_expedicoes (id,processo_id,categoria_id,regra_id,situacao,prioridade,criado_por,iniciada_em,created_at,updated_at) VALUES (:id,:processo_id,:categoria_id,:regra_id,:situacao,:prioridade,:criado_por,NOW(),NOW(),NOW())')->execute($d);
    }
    public function criarTarefa(array $d): void
    {
        $this->connection->prepare('INSERT INTO gestao_expedicoes_tarefas (id,expedicao_id,regra_id,etapa_id,tarefa_pai_id,ordem,natureza,titulo,verbo_id,tipo_tarefa_id,destino_id,meio_id,area,prazo_dias,prioridade_minima,prioridade,alocacao_regra_id,status,concluida_em,concluida_por,created_at,updated_at) VALUES (:id,:expedicao_id,:regra_id,:etapa_id,:tarefa_pai_id,:ordem,:natureza,:titulo,:verbo_id,:tipo_tarefa_id,:destino_id,:meio_id,:area,:prazo_dias,:prioridade_minima,:prioridade,:alocacao_regra_id,:status,:concluida_em,:concluida_por,NOW(),NOW())')->execute($d);
    }
    /** @return array<string,mixed>|null */
    public function tarefa(string $id): ?array {$s=$this->connection->prepare('SELECT * FROM gestao_expedicoes_tarefas WHERE id=:id');$s->execute([':id'=>$id]);$r=$s->fetch(PDO::FETCH_ASSOC);return $r===false?null:$r;}
    public function concluirTarefa(string $id,string $ator): void {$this->connection->prepare('UPDATE gestao_expedicoes_tarefas SET status="concluida",concluida_em=NOW(),concluida_por=:ator,updated_at=NOW() WHERE id=:id AND status IN ("pendente","em_andamento")')->execute([':id'=>$id,':ator'=>$ator]);}
    /** @return array<string,mixed>|null */
    public function proximaTarefa(string $expedicaoId,int $ordem): ?array {$s=$this->connection->prepare('SELECT * FROM gestao_expedicoes_tarefas WHERE expedicao_id=:id AND ordem>:ordem AND status="bloqueada" ORDER BY ordem LIMIT 1');$s->execute([':id'=>$expedicaoId,':ordem'=>$ordem]);$r=$s->fetch(PDO::FETCH_ASSOC);return $r===false?null:$r;}
    public function liberarTarefa(string $id,?string $vencimento): void {$this->connection->prepare('UPDATE gestao_expedicoes_tarefas SET status="pendente",vencimento_em=:vencimento,updated_at=NOW() WHERE id=:id AND status="bloqueada"')->execute([':id'=>$id,':vencimento'=>$vencimento]);}
    public function cancelarTarefa(string $id,string $ator): void {$this->connection->prepare('UPDATE gestao_expedicoes_tarefas SET status="cancelada",cancelada_em=NOW(),cancelada_por=:ator,updated_at=NOW() WHERE id=:id AND status IN ("pendente","em_andamento","bloqueada")')->execute([':id'=>$id,':ator'=>$ator]);}
    public function tarefasAbertas(string $expedicaoId): int
    {
        $s=$this->connection->prepare("SELECT COUNT(*) FROM gestao_expedicoes_tarefas WHERE expedicao_id=:id AND natureza='executavel' AND status NOT IN ('concluida','cancelada')");
        $s->execute([':id'=>$expedicaoId]); return (int)$s->fetchColumn();
    }
    public function concluirExpedicao(string $id): void
    {
        $this->connection->prepare("UPDATE gestao_expedicoes SET situacao='concluida', concluida_em=NOW(), updated_at=NOW() WHERE id=:id AND situacao='em_andamento'")->execute([':id'=>$id]);
    }
    public function registrarCancelamento(string $expedicaoId,string $atorId,string $tarefaId): void
    {
        $this->connection->prepare("INSERT INTO gestao_expedicoes_historico (id,ator_id,entidade_tipo,entidade_id,evento,campos_anteriores,campos_novos,ocorrido_em) VALUES (:id,:ator,'tarefa',:entidade,'tarefa_cancelada',:anterior,:novo,NOW())")->execute([
            ':id'=>IdGenerator::generateUniquePrefixedId($this->connection,'gestao_expedicoes_historico','id','GEH'),
            ':ator'=>$atorId,':entidade'=>$tarefaId,':anterior'=>json_encode(['expedicao_id'=>$expedicaoId],JSON_THROW_ON_ERROR),':novo'=>json_encode(['status'=>'cancelada'],JSON_THROW_ON_ERROR)
        ]);
    }
    /** @return array<string,mixed>|null */
    public function expedicao(string $id): ?array
    {
        $s=$this->connection->prepare('SELECT * FROM gestao_expedicoes WHERE id=:id');$s->execute([':id'=>$id]);$r=$s->fetch(PDO::FETCH_ASSOC);return $r===false?null:$r;
    }

    /** @return list<array<string,mixed>> */
    public function listarPorProcesso(string $processoId, int $limite, int $offset): array
    {
        $limite = max(1, min(50, $limite));
        $offset = max(0, $offset);
        $sql = 'SELECT id, processo_id, categoria_id, regra_id, situacao, prioridade, criado_por, iniciada_em, concluida_em, cancelada_em
                FROM gestao_expedicoes WHERE processo_id = :processo
                ORDER BY iniciada_em DESC, id
                LIMIT ' . $limite . ' OFFSET ' . $offset;
        $statement = $this->connection->prepare($sql);
        $statement->execute([':processo' => $processoId]);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    public function contarPorProcesso(string $processoId): int
    {
        $statement = $this->connection->prepare('SELECT COUNT(*) FROM gestao_expedicoes WHERE processo_id = :processo');
        $statement->execute([':processo' => $processoId]);

        return (int) $statement->fetchColumn();
    }

    /** @return list<array<string,mixed>> */
    public function listarTarefas(string $expedicaoId): array
    {
        $statement = $this->connection->prepare(
            'SELECT id, expedicao_id, ordem, natureza, titulo, area, status, prazo_dias, vencimento_em, prioridade, prioridade_minima
             FROM gestao_expedicoes_tarefas WHERE expedicao_id = :id ORDER BY ordem, id'
        );
        $statement->execute([':id' => $expedicaoId]);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /** @return list<array<string,mixed>> */
    public function listarHistorico(string $entidadeTipo, string $entidadeId): array
    {
        $statement = $this->connection->prepare(
            'SELECT id, ator_id, entidade_tipo, entidade_id, evento, estado_anterior, estado_novo, campos_anteriores, campos_novos, ocorrido_em
             FROM gestao_expedicoes_historico
             WHERE entidade_tipo = :tipo AND entidade_id = :id
             ORDER BY ocorrido_em, id
             LIMIT 100'
        );
        $statement->execute([':tipo' => $entidadeTipo, ':id' => $entidadeId]);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }
}
