<?php
declare(strict_types=1);

require_once __DIR__ . '/../helpers/CnjValidator.php';
require_once __DIR__ . '/../helpers/TextFormatter.php';
require_once __DIR__ . '/../repositories/ClassesRepository.php';

/** Chamador deve autorizar o registro em transação; não acessa a rede. */
final class ProcessoDjenVinculoService
{
    public function __construct(private PDO $db) {}

    public function vincular(string $id, string $numero, string $usuario, array $publicacao, array $campos): array
    {
        if (!$this->db->inTransaction()) throw new LogicException('Transação obrigatória.');
        $digits = CnjValidator::digits20OrThrow($numero);
        // O campo legado processo_djen_vinculos.data_publicacao registra a data de disponibilização DJEN.
        $data = $publicacao['data'] ?? null;
        $date = is_string($data) ? DateTimeImmutable::createFromFormat('!Y-m-d', $data) : false;
        if (!$date || $date->format('Y-m-d') !== $data) throw new InvalidArgumentException('Data inválida.');
        if (($publicacao['tribunal'] ?? null) !== 'TJBA') throw new InvalidArgumentException('Tribunal incompatível.');

        // Falha fechada enquanto a migração de proveniência não estiver aplicada.
        if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $check = $this->db->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='processos' AND COLUMN_NAME='classe_origem'");
            $type = $check->fetchColumn();
            if ($type !== "enum('manual','datajud','djen')") throw new RuntimeException('Schema indisponível.');
            $check = $this->db->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='processo_djen_vinculos' AND TABLE_TYPE='BASE TABLE'");
            if ($check->fetchColumn() !== 'InnoDB') throw new RuntimeException('Schema indisponível.');
            $check = $this->db->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='processos' AND TABLE_TYPE='BASE TABLE'");
            if ($check->fetchColumn() !== 'InnoDB') throw new RuntimeException('Schema indisponível.');
            $check = $this->db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='processo_djen_vinculos' AND IS_NULLABLE='NO' AND ((COLUMN_NAME='processo_id' AND COLUMN_TYPE='varchar(80)') OR (COLUMN_NAME='campo' AND COLUMN_TYPE='varchar(16)') OR (COLUMN_NAME='valor' AND COLUMN_TYPE='varchar(180)') OR (COLUMN_NAME='data_publicacao' AND COLUMN_TYPE='date') OR (COLUMN_NAME='usuario_id' AND COLUMN_TYPE='varchar(80)') OR (COLUMN_NAME='created_at' AND COLUMN_TYPE='datetime'))");
            if ((int)$check->fetchColumn() !== 6) throw new RuntimeException('Schema indisponível.');
        }
        $this->db->query('SELECT processo_id, campo, valor, data_publicacao, usuario_id FROM processo_djen_vinculos WHERE 1=0');
        $colunaDisponibilizacao = $this->temColunaDisponibilizacao();
        $sql = 'SELECT numero_processo, sigiloso, classe_id, classe_origem, vara_nome, vara_nome_datajud FROM processos WHERE id = :id';
        if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') $sql .= ' FOR UPDATE';
        $stmt = $this->db->prepare($sql);
        $stmt->execute([':id'=>$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if (!$row || !in_array($row['sigiloso'] ?? null, [0, '0', false], true)
            || CnjValidator::onlyDigits((string)$row['numero_processo']) !== $digits) {
            throw new DomainException('Processo indisponível ou alterado.');
        }
        $alterados = [];
        $classe = null;
        $vara = null;
        $codigo = $publicacao['codigo_classe'] ?? null;
        // 1268 exige regras de proteção derivadas; não criar vínculo incompleto.
        if (in_array('classe', $campos, true) && trim((string)($row['classe_id'] ?? '')) === '' && $row['classe_origem'] === null && is_string($codigo)
            && preg_match('/^[0-9]{1,20}$/D', $codigo) && $codigo !== '1268') {
            $oficial = (new ClassesRepository($this->db))->findByCodigo($codigo);
            if ($oficial !== null) {
                $stmt = $this->db->prepare("UPDATE processos SET classe_id=:classe, classe_origem='djen', updated_at=CURRENT_TIMESTAMP WHERE id=:id AND (classe_id IS NULL OR classe_id='') AND classe_origem IS NULL");
                $stmt->execute([':classe'=>$oficial['id'], ':id'=>$id]);
                if ($stmt->rowCount() === 1) {
                    $classe = (string)$oficial['nome'];
                    $this->registrar($id, 'classe', (string)$oficial['id'], $data, $usuario, $colunaDisponibilizacao);
                    $alterados[] = 'classe';
                }
            }
        }
        $orgao = $publicacao['orgao'] ?? null;
        if (in_array('vara', $campos, true) && trim((string)($row['vara_nome'] ?? '')) === '' && trim((string)($row['vara_nome_datajud'] ?? '')) === ''
            && is_string($orgao) && trim($orgao) !== '' && mb_strlen(trim($orgao), 'UTF-8') <= 180
            && preg_match('/[\x00-\x1F\x7F]/u', $orgao) === 0) {
            $valor = TextFormatter::formatProperName($orgao, 180);
            $valor = preg_replace_callback('/\b(tjba|pje|cnj|mpba)\b/iu', static fn($m) => mb_strtoupper($m[0], 'UTF-8'), $valor);
            $stmt = $this->db->prepare("UPDATE processos SET vara_nome=:vara, updated_at=CURRENT_TIMESTAMP WHERE id=:id AND (vara_nome IS NULL OR TRIM(vara_nome)='') AND (vara_nome_datajud IS NULL OR TRIM(vara_nome_datajud)='')");
            $stmt->execute([':vara'=>$valor, ':id'=>$id]);
            if ($stmt->rowCount() === 1) {
                $vara = $valor;
                $this->registrar($id, 'vara', $valor, $data, $usuario, $colunaDisponibilizacao);
                $alterados[] = 'vara';
            }
        }
        $stmt = $this->db->prepare('SELECT c.nome AS classe, p.vara_nome, p.vara_nome_datajud FROM processos p LEFT JOIN classes c ON c.id = p.classe_id WHERE p.id = :id');
        $stmt->execute([':id'=>$id]);
        $efetivo = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if (!$efetivo) throw new DomainException('Processo indisponível ou alterado.');
        $classe = is_string($efetivo['classe']) && trim($efetivo['classe']) !== '' ? $efetivo['classe'] : null;
        $vara = trim((string)($efetivo['vara_nome_datajud'] ?? '')) !== '' ? $efetivo['vara_nome_datajud'] : $efetivo['vara_nome'];
        $vara = is_string($vara) && trim($vara) !== '' ? $vara : null;
        return ['estado'=>'vinculado', 'classe'=>$classe, 'vara'=>$vara, 'alterados'=>$alterados];
    }

    /** Aceita o esquema legado ou o aditivo validado, sem inferir o conteúdo das linhas antigas. */
    private function temColunaDisponibilizacao(): bool
    {
        $driver = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'mysql') {
            $check = $this->db->query("SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA, COLUMN_KEY
                FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
                  AND TABLE_NAME='processo_djen_vinculos' AND COLUMN_NAME='data_disponibilizacao'");
            $coluna = $check->fetch(PDO::FETCH_ASSOC);
            if ($coluna === false) return false;
            if (strtolower((string) $coluna['COLUMN_TYPE']) !== 'date' || $coluna['IS_NULLABLE'] !== 'YES'
                || ($coluna['COLUMN_DEFAULT'] !== null && strtoupper((string) $coluna['COLUMN_DEFAULT']) !== 'NULL')
                || $coluna['EXTRA'] !== '' || $coluna['COLUMN_KEY'] !== '') {
                throw new RuntimeException('Schema indisponível.');
            }
            return true;
        }
        if ($driver === 'sqlite') {
            foreach ($this->db->query("PRAGMA table_info('processo_djen_vinculos')")->fetchAll(PDO::FETCH_ASSOC) as $coluna) {
                if ($coluna['name'] !== 'data_disponibilizacao') continue;
                if (!in_array(strtoupper((string) $coluna['type']), ['DATE', 'TEXT'], true)
                    || (int) $coluna['notnull'] !== 0
                    || ($coluna['dflt_value'] !== null && strtoupper((string) $coluna['dflt_value']) !== 'NULL')
                    || (int) $coluna['pk'] !== 0) {
                    throw new RuntimeException('Schema indisponível.');
                }
                return true;
            }
            return false;
        }
        throw new RuntimeException('Schema indisponível.');
    }

    private function registrar(string $id, string $campo, string $valor, string $data, string $usuario, bool $colunaDisponibilizacao): void
    {
        // A coluna antiga continua a receber o valor para compatibilidade com versões anteriores.
        $sql = $colunaDisponibilizacao
            ? 'INSERT INTO processo_djen_vinculos (processo_id,campo,valor,data_publicacao,data_disponibilizacao,usuario_id,created_at) VALUES (:id,:campo,:valor,:data,:disponibilizacao,:usuario,CURRENT_TIMESTAMP)'
            : 'INSERT INTO processo_djen_vinculos (processo_id,campo,valor,data_publicacao,usuario_id,created_at) VALUES (:id,:campo,:valor,:data,:usuario,CURRENT_TIMESTAMP)';
        $params = [':id'=>$id, ':campo'=>$campo, ':valor'=>$valor, ':data'=>$data, ':usuario'=>$usuario];
        if ($colunaDisponibilizacao) $params[':disponibilizacao'] = $data;
        $this->db->prepare($sql)->execute($params);
    }
}
