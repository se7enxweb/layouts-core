<?php

declare(strict_types=1);

namespace Netgen\Layouts\Persistence\Exponential;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Netgen\Layouts\Exception\Persistence\ReadOnlyStorageException;
use Ramsey\Uuid\Uuid;

use function array_chunk;
use function array_column;
use function array_fill;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function implode;
use function max;
use function sprintf;
use function time;

/**
 * Writes to the tables of Exponential Layouts, in the same way in which its own editor writes to them:
 *
 * - The draft is a layout row of its own, with the identifier of the published layout and an ID of its own. Publishing
 *   replaces the content of the published row, which keeps its ID, as rules and linked zones refer to it.
 * - The rows of zones, blocks and collections are copied under new IDs. Blocks keep their UUID.
 * - The version which a publish replaces is kept in a table of its own, see LayoutVersions.
 *
 * Rows are copied with all of their columns, as other versions of the extension can have other columns. Every method
 * runs in the transaction which is active, or in one of its own.
 *
 * @internal
 */
final class LayoutWriter
{
    private const MAX_IDS = 500;

    private Connection $connection;

    private Gateway $gateway;

    private ChangeNotifier $changeNotifier;

    private LayoutVersions $layoutVersions;

    public function __construct(
        Connection $connection,
        Gateway $gateway,
        ?ChangeNotifier $changeNotifier = null,
        ?LayoutVersions $layoutVersions = null
    ) {
        $this->connection = $connection;
        $this->gateway = $gateway;
        $this->changeNotifier = $changeNotifier ?? new ChangeNotifier($connection, $gateway);
        $this->layoutVersions = $layoutVersions ?? new LayoutVersions($connection, $gateway);
    }

    /**
     * @param array<string, mixed> $publishedRow
     */
    public function createDraft(array $publishedRow): void
    {
        $this->write(
            function () use ($publishedRow): void {
                $this->lockLayout((int) $publishedRow['id']);
                [$zoneRows, $blockRows] = $this->loadContent($publishedRow);

                $draftId = $this->insertCopy(
                    'explayouts_layout',
                    $publishedRow,
                    ['status' => Gateway::STATUS_DRAFT, 'modified' => time()],
                );

                $this->copyContent($zoneRows, $blockRows, $draftId, Gateway::STATUS_DRAFT);
            },
        );
    }

    /**
     * @param array<string, mixed> $draftRow
     * @param array<string, mixed>|null $publishedRow
     */
    public function publish(array $draftRow, ?array $publishedRow): void
    {
        $this->write(
            function () use ($draftRow, $publishedRow): void {
                $this->lockLayout((int) ($publishedRow ?? $draftRow)['id']);
                $this->refuseWaitingRules((string) $draftRow['identifier']);
                $this->changeNotifier->layoutPublished((string) $draftRow['identifier']);
                [$zoneRows, $blockRows] = $this->loadContent($draftRow);

                if ($publishedRow === null) {
                    $this->publishFirstDraft((int) $draftRow['id']);

                    return;
                }

                $this->layoutVersions->keep((int) $publishedRow['id']);

                $values = $draftRow;
                unset($values['id'], $values['identifier'], $values['created']);

                // A draft made by an older version of the extension does not know the description
                if (!isset($values['description'])) {
                    unset($values['description']);
                }

                $this->connection->update(
                    'explayouts_layout',
                    ['status' => Gateway::STATUS_PUBLISHED, 'modified' => time()] + $values,
                    ['id' => (int) $publishedRow['id']],
                );

                $this->deleteContent($publishedRow);
                $this->copyContent($zoneRows, $blockRows, (int) $publishedRow['id'], Gateway::STATUS_PUBLISHED);
                $this->deleteDraft($draftRow);
            },
        );
    }

