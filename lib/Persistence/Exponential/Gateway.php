<?php

declare(strict_types=1);

namespace Netgen\Layouts\Persistence\Exponential;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;

use function array_column;
use function array_filter;
use function array_values;
use function count;
use function mb_strtolower;
use function mb_strtoupper;

/**
 * Reads the tables of Exponential Layouts. It never writes.
 *
 * Every row is selected with all of its columns, as older versions of the extension do not have all of them
 * (e.g. the UUID of the block).
 *
 * @internal
 */
final class Gateway
{
    public const STATUS_DRAFT = 1;

    public const STATUS_PUBLISHED = 2;

    private const SAVEPOINT = 'exponential_layouts';

    private Connection $connection;

    private LayoutTypeFilter $layoutTypeFilter;

    /**
     * @var array<string, bool>
     */
    private array $tables = [];

    public function __construct(Connection $connection, LayoutTypeFilter $layoutTypeFilter)
    {
        $this->connection = $connection;
        $this->layoutTypeFilter = $layoutTypeFilter;
    }

    /**
     * Returns if platform tables exist and have at least one layout.
     */
    public function hasPlatformLayouts(): bool
    {
        return count($this->fetchFromOptionalTable('nglayouts_layout', 'SELECT id FROM nglayouts_layout LIMIT 1')) > 0;
    }

    /**
     * Returns if Exponential Layouts tables exist and have at least one layout made for the site.
     */
    public function hasSiteLayouts(): bool
    {
        $rows = $this->fetchFromOptionalTable('explayouts_layout', 'SELECT DISTINCT layout_type FROM explayouts_layout');

        foreach (array_column($rows, 'layout_type') as $layoutType) {
            if ($this->layoutTypeFilter->isSiteLayoutType((string) $layoutType)) {
                return true;
            }
        }

        return false;
    }

    public function reset(): void
    {
        $this->tables = [];
    }

