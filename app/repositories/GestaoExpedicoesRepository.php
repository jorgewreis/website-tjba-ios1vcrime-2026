<?php
declare(strict_types=1);

require_once __DIR__ . '/../helpers/GestaoExpedicoesEstados.php';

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
        $s=$this->connection->prepare(
            'SELECT r.* FROM gestao_expedicoes_regras_tarefas r
             INNER JOIN gestao_expedicoes_categorias c ON c.id = r.categoria_id AND c.ativo = 1
             WHERE r.id=:id AND r.categoria_id=:categoria AND r.ativo=1 LIMIT 1'
        );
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
            WHERE e.regra_id=:id AND (v.id IS NULL OR t.id IS NULL OR (e.destino_id IS NOT NULL AND TRIM(e.destino_id) <> '' AND d.id IS NULL) OR m.id IS NULL)";
        $s=$this->connection->prepare($sql);$s->execute([':id'=>$regraId]);return (int)$s->fetchColumn()===0;
    }
    public function criarExpedicao(array $d): void
    {
        $d[':concluida_em'] = $d[':concluida_em'] ?? null;
        $this->connection->prepare('INSERT INTO gestao_expedicoes (id,processo_id,categoria_id,regra_id,situacao,prioridade,criado_por,iniciada_em,concluida_em,created_at,updated_at) VALUES (:id,:processo_id,:categoria_id,:regra_id,:situacao,:prioridade,:criado_por,NOW(),:concluida_em,NOW(),NOW())')->execute($d);
    }
    public function criarTarefa(array $d): void
    {
        $this->connection->prepare('INSERT INTO gestao_expedicoes_tarefas (id,expedicao_id,regra_id,etapa_id,tarefa_pai_id,ordem,natureza,titulo,verbo_id,tipo_tarefa_id,destino_id,meio_id,area,prazo_dias,prioridade_minima,prioridade,alocacao_regra_id,responsavel_id,status,concluida_em,concluida_por,created_at,updated_at) VALUES (:id,:expedicao_id,:regra_id,:etapa_id,:tarefa_pai_id,:ordem,:natureza,:titulo,:verbo_id,:tipo_tarefa_id,:destino_id,:meio_id,:area,:prazo_dias,:prioridade_minima,:prioridade,:alocacao_regra_id,:responsavel_id,:status,:concluida_em,:concluida_por,NOW(),NOW())')->execute($d);
    }
    /** @return array<string,mixed>|null */
    public function tarefa(string $id): ?array {$s=$this->connection->prepare('SELECT * FROM gestao_expedicoes_tarefas WHERE id=:id');$s->execute([':id'=>$id]);$r=$s->fetch(PDO::FETCH_ASSOC);return $r===false?null:$r;}
    public function concluirTarefa(string $id,string $ator): void {$this->connection->prepare('UPDATE gestao_expedicoes_tarefas SET status="concluida",concluida_em=NOW(),concluida_por=:ator,updated_at=NOW() WHERE id=:id AND status IN ("'.implode('","', GestaoExpedicoesEstados::CONCLUIVEIS).'")')->execute([':id'=>$id,':ator'=>$ator]);}
    public function iniciarTarefa(string $id,string $ator): void {$this->connection->prepare('UPDATE gestao_expedicoes_tarefas SET status="em_andamento",iniciada_em=NOW(),iniciada_por=:ator,updated_at=NOW() WHERE id=:id AND status IN ("pendente","planejada","a_fazer")')->execute([':id'=>$id,':ator'=>$ator]);}
    public function atribuirResponsavel(string $id,string $ator): void {$this->connection->prepare('UPDATE gestao_expedicoes_tarefas SET responsavel_id=:ator,updated_at=NOW() WHERE id=:id')->execute([':id'=>$id,':ator'=>$ator]);}
    public function cancelarExpedicao(string $id): void {$this->connection->prepare('UPDATE gestao_expedicoes SET situacao=\'cancelada\', cancelada_em=NOW(), updated_at=NOW() WHERE id=:id AND situacao IN (' . GestaoExpedicoesEstados::sqlInSituacoesAbertas() . ')')->execute([':id'=>$id]);}
    public function cancelarTarefasAbertas(string $expedicaoId,string $ator): void {$this->connection->prepare('UPDATE gestao_expedicoes_tarefas SET status="cancelada",cancelada_em=NOW(),cancelada_por=:ator,updated_at=NOW() WHERE expedicao_id=:id AND status IN ("'.implode('","', array_merge(GestaoExpedicoesEstados::CONCLUIVEIS, ['bloqueada'])).'")')->execute([':id'=>$expedicaoId,':ator'=>$ator]);}
    /** @return array<string,mixed>|null */
    public function proximaTarefa(string $expedicaoId,int $ordem): ?array {$s=$this->connection->prepare('SELECT t.*, e.estado_inicial FROM gestao_expedicoes_tarefas t LEFT JOIN gestao_expedicoes_regra_etapas e ON e.id=t.etapa_id WHERE t.expedicao_id=:id AND t.ordem>:ordem AND t.status="bloqueada" ORDER BY t.ordem LIMIT 1');$s->execute([':id'=>$expedicaoId,':ordem'=>$ordem]);$r=$s->fetch(PDO::FETCH_ASSOC);return $r===false?null:$r;}
    public function liberarTarefa(string $id,?string $vencimento,string $status='pendente'): void {$status=GestaoExpedicoesEstados::statusLiberacao($status); $this->connection->prepare('UPDATE gestao_expedicoes_tarefas SET status=:status,vencimento_em=:vencimento,updated_at=NOW() WHERE id=:id AND status="bloqueada"')->execute([':id'=>$id,':vencimento'=>$vencimento,':status'=>$status]);}
    public function cancelarTarefa(string $id,string $ator): void {$this->connection->prepare('UPDATE gestao_expedicoes_tarefas SET status="cancelada",cancelada_em=NOW(),cancelada_por=:ator,updated_at=NOW() WHERE id=:id AND status IN ("'.implode('","', array_merge(GestaoExpedicoesEstados::CONCLUIVEIS, ['bloqueada'])).'")')->execute([':id'=>$id,':ator'=>$ator]);}
    public function tarefasAbertas(string $expedicaoId): int
    {
        $s=$this->connection->prepare("SELECT COUNT(*) FROM gestao_expedicoes_tarefas WHERE expedicao_id=:id AND natureza='executavel' AND status NOT IN ('concluida','cancelada')");
        $s->execute([':id'=>$expedicaoId]); return (int)$s->fetchColumn();
    }
    public function executaveisConcluidas(string $expedicaoId): int
    {
        $s = $this->connection->prepare("SELECT COUNT(*) FROM gestao_expedicoes_tarefas WHERE expedicao_id=:id AND natureza='executavel' AND status='concluida'");
        $s->execute([':id' => $expedicaoId]);

        return (int) $s->fetchColumn();
    }
    /** @return array<string,mixed>|null */
    public function tarefaAgrupadoraPorExpedicao(string $expedicaoId): ?array
    {
        $s = $this->connection->prepare(
            "SELECT * FROM gestao_expedicoes_tarefas WHERE expedicao_id=:id AND natureza='agrupadora' LIMIT 1"
        );
        $s->execute([':id' => $expedicaoId]);
        $row = $s->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }
    /** @return list<array<string,mixed>> */
    public function listarTarefasExecutaveis(string $expedicaoId): array
    {
        $s = $this->connection->prepare(
            "SELECT id, status, vencimento_em, ordem, responsavel_id FROM gestao_expedicoes_tarefas
             WHERE expedicao_id=:id AND natureza='executavel' ORDER BY ordem, id"
        );
        $s->execute([':id' => $expedicaoId]);
        $rows = $s->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }
    public function atualizarAgrupadoraDerivada(string $agrupadoraId, string $status, ?string $vencimento, ?string $responsavel = null): void
    {
        $responsavel = $responsavel !== null ? trim($responsavel) : '';
        if ($responsavel === '') {
            $this->connection->prepare(
                'UPDATE gestao_expedicoes_tarefas SET status=:status, vencimento_em=:vencimento, updated_at=NOW()
                 WHERE id=:id AND natureza=\'agrupadora\''
            )->execute([':id' => $agrupadoraId, ':status' => $status, ':vencimento' => $vencimento]);

            return;
        }
        $this->connection->prepare(
            'UPDATE gestao_expedicoes_tarefas SET status=:status, vencimento_em=:vencimento, responsavel_id=:responsavel, updated_at=NOW()
             WHERE id=:id AND natureza=\'agrupadora\''
        )->execute([
            ':id' => $agrupadoraId,
            ':status' => $status,
            ':vencimento' => $vencimento,
            ':responsavel' => $responsavel,
        ]);
    }

    public function definirResponsavelAgrupadora(string $agrupadoraId, string $responsavel): void
    {
        $responsavel = trim($responsavel);
        if ($responsavel === '') {
            return;
        }
        $this->connection->prepare(
            'UPDATE gestao_expedicoes_tarefas SET responsavel_id=:responsavel, updated_at=NOW()
             WHERE id=:id AND natureza=\'agrupadora\''
        )->execute([':id' => $agrupadoraId, ':responsavel' => $responsavel]);
    }
    public function atualizarSituacaoExpedicaoAberta(string $expedicaoId, string $situacao): void
    {
        $this->connection->prepare(
            'UPDATE gestao_expedicoes SET situacao=:situacao, updated_at=NOW()
             WHERE id=:id AND situacao IN (' . GestaoExpedicoesEstados::sqlInSituacoesAbertas() . ')'
        )->execute([':id' => $expedicaoId, ':situacao' => $situacao]);
    }
    public function concluirExpedicao(string $id): void
    {
        $this->connection->prepare('UPDATE gestao_expedicoes SET situacao=\'concluida\', concluida_em=COALESCE(concluida_em, NOW()), updated_at=NOW() WHERE id=:id AND situacao IN (' . GestaoExpedicoesEstados::sqlInSituacoesAbertas() . ')')->execute([':id'=>$id]);
        $this->connection->prepare("UPDATE gestao_expedicoes_tarefas SET status='concluida', concluida_em=COALESCE(concluida_em, NOW()), updated_at=NOW() WHERE expedicao_id=:id AND natureza='agrupadora' AND status NOT IN ('concluida','cancelada')")->execute([':id'=>$id]);
    }
    public function registrarCancelamento(string $expedicaoId,string $atorId,string $tarefaId): void
    {
        $this->registrarEvento($atorId, 'tarefa', $tarefaId, 'tarefa_cancelada', ['expedicao_id'=>$expedicaoId], ['status'=>'cancelada']);
    }

    /**
     * @param array<string,mixed>|null $anterior
     * @param array<string,mixed>|null $novo
     */
    public function registrarEvento(string $atorId, string $tipo, string $entidadeId, string $evento, ?array $anterior, ?array $novo, ?string $estadoAnterior = null, ?string $estadoNovo = null): void
    {
        require_once __DIR__ . '/../helpers/IdGenerator.php';
        $this->connection->prepare('INSERT INTO gestao_expedicoes_historico (id,ator_id,entidade_tipo,entidade_id,evento,estado_anterior,estado_novo,campos_anteriores,campos_novos,ocorrido_em) VALUES (:id,:ator,:tipo,:entidade,:evento,:estado_anterior,:estado_novo,:anterior,:novo,NOW())')->execute([
            ':id' => IdGenerator::generateUniquePrefixedId($this->connection, 'gestao_expedicoes_historico', 'id', 'GEH'),
            ':ator' => $atorId,
            ':tipo' => $tipo,
            ':entidade' => $entidadeId,
            ':evento' => $evento,
            ':estado_anterior' => $estadoAnterior,
            ':estado_novo' => $estadoNovo,
            ':anterior' => $anterior === null ? null : json_encode($anterior, JSON_THROW_ON_ERROR),
            ':novo' => $novo === null ? null : json_encode($novo, JSON_THROW_ON_ERROR),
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
            'SELECT t.id, t.expedicao_id, t.ordem, t.natureza, t.titulo, t.area, t.status, t.prazo_dias, t.vencimento_em,
                    t.prioridade, t.prioridade_minima, t.responsavel_id, t.alocacao_regra_id, t.concluida_em, t.concluida_por,
                    t.cancelada_em, t.cancelada_por, t.iniciada_em, t.iniciada_por,
                    CONCAT_WS(\' \', NULLIF(TRIM(u.`nome`), \'\'), NULLIF(TRIM(u.`sobrenome`), \'\')) AS responsavel_nome
             FROM gestao_expedicoes_tarefas t
             LEFT JOIN usuarios u ON u.`id_usuario` = t.`responsavel_id`
             WHERE t.expedicao_id = :id ORDER BY t.ordem, t.id'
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

    /** @return array{id:string,numero_processo:string}|null */
    public function encontrarProcessoPorNumero(string $numero): ?array
    {
        require_once __DIR__ . '/../helpers/CnjValidator.php';
        $numero = trim($numero);
        if ($numero === '') {
            return null;
        }
        $statement = $this->connection->prepare(
            'SELECT `id`, `numero_processo` FROM `processos` WHERE `numero_processo` = :numero LIMIT 2'
        );
        $statement->execute([':numero' => $numero]);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        if (is_array($rows) && count($rows) === 1) {
            return $rows[0];
        }
        $digits = CnjValidator::onlyDigits($numero);
        if ($digits === '') {
            return null;
        }
        $statement = $this->connection->prepare(
            "SELECT `id`, `numero_processo` FROM `processos`
             WHERE REPLACE(REPLACE(REPLACE(REPLACE(`numero_processo`, '.', ''), '-', ''), '/', ''), ' ', '') = :digits
             LIMIT 2"
        );
        $statement->execute([':digits' => $digits]);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        if (!is_array($rows) || count($rows) !== 1) {
            return null;
        }

        return $rows[0];
    }

    /** @return list<array<string,mixed>> */
    public function listarHistoricoExpedicao(string $expedicaoId): array
    {
        $statement = $this->connection->prepare(
            'SELECT h.id, h.ator_id, h.entidade_tipo, h.entidade_id, h.evento, h.estado_anterior, h.estado_novo,
                    h.campos_anteriores, h.campos_novos, h.ocorrido_em,
                    CONCAT_WS(\' \', NULLIF(TRIM(u.`nome`), \'\'), NULLIF(TRIM(u.`sobrenome`), \'\')) AS ator_nome
             FROM gestao_expedicoes_historico h
             LEFT JOIN usuarios u ON u.`id_usuario` = h.`ator_id`
             WHERE (h.entidade_tipo = \'expedicao\' AND h.entidade_id = :id)
                OR (h.entidade_tipo = \'tarefa\' AND h.entidade_id IN (SELECT t.id FROM gestao_expedicoes_tarefas t WHERE t.expedicao_id = :id2))
             ORDER BY h.ocorrido_em, h.id
             LIMIT 200'
        );
        $statement->execute([':id' => $expedicaoId, ':id2' => $expedicaoId]);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /** @return array{id:string,numero_processo:string,classe_nome:string}|null */
    public function processoPorId(string $id): ?array
    {
        $statement = $this->connection->prepare(
            'SELECT p.`id`, p.`numero_processo`, COALESCE(NULLIF(TRIM(cl.`nome`), \'\'), \'\') AS `classe_nome`
             FROM `processos` p
             LEFT JOIN `classes` cl ON cl.`id` = p.`classe_id`
             WHERE p.`id` = :id LIMIT 1'
        );
        $statement->execute([':id' => $id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /**
     * @param array{situacao?:string,processo?:string,categoria_id?:string,regra_id?:string,vencimento?:string} $filtros
     * @return list<array<string,mixed>>
     */
    public function listarVisiveis(string $usuarioId, array $filtros, int $limite, int $offset): array
    {
        [$sql, $params] = $this->sqlListagemVisivel($usuarioId, $filtros, false);
        $limite = max(1, min(50, $limite));
        $offset = max(0, $offset);
        $sql .= ' ORDER BY e.`iniciada_em` DESC, e.`id` DESC LIMIT ' . $limite . ' OFFSET ' . $offset;
        $statement = $this->connection->prepare($sql);
        $statement->execute($params);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /** @param array{situacao?:string,processo?:string,categoria_id?:string,regra_id?:string,vencimento?:string} $filtros */
    public function contarVisiveis(string $usuarioId, array $filtros): int
    {
        [$sql, $params] = $this->sqlListagemVisivel($usuarioId, $filtros, true);
        $statement = $this->connection->prepare($sql);
        $statement->execute($params);

        return (int) $statement->fetchColumn();
    }

    /**
     * Carga operacional agrupada pela regra, sem filtrar por usuário titular.
     *
     * @return list<array{regra_id:string,regra_nome:string,processos_andamento:int,processos_vencidos:int}>
     */
    public function resumirFilasVisiveis(string $usuarioId, ?DateTimeInterface $agora = null): array
    {
        $agora = DateTimeImmutable::createFromInterface($agora ?? new DateTimeImmutable('now'))
            ->setTimezone(new DateTimeZone('America/Bahia'))
            ->format('Y-m-d H:i:s');
        require_once __DIR__ . '/../helpers/ProcessResponsibleSectorDefault.php';
        $default = ProcessResponsibleSectorDefault::resolve($this->connection);
        $setorPadrao = is_array($default) ? trim((string) ($default['id_setor'] ?? '')) : '';
        $abertos = GestaoExpedicoesEstados::sqlInAbertos();
        $emAndamento = '(e.`situacao` = \'em_andamento\' OR EXISTS (
                            SELECT 1 FROM `gestao_expedicoes_tarefas` ta
                            WHERE ta.`expedicao_id` = e.`id`
                              AND ta.`natureza` = \'executavel\'
                              AND ta.`status` = \'em_andamento\'
                         ))';
        $sql = 'SELECT e.`regra_id`, MAX(r.`nome`) AS `regra_nome`,
                       COUNT(DISTINCT CASE WHEN ' . $emAndamento . ' THEN e.`id` END) AS `processos_andamento`,
                       COUNT(DISTINCT CASE
                         WHEN EXISTS (
                            SELECT 1 FROM `gestao_expedicoes_tarefas` tv
                            WHERE tv.`expedicao_id` = e.`id`
                              AND tv.`natureza` = \'executavel\'
                              AND tv.`status` IN (' . $abertos . ')
                              AND tv.`vencimento_em` IS NOT NULL
                              AND tv.`vencimento_em` < :agora_fila
                         ) THEN e.`id` END) AS `processos_vencidos`
                FROM `gestao_expedicoes` e
                INNER JOIN `processos` p ON p.`id` = e.`processo_id`
                LEFT JOIN `gestao_expedicoes_regras_tarefas` r ON r.`id` = e.`regra_id`
                WHERE EXISTS (
                    SELECT 1 FROM `usuario_setor` us
                    INNER JOIN `setores` s ON s.`id_setor` = us.`setor` AND s.`ativo` = 1
                    WHERE us.`usuario` = :usuario
                      AND (
                        (p.`id_setor_responsavel` IS NOT NULL AND TRIM(p.`id_setor_responsavel`) <> \'\' AND us.`setor` = p.`id_setor_responsavel`)
                        OR
                        ((p.`id_setor_responsavel` IS NULL OR TRIM(p.`id_setor_responsavel`) = \'\') AND :setor_padrao_ok <> \'\' AND us.`setor` = :setor_padrao_id)
                      )
                )
                  AND e.`situacao` IN (' . GestaoExpedicoesEstados::sqlInSituacoesAbertas() . ')
                  AND ' . GestaoExpedicoesEstados::sqlCondicaoExecutavelAberta() . '
                GROUP BY e.`regra_id`
                ORDER BY `regra_nome` ASC, e.`regra_id` ASC';
        $params = [
            ':usuario' => $usuarioId,
            ':setor_padrao_ok' => $setorPadrao,
            ':setor_padrao_id' => $setorPadrao,
            ':agora_fila' => $agora,
        ];
        $statement = $this->connection->prepare($sql);
        $statement->execute($params);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $out[] = [
                'regra_id' => (string) ($row['regra_id'] ?? ''),
                'regra_nome' => (string) ($row['regra_nome'] ?? ''),
                'processos_andamento' => (int) ($row['processos_andamento'] ?? 0),
                'processos_vencidos' => (int) ($row['processos_vencidos'] ?? 0),
            ];
        }

        return $out;
    }

    /**
     * @param array{situacao?:string,processo?:string,categoria_id?:string,regra_id?:string,vencimento?:string} $filtros
     * @return array{0:string,1:array<string,mixed>}
     */
    private function sqlListagemVisivel(string $usuarioId, array $filtros, bool $contar): array
    {
        require_once __DIR__ . '/../helpers/ProcessResponsibleSectorDefault.php';
        require_once __DIR__ . '/../helpers/CnjValidator.php';
        $default = ProcessResponsibleSectorDefault::resolve($this->connection);
        $setorPadrao = is_array($default) ? trim((string) ($default['id_setor'] ?? '')) : '';
        $abertos = GestaoExpedicoesEstados::sqlInAbertos();
        $ordemStatus = 'CASE t.`status` WHEN \'em_andamento\' THEN 0 WHEN \'a_fazer\' THEN 1 WHEN \'pendente\' THEN 2 WHEN \'planejada\' THEN 3 ELSE 4 END';
        $select = $contar
            ? 'SELECT COUNT(*) FROM `gestao_expedicoes` e'
            : 'SELECT e.`id`, e.`processo_id`, p.`numero_processo`,
                      COALESCE(NULLIF(TRIM(cl.`nome`), \'\'), \'\') AS `classe_nome`,
                      e.`categoria_id`, c.`nome` AS `categoria_nome`,
                      e.`regra_id`, r.`nome` AS `regra_nome`, e.`situacao`, e.`prioridade`, e.`iniciada_em`,
                      e.`created_at`, e.`concluida_em`, e.`cancelada_em`,
                      (SELECT MIN(t.`vencimento_em`) FROM `gestao_expedicoes_tarefas` t
                        WHERE t.`expedicao_id` = e.`id` AND t.`natureza` = \'executavel\'
                          AND t.`status` IN (' . $abertos . ')
                          AND t.`vencimento_em` IS NOT NULL) AS `proximo_vencimento`,
                      (SELECT t.`titulo` FROM `gestao_expedicoes_tarefas` t
                        WHERE t.`expedicao_id` = e.`id` AND t.`natureza` = \'executavel\'
                          AND t.`status` IN (' . $abertos . ')
                        ORDER BY ' . $ordemStatus . ', t.`ordem`, t.`id` LIMIT 1) AS `etapa_atual`,
                      (SELECT t.`status` FROM `gestao_expedicoes_tarefas` t
                        WHERE t.`expedicao_id` = e.`id` AND t.`natureza` = \'executavel\'
                          AND t.`status` IN (' . $abertos . ')
                        ORDER BY ' . $ordemStatus . ', t.`ordem`, t.`id` LIMIT 1) AS `etapa_status`,
                      (SELECT COUNT(*) FROM `gestao_expedicoes_tarefas` t
                        WHERE t.`expedicao_id` = e.`id` AND t.`natureza` = \'executavel\') AS `etapas_total`,
                      (SELECT COUNT(*) FROM `gestao_expedicoes_tarefas` t
                        WHERE t.`expedicao_id` = e.`id` AND t.`natureza` = \'executavel\' AND t.`status` = \'concluida\') AS `etapas_concluidas`,
                      COALESCE(
                        (SELECT CONCAT_WS(\' \', NULLIF(TRIM(u.`nome`), \'\'), NULLIF(TRIM(u.`sobrenome`), \'\'))
                          FROM `gestao_expedicoes_tarefas` t INNER JOIN `usuarios` u ON u.`id_usuario` = t.`responsavel_id`
                          WHERE t.`expedicao_id` = e.`id` AND t.`natureza` = \'executavel\' AND t.`responsavel_id` IS NOT NULL
                            AND t.`status` IN (' . $abertos . ')
                          ORDER BY ' . $ordemStatus . ', t.`ordem`, t.`id` LIMIT 1),
                        (SELECT CONCAT_WS(\' \', NULLIF(TRIM(u.`nome`), \'\'), NULLIF(TRIM(u.`sobrenome`), \'\'))
                          FROM `gestao_expedicoes_tarefas` t INNER JOIN `usuarios` u ON u.`id_usuario` = t.`responsavel_id`
                          WHERE t.`expedicao_id` = e.`id` AND t.`natureza` = \'agrupadora\' AND t.`responsavel_id` IS NOT NULL
                          LIMIT 1),
                        (SELECT CONCAT_WS(\' \', NULLIF(TRIM(u.`nome`), \'\'), NULLIF(TRIM(u.`sobrenome`), \'\'))
                          FROM `gestao_expedicoes_tarefas` t INNER JOIN `usuarios` u ON u.`id_usuario` = t.`responsavel_id`
                          WHERE t.`expedicao_id` = e.`id` AND t.`natureza` = \'executavel\' AND t.`status` = \'concluida\'
                            AND t.`responsavel_id` IS NOT NULL
                          ORDER BY t.`ordem` DESC, t.`id` DESC LIMIT 1)
                      ) AS `responsavel_nome`,
                      (SELECT t.`created_at`
                        FROM `gestao_expedicoes_tarefas` t
                        WHERE t.`expedicao_id` = e.`id` AND t.`natureza` = \'executavel\'
                          AND t.`status` IN (' . $abertos . ')
                        ORDER BY ' . $ordemStatus . ', t.`ordem`, t.`id` LIMIT 1) AS `fila_desde`
               FROM `gestao_expedicoes` e';
        $sql = $select . '
            INNER JOIN `processos` p ON p.`id` = e.`processo_id`
            LEFT JOIN `classes` cl ON cl.`id` = p.`classe_id`
            LEFT JOIN `gestao_expedicoes_categorias` c ON c.`id` = e.`categoria_id`
            LEFT JOIN `gestao_expedicoes_regras_tarefas` r ON r.`id` = e.`regra_id`
            WHERE EXISTS (
                SELECT 1 FROM `usuario_setor` us
                INNER JOIN `setores` s ON s.`id_setor` = us.`setor` AND s.`ativo` = 1
                WHERE us.`usuario` = :usuario
                  AND (
                    (p.`id_setor_responsavel` IS NOT NULL AND TRIM(p.`id_setor_responsavel`) <> \'\' AND us.`setor` = p.`id_setor_responsavel`)
                    OR
                    ((p.`id_setor_responsavel` IS NULL OR TRIM(p.`id_setor_responsavel`) = \'\') AND :setor_padrao_ok <> \'\' AND us.`setor` = :setor_padrao_id)
                  )
            )';
        $params = [
            ':usuario' => $usuarioId,
            ':setor_padrao_ok' => $setorPadrao,
            ':setor_padrao_id' => $setorPadrao,
        ];
        $situacao = trim((string) ($filtros['situacao'] ?? ''));
        if ($situacao === 'abertas') {
            $sql .= ' AND e.`situacao` IN (' . GestaoExpedicoesEstados::sqlInSituacoesAbertas() . ')';
            $sql .= ' AND ' . GestaoExpedicoesEstados::sqlCondicaoExecutavelAberta();
        } elseif (isset(GestaoExpedicoesEstados::SITUACOES[$situacao])) {
            $sql .= ' AND e.`situacao` = :situacao';
            $params[':situacao'] = $situacao;
        }
        $categoriaId = trim((string) ($filtros['categoria_id'] ?? ''));
        if (preg_match('/^ECA-[A-Z0-9]{26}$/', $categoriaId) === 1) {
            $sql .= ' AND e.`categoria_id` = :categoria_id';
            $params[':categoria_id'] = $categoriaId;
        }
        $regraId = trim((string) ($filtros['regra_id'] ?? ''));
        if (preg_match('/^EGR-[A-Z0-9]{26}$/', $regraId) === 1) {
            $sql .= ' AND e.`regra_id` = :regra_id';
            $params[':regra_id'] = $regraId;
        }
        $processo = trim((string) ($filtros['processo'] ?? ''));
        if ($processo !== '') {
            $digits = CnjValidator::onlyDigits($processo);
            $sql .= ' AND (p.`numero_processo` = :processo OR REPLACE(REPLACE(REPLACE(REPLACE(p.`numero_processo`, \'.\', \'\'), \'-\', \'\'), \'/\', \'\'), \' \', \'\') = :processo_digits)';
            $params[':processo'] = $processo;
            $params[':processo_digits'] = $digits === '' ? $processo : $digits;
        }
        $vencimento = trim((string) ($filtros['vencimento'] ?? ''));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $vencimento) === 1) {
            $sql .= ' AND EXISTS (
                SELECT 1 FROM `gestao_expedicoes_tarefas` tv
                WHERE tv.`expedicao_id` = e.`id`
                  AND tv.`natureza` = \'executavel\'
                  AND tv.`status` IN (' . $abertos . ')
                  AND tv.`vencimento_em` IS NOT NULL
                  AND DATE(tv.`vencimento_em`) <= :vencimento
            )';
            $params[':vencimento'] = $vencimento;
        }

        return [$sql, $params];
    }
}