    /**
     * Makes a draft from an old version of the published layout, which must not have a draft.
     *
     * The name and if the layout is shared stay as they are now, since other layouts can already have the name or can
     * use the zones. A link to a zone which does not exist any more is left out.
     *
     * @param array<string, mixed> $document Content of the version
     * @param array<string, mixed> $publishedRow
     */
    public function restoreVersion(array $document, array $publishedRow): void
    {
        $this->write(
            function () use ($document, $publishedRow): void {
                $this->lockLayout((int) $publishedRow['id']);

                $draftId = $this->insertCopy(
                    'explayouts_layout',
                    $document['layout'],
                    [
                        'identifier' => $publishedRow['identifier'],
                        'name' => $publishedRow['name'],
                        'shared' => $publishedRow['shared'] ?? 0,
                        'created' => $publishedRow['created'],
                        'modified' => time(),
                        'status' => Gateway::STATUS_DRAFT,
                    ],
                );

                $newIds = ['layout' => [(int) $document['layout']['id'] => $draftId]];
                foreach (LayoutVersionRows::PARTS as $part => [$table, $column, $parentPart]) {
                    $rows = $part === 'blocks' ? $this->sortByParent($document[$part]) : $document[$part];

                    if ($part === 'block_translations' && !$this->gateway->hasTranslationTable()) {
                        $rows = [];
                    }

                    foreach ($rows as $row) {
                        // Rows which belong to nothing are left out
                        $parentId = $newIds[$parentPart][(int) $row[$column]] ?? null;
                        $containerId = $part === 'blocks' && (int) $row['parent_id'] > 0 ? $newIds['blocks'][(int) $row['parent_id']] ?? null : 0;
                        if ($parentId === null || $containerId === null) {
                            continue;
                        }

                        $values = [$column => $parentId];

                        if ($part === 'zones' && !$this->isLinkValid($row)) {
                            $values += ['linked_layout_id' => null, 'linked_zone_identifier' => null];
                        }

                        if ($part === 'blocks') {
                            $values += ['layout_id' => $draftId, 'parent_id' => $containerId];
                        }

                        if (isset($row['status'])) {
                            $values['status'] = Gateway::STATUS_DRAFT;
                        }

                        $newIds[$part][(int) $row['id']] = $this->insertCopy($table, $row, $values);
                    }
                }
            },
        );
    }

    /**
     * @param array<string, mixed> $draftRow
     */
    public function deleteDraft(array $draftRow): void
    {
        $this->write(
            function () use ($draftRow): void {
                $draftId = (int) $draftRow['id'];

                // Nothing should refer to the draft, but Exponential makes sure of it too
                $this->connection->executeStatement('UPDATE explayouts_rule SET enabled = 0 WHERE layout_id = ?', [$draftId]);
                $this->connection->executeStatement(
                    'UPDATE explayouts_zone SET linked_layout_id = NULL, linked_zone_identifier = NULL WHERE linked_layout_id = ?',
                    [$draftId],
                );

                $this->deleteContent($draftRow);
                $this->connection->delete('explayouts_layout', ['id' => $draftId]);
            },
        );
    }

    /**
     * @param array<string, mixed> $values
     */
    public function updateLayout(int $layoutId, array $values): void
    {
        $this->updateRow('explayouts_layout', $layoutId, $values);
    }

    /**
     * @param array<string, mixed> $blockRow
     * @param array<string, mixed> $values
     */
    public function updateBlock(array $blockRow, array $values): void
    {
        $this->updateRow('explayouts_block', (int) $blockRow['id'], $values);
    }

