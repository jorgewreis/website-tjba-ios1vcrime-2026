<?php
declare(strict_types=1);

require_once __DIR__ . '/../helpers/OficiosCartorioTipos.php';

final class OficiosCartorioFluxosRepository
{
    public function __construct(private PDO $connection, private string $table = 'oficios_cartorio_fluxos')
    {
    }

    /** @return array<string,string> Mapeia somente exceções; ausência significa CCM. */
    public function excecoes(): array
    {
        $rows = $this->connection->query(sprintf('SELECT `tipo_oficio` FROM `%s` ORDER BY `tipo_oficio`', $this->table))
            ->fetchAll(PDO::FETCH_COLUMN);
        $validos = OficiosCartorioTipos::lista();
        $result = [];
        foreach ($rows as $tipo) {
            $tipo = (string) $tipo;
            if (in_array($tipo, $validos, true)) {
                $result[$tipo] = 'cartorio';
            }
        }
        return $result;
    }

    public function fluxoPara(string $tipo): string
    {
        try {
            $stmt = $this->connection->prepare(sprintf('SELECT 1 FROM `%s` WHERE `tipo_oficio` = :tipo LIMIT 1', $this->table));
            $stmt->execute([':tipo' => $tipo]);
            return $stmt->fetchColumn() !== false ? 'cartorio' : 'ccm';
        } catch (PDOException $exception) {
            $driverCode = (int) ($exception->errorInfo[1] ?? 0);
            if ($exception->getCode() === '42S02' || $driverCode === 1146) {
                return 'ccm';
            }
            throw $exception;
        }
    }

    /** @param list<string> $excecoes */
    public function salvarExcecoes(array $excecoes): void
    {
        $validos = OficiosCartorioTipos::lista();
        $excecoes = array_values(array_unique($excecoes));
        foreach ($excecoes as $tipo) {
            if (!in_array($tipo, $validos, true)) {
                throw new InvalidArgumentException('Tipo de ofício inválido.');
            }
        }

        $this->connection->beginTransaction();
        try {
            $this->connection->exec(sprintf('DELETE FROM `%s`', $this->table));
            $stmt = $this->connection->prepare(sprintf('INSERT INTO `%s` (`tipo_oficio`) VALUES (:tipo)', $this->table));
            foreach ($excecoes as $tipo) {
                $stmt->execute([':tipo' => $tipo]);
            }
            $this->connection->commit();
        } catch (Throwable $exception) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }
    }
}
