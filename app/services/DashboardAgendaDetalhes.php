<?php
declare(strict_types=1);

require_once __DIR__ . '/../repositories/ProcessoAssuntosRepository.php';
require_once __DIR__ . '/../repositories/ProcessoPrioridadesRepository.php';
require_once __DIR__ . '/../repositories/SalaAudienciasPautaAlocadosRepository.php';
require_once __DIR__ . '/../repositories/SalaAudienciasPautaParteRepository.php';
require_once __DIR__ . '/../helpers/PrioridadesProcessuaisCatalog.php';

/** Dados mínimos para a agenda já autorizada; falhas de fonte preservam o sigilo. */
final class DashboardAgendaDetalhes
{
    public function __construct(private PDO $pdo) {}

    public function byPautaIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('strval', $ids), static fn($v) => $v !== '')));
        if ($ids === []) return [];
        $out = array_fill_keys($ids, ['processo' => null, 'detalhes' => null]);
        try {
            $marks = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $this->pdo->prepare("SELECT a.id_pauta, p.id AS processo_id, p.numero_processo, p.sigiloso, p.classe_id FROM sala_audiencias_pauta a LEFT JOIN processos p ON p.id = a.processo WHERE a.id_pauta IN ($marks)");
            $stmt->execute($ids);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $processIds = array_values(array_unique(array_filter(array_column($rows, 'processo_id'))));
            // A tabela de prioridades também pode marcar sigilo: não revelar se a consulta falhar.
            $priorities = (new ProcessoPrioridadesRepository($this->pdo))->findByProcessoIds($processIds);
            $protections = [];
            if ($processIds !== []) {
                $processMarks = implode(',', array_fill(0, count($processIds), '?'));
                $stmt = $this->pdo->prepare("SELECT p.id, p.classe_id, c.codigo FROM processos p LEFT JOIN classes c ON c.id = p.classe_id WHERE p.id IN ($processMarks)");
                $stmt->execute($processIds);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $protections[(string) $row['id']] = ['unknown' => $row['classe_id'] !== null && $row['codigo'] === null, 'minor' => false, 'class_secret' => (string) ($row['codigo'] ?? '') === '1268'];
                }
                $stmt = $this->pdo->prepare("SELECT pp.processo_id, pp.prioridade_crianca_adolescente, pessoa.id AS pessoa_id, pessoa.data_nascimento, TIMESTAMPDIFF(YEAR, pessoa.data_nascimento, CURDATE()) AS idade FROM processos_partes pp LEFT JOIN partes pessoa ON pessoa.id = pp.parte_id WHERE pp.processo_id IN ($processMarks)");
                $stmt->execute($processIds);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $pid = (string) $row['processo_id'];
                    if (!isset($protections[$pid])) continue;
                    $flag = $row['prioridade_crianca_adolescente'];
                    if ($row['pessoa_id'] === null || !in_array((string) $flag, ['0', '1'], true) || ($row['data_nascimento'] === null && (string) $flag !== '1')) $protections[$pid]['unknown'] = true;
                    if ((string) $flag === '1' || ($row['idade'] !== null && (int) $row['idade'] < 18)) $protections[$pid]['minor'] = true;
                }
                $stmt = $this->pdo->prepare("SELECT pa.processo, pp.maioridade FROM sala_audiencias_pauta pa INNER JOIN sala_audiencias_pauta_parte pp ON pp.pauta = pa.id_pauta WHERE pa.ativo = 1 AND pp.ativo = 1 AND pa.processo IN ($processMarks)");
                $stmt->execute($processIds);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $pid = (string) $row['processo'];
                    if (!isset($protections[$pid])) continue;
                    $age = mb_strtolower(trim((string) ($row['maioridade'] ?? '')), 'UTF-8');
                    if ($age === 'menor') $protections[$pid]['minor'] = true;
                    elseif ($age !== 'maior') $protections[$pid]['unknown'] = true;
                }
            }
        } catch (Throwable $e) {
            error_log('dashboard agenda [vinculo ou sigilo]: falha interna.');
            return $out;
        }
        $public = [];
        foreach ($rows as $row) {
            $pauta = (string) $row['id_pauta'];
            $processId = (string) ($row['processo_id'] ?? '');
            if ($processId === '' || !in_array((string) ($row['sigiloso'] ?? ''), ['0', '1'], true)) continue;
            $codes = [];
            $unknownPriority = false;
            foreach ($priorities[$processId] ?? [] as $priority) {
                $code = PrioridadesProcessuaisCatalog::normalizeToCodigo((string) ($priority['codigo'] ?? ''));
                if ($code === null) $unknownPriority = true;
                else $codes[] = $code;
            }
            $protection = $protections[$processId] ?? null;
            if ($protection === null) continue;
            $restricted = (string) $row['sigiloso'] === '1' || $protection['minor'] || $protection['class_secret'] || count(array_intersect($codes, ['sigiloso', 'crianca_adolescente', 'violencia_domestica', 'medida_protetiva'])) > 0;
            if ($restricted) {
                $out[$pauta]['processo'] = ['numero' => null, 'classe' => null, 'sigilo' => 'sigiloso', 'assuntos' => null, 'prioridades' => null];
                continue;
            }
            if ($protection['unknown'] || $unknownPriority) continue;
            $labels = [];
            foreach ($codes as $code) $labels[] = PrioridadesProcessuaisCatalog::labelForCodigo($code);
            $out[$pauta]['processo'] = ['numero' => self::text($row['numero_processo']), 'classe' => null, 'sigilo' => 'publico', 'assuntos' => null, 'prioridades' => $labels];
            $out[$pauta]['detalhes'] = ['alocados' => null, 'partes' => null];
            $public[$pauta] = $row;
        }
        if ($public === []) return $out;
        try {
            $classIds = array_values(array_unique(array_filter(array_column($public, 'classe_id'))));
            $classes = [];
            if ($classIds !== []) {
                $classMarks = implode(',', array_fill(0, count($classIds), '?'));
                $stmt = $this->pdo->prepare("SELECT id, nome FROM classes WHERE id IN ($classMarks)");
                $stmt->execute($classIds);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $class) $classes[(string) $class['id']] = self::text($class['nome']);
            }
            foreach ($public as $pauta => $row) {
                $out[$pauta]['processo']['classe'] = $classes[(string) ($row['classe_id'] ?? '')] ?? null;
            }
        } catch (Throwable $e) { error_log('dashboard agenda [classes]: falha interna.'); }
        try {
            $subjects = (new ProcessoAssuntosRepository($this->pdo))->findByProcessoIds(array_column($public, 'processo_id'));
            foreach ($public as $pauta => $row) {
                $out[$pauta]['processo']['assuntos'] = array_values(array_filter(array_map(static fn($s) => self::text($s['assunto_descricao'] ?? null), $subjects[$row['processo_id']] ?? []), static fn($v) => $v !== null));
            }
        } catch (Throwable $e) { error_log('dashboard agenda [assuntos]: falha interna.'); }
        try {
            $allocated = (new SalaAudienciasPautaAlocadosRepository($this->pdo))->findByPautaIds(array_keys($public));
            foreach ($public as $pauta => $_) {
                $out[$pauta]['detalhes']['alocados'] = array_map(static fn($a) => ['nome' => self::text($a['nome_completo'] ?? null)], $allocated[$pauta] ?? []);
            }
        } catch (Throwable $e) { error_log('dashboard agenda [alocados]: falha interna.'); }
        try {
            $parties = (new SalaAudienciasPautaParteRepository($this->pdo))->listCumprimentosByPautaIds(array_keys($public));
            foreach ($public as $pauta => $_) {
                $out[$pauta]['detalhes']['partes'] = array_map(static fn($p) => ['nome' => self::text($p['nome_parte'] ?? null), 'papel' => self::text($p['tipo_parte'] ?? null), 'cumprimento' => self::text($p['cumprimento'] ?? null)], $parties[$pauta] ?? []);
            }
        } catch (Throwable $e) { error_log('dashboard agenda [partes]: falha interna.'); }
        return $out;
    }

    private static function text(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));
        return $value === '' ? null : $value;
    }
}
