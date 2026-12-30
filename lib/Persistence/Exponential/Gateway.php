<?php

declare(strict_types=1);

namespace Netgen\Layouts\Persistence\Exponential;

use Closure;
use Symfony\Component\HttpFoundation\RequestStack;

use function array_column;
use function array_fill_keys;
use function array_filter;
use function array_find;
use function array_key_exists;
use function array_map;
use function array_slice;
use function array_unique;
use function array_values;
use function count;
use function in_array;
use function is_array;
use function json_decode;
use function mb_strtolower;
use function mb_strtoupper;
use function serialize;
use function sort;
use function str_starts_with;
use function usort;

/**
 * Reads the tables of Exponential Layouts. It never writes, see LayoutWriter for that.
 *
 * Every row is selected with all of its columns, as older versions of the extension do not have all of them
 * (e.g. the UUID of the block).
 *
 * While a page is being served, the rows are kept and read for all blocks known at that moment, instead of one block
 * at a time. They are dropped with the request, and they are not kept at all outside of a request or if the request
 * can change the data, so a process which serves many requests never uses the rows of an earlier one.
 *
 * @internal
 */
final class Gateway
{
    public const int STATUS_DRAFT = 1;

    public const int STATUS_PUBLISHED = 2;

    /**
     * Status of the rows of old versions. Exponential does not have rows with this status in its tables.
     */
    public const int STATUS_ARCHIVED = 3;

    /**
     * Entry of the site data in which Exponential tells the settings which concern everyone who writes layouts.
     */
    private const string SHARED_SETTINGS = 'explayouts_shared_settings';

    /**
     * Tables which older versions of the extension do not have.
     */
    private const array OPTIONAL_TABLES = ['explayouts_block_parameter_translation'];

    /**
     * Tables whose rows are referenced by the rows of other tables.
     */
    private const array REFERENCED_TABLES = ['explayouts_zone', 'explayouts_block', 'explayouts_collection'];

    private TableNames $tableNames;

    private ?RowCache $rowCache = null;

    /**
     * @var array<string, bool>
     */
    private array $tables = [];

    /**
     * IDs of the old versions which were chosen, by the identifier of the layout.
     *
     * @var array<string, int>
     */
    private array $usedVersionIds = [];

    /**
     * The old version which was read last.
     */
    private ?LayoutVersionRows $versionRows = null;

    public function __construct(
        private RowStorageInterface $rowStorage,
        private LayoutTypeFilter $layoutTypeFilter,
        private ?RequestStack $requestStack = null,
        ?TableNames $tableNames = null,
    ) {
        $this->tableNames = $tableNames ?? new TableNames($rowStorage);
    }

    /**
     * Returns if the database can have platform tables. If not, all layouts are in the tables of Exponential Layouts.
     */
    public function canHavePlatformTables(): bool
    {
        return $this->rowStorage->canHavePlatformTables();
    }

    /**
     * Returns the name of a table which Exponential and the platform have in common, to store something.
     *
     * @throws \Netgen\Layouts\Exception\Persistence\ReadOnlyStorageException If the database does not have the table
     */
    public function getExistingTable(string $table): string
    {
        return $this->tableNames->getExisting($table);
    }

    /**
     * Returns if platform tables exist and have at least one layout.
     */
    public function hasPlatformLayouts(): bool
    {
        return $this->canHavePlatformTables()
            && count($this->findInOptionalTable('nglayouts_layout', [], ['id' => 'ASC'], 1, ['id'])) > 0;
    }

    /**
     * Returns if Exponential Layouts tables exist and have at least one layout made for the site.
     */
    public function hasSiteLayouts(): bool
    {
        $rows = $this->readOptionalTable(
            'explayouts_layout',
            fn (): array => $this->read(['layout types'], fn (): array => $this->rowStorage->findDistinct('explayouts_layout', 'layout_type')),
        );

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
        $this->tableNames->reset();
        $this->rowCache = null;
        $this->usedVersionIds = [];
        $this->versionRows = null;
    }