    /**
     * @param array<string, mixed> $blockRow
     * @param array<string, string> $parameters
     */
    public function updateBlockParameters(array $blockRow, array $parameters): void
    {
        $this->write(
            function () use ($blockRow, $parameters): void {
                $blockId = (int) $blockRow['id'];
                $this->lockLayout((int) $blockRow['layout_id']);

                $storedIds = array_column($this->fetchRows('explayouts_block_parameter', 'block_id', [$blockId]), 'id', 'name');

                foreach ($parameters as $name => $value) {
                    isset($storedIds[$name]) ?
                        $this->connection->update('explayouts_block_parameter', ['value' => $value], ['id' => (int) $storedIds[$name]]) :
                        $this->connection->insert('explayouts_block_parameter', ['block_id' => $blockId, 'name' => $name, 'value' => $value]);
                }

                // MySQL can shorten a value which is too long without an error
                $storedValues = array_column($this->fetchRows('explayouts_block_parameter', 'block_id', [$blockId]), 'value', 'name');
                foreach ($parameters as $name => $value) {
                    if (($storedValues[$name] ?? null) !== $value) {
                        throw ReadOnlyStorageException::cannotStore(sprintf('the database cannot hold the value of "%s"', $name));
                    }
                }
            },
        );
    }

    /**
     * Stores the settings of a block and of its items, together with the copy for older versions of the extension.
     *
     * @param array<string, mixed> $blockRow
     * @param array<string, mixed> $values
     * @param array<int, array<string, mixed>> $itemValues Values by the ID of the item
     * @param string|null $copy The copy, or null if there must not be one
     */
    public function updateBlockSettings(array $blockRow, array $values, array $itemValues, ?string $copy): void
    {
        $this->write(
            function () use ($blockRow, $values, $itemValues, $copy): void {
                $blockId = (int) $blockRow['id'];
                $this->lockLayout((int) $blockRow['layout_id']);

                if (count($values) > 0) {
                    $this->updateRow('explayouts_block', $blockId, $values);
                }

                foreach ($itemValues as $itemId => $columns) {
                    $this->updateRow('explayouts_collection_item', $itemId, $columns);
                }

                $copy !== null ?
                    $this->updateBlockParameters($blockRow, [BlockSettings::PARAMETER => $copy]) :
                    $this->connection->delete('explayouts_block_parameter', ['block_id' => $blockId, 'name' => BlockSettings::PARAMETER]);
            },
        );
    }

