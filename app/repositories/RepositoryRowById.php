<?php
declare(strict_types=1);

/** Update, delete and find by primary id shared by mirrored repositories. */
trait RepositoryRowById
{
    private function updateAllowedColumns(string $id, array $payload, array $allowed): bool
    {
        $set = [];
        $params = [':id' => $id];
        foreach ($allowed as $column) {
            if (!array_key_exists($column, $payload)) {
                continue;
            }
            $set[] = "`{$column}` = :{$column}";
            $params[":{$column}"] = $payload[$column];
        }
        if ($set === []) {
            return false;
        }
        $set[] = '`updated_at` = NOW()';
        $statement = $this->connection->prepare(sprintf(
            'UPDATE `%s` SET %s WHERE `id` = :id LIMIT 1',
            $this->table,
            implode(', ', $set)
        ));
        foreach ($params as $name => $value) {
            $statement->bindValue($name, $value);
        }
        $statement->execute();

        return $statement->rowCount() > 0;
    }

    private function deleteByPrimaryId(string $id): bool
    {
        $statement = $this->connection->prepare(sprintf('DELETE FROM `%s` WHERE `id` = :id LIMIT 1', $this->table));
        $statement->bindValue(':id', $id);
        $statement->execute();

        return $statement->rowCount() > 0;
    }

    private function findByPrimaryId(string $id): ?array
    {
        $statement = $this->connection->prepare(sprintf('SELECT * FROM `%s` WHERE `id` = :id LIMIT 1', $this->table));
        $statement->bindValue(':id', $id);
        $statement->execute();
        $result = $statement->fetch(PDO::FETCH_ASSOC);

        return $result === false ? null : $result;
    }
}
