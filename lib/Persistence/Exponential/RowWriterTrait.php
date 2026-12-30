<?php

declare(strict_types=1);

namespace Netgen\Layouts\Persistence\Exponential;

use Closure;
use Netgen\Layouts\Exception\Persistence\ReadOnlyStorageException;

use function array_chunk;
use function count;
use function sprintf;

/**
 * Writes rows in one transaction and makes sure that the database holds what was written.
 *
 * @internal
 */
trait RowWriterTrait
{
    private RowStorageInterface $rowStorage;

    private Gateway $gateway;

    /**
     * Makes all of the changes, or none of them. Rows which were read before the change are forgotten.
     *
     * @param \Closure(): void $changes
     */
    private function write(Closure $changes): void
    {
        try {
            $this->rowStorage->transactional($changes);
        } finally {
            $this->gateway->reset();
        }
    }

    /**
     * @param array<string, mixed> $values
     */
    private function updateRow(string $table, int $id, array $values): void
    {
        $this->write(
            function () use ($table, $id, $values): void {
                $this->rowStorage->update($table, ['id' => $id], $values);
                $this->checkRow($table, $id, $values);
            },
        );
    }

    /**
     * MySQL can shorten a value which is too long without an error.
     *
     * @param array<string, mixed> $values
     */
    private function checkRow(string $table, int $id, array $values): void
    {
        $row = $this->fetchRows($table, 'id', [$id])[0] ?? [];
        foreach ($values as $column => $value) {
            if ((string) ($row[$column] ?? '') !== (string) $value) {
                throw ReadOnlyStorageException::cannotStore(sprintf('the database cannot hold the value of "%s"', $column));
            }
        }
    }

    /**
     * Inserts the copy of the row with the provided values changed, and returns its ID.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $values
     */
    private function insertCopy(string $table, array $row, array $values): int
    {
        $row = $values + $row;
        unset($row['id']);

        return $this->rowStorage->insert($table, $row);
    }

    /**
     * @param int[] $values
     * @param array<string, string> $order
     *
     * @return array<int, array<string, mixed>>
     */
    private function fetchRows(string $table, string $column, array $values, array $order = ['id' => 'ASC']): array
    {
        if (count($values) === 0) {
            return [];
        }

        $rows = [];
        foreach (array_chunk($values, 500) as $chunk) {
            $rows = [...$rows, ...$this->rowStorage->find($table, [$column => ['in' => $chunk]], $order)];
        }

        return $rows;
    }

    /**
     * @param int[] $values
     */
    private function deleteRows(string $table, string $column, array $values): void
    {
        foreach (array_chunk($values, 500) as $chunk) {
            $this->rowStorage->delete($table, [$column => ['in' => $chunk]]);
        }
    }
}