    /**
     * Makes all of the changes, or none of them. Rows which were read before the change are forgotten.
     *
     * @param \Closure(): void $changes
     */
    private function write(Closure $changes): void
    {
        try {
            $this->connection->isTransactionActive() ? $changes() : $this->connection->transactional($changes);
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
                $this->connection->update($table, $values, ['id' => $id]);

                $row = $this->fetchRows($table, 'id', [$id])[0] ?? [];
                foreach ($values as $column => $value) {
                    if ((string) ($row[$column] ?? '') !== (string) $value) {
                        throw ReadOnlyStorageException::cannotStore(sprintf('the database cannot hold the value of "%s"', $column));
                    }
                }
            },
        );
    }

    /**
     * Exponential activates the rules which wait for the layout after it checks the other rules of the page. It does
     * so for a layout which is published here too, if its version looks for such layouts.
     */
    private function refuseWaitingRules(string $identifier): void
    {
        $isRead = $this->changeNotifier->isRead();
        if ($isRead && $this->changeNotifier->isUpToDate()) {
            return;
        }

        foreach ($this->gateway->loadRules() as $ruleRow) {
            if ((int) $ruleRow['enabled'] === 0 && (string) ($ruleRow['activate_with_layout'] ?? '') === $identifier) {
                throw ReadOnlyStorageException::cannotStore(
                    sprintf(
                        $isRead ?
                            'mapping %d is waiting for this layout, but Exponential did not react to the last published layout yet. It does so with the next request which it serves' :
                            'mapping %d is waiting for this layout and is activated only when the layout is published in Exponential. A newer version of its extension "explayouts" activates it from here too',
                        $ruleRow['id'],
                    ),
                );
            }
        }
    }

    /**
     * The draft of a layout which was never published becomes the published layout, with the same IDs.
     */
    private function publishFirstDraft(int $layoutId): void
    {
        $this->connection->update('explayouts_layout', ['status' => Gateway::STATUS_PUBLISHED, 'modified' => time()], ['id' => $layoutId]);

        $zoneIds = $this->getIds($this->fetchRows('explayouts_zone', 'layout_id', [$layoutId]));
        $blockRows = $this->fetchRows('explayouts_block', 'zone_id', $zoneIds);
        $this->addMissingUuids($blockRows);

        foreach (['explayouts_zone' => $zoneIds, 'explayouts_block' => $this->getIds($blockRows)] as $table => $ids) {
            foreach ($ids as $id) {
                $this->connection->update($table, ['status' => Gateway::STATUS_PUBLISHED], ['id' => $id]);
            }
        }
    }

    /**
     * Returns if the zone is not linked, or linked to a zone of a layout which is published and shared.
     *
     * @param array<string, mixed> $zoneRow
     */
    private function isLinkValid(array $zoneRow): bool
    {
        $layoutId = (int) ($zoneRow['linked_layout_id'] ?? 0);
        $zoneIdentifier = (string) ($zoneRow['linked_zone_identifier'] ?? '');
        if ($layoutId <= 0 || $zoneIdentifier === '') {
            return true;
        }

        $layoutRow = $this->fetchRows('explayouts_layout', 'id', [$layoutId])[0] ?? null;

        return $layoutRow !== null
            && (int) $layoutRow['status'] === Gateway::STATUS_PUBLISHED
            && (bool) ($layoutRow['shared'] ?? false)
            && $this->gateway->loadLayoutZone($layoutId, $zoneIdentifier, Gateway::STATUS_PUBLISHED) !== null;
    }

    /**
     * Returns the blocks with every container before the blocks which are in it. Blocks without their container are
     * left out.
     *
     * @param array<int, array<string, mixed>> $blockRows
     *
     * @return array<int, array<string, mixed>>
     */
    private function sortByParent(array $blockRows): array
    {
        $childRows = [];
        foreach ($blockRows as $blockRow) {
            $childRows[max(0, (int) $blockRow['parent_id'])][] = $blockRow;
        }

        $sortedRows = $childRows[0] ?? [];
        for ($i = 0; $i < count($sortedRows); ++$i) {
            $sortedRows = [...$sortedRows, ...$childRows[(int) $sortedRows[$i]['id']] ?? []];
        }

        return $sortedRows;
    }

    /**
     * Returns the zones of the layout and the blocks in them.
     *
     * @param array<string, mixed> $layoutRow
     *
     * @return array{array<int, array<string, mixed>>, array<int, array<string, mixed>>}
     */
    private function loadContent(array $layoutRow): array
    {
        $status = (int) $layoutRow['status'];
        $zoneRows = $this->filterStatus(
            $this->fetchRows('explayouts_zone', 'layout_id', [(int) $layoutRow['id']], 'position ASC, id ASC'),
            $status,
        );

        return [$zoneRows, $this->loadBlockTree($zoneRows, $status)];
    }

    /**
     * Copies the zones, with their links and their blocks, to the layout which does not have any.
     *
     * @param array<int, array<string, mixed>> $zoneRows
     * @param array<int, array<string, mixed>> $blockRows Containers are before the blocks which are in them
     */
    private function copyContent(array $zoneRows, array $blockRows, int $targetLayoutId, int $targetStatus): void
    {
        $this->addMissingUuids($blockRows);

        $zoneIds = [];
        foreach ($zoneRows as $zoneRow) {
            $zoneId = (int) $zoneRow['id'];

            // A zone is linked only if both the layout and the zone are set
            if ((int) ($zoneRow['linked_layout_id'] ?? 0) <= 0 || (string) ($zoneRow['linked_zone_identifier'] ?? '') === '') {
                unset($zoneRow['linked_layout_id'], $zoneRow['linked_zone_identifier']);
            }

            $zoneIds[$zoneId] = $this->insertCopy('explayouts_zone', $zoneRow, ['layout_id' => $targetLayoutId, 'status' => $targetStatus]);
        }

        $blockIds = [];
        $blockZoneIds = [];
        foreach ($blockRows as $blockRow) {
            $blockId = (int) $blockRow['id'];
            $parentId = (int) $blockRow['parent_id'];

            // Nested blocks belong to the zone of their container
            $blockZoneIds[$blockId] = $parentId > 0 ? $blockZoneIds[$parentId] : $zoneIds[(int) $blockRow['zone_id']];

            $blockIds[$blockId] = $this->insertCopy(
                'explayouts_block',
                $blockRow,
                [
                    'layout_id' => $targetLayoutId,
                    'zone_id' => $blockZoneIds[$blockId],
                    'parent_id' => $parentId > 0 ? $blockIds[$parentId] : 0,
                    'placeholder' => $parentId > 0 ? $blockRow['placeholder'] : '',
                    'status' => $targetStatus,
                ],
            );
        }

        $sourceBlockIds = array_keys($blockIds);
        $this->copyRows('explayouts_block_parameter', $this->fetchRows('explayouts_block_parameter', 'block_id', $sourceBlockIds), 'block_id', $blockIds);
        $this->copyRows('explayouts_block_parameter_translation', $this->gateway->loadBlockTranslationRows($sourceBlockIds), 'block_id', $blockIds);

        $collectionIds = $this->copyRows(
            'explayouts_collection',
            $this->fetchRows('explayouts_collection', 'block_id', $sourceBlockIds),
            'block_id',
            $blockIds,
            ['status' => $targetStatus],
        );

        foreach (['explayouts_collection_query', 'explayouts_collection_item'] as $table) {
            $this->copyRows($table, $this->fetchRows($table, 'collection_id', array_keys($collectionIds)), 'collection_id', $collectionIds);
        }
    }

    /**
     * Deletes the zones of the layout with everything that belongs to them.
     *
     * @param array<string, mixed> $layoutRow
     */
    private function deleteContent(array $layoutRow): void
    {
        $status = (int) $layoutRow['status'];
        $zoneIds = $this->getIds($this->filterStatus($this->fetchRows('explayouts_zone', 'layout_id', [(int) $layoutRow['id']]), $status));
        $blockIds = $this->getIds($this->filterStatus($this->fetchRows('explayouts_block', 'zone_id', $zoneIds), $status));
        $collectionIds = $this->getIds($this->fetchRows('explayouts_collection', 'block_id', $blockIds));

        $this->deleteRows('explayouts_collection_item', 'collection_id', $collectionIds);
        $this->deleteRows('explayouts_collection_query', 'collection_id', $collectionIds);
        $this->deleteRows('explayouts_collection', 'id', $collectionIds);

        $translationRows = $this->gateway->loadBlockTranslationRows($blockIds);
        if (count($translationRows) > 0) {
            $this->deleteRows('explayouts_block_parameter_translation', 'id', $this->getIds($translationRows));
        }

        $this->deleteRows('explayouts_block_parameter', 'block_id', $blockIds);
        $this->deleteRows('explayouts_block', 'id', $blockIds);
        $this->deleteRows('explayouts_zone', 'id', $zoneIds);
    }

    /**
     * Returns the blocks of provided zones, every container before the blocks which are in it.
     *
     * @param array<int, array<string, mixed>> $zoneRows
     *
     * @return array<int, array<string, mixed>>
     */
    private function loadBlockTree(array $zoneRows, int $status): array
    {
        $zoneBlockRows = $this->filterStatus(
            $this->fetchRows('explayouts_block', 'zone_id', $this->getIds($zoneRows), 'position ASC, id ASC'),
            $status,
        );

        $levelRows = [];
        foreach ($zoneBlockRows as $blockRow) {
            if ((int) $blockRow['parent_id'] <= 0) {
                $levelRows[] = $blockRow;
            }
        }

        $blockRows = [];
        while (count($levelRows) > 0) {
            foreach ($levelRows as $blockRow) {
                $blockRows[(int) $blockRow['id']] = $blockRow;
            }

            // Every block has a single parent, so a block is never found twice
            $levelRows = $this->filterStatus(
                $this->fetchRows('explayouts_block', 'parent_id', $this->getIds($levelRows), 'position ASC, id ASC'),
                $status,
            );
        }

        foreach ($zoneBlockRows as $blockRow) {
            if (!isset($blockRows[(int) $blockRow['id']])) {
                throw ReadOnlyStorageException::cannotStore(
                    sprintf('block %d is inside of a container which does not exist any more and would be lost', $blockRow['id']),
                );
            }
        }

        return array_values($blockRows);
    }

    /**
     * Blocks made by older versions of the extension do not have a UUID. Exponential adds it to the source before it
     * copies the block, so the block is the same one in the draft and in the published layout.
     *
     * @param array<int, array<string, mixed>> $blockRows
     */
    private function addMissingUuids(array &$blockRows): void
    {
        foreach ($blockRows as &$blockRow) {
            // The column does not exist in older versions of the extension
            if (isset($blockRow['uuid']) && $blockRow['uuid'] === '') {
                $blockRow['uuid'] = Uuid::uuid4()->toString();
                $this->connection->update('explayouts_block', ['uuid' => $blockRow['uuid']], ['id' => (int) $blockRow['id']]);
            }
        }
    }

    /**
     * Holds back others who want to change the same layout until the end of the transaction.
     */
    private function lockLayout(int $layoutId): void
    {
        $this->connection->executeStatement('UPDATE explayouts_layout SET modified = modified WHERE id = ?', [$layoutId]);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @param array<int, int> $newIds IDs of copied rows to which the rows belong, by the ID of the source row
     * @param array<string, mixed> $values
     *
     * @return array<int, int> IDs of new rows by the ID of the source row
     */
    private function copyRows(string $table, array $rows, string $column, array $newIds, array $values = []): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $ids[(int) $row['id']] = $this->insertCopy($table, $row, [$column => $newIds[(int) $row[$column]]] + $values);
        }

        return $ids;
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

        // The names of sequences are not known in PostgreSQL
        if ($this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            return (int) $this->connection->fetchOne(
                sprintf(
                    'INSERT INTO %s (%s) VALUES (%s) RETURNING id',
                    $table,
                    implode(', ', array_keys($row)),
                    implode(', ', array_fill(0, count($row), '?')),
                ),
                array_values($row),
            );
        }

        $this->connection->insert($table, $row);

        return (int) $this->connection->lastInsertId();
    }

    /**
     * @param int[] $values
     *
     * @return array<int, array<string, mixed>>
     */
    private function fetchRows(string $table, string $column, array $values, string $order = 'id ASC'): array
    {
        if (count($values) === 0) {
            return [];
        }

        $rows = [];
        foreach (array_chunk($values, self::MAX_IDS) as $chunk) {
            $chunkRows = $this->connection->executeQuery(
                sprintf('SELECT * FROM %s WHERE %s IN (?) ORDER BY %s', $table, $column, $order),
                [$chunk],
                [Connection::PARAM_INT_ARRAY],
            )->fetchAllAssociative();

            $rows = [...$rows, ...$chunkRows];
        }

        return $rows;
    }

    /**
     * @param int[] $values
     */
    private function deleteRows(string $table, string $column, array $values): void
    {
        foreach (array_chunk($values, self::MAX_IDS) as $chunk) {
            $this->connection->executeStatement(
                sprintf('DELETE FROM %s WHERE %s IN (?)', $table, $column),
                [$chunk],
                [Connection::PARAM_INT_ARRAY],
            );
        }
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<int, array<string, mixed>>
     */
    private function filterStatus(array $rows, int $status): array
    {
        $filteredRows = [];
        foreach ($rows as $row) {
            if ((int) $row['status'] === $status) {
                $filteredRows[] = $row;
            }
        }

        return $filteredRows;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     *
     * @return int[]
     */
    private function getIds(array $rows): array
    {
        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }
}
