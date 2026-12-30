<?php

declare(strict_types=1);

namespace Netgen\Layouts\Persistence\Exponential;

use Closure;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\ParameterType;
use InvalidArgumentException;

use function array_all;
use function array_fill;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function implode;
use function is_array;
use function is_int;
use function sprintf;

/**
 * Rows of the tables of Exponential in an SQL database.
 *
 * @internal
 */
final class SqlRowStorage implements RowStorageInterface
{
    private const string SAVEPOINT = 'exponential_layouts';

    private RowInserterInterface $rowInserter;

    public function __construct(
        private Connection $connection,
        ?RowInserterInterface $rowInserter = null,
    ) {
        $this->rowInserter = $rowInserter ?? new RowInserter($connection);
    }

    public function canHavePlatformTables(): bool
    {
        return true;
    }

    public function find(string $table, array $conditions = [], array $order = [], ?int $limit = null, array $columns = []): array
    {
        [$where, $parameters, $types] = $this->getWhere($conditions);

        $sql = sprintf('SELECT %s FROM %s%s', count($columns) > 0 ? implode(', ', $columns) : '*', $table, $where);

        if (count($order) > 0) {
            $directions = [];
            foreach ($order as $column => $direction) {
                $directions[] = $column . ' ' . $direction;
            }

            $sql .= ' ORDER BY ' . implode(', ', $directions);
        }

        if ($limit !== null) {
            // Not every database knows LIMIT, so the platform object adds what the database needs
            $sql = $this->connection->getDatabasePlatform()->modifyLimitQuery($sql, $limit);
        }

        return $this->connection->executeQuery($sql, $parameters, $types)->fetchAllAssociative();
    }

    public function findDistinct(string $table, string $column): array
    {
        return $this->connection->executeQuery(sprintf('SELECT DISTINCT %s FROM %s', $column, $table))->fetchAllAssociative();
    }

    public function findHighest(string $table, string $column, array $conditions): int
    {
        [$where, $parameters, $types] = $this->getWhere($conditions);

        return (int) $this->connection->fetchOne(sprintf('SELECT MAX(%s) FROM %s%s', $column, $table, $where), $parameters, $types);
    }

    public function findBlockLanguages(array $layoutIds): array
    {
        return $this->connection->executeQuery(
            'SELECT DISTINCT b.layout_id, t.language_code FROM explayouts_block_parameter_translation t'
            . ' INNER JOIN explayouts_block b ON b.id = t.block_id'
            . ' WHERE b.layout_id IN (?) ORDER BY t.language_code ASC',
            [array_values($layoutIds)],
            [ArrayParameterType::INTEGER],
        )->fetchAllAssociative();
    }

    public function findEnabledRulesWithTargets(array $targetTypes): array
    {
        return $this->connection->executeQuery(
            'SELECT r.*, t.target_type, t.target_value FROM explayouts_rule r'
            . ' INNER JOIN explayouts_rule_target t ON t.rule_id = r.id'
            . ' WHERE r.enabled = 1 AND t.target_type IN (?)'
            . ' ORDER BY r.priority DESC, r.id DESC, t.id ASC',
            [array_values($targetTypes)],
            [ArrayParameterType::STRING],
        )->fetchAllAssociative();
    }

    public function readIfTableExists(Closure $read): ?array
    {
        // A failed query ends a running transaction in PostgreSQL, unless there is a savepoint before it
        $inTransaction = $this->connection->isTransactionActive();
        if ($inTransaction) {
            $this->connection->createSavepoint(self::SAVEPOINT);
        }

        try {
            $rows = $read();
        } catch (TableNotFoundException) {
            $rows = null;

            if ($inTransaction) {
                $this->connection->rollbackSavepoint(self::SAVEPOINT);
            }
        } catch (DriverException $e) {
            if ($inTransaction) {
                $this->connection->rollbackSavepoint(self::SAVEPOINT);
            }

            throw $e;
        }

        if ($inTransaction) {
            $this->connection->releaseSavepoint(self::SAVEPOINT);
        }

        return $rows;
    }

    public function insert(string $table, array $row): int
    {
        return $this->rowInserter->insert($table, $row);
    }

    public function insertWithoutId(string $table, array $row): void
    {
        $this->connection->insert($table, $row);
    }

    public function update(string $table, array $conditions, array $values): void
    {
        [$where, $parameters, $types] = $this->getWhere($conditions);

        $assignments = array_map(static fn (string $column): string => $column . ' = ?', array_keys($values));

        $this->connection->executeStatement(
            sprintf('UPDATE %s SET %s%s', $table, implode(', ', $assignments), $where),
            [...array_values($values), ...$parameters],
            [...array_fill(0, count($values), ParameterType::STRING), ...$types],
        );
    }

    public function delete(string $table, array $conditions): void
    {
        if (count($conditions) === 0) {
            throw new InvalidArgumentException(sprintf('Refused to delete every row of "%s".', $table));
        }

        [$where, $parameters, $types] = $this->getWhere($conditions);

        $this->connection->executeStatement(sprintf('DELETE FROM %s%s', $table, $where), $parameters, $types);
    }

    public function lock(string $table, array $conditions, string $column): void
    {
        [$where, $parameters, $types] = $this->getWhere($conditions);

        $this->connection->executeStatement(sprintf('UPDATE %1$s SET %2$s = %2$s%3$s', $table, $column, $where), $parameters, $types);
    }

    public function isTransactionActive(): bool
    {
        return $this->connection->isTransactionActive();
    }

    public function transactional(Closure $changes): void
    {
        $this->connection->isTransactionActive() ? $changes() : $this->connection->transactional($changes);
    }

    /**
     * @param array<string, mixed> $conditions
     *
     * @return array{string, list<mixed>, list<\Doctrine\DBAL\ArrayParameterType|\Doctrine\DBAL\ParameterType>}
     */
    private function getWhere(array $conditions): array
    {
        $expressions = [];
        $parameters = [];
        $types = [];

        foreach ($conditions as $column => $condition) {
            if ($condition === null) {
                $expressions[] = $column . ' IS NULL';

                continue;
            }

            foreach (is_array($condition) ? $condition : ['eq' => $condition] as $operator => $value) {
                $expressions[] = $column . match ($operator) {
                    'eq' => ' = ?',
                    'in' => ' IN (?)',
                    'lt' => ' < ?',
                    'prefix' => ' LIKE ?',
                    default => throw new InvalidArgumentException(sprintf('The operator "%s" is not known.', $operator)),
                };

                $parameters[] = match ($operator) {
                    'in' => array_values($value),
                    // An underscore in the prefix stands for any character, so the caller has to look at the values too
                    'prefix' => $value . '%',
                    default => $value,
                };

                $types[] = match (true) {
                    $operator !== 'in' => ParameterType::STRING,
                    array_all($value, static fn (mixed $id): bool => is_int($id)) => ArrayParameterType::INTEGER,
                    default => ArrayParameterType::STRING,
                };
            }
        }

        return [count($expressions) > 0 ? ' WHERE ' . implode(' AND ', $expressions) : '', $parameters, $types];
    }
}
