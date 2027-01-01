<?php

declare(strict_types=1);

namespace Netgen\Layouts\Persistence\Doctrine\QueryHandler;

use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Types\Types;
use Netgen\Layouts\Persistence\Values\Status;

use function array_key_exists;
use function array_values;
use function implode;
use function is_int;
use function is_string;
use function serialize;

trait QueryHandlerTrait
{
    /**
     * Applies ID condition to the query.
     */
    private function applyIdCondition(
        QueryBuilder $query,
        int|string $id,
        string $idColumn = 'id',
        string $uuidColumn = 'uuid',
        string $idParamName = 'id',
        string $uuidParamName = 'uuid',
    ): void {
        $isUuid = is_string($id);

        $query->andWhere(
            $isUuid ?
                $query->expr()->eq($uuidColumn, ':' . $uuidParamName) :
                $query->expr()->eq($idColumn, ':' . $idParamName),
        )->setParameter(
            $isUuid ? $uuidParamName : $idParamName,
            $id,
            $isUuid ? Types::STRING : Types::INTEGER,
        );
    }

    /**
     * Applies status condition to the query.
     */
    private function applyStatusCondition(
        QueryBuilder $query,
        Status $status,
        string $statusColumn = 'status',
        string $paramName = 'status',
    ): void {
        $query->andWhere($query->expr()->eq($statusColumn, ':' . $paramName))
            ->setParameter($paramName, $status->value, Types::INTEGER);
    }

    /**
     * Selects each row once. The columns include one with a long text.
     *
     * Oracle cannot compare long texts, so there the method fetchRows() leaves out the repeated rows. Use this
     * with a limit only if the query finds no row twice.
     */
    private function selectDistinct(QueryBuilder $query, string ...$columns): QueryBuilder
    {
        return $query->select(($this->isOracle() ? '' : 'DISTINCT ') . implode(', ', $columns));
    }

    /**
     * Returns all rows of the query, with the names of the columns which can be without a value.
     *
     * Oracle knows no difference between an empty text and no value, and its driver returns an empty text for both.
     *
     * @return array<int, array<string, mixed>>
     */
    private function fetchRows(QueryBuilder $query, string ...$nullableColumns): array
    {
        $rows = $query->fetchAllAssociative();

        if (!$this->isOracle()) {
            return $rows;
        }

        $distinctRows = [];
        foreach ($rows as $row) {
            foreach ($nullableColumns as $column) {
                if (array_key_exists($column, $row) && $row[$column] === '') {
                    $row[$column] = null;
                }
            }

            $distinctRows[serialize($row)] = $row;
        }

        return array_values($distinctRows);
    }

    private function isOracle(): bool
    {
        return $this->connection->getDatabasePlatform() instanceof OraclePlatform;
    }

    /**
     * Applies offset and limit to the query.
     */
    private function applyOffsetAndLimit(QueryBuilder $query, ?int $offset, ?int $limit): void
    {
        $query->setFirstResult($offset ?? 0);

        if (is_int($limit) && $limit > 0) {
            $query->setMaxResults($limit);
        }
    }
}