    /**
     * Returns all layouts made for the site, ordered by name.
     *
     * @return array<int, array<string, mixed>>
     */
    public function loadLayouts(): array
    {
        return $this->filterLayouts(
            $this->find('explayouts_layout', [], ['name' => 'ASC', 'id' => 'ASC']),
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function loadLayout(int $layoutId): ?array
    {
        if (LayoutVersionRows::isVersionRowId($layoutId)) {
            return $this->findVersionRows('explayouts_layout', 'id', $layoutId)[0] ?? null;
        }

        return $this->filterLayouts(
            $this->find('explayouts_layout', ['id' => $layoutId]),
        )[0] ?? null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function loadLayoutByIdentifier(string $identifier, int $status): ?array
    {
        return $this->filterLayouts(
            $this->find('explayouts_layout', ['identifier' => $identifier, 'status' => $status], ['id' => 'ASC']),
        )[0] ?? null;
    }

    /**
     * Returns the old version of the published layout which was chosen, or the newest one.
     *
     * @param array<string, mixed> $publishedRow
     *
     * @return array<string, mixed>|null
     */
    public function loadArchivedLayout(array $publishedRow): ?array
    {
        $identifier = (string) $publishedRow['identifier'];
        $versionId = $this->usedVersionIds[$identifier]
            ?? $this->loadLayoutVersions($identifier, (int) $publishedRow['created'])[0]['id']
            ?? null;

        $versionRows = $versionId !== null ? $this->loadVersionRows((int) $versionId) : null;

        return $versionRows !== null ? $this->loadLayout($versionRows->getLayoutId()) : null;
    }

    /**
     * Uses the version instead of the newest one until the rows are read again.
     */
    public function useLayoutVersion(string $identifier, int $versionId): void
    {
        $this->usedVersionIds[$identifier] = $versionId;
    }

    /**
     * Returns if the version of the extension keeps old versions of layouts.
     */
    public function hasLayoutVersions(): bool
    {
        return $this->hasTable('explayouts_layout_version');
    }

    /**
     * Returns if blocks and items have settings, which were added together with the description of layouts.
     */
    public function hasBlockSettings(): bool
    {
        return $this->hasLayoutDescription();
    }

    /**
     * Returns if the version of the extension has a description of layouts.
     */
    public function hasLayoutDescription(): bool
    {
        return array_key_exists('description', $this->findInOptionalTable('explayouts_layout', [], ['id' => 'ASC'], 1)[0] ?? []);
    }

    /**
     * Returns the old versions of the layout without their content, the newest one first.
     *
     * A layout can get the identifier of a deleted one, so the time at which it was created has to be the same too.
     *
     * @return array<int, array<string, mixed>>
     */
    public function loadLayoutVersions(string $identifier, int $created): array
    {
        return $this->findInOptionalTable(
            'explayouts_layout_version',
            ['layout_identifier' => $identifier, 'layout_created' => $created],
            ['version' => 'DESC'],
            null,
            ['id', 'layout_identifier', 'layout_created', 'version', 'layout_id', 'name', 'published', 'archived'],
        );
    }

    /**
     * Returns the content of the old version of a layout, or null if it cannot be read.
     *
     * @return array<string, mixed>|null
     */
    public function loadLayoutVersionDocument(int $versionId): ?array
    {
        $row = $this->findInOptionalTable('explayouts_layout_version', ['id' => $versionId], [], null, ['data'])[0] ?? null;

        return $row !== null ? LayoutVersionRows::decode((string) $row['data']) : null;
    }

    /**
     * Returns the settings of Exponential which concern everyone who writes layouts. They are empty if the version of
     * the extension does not tell them.
     *
     * @return array<string, mixed>
     */
    public function loadSharedSettings(): array
    {
        $row = $this->findInCommonTable(TableNames::SITE_DATA, ['name' => self::SHARED_SETTINGS])[0] ?? null;
        $settings = json_decode((string) ($row['value'] ?? ''), true);

        return is_array($settings) ? $settings : [];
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
        $languages = [];
        foreach ($layoutIds as $index => $layoutId) {
            if (LayoutVersionRows::isVersionRowId($layoutId)) {
                $languages[$layoutId] = $this->loadVersionLanguages($layoutId);
                unset($layoutIds[$index]);
            }
        }

        if (count($layoutIds) === 0) {
            return $languages;
        }

        $layoutIds = array_values($layoutIds);
        $rows = $this->readOptionalTable(
            'explayouts_block_parameter_translation',
            fn (): array => $this->read(['block languages', $layoutIds], fn (): array => $this->rowStorage->findBlockLanguages($layoutIds)),
        );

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
        if (LayoutVersionRows::isVersionRowId($layoutId)) {
            return $this->findVersionRows('explayouts_zone', 'layout_id', $layoutId);
        }

        $rows = $this->find('explayouts_zone', ['layout_id' => $layoutId, 'status' => $status], ['position' => 'ASC', 'id' => 'ASC']);

        $this->keepRows('explayouts_zone', $rows);

        return $rows;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function loadZone(int $zoneId): ?array
    {
        return $this->fetchById('explayouts_zone', $zoneId);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function loadLayoutZone(int $layoutId, string $identifier, int $status): ?array
    {
        $rows = $this->find(
            'explayouts_zone',
            ['layout_id' => $layoutId, 'identifier' => $identifier, 'status' => $status],
            ['id' => 'ASC'],
        );

        $this->keepRows('explayouts_zone', array_slice($rows, 0, 1));

        return $rows[0] ?? null;
    }

    /**
     * Returns the IDs of published layouts with a zone linked to any zone of the provided layout.
     *
     * @return int[]
     */
    public function loadRelatedLayoutIds(int $layoutId): array
    {
        $rows = $this->find(
            'explayouts_zone',
            ['linked_layout_id' => $layoutId, 'status' => self::STATUS_PUBLISHED],
            ['layout_id' => 'ASC', 'id' => 'ASC'],
            null,
            ['layout_id', 'linked_zone_identifier'],
        );

        $layoutIds = [];
        foreach ($rows as $row) {
            // Not a part of the query, since an empty string is NULL in some of the databases
            if ((string) $row['linked_zone_identifier'] !== '') {
                $layoutIds[(int) $row['layout_id']] = (int) $row['layout_id'];
            }
        }

        return array_values($layoutIds);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function loadBlock(int $blockId, int $status): ?array
    {
        $row = $this->fetchById('explayouts_block', $blockId);

        return $row !== null && (int) $row['status'] === $status && (string) $row['definition_identifier'] !== '' ? $row : null;
    }

    /**
     * Returns the block with the UUID stored by Exponential.
     *
     * @return array<string, mixed>|null
     */
    public function loadBlockByUuid(string $uuid, int $status): ?array
    {
        if ($status === self::STATUS_ARCHIVED) {
            // The block can be in many versions, only the one in use is meant
            return $this->versionRows !== null ?
                $this->versionRows->find('explayouts_block', 'uuid', mb_strtolower($uuid))[0] ?? null :
                null;
        }

        $row = $this->find('explayouts_block', [], ['id' => 'ASC'], 1)[0] ?? [];
        if (!array_key_exists('uuid', $row)) {
            return null;
        }

        $rows = $this->find(
            'explayouts_block',
            ['uuid' => ['in' => [mb_strtolower($uuid), mb_strtoupper($uuid)]], 'status' => $status],
            ['id' => 'ASC'],
        );

        return array_find($rows, static fn (array $row): bool => (string) $row['definition_identifier'] !== '');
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
        $rows = [];
        foreach ($this->fetchByColumn('explayouts_block', 'zone_id', 'explayouts_zone', $zoneIds, ['position' => 'ASC', 'id' => 'ASC']) as $zoneRows) {
            $rows = [...$rows, ...$zoneRows];
        }

        if (count($zoneIds) > 1) {
            usort(
                $rows,
                static fn (array $row1, array $row2): int => [(int) $row1['position'], (int) $row1['id']] <=> [(int) $row2['position'], (int) $row2['id']],
            );
        }

        return array_values(
            array_filter($rows, static fn (array $row): bool => (int) $row['status'] === $status),
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadChildBlocks(int $blockId, int $status): array
    {
        return array_values(
            array_filter(
                $this->fetchByColumn('explayouts_block', 'parent_id', 'explayouts_block', [$blockId], ['position' => 'ASC', 'id' => 'ASC'])[$blockId],
                static fn (array $row): bool => (int) $row['status'] === $status && (string) $row['definition_identifier'] !== '',
            ),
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
        $parameters = [];
        foreach ($this->fetchByColumn('explayouts_block_parameter', 'block_id', 'explayouts_block', $blockIds, ['id' => 'ASC']) as $blockId => $rows) {
            foreach ($rows as $row) {
                $parameters[$blockId][(string) $row['name']] = $row['value'] !== null ? (string) $row['value'] : null;
            }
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
        $translations = [];
        foreach ($this->fetchByColumn('explayouts_block_parameter_translation', 'block_id', 'explayouts_block', $blockIds, ['language_code' => 'ASC', 'id' => 'ASC']) as $blockId => $rows) {
            foreach ($rows as $row) {
                $translations[$blockId][(string) $row['language_code']][(string) $row['name']] = (string) $row['value'];
            }
        }

        return $translations;
    }

    /**
     * Returns all columns of the translations of block parameters.
     *
     * @param int[] $blockIds
     *
     * @return array<int, array<string, mixed>>
     */
    public function loadBlockTranslationRows(array $blockIds): array
    {
        $translationRows = [];
        foreach ($this->fetchByColumn('explayouts_block_parameter_translation', 'block_id', 'explayouts_block', $blockIds, ['id' => 'ASC']) as $rows) {
            $translationRows = [...$translationRows, ...$rows];
        }

        return $translationRows;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function loadCollection(int $collectionId): ?array
    {
        return $this->fetchById('explayouts_collection', $collectionId);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function loadBlockCollection(int $blockId): ?array
    {
        return $this->fetchByColumn('explayouts_collection', 'block_id', 'explayouts_block', [$blockId], ['id' => 'ASC'])[$blockId][0] ?? null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function loadItem(int $itemId): ?array
    {
        if (LayoutVersionRows::isVersionRowId($itemId)) {
            return $this->findVersionRows('explayouts_collection_item', 'id', $itemId)[0] ?? null;
        }

        return $this->find('explayouts_collection_item', ['id' => $itemId])[0] ?? null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadCollectionItems(int $collectionId): array
    {
        return $this->fetchByColumn('explayouts_collection_item', 'collection_id', 'explayouts_collection', [$collectionId], ['position' => 'ASC', 'id' => 'ASC'])[$collectionId];
    }

    /**
     * Returns the items of all collections of the block, ordered by collection and position.
     *
     * @return array<int, array<string, mixed>>
     */
    public function loadBlockItems(int $blockId): array
    {
        $itemRows = [];
        foreach ($this->fetchByColumn('explayouts_collection', 'block_id', 'explayouts_block', [$blockId], ['id' => 'ASC'])[$blockId] as $collectionRow) {
            $itemRows = [...$itemRows, ...$this->loadCollectionItems((int) $collectionRow['id'])];
        }

        return $itemRows;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function loadQuery(int $queryId): ?array
    {
        if (LayoutVersionRows::isVersionRowId($queryId)) {
            return $this->findVersionRows('explayouts_collection_query', 'id', $queryId)[0] ?? null;
        }

        return $this->find('explayouts_collection_query', ['id' => $queryId])[0] ?? null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function loadCollectionQuery(int $collectionId): ?array
    {
        return $this->fetchByColumn('explayouts_collection_query', 'collection_id', 'explayouts_collection', [$collectionId], ['id' => 'ASC'])[$collectionId][0] ?? null;
    }

    /**
     * Returns all rules, in the order in which Exponential tries them.
     *
     * @return array<int, array<string, mixed>>
     */
    public function loadRules(): array
    {
        return $this->find('explayouts_rule', [], ['priority' => 'DESC', 'id' => 'DESC']);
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
        return $this->read(
            ['enabled rules', $targetTypes],
            fn (): array => $this->rowStorage->findEnabledRulesWithTargets($targetTypes),
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function loadTarget(int $targetId): ?array
    {
        return $this->find('explayouts_rule_target', ['id' => $targetId])[0] ?? null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadRuleTargets(int $ruleId): array
    {
        return $this->find('explayouts_rule_target', ['rule_id' => $ruleId], ['id' => 'ASC']);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function loadCondition(int $conditionId): ?array
    {
        return $this->find('explayouts_rule_condition', ['id' => $conditionId])[0] ?? null;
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

        $rows = $this->find('explayouts_rule_condition', ['rule_id' => ['in' => $ruleIds]], ['id' => 'ASC']);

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
        return $this->loadLanguageCodes()[0] ?? null;
    }

    /**
     * Returns the codes of the languages of the site, the default one first, or null if the database has no table with
     * languages.
     *
     * @return string[]|null
     */
    public function loadLanguageCodes(): ?array
    {
        $rows = $this->findInCommonTable(TableNames::LANGUAGES, ['disabled' => 0], ['id' => 'ASC'], ['locale']);

        return $rows !== null ? array_map(static fn (array $row): string => (string) $row['locale'], $rows) : null;
    }

    /**
     * Returns if any of the blocks uses the block definition, which means that Exponential knows it.
     */
    public function usesBlockDefinition(string $identifier): bool
    {
        return count(
            $this->find('explayouts_block', ['definition_identifier' => $identifier], ['id' => 'ASC'], 1, ['id']),
        ) > 0;
    }

    /**
     * Returns if any of the layouts has the layout type, which means that Exponential knows it.
     */
    public function usesLayoutType(string $layoutType): bool
    {
        return count(
            $this->filterLayouts($this->find('explayouts_layout', ['layout_type' => $layoutType], ['id' => 'ASC'], 1)),
        ) > 0;
    }

    /**
     * Returns if the version of the extension can translate blocks.
     */
    public function hasBlockTranslations(): bool
    {
        return $this->hasTable('explayouts_block_parameter_translation');
    }

    /**
     * Returns if the site data of Exponential has an entry with the provided name.
     */
    public function hasSiteData(string $name): bool
    {
        return count($this->findInCommonTable(TableNames::SITE_DATA, ['name' => $name], [], ['name']) ?? []) > 0;
    }

    /**
     * Returns the entries of the site data whose names begin with the prefix, by their name.
     *
     * @return array<string, string>
     */
    public function loadSiteData(string $prefix): array
    {
        $values = [];
        foreach ($this->findInCommonTable(TableNames::SITE_DATA, ['name' => ['prefix' => $prefix]], ['name' => 'ASC'], ['name', 'value']) ?? [] as $row) {
            // The underscore stands for any character in SQL
            if (str_starts_with((string) $row['name'], $prefix)) {
                $values[(string) $row['name']] = (string) $row['value'];
            }
        }

        return $values;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function loadRule(int $ruleId): ?array
    {
        return $this->find('explayouts_rule', ['id' => $ruleId])[0] ?? null;
    }

    /**
     * Returns if Exponential has an action left to do which was created before the provided time.
     */
    public function hasPendingAction(string $action, int $before): bool
    {
        return count(
            $this->findInOptionalTable('ezpending_actions', ['action' => $action, 'created' => ['lt' => $before]], [], null, ['id']),
        ) > 0;
    }

    /**
     * Returns the location ID with the provided remote ID.
     */
    public function loadLocationIdByRemoteId(string $remoteId): ?int
    {
        $row = $this->findInCommonTable(TableNames::LOCATIONS, ['remote_id' => $remoteId], [], ['node_id'])[0] ?? null;

        return $row !== null ? (int) $row['node_id'] : null;
    }

    /**
     * Returns the main location ID of the content.
     */
    public function loadMainLocationId(int $contentId): ?int
    {
        $row = $this->findInCommonTable(TableNames::LOCATIONS, ['contentobject_id' => $contentId], [], ['main_node_id'])[0] ?? null;

        return $row !== null ? (int) $row['main_node_id'] : null;
    }

    public function loadContentIdByRemoteId(string $remoteId): ?int
    {
        $row = $this->findInCommonTable(TableNames::CONTENT, ['remote_id' => $remoteId], [], ['id'])[0] ?? null;

        return $row !== null ? (int) $row['id'] : null;
    }

    public function contentExists(int $contentId): bool
    {
        return count($this->findInCommonTable(TableNames::CONTENT, ['id' => $contentId], [], ['id']) ?? []) > 0;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchById(string $table, int $id): ?array
    {
        return $this->fetchByColumn($table, 'id', $table, [$id], ['id' => 'ASC'])[$id][0] ?? null;
    }

    /**
     * Returns the rows by the value of the column, which holds an ID from the referenced table.
     *
     * @param int[] $ids
     * @param array<string, string> $order
     *
     * @return array<int, array<int, array<string, mixed>>>
     */
    private function fetchByColumn(string $table, string $column, string $referencedTable, array $ids, array $order): array
    {
        $versionRows = [];
        foreach ($ids as $index => $id) {
            if (LayoutVersionRows::isVersionRowId($id)) {
                $versionRows[$id] = $this->findVersionRows($table, $column, $id);
                unset($ids[$index]);
            }
        }

        if (count($versionRows) > 0 && count($ids) === 0) {
            return $versionRows;
        }

        $ids = array_values($ids);
        $rowCache = $this->getRowCache();
        $missingIds = $rowCache !== null ? $rowCache->getMissingIds($table, $column, $referencedTable, $ids) : $ids;

        $fetchedRows = array_fill_keys($missingIds, []);

        if (count($missingIds) > 0) {
            $conditions = [$column => ['in' => $missingIds]];

            $rows = in_array($table, self::OPTIONAL_TABLES, true) ?
                $this->findInOptionalTable($table, $conditions, $order) :
                $this->find($table, $conditions, $order);

            foreach ($rows as $row) {
                $fetchedRows[(int) $row[$column]][] = $row;
            }

            if ($rowCache !== null) {
                foreach ($fetchedRows as $id => $idRows) {
                    $rowCache->setRows($table, $column, $id, $idRows);
                }

                $this->keepRows($table, $rows);
            }
        }

        $rowsById = $versionRows;
        foreach ($ids as $id) {
            $rowsById[$id] = $fetchedRows[$id] ?? ($rowCache !== null ? $rowCache->getRows($table, $column, $id) : null) ?? [];
        }

        return $rowsById;
    }

    /**
     * Returns the rows of the old version to which the ID belongs.
     *
     * @return array<int, array<string, mixed>>
     */
    private function findVersionRows(string $table, string $column, int $id): array
    {
        $versionRows = $this->loadVersionRows(LayoutVersionRows::getVersionId($id));

        return $versionRows !== null ? $versionRows->find($table, $column, $id) : [];
    }

    private function loadVersionRows(int $versionId): ?LayoutVersionRows
    {
        if ($this->versionRows === null || LayoutVersionRows::getVersionId($this->versionRows->getLayoutId()) !== $versionId) {
            $document = $this->loadLayoutVersionDocument($versionId);
            $this->versionRows = $document !== null ? new LayoutVersionRows($versionId, $document) : null;
        }

        return $this->versionRows;
    }

    /**
     * @return string[]
     */
    private function loadVersionLanguages(int $layoutId): array
    {
        $blockIds = array_column($this->findVersionRows('explayouts_block', 'layout_id', $layoutId), 'id');

        $languages = array_values(array_unique(array_column($this->loadBlockTranslationRows($blockIds), 'language_code')));
        sort($languages);

        return $languages;
    }

    private function hasTable(string $table): bool
    {
        $this->findInOptionalTable($table, [], ['id' => 'ASC'], 1, ['id']);

        return $this->tables[$table];
    }

    /**
     * Keeps the rows for the time of the request, together with their IDs.
     *
     * @param array<int, array<string, mixed>> $rows
     */
    private function keepRows(string $table, array $rows): void
    {
        $rowCache = $this->getRowCache();
        if ($rowCache === null || !in_array($table, self::REFERENCED_TABLES, true)) {
            return;
        }

        foreach ($rows as $row) {
            $rowCache->addId($table, (int) $row['id']);
            $rowCache->setRows($table, 'id', (int) $row['id'], [$row]);
        }
    }

    /**
     * Returns the rows kept for the current request, or null if the rows must not be kept.
     */
    private function getRowCache(): ?RowCache
    {
        $request = $this->requestStack?->getMainRequest();

        if ($request === null || !in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return $this->rowCache = null;
        }

        if ($this->rowCache === null || !$this->rowCache->isFor($request)) {
            $this->rowCache = new RowCache($request);
        }

        return $this->rowCache;
    }

    /**
     * @param array<string, mixed> $conditions
     * @param array<string, string> $order
     * @param string[] $columns
     *
     * @return array<int, array<string, mixed>>
     */
    private function find(string $table, array $conditions = [], array $order = [], ?int $limit = null, array $columns = []): array
    {
        return $this->read(
            [$table, $conditions, $order, $limit, $columns],
            fn (): array => $this->rowStorage->find($table, $conditions, $order, $limit, $columns),
        );
    }

    /**
     * Returns no rows if the table does not exist.
     *
     * @param array<string, mixed> $conditions
     * @param array<string, string> $order
     * @param string[] $columns
     *
     * @return array<int, array<string, mixed>>
     */
    private function findInOptionalTable(string $table, array $conditions = [], array $order = [], ?int $limit = null, array $columns = []): array
    {
        return $this->readOptionalTable($table, fn (): array => $this->find($table, $conditions, $order, $limit, $columns));
    }

    /**
     * Returns null if the database does not have the table, which Exponential and the platform have in common.
     *
     * @param array<string, mixed> $conditions
     * @param array<string, string> $order
     * @param string[] $columns
     *
     * @return array<int, array<string, mixed>>|null
     */
    private function findInCommonTable(string $table, array $conditions, array $order = [], array $columns = []): ?array
    {
        return $this->tableNames->read($table, fn (string $name): array => $this->find($name, $conditions, $order, null, $columns));
    }

    /**
     * Reads the same rows only once while they may be kept.
     *
     * @param mixed[] $question What is read
     * @param \Closure(): array<int, array<string, mixed>> $read
     *
     * @return array<int, array<string, mixed>>
     */
    private function read(array $question, Closure $read): array
    {
        $rowCache = $this->getRowCache();
        if ($rowCache === null) {
            return $read();
        }

        return $rowCache->results[serialize($question)] ??= $read();
    }

    /**
     * Returns no rows if the table does not exist.
     *
     * @param \Closure(): array<int, array<string, mixed>> $read
     *
     * @return array<int, array<string, mixed>>
     */
    private function readOptionalTable(string $table, Closure $read): array
    {
        if (isset($this->tables[$table])) {
            return $this->tables[$table] ? $read() : [];
        }

        $rows = $this->rowStorage->readIfTableExists($read);
        $this->tables[$table] = $rows !== null;

        return $rows ?? [];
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