    /**
     * Returns all layouts made for the site, ordered by name.
     *
     * @return array<int, array<string, mixed>>
     */
    public function loadLayouts(): array
    {
        return $this->filterLayouts(
            $this->fetch('SELECT * FROM explayouts_layout ORDER BY name ASC, id ASC'),
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function loadLayout(int $layoutId): ?array
    {
        return $this->filterLayouts(
            $this->fetch('SELECT * FROM explayouts_layout WHERE id = ?', [$layoutId]),
        )[0] ?? null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function loadLayoutByIdentifier(string $identifier, int $status): ?array
    {
        return $this->filterLayouts(
            $this->fetch(
                'SELECT * FROM explayouts_layout WHERE identifier = ? AND status = ? ORDER BY id ASC',
                [$identifier, $status],
            ),
        )[0] ?? null;
    }

    /**
     * Returns the codes of languages to which any of the blocks of provided layouts is translated, by layout ID.
     *
     * @param int[] $layoutIds
     *
     * @return array<int, string[]>
     */
    public function loadLayoutLanguages(array $layoutIds): array
    {
        if (count($layoutIds) === 0) {
            return [];
        }

        $rows = $this->fetchFromOptionalTable(
            'explayouts_block_parameter_translation',
            'SELECT DISTINCT b.layout_id, t.language_code FROM explayouts_block_parameter_translation t'
            . ' INNER JOIN explayouts_block b ON b.id = t.block_id'
            . ' WHERE b.layout_id IN (?) ORDER BY t.language_code ASC',
            [$layoutIds],
            [Connection::PARAM_INT_ARRAY],
        );

        $languages = [];
        foreach ($rows as $row) {
            $languages[(int) $row['layout_id']][] = (string) $row['language_code'];
        }

        return $languages;
    }

    /**
     * Returns the zones of the layout in the order in which Exponential shows them.
     *
     * @return array<int, array<string, mixed>>
     */
    public function loadZones(int $layoutId, int $status): array
    {
        return $this->fetch(
            'SELECT * FROM explayouts_zone WHERE layout_id = ? AND status = ? ORDER BY position ASC, id ASC',
            [$layoutId, $status],
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function loadZone(int $zoneId): ?array
    {
        return $this->fetch('SELECT * FROM explayouts_zone WHERE id = ?', [$zoneId])[0] ?? null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function loadLayoutZone(int $layoutId, string $identifier, int $status): ?array
    {
        return $this->fetch(
            'SELECT * FROM explayouts_zone WHERE layout_id = ? AND identifier = ? AND status = ? ORDER BY id ASC',
            [$layoutId, $identifier, $status],
        )[0] ?? null;
    }

    /**
     * Returns the IDs of published layouts with a zone linked to any zone of the provided layout.
     *
     * @return int[]
     */
    public function loadRelatedLayoutIds(int $layoutId): array
    {
        $rows = $this->fetch(
            "SELECT DISTINCT layout_id FROM explayouts_zone WHERE linked_layout_id = ? AND linked_zone_identifier <> '' AND status = ?",
            [$layoutId, self::STATUS_PUBLISHED],
        );

        $layoutIds = [];
        foreach ($rows as $row) {
            $layoutIds[] = (int) $row['layout_id'];
        }

        return $layoutIds;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function loadBlock(int $blockId, int $status): ?array
    {
        return $this->fetch(
            "SELECT * FROM explayouts_block WHERE id = ? AND status = ? AND definition_identifier <> ''",
            [$blockId, $status],
        )[0] ?? null;
    }

    /**
     * Returns the block with the UUID stored by Exponential.
     *
     * @return array<string, mixed>|null
     */
    public function loadBlockByUuid(string $uuid, int $status): ?array
    {
        $row = $this->fetch('SELECT * FROM explayouts_block LIMIT 1')[0] ?? [];
        if (!isset($row['uuid'])) {
            return null;
        }

        return $this->fetch(
            "SELECT * FROM explayouts_block WHERE uuid IN (?, ?) AND status = ? AND definition_identifier <> '' ORDER BY id ASC",
            [mb_strtolower($uuid), mb_strtoupper($uuid), $status],
        )[0] ?? null;
    }

    /**
     * Returns all blocks of provided zones, nested ones included, in the order in which Exponential shows them.
     *
     * @param int[] $zoneIds
     *
     * @return array<int, array<string, mixed>>
     */
    public function loadZoneBlocks(array $zoneIds, int $status): array
    {
        if (count($zoneIds) === 0) {
            return [];
        }

        return $this->fetch(
            'SELECT * FROM explayouts_block WHERE zone_id IN (?) AND status = ? ORDER BY position ASC, id ASC',
            [$zoneIds, $status],
            [Connection::PARAM_INT_ARRAY],
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadChildBlocks(int $blockId, int $status): array
    {
        return $this->fetch(
            "SELECT * FROM explayouts_block WHERE parent_id = ? AND status = ? AND definition_identifier <> '' ORDER BY position ASC, id ASC",
            [$blockId, $status],
        );
    }

    /**
     * Returns the values of block parameters by block ID and parameter name.
     *
     * @param int[] $blockIds
     *
     * @return array<int, array<string, string|null>>
     */
    public function loadBlockParameters(array $blockIds): array
    {
        if (count($blockIds) === 0) {
            return [];
        }

        $rows = $this->fetch(
            'SELECT * FROM explayouts_block_parameter WHERE block_id IN (?) ORDER BY id ASC',
            [$blockIds],
            [Connection::PARAM_INT_ARRAY],
        );

        $parameters = [];
        foreach ($rows as $row) {
            $parameters[(int) $row['block_id']][(string) $row['name']] = $row['value'] !== null ? (string) $row['value'] : null;
        }

        return $parameters;
    }

    /**
     * Returns the translations of block parameters by block ID, language code and parameter name.
     *
     * @param int[] $blockIds
     *
     * @return array<int, array<string, array<string, string>>>
     */
    public function loadBlockTranslations(array $blockIds): array
    {
        if (count($blockIds) === 0) {
            return [];
        }

        $rows = $this->fetchFromOptionalTable(
            'explayouts_block_parameter_translation',
            'SELECT * FROM explayouts_block_parameter_translation WHERE block_id IN (?) ORDER BY language_code ASC, id ASC',
            [$blockIds],
            [Connection::PARAM_INT_ARRAY],
        );

        $translations = [];
        foreach ($rows as $row) {
            $translations[(int) $row['block_id']][(string) $row['language_code']][(string) $row['name']] = (string) $row['value'];
        }

        return $translations;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function loadCollection(int $collectionId): ?array
    {
        return $this->fetch('SELECT * FROM explayouts_collection WHERE id = ?', [$collectionId])[0] ?? null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function loadBlockCollection(int $blockId): ?array
    {
        return $this->fetch('SELECT * FROM explayouts_collection WHERE block_id = ? ORDER BY id ASC', [$blockId])[0] ?? null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function loadItem(int $itemId): ?array
    {
        return $this->fetch('SELECT * FROM explayouts_collection_item WHERE id = ?', [$itemId])[0] ?? null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadCollectionItems(int $collectionId): array
    {
        return $this->fetch(
            'SELECT * FROM explayouts_collection_item WHERE collection_id = ? ORDER BY position ASC, id ASC',
            [$collectionId],
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function loadQuery(int $queryId): ?array
    {
        return $this->fetch('SELECT * FROM explayouts_collection_query WHERE id = ?', [$queryId])[0] ?? null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function loadCollectionQuery(int $collectionId): ?array
    {
        return $this->fetch(
            'SELECT * FROM explayouts_collection_query WHERE collection_id = ? ORDER BY id ASC',
            [$collectionId],
        )[0] ?? null;
    }

    /**
     * Returns all rules, in the order in which Exponential tries them.
     *
     * @return array<int, array<string, mixed>>
     */
    public function loadRules(): array
    {
        return $this->fetch('SELECT * FROM explayouts_rule ORDER BY priority DESC, id DESC');
    }

    /**
     * Returns enabled rules together with those of their targets which have one of the provided types, in the
     * order in which Exponential tries the rules.
     *
     * @param string[] $targetTypes
     *
     * @return array<int, array<string, mixed>>
     */
    public function loadEnabledRulesByTargetTypes(array $targetTypes): array
    {
        return $this->fetch(
            'SELECT r.*, t.target_type, t.target_value FROM explayouts_rule r'
            . ' INNER JOIN explayouts_rule_target t ON t.rule_id = r.id'
            . ' WHERE r.enabled = 1 AND t.target_type IN (?)'
            . ' ORDER BY r.priority DESC, r.id DESC, t.id ASC',
            [array_values($targetTypes)],
            [Connection::PARAM_STR_ARRAY],
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function loadTarget(int $targetId): ?array
    {
        return $this->fetch('SELECT * FROM explayouts_rule_target WHERE id = ?', [$targetId])[0] ?? null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadRuleTargets(int $ruleId): array
    {
        return $this->fetch('SELECT * FROM explayouts_rule_target WHERE rule_id = ? ORDER BY id ASC', [$ruleId]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function loadCondition(int $conditionId): ?array
    {
        return $this->fetch('SELECT * FROM explayouts_rule_condition WHERE id = ?', [$conditionId])[0] ?? null;
    }

    /**
     * Returns the conditions of provided rules by rule ID.
     *
     * @param int[] $ruleIds
     *
     * @return array<int, array<int, array<string, mixed>>>
     */
    public function loadRuleConditions(array $ruleIds): array
    {
        if (count($ruleIds) === 0) {
            return [];
        }

        $rows = $this->fetch(
            'SELECT * FROM explayouts_rule_condition WHERE rule_id IN (?) ORDER BY id ASC',
            [$ruleIds],
            [Connection::PARAM_INT_ARRAY],
        );

        $conditions = [];
        foreach ($rows as $row) {
            $conditions[(int) $row['rule_id']][] = $row;
        }

        return $conditions;
    }

    /**
     * Returns the code of the first content language of the site.
     */
    public function loadDefaultLanguageCode(): ?string
    {
        $row = $this->fetchFromOptionalTable(
            'ezcontent_language',
            'SELECT locale FROM ezcontent_language WHERE disabled = 0 ORDER BY id ASC',
        )[0] ?? null;

        return $row !== null ? (string) $row['locale'] : null;
    }

    /**
     * Returns the location ID with the provided remote ID.
     */
    public function loadLocationIdByRemoteId(string $remoteId): ?int
    {
        $row = $this->fetchFromOptionalTable(
            'ezcontentobject_tree',
            'SELECT node_id FROM ezcontentobject_tree WHERE remote_id = ?',
            [$remoteId],
        )[0] ?? null;

        return $row !== null ? (int) $row['node_id'] : null;
    }

    /**
     * Returns the main location ID of the content.
     */
    public function loadMainLocationId(int $contentId): ?int
    {
        $row = $this->fetchFromOptionalTable(
            'ezcontentobject_tree',
            'SELECT main_node_id FROM ezcontentobject_tree WHERE contentobject_id = ?',
            [$contentId],
        )[0] ?? null;

        return $row !== null ? (int) $row['main_node_id'] : null;
    }

    public function loadContentIdByRemoteId(string $remoteId): ?int
    {
        $row = $this->fetchFromOptionalTable(
            'ezcontentobject',
            'SELECT id FROM ezcontentobject WHERE remote_id = ?',
            [$remoteId],
        )[0] ?? null;

        return $row !== null ? (int) $row['id'] : null;
    }

    public function contentExists(int $contentId): bool
    {
        return count(
            $this->fetchFromOptionalTable('ezcontentobject', 'SELECT id FROM ezcontentobject WHERE id = ?', [$contentId]),
        ) > 0;
    }

    /**
     * @param mixed[] $parameters
     * @param mixed[] $types
     *
     * @return array<int, array<string, mixed>>
     */
    private function fetch(string $sql, array $parameters = [], array $types = []): array
    {
        return $this->connection->executeQuery($sql, $parameters, $types)->fetchAllAssociative();
    }

    /**
     * Returns no rows if the table does not exist.
     *
     * @param mixed[] $parameters
     * @param mixed[] $types
     *
     * @return array<int, array<string, mixed>>
     */
    private function fetchFromOptionalTable(string $table, string $sql, array $parameters = [], array $types = []): array
    {
        if ($this->tables[$table] ?? false) {
            return $this->fetch($sql, $parameters, $types);
        }

        if (($this->tables[$table] ?? true) === false) {
            return [];
        }

        // A failed query ends a running transaction in PostgreSQL, unless there is a savepoint before it
        $inTransaction = $this->connection->isTransactionActive();
        if ($inTransaction) {
            $this->connection->createSavepoint(self::SAVEPOINT);
        }

        try {
            $rows = $this->fetch($sql, $parameters, $types);
            $this->tables[$table] = true;
        } catch (TableNotFoundException $e) {
            $rows = [];
            $this->tables[$table] = false;

            if ($inTransaction) {
                $this->connection->rollbackSavepoint(self::SAVEPOINT);
            }
        }

        if ($inTransaction) {
            $this->connection->releaseSavepoint(self::SAVEPOINT);
        }

        return $rows;
    }

    /**
     * Leaves out the layouts of Exponential administration and mails, which are never shown on the site.
     *
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<int, array<string, mixed>>
     */
    private function filterLayouts(array $rows): array
    {
        return array_values(
            array_filter(
                $rows,
                fn (array $row): bool => $this->layoutTypeFilter->isSiteLayoutType((string) $row['layout_type']),
            ),
        );
    }
}
