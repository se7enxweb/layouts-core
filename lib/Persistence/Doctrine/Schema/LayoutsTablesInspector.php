<?php

declare(strict_types=1);

namespace Netgen\Layouts\Persistence\Doctrine\Schema;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Column;

use function array_diff;
use function array_filter;
use function array_map;
use function array_values;
use function in_array;
use function mb_strtolower;
use function sprintf;

/**
 * Compares the tables of Exponential Platform Layouts in a database with their current form.
 *
 * Only these tables are read, never the whole database, which can have tables Doctrine cannot read.
 * Projects can hide these tables from Doctrine with the setting "schema_filter". They are found nevertheless.
 */
final class LayoutsTablesInspector
{
    /**
     * Two of the names the tables had before Layouts 1.0.
     */
    private const array EARLIER_TABLE_NAMES = ['ngbm_layout', 'ngbm_block'];

    public function __construct(
        private Connection $connection,
    ) {}

    /**
     * Returns if the database has none of the tables, under no name they ever had.
     */
    public function hasNoTables(): bool
    {
        return $this->findTables([...LayoutsTables::getTableNames(), ...self::EARLIER_TABLE_NAMES]) === [];
    }

    /**
     * Returns if the database has at least one of the tables under its current name.
     */
    public function hasCurrentTables(): bool
    {
        return $this->findTables(LayoutsTables::getTableNames()) !== [];
    }

    /**
     * Returns the tables which do not exist, and the columns which do not exist in the other tables.
     *
     * @return list<string>
     */
    public function getMissingParts(): array
    {
        $tableNames = LayoutsTables::getTableNames();
        $existingTableNames = $this->findTables($tableNames);
        $missingParts = array_values(array_diff($tableNames, $existingTableNames));

        foreach ($existingTableNames as $tableName) {
            // The keys of the list are quoted when PostgreSQL uses the name itself, like "position"
            $existingColumnNames = array_map(
                static fn (Column $column): string => mb_strtolower($column->getName()),
                $this->withAllTables(fn (): array => $this->connection->createSchemaManager()->listTableColumns($tableName)),
            );

            foreach (array_diff(LayoutsTables::getColumnNames($tableName), $existingColumnNames) as $columnName) {
                $missingParts[] = sprintf('%s.%s', $tableName, $columnName);
            }
        }

        return $missingParts;
    }

    /**
     * Returns the statements which create the missing indexes.
     *
     * An index with the same columns in the same order counts, whatever its name is.
     *
     * @return list<string>
     */
    public function getMissingIndexStatements(): array
    {
        $platform = $this->connection->getDatabasePlatform();
        $schema = LayoutsTables::createSchema($platform);
        $statements = [];

        foreach (LayoutsTables::getTableNames() as $tableName) {
            $existingColumns = $this->getIndexedColumns($tableName);

            foreach (LayoutsTables::getIndexes($tableName) as $indexName => $columnNames) {
                if (!in_array($columnNames, $existingColumns, true)) {
                    $statements[] = $platform->getCreateIndexSQL($schema->getTable($tableName)->getIndex($indexName), $tableName);
                }
            }
        }

        return $statements;
    }

    /**
     * Returns the columns of every index of a table. An index for a part of the rows, or one
     * for an expression, is left out, because it does not replace one for the columns.
     *
     * @return list<list<string>>
     */
    private function getIndexedColumns(string $tableName): array
    {
        $platform = $this->connection->getDatabasePlatform();

        // Doctrine does not tell on every database which indexes are for a part of the rows or for an expression
        $query = match (true) {
            $platform instanceof PostgreSQLPlatform => <<<'SQL'
            SELECT i.indexrelid AS index_name, a.attname AS column_name
            FROM pg_index i
            CROSS JOIN LATERAL unnest(i.indkey) WITH ORDINALITY AS k (number, position)
            INNER JOIN pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = k.number
            WHERE i.indrelid = to_regclass(?) AND i.indpred IS NULL AND i.indexprs IS NULL AND i.indisvalid
            ORDER BY i.indexrelid, k.position
            SQL,
            $platform instanceof SQLitePlatform => <<<'SQL'
            SELECT l.name AS index_name, i.name AS column_name
            FROM pragma_index_list(?) l, pragma_index_info(l.name) i
            WHERE l.partial = 0
            ORDER BY l.name, i.seqno
            SQL,
            default => null,
        };

        $indexedColumns = [];

        if ($query !== null) {
            foreach ($this->connection->fetchAllAssociative($query, [$tableName]) as $row) {
                $indexedColumns[$row['index_name']][] = mb_strtolower((string) $row['column_name']);
            }

            return array_values($indexedColumns);
        }

        foreach ($this->withAllTables(fn (): array => $this->connection->createSchemaManager()->listTableIndexes($tableName)) as $index) {
            if (!$index->hasOption('where')) {
                $indexedColumns[] = array_map(mb_strtolower(...), $index->getUnquotedColumns());
            }
        }

        return $indexedColumns;
    }

    /**
     * @param list<string> $tableNames
     *
     * @return list<string>
     */
    private function findTables(array $tableNames): array
    {
        if ($this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            // Finds a table wherever the queries of Layouts find it, in every schema of the search path
            return array_values(
                array_filter(
                    $tableNames,
                    fn (string $tableName): bool => $this->connection->fetchOne('SELECT to_regclass(?)', [$tableName]) !== null,
                ),
            );
        }

        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            // Asks only for these tables: others can have columns without a type, which Doctrine cannot read
            return array_values(
                array_filter(
                    $tableNames,
                    fn (string $tableName): bool => $this->connection->fetchOne(
                        "SELECT name FROM sqlite_master WHERE type = 'table' AND LOWER(name) = ?",
                        [$tableName],
                    ) !== false,
                ),
            );
        }

        $existingTableNames = array_map(
            mb_strtolower(...),
            $this->withAllTables(fn (): array => $this->connection->createSchemaManager()->listTableNames()),
        );

        return array_values(
            array_filter(
                $tableNames,
                static fn (string $tableName): bool => in_array($tableName, $existingTableNames, true),
            ),
        );
    }

    /**
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    private function withAllTables(callable $callback): mixed
    {
        $configuration = $this->connection->getConfiguration();
        $filter = $configuration->getSchemaAssetsFilter();
        $configuration->setSchemaAssetsFilter(static fn (): bool => true);

        try {
            return $callback();
        } finally {
            $configuration->setSchemaAssetsFilter($filter);
        }
    }
}
