<?php

declare(strict_types=1);

namespace Netgen\Layouts\Persistence\Exponential;

use Closure;

/**
 * Rows of the tables of Exponential, in the database in which Exponential keeps them.
 *
 * Conditions are a list of columns which all have to match. The condition of a column is the value, or an operator with
 * its value: ['in' => [1, 2]], ['lt' => 5] or ['prefix' => 'text']. The value null finds the rows without a value.
 * The order is a list of columns with ASC or DESC.
 *
 * @internal
 */
interface RowStorageInterface
{
    /**
     * Returns if the database can have the tables of the platform next to those of Exponential.
     */
    public function canHavePlatformTables(): bool;

    /**
     * @param array<string, mixed> $conditions
     * @param array<string, string> $order
     * @param string[] $columns All columns if it is empty
     *
     * @return array<int, array<string, mixed>>
     */
    public function find(string $table, array $conditions = [], array $order = [], ?int $limit = null, array $columns = []): array;

    /**
     * Returns the different values of the column, each in a row of its own.
     *
     * @return array<int, array<string, mixed>>
     */
    public function findDistinct(string $table, string $column): array;

    /**
     * Returns the highest value of the column, or 0 if there is no row.
     *
     * @param array<string, mixed> $conditions
     */
    public function findHighest(string $table, string $column, array $conditions): int;

    /**
     * Returns the languages to which the blocks of the layouts are translated, ordered by language.
     *
     * @param int[] $layoutIds
     *
     * @return array<int, array<string, mixed>> The columns are layout_id and language_code
     */
    public function findBlockLanguages(array $layoutIds): array;

    /**
     * Returns the enabled rules with those of their targets which have one of the types, a row for each target, in the
     * order in which Exponential tries the rules.
     *
     * @param string[] $targetTypes
     *
     * @return array<int, array<string, mixed>> All columns of the rule, and the type and the value of the target
     */
    public function findEnabledRulesWithTargets(array $targetTypes): array;

    /**
     * Returns the rows which are read by the closure, or null if their table does not exist. An active transaction
     * goes on in both cases.
     *
     * @param \Closure(): array<int, array<string, mixed>> $read
     *
     * @return array<int, array<string, mixed>>|null
     */
    public function readIfTableExists(Closure $read): ?array;

    /**
     * Inserts a row into a table whose rows have an ID, and returns the ID.
     *
     * @param array<string, mixed> $row
     */
    public function insert(string $table, array $row): int;

    /**
     * Inserts a row whose ID, if it has one, is not needed.
     *
     * @param array<string, mixed> $row
     */
    public function insertWithoutId(string $table, array $row): void;

    /**
     * @param array<string, mixed> $conditions
     * @param array<string, mixed> $values
     */
    public function update(string $table, array $conditions, array $values): void;

    /**
     * @param array<string, mixed> $conditions
     */
    public function delete(string $table, array $conditions): void;

    /**
     * Holds back others who want to change the same rows until the end of the transaction. The column is not changed.
     *
     * What was read before in the transaction can be outdated afterwards, so it has to be read again.
     *
     * @param array<string, mixed> $conditions
     */
    public function lock(string $table, array $conditions, string $column): void;

    public function isTransactionActive(): bool;

    /**
     * Makes all of the changes, or none of them, in the active transaction or in one of its own.
     *
     * @param \Closure(): void $changes
     */
    public function transactional(Closure $changes): void;
}
