<?php
declare(strict_types=1);

namespace DRESeo\Test\Integration\Double;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

/**
 * A DBAL connection (pass it as DriverManager's `wrapperClass`) that runs
 * another worker's statements at the one moment a race needs them: right
 * after a read, or right after an insert collides. Each hook runs once.
 */
class InterleavingConnection extends Connection
{
    /** Runs after the next fetchAllAssociative(), before its rows are returned. */
    public ?\Closure $afterRead = null;

    /** Runs when the next insert() collides, before the collision is thrown. */
    public ?\Closure $onInsertConflict = null;

    /**
     * @param array<int|string,mixed> $params
     * @param array<int|string,mixed> $types
     * @return list<array<string,mixed>>
     */
    public function fetchAllAssociative(string $query, array $params = [], array $types = []): array
    {
        $rows = parent::fetchAllAssociative($query, $params, $types);
        $hook = $this->afterRead;
        $this->afterRead = null;
        if ($hook !== null) {
            $hook();
        }
        return $rows;
    }

    /**
     * @param string $table
     * @param array<string,mixed> $data
     * @param array<int|string,mixed> $types
     * @return int|string
     */
    public function insert($table, array $data, array $types = [])
    {
        try {
            return parent::insert($table, $data, $types);
        } catch (UniqueConstraintViolationException $e) {
            $hook = $this->onInsertConflict;
            $this->onInsertConflict = null;
            if ($hook !== null) {
                $hook();
            }
            throw $e;
        }
    }
}
