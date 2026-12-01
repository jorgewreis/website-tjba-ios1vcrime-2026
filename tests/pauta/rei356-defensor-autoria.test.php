<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/services/SalaAudienciasPautaService.php';

final class Rei356Sqlite extends PDO
{
    public function __construct()
    {
        parent::__construct('sqlite::memory:');
        $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->exec('CREATE TABLE partes (id TEXT PRIMARY KEY, cpf TEXT, nome_completo TEXT, sexo TEXT, data_nascimento TEXT, profissao TEXT, criado_por TEXT, created_at TEXT, updated_at TEXT)');
        $this->exec('CREATE TABLE dashboard2_metric_coverage (metric_key TEXT PRIMARY KEY, coverage_started_at_utc TEXT)');
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare($this->adapt($query), $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $query = $this->adapt($query);
        if ($fetchMode === null) {
            return parent::query($query);
        }

        return parent::query($query, $fetchMode, ...$fetchModeArgs);
    }

    private function adapt(string $query): string
    {
        $query = str_replace('INSERT IGNORE INTO', 'INSERT OR IGNORE INTO', $query);
        $query = str_replace('UTC_TIMESTAMP(6)', "'2026-12-01 02:00:00.000000'", $query);

        return preg_replace('/\bNOW\(\)/', "'2026-12-01 02:00:00'", $query) ?? $query;
    }
}

function rei356Normalize(PDO $db, array $payload, string $tipo, ?string $usuarioId): array
{
    $service = new SalaAudienciasPautaService($db);
    $method = new ReflectionMethod(SalaAudienciasPautaService::class, 'normalizeDefensorPayloadForSave');
    $method->invokeArgs($service, [&$payload, $tipo, $usuarioId]);

    return $payload;
}

$db = new Rei356Sqlite();
$publico = rei356Normalize($db, [
    'tipo_defensor' => 'publico',
    'defensor_publico_id' => 'outro',
    'defensor_publico_outro' => 'Maria Defensora Publica',
], 'reu', 'USER-356');
$row = $db->query("SELECT criado_por, profissao FROM partes WHERE criado_por = 'USER-356'")->fetch(PDO::FETCH_ASSOC);
if ($row === false || $row['profissao'] !== 'Defensor Público' || $publico['defensor_publico_id'] === 'outro' || $publico['defensor_publico_id'] === '') {
    throw new RuntimeException('Defensor público criado por "outro" ficou sem autoria.');
}

$privado = rei356Normalize($db, [
    'tipo_defensor' => 'privado',
    'defensor_privado_id' => 'outro',
    'defensor_privado_outro' => 'Joao Advogado Particular',
], 'vitima', 'USER-357');
$advogado = $db->query("SELECT profissao FROM partes WHERE criado_por = 'USER-357'")->fetch(PDO::FETCH_ASSOC);
if ($advogado === false || $advogado['profissao'] !== 'Advogado' || $privado['defensor_privado_id'] === 'outro') {
    throw new RuntimeException('Defensor privado criado por "outro" ficou sem autoria.');
}

echo "PASS autoria do defensor criado pela pauta\n";
