<?php

declare(strict_types=1);

namespace Netgen\Layouts\Persistence\Exponential\Handler;

use Netgen\Layouts\Exception\NotFoundException;
use Netgen\Layouts\Exception\Persistence\ReadOnlyStorageException;
use Netgen\Layouts\Persistence\Exponential\BlockSettings;
use Netgen\Layouts\Persistence\Exponential\Definitions;
use Netgen\Layouts\Persistence\Exponential\Gateway;
use Netgen\Layouts\Persistence\Exponential\IdentifierMap;
use Netgen\Layouts\Persistence\Exponential\LayoutLoader;
use Netgen\Layouts\Persistence\Exponential\LayoutWriter;
use Netgen\Layouts\Persistence\Exponential\ParameterNormalizer;
use Netgen\Layouts\Persistence\Exponential\ReferenceResolver;
use Netgen\Layouts\Persistence\Exponential\UuidFactory;
use Netgen\Layouts\Persistence\Handler\BlockHandlerInterface;
use Netgen\Layouts\Persistence\Handler\CollectionHandlerInterface;
use Netgen\Layouts\Persistence\Values\Block\Block;
use Netgen\Layouts\Persistence\Values\Block\CollectionReference;
use Netgen\Layouts\Persistence\Values\Collection\Collection;
use Netgen\Layouts\Persistence\Values\Collection\CollectionCreateStruct;
use Netgen\Layouts\Persistence\Values\Collection\CollectionUpdateStruct;
use Netgen\Layouts\Persistence\Values\Collection\Item;
use Netgen\Layouts\Persistence\Values\Collection\ItemCreateStruct;
use Netgen\Layouts\Persistence\Values\Collection\ItemUpdateStruct;
use Netgen\Layouts\Persistence\Values\Collection\Query;
use Netgen\Layouts\Persistence\Values\Collection\QueryCreateStruct;
use Netgen\Layouts\Persistence\Values\Collection\QueryTranslationUpdateStruct;
use Netgen\Layouts\Persistence\Values\Collection\Slot;
use Netgen\Layouts\Persistence\Values\Collection\SlotCreateStruct;
use Netgen\Layouts\Persistence\Values\Collection\SlotUpdateStruct;
use Netgen\Layouts\Persistence\Values\Value;
use Ramsey\Uuid\UuidInterface;

use function array_map;
use function count;
use function explode;
use function in_array;
use function is_array;
use function is_int;
use function is_numeric;
use function json_decode;
use function preg_split;
use function sprintf;
use function trim;

use const PREG_SPLIT_NO_EMPTY;

/**
 * Reads the collections of blocks made in Exponential Layouts from its own tables.
 *
 * A block has one collection in Exponential. Its items come from the query of the collection, from the query set in
 * the parameters of the block or from the items picked by hand, in the same order of precedence as in Exponential.
 *
 * A collection (or a query) which only exists in the parameters of the block has the negative ID of the block.
 */
final class CollectionHandler implements CollectionHandlerInterface
{
    private const COLLECTION_IDENTIFIER = 'default';

    private const ITEM_VALUE_TYPE = 'ibexa_location';

    /**
     * Value types whose value is the ID of the location.
     */
    private const LOCATION_VALUE_TYPES = ['ez_content', 'ez_location'];

    /**
     * Queries set in the parameters of the block which have a counterpart in the content search query, with the
     * value of its "query_type" parameter.
     */
    private const BLOCK_QUERY_TYPES = [
        'children' => 'list',
        'latest' => 'list',
        'subtree' => 'tree',
    ];

    private const BLOCK_QUERY_LIMIT = 10;

    private Gateway $gateway;

    private BlockHandlerInterface $blockHandler;

    private IdentifierMap $identifierMap;

    private Definitions $definitions;

    private ParameterNormalizer $parameterNormalizer;

    private ReferenceResolver $referenceResolver;

    private ?LayoutWriter $layoutWriter;

    private BlockSettings $blockSettings;

    public function __construct(
        Gateway $gateway,
        BlockHandlerInterface $blockHandler,
        IdentifierMap $identifierMap,
        Definitions $definitions,
        ParameterNormalizer $parameterNormalizer,
        ReferenceResolver $referenceResolver,
        ?LayoutWriter $layoutWriter = null,
        ?BlockSettings $blockSettings = null
    ) {
        $this->gateway = $gateway;
        $this->blockHandler = $blockHandler;
        $this->identifierMap = $identifierMap;
        $this->definitions = $definitions;
        $this->parameterNormalizer = $parameterNormalizer;
        $this->referenceResolver = $referenceResolver;
        $this->layoutWriter = $layoutWriter;
        $this->blockSettings = $blockSettings ?? new BlockSettings($gateway);
    }

    public function loadCollection($collectionId, int $status): Collection
    {
        $collectionId = $collectionId instanceof UuidInterface ? $collectionId->toString() : $collectionId;
        $collection = $this->findCollection($collectionId, $status);

        if ($collection === null) {
            throw new NotFoundException('collection', $collectionId);
        }

        return $collection;
    }

    public function loadCollections(Block $block): array
    {
        $definition = $this->definitions->getBlockDefinition($block->definitionIdentifier);

        return $definition !== null && $definition->hasCollection(self::COLLECTION_IDENTIFIER) ?
            [self::COLLECTION_IDENTIFIER => $this->mapCollection($block, $this->gateway->loadBlockCollection($block->id))] :
            [];
    }

    public function loadCollectionReference(Block $block, string $identifier): CollectionReference
    {
        foreach ($this->loadCollectionReferences($block) as $collectionReference) {
            if ($collectionReference->identifier === $identifier) {
                return $collectionReference;
            }
        }

        throw new NotFoundException('collection reference', $identifier);
    }

    public function loadCollectionReferences(Block $block): array
    {
        $collectionReferences = [];

        foreach ($this->loadCollections($block) as $identifier => $collection) {
            $collectionReferences[] = CollectionReference::fromArray(
                [
                    'blockId' => $block->id,
                    'blockStatus' => $block->status,
                    'collectionId' => $collection->id,
                    'collectionStatus' => $collection->status,
                    'identifier' => $identifier,
                ],
            );
        }

        return $collectionReferences;
    }

    public function loadItem($itemId, int $status): Item
    {
        $itemId = $itemId instanceof UuidInterface ? $itemId->toString() : $itemId;
        $numericId = is_int($itemId) ? $itemId : UuidFactory::getId(UuidFactory::TYPE_ITEM, $itemId);

        $row = $numericId !== null ? $this->gateway->loadItem($numericId) : null;
        $collection = $row !== null ? $this->findCollection((int) $row['collection_id'], $status) : null;

        foreach ($collection !== null ? $this->loadCollectionItems($collection) : [] as $item) {
            if ($item->id === $numericId) {
                return $item;
            }
        }

        throw new NotFoundException('item', $itemId);
    }

    public function loadItemWithPosition(Collection $collection, int $position): Item
    {
        foreach ($this->loadCollectionItems($collection) as $item) {
            if ($item->position === $position) {
                return $item;
            }
        }

        throw new NotFoundException(
            sprintf(
                'item in collection with ID "%s" at position %d',
                $collection->id,
                $position,
            ),
        );
    }

    public function loadCollectionItems(Collection $collection): array
    {
        $collectionRow = $collection->id > 0 ? $this->gateway->loadCollection($collection->id) : null;
        if ($collectionRow === null) {
            return [];
        }

        $source = $this->getSource($collection->blockId, $collectionRow);
        if (!$source['items']) {
            return [];
        }

        $itemRows = $this->gateway->loadCollectionItems($collection->id);
        $itemSettings = $this->blockSettings->getItemSettings(
            $itemRows,
            $this->gateway->loadBlockParameters([$collection->blockId])[$collection->blockId] ?? [],
        );

        $items = [];
        foreach ($itemRows as $row) {
            // Other values are placeholders for content which does not have a location yet
            if ((int) $row['value_id'] <= 0 || !in_array($row['value_type'], self::LOCATION_VALUE_TYPES, true)) {
                continue;
            }

            $uuid = UuidFactory::create(UuidFactory::TYPE_ITEM, (int) $row['id']);
            $settings = $itemSettings[(int) $row['id']];
            $this->blockSettings->remember($uuid, $collection->status, $settings);

            $items[] = Item::fromArray(
                [
                    'id' => (int) $row['id'],
                    'uuid' => $uuid,
                    'collectionId' => $collection->id,
                    'collectionUuid' => $collection->uuid,
                    // Items of a query stay at their position between the results of the query
                    'position' => $source['query_type'] !== null ? (int) $row['position'] : count($items),
                    'value' => (int) $row['value_id'],
                    'valueType' => self::ITEM_VALUE_TYPE,
                    'viewType' => $this->getItemViewType($collection->blockId, (int) LayoutLoader::getExponentialStatus($collection->status), $settings['view_type']),
                    'status' => $collection->status,
                    'config' => $settings['config'],
                ],
            );
        }

        return $items;
    }

    public function loadQuery($queryId, int $status): Query
    {
        $queryId = $queryId instanceof UuidInterface ? $queryId->toString() : $queryId;

        $blockId = is_int($queryId) ?
            ($queryId < 0 ? -$queryId : null) :
            UuidFactory::getId(UuidFactory::TYPE_BLOCK_QUERY, $queryId);

        if ($blockId !== null) {
            $collectionRow = $this->gateway->loadBlockCollection($blockId);
            $collectionId = $collectionRow !== null ? (int) $collectionRow['id'] : -$blockId;
        } else {
            $numericId = is_int($queryId) ? $queryId : UuidFactory::getId(UuidFactory::TYPE_QUERY, $queryId);
            $queryRow = $numericId !== null ? $this->gateway->loadQuery($numericId) : null;
            $collectionId = $queryRow !== null ? (int) $queryRow['collection_id'] : null;
        }

        $collection = $collectionId !== null ? $this->findCollection($collectionId, $status) : null;
        $query = $collection !== null ? $this->findQuery($collection) : null;

        if ($query === null || !in_array($queryId, [$query->id, $query->uuid], true)) {
            throw new NotFoundException('query', $queryId);
        }

        return $query;
    }

    public function loadCollectionQuery(Collection $collection): Query
    {
        $query = $this->findQuery($collection);

        if ($query === null) {
            throw new NotFoundException('query for collection', $collection->id);
        }

        return $query;
    }

    public function loadSlot($slotId, int $status): Slot
    {
        throw new NotFoundException('slot', $slotId instanceof UuidInterface ? $slotId->toString() : $slotId);
    }

    public function loadCollectionSlots(Collection $collection): array
    {
        return [];
    }

    public function collectionExists($collectionId, int $status): bool
    {
        $collectionId = $collectionId instanceof UuidInterface ? $collectionId->toString() : $collectionId;

        return $this->findCollection($collectionId, $status) !== null;
    }

    public function slotWithPositionExists(Collection $collection, int $position): bool
    {
        return false;
    }

    public function createCollection(CollectionCreateStruct $collectionCreateStruct, Block $block, string $collectionIdentifier): Collection
    {
        throw ReadOnlyStorageException::cannotWrite('createCollection');
    }

    public function createCollectionTranslation(Collection $collection, string $locale, string $sourceLocale): Collection
    {
        throw ReadOnlyStorageException::cannotWrite('createCollectionTranslation');
    }

    public function createCollectionReference(Collection $collection, Block $block, string $collectionIdentifier): CollectionReference
    {
        throw ReadOnlyStorageException::cannotWrite('createCollectionReference');
    }

    public function setMainTranslation(Collection $collection, string $mainLocale): Collection
    {
        throw ReadOnlyStorageException::cannotWrite('setMainTranslation');
    }

    public function updateCollection(Collection $collection, CollectionUpdateStruct $collectionUpdateStruct): Collection
    {
        throw ReadOnlyStorageException::cannotWrite('updateCollection');
    }

    public function copyCollection(Collection $collection, Block $block, string $collectionIdentifier): Collection
    {
        throw ReadOnlyStorageException::cannotWrite('copyCollection');
    }

    public function createCollectionStatus(Collection $collection, int $newStatus): Collection
    {
        throw ReadOnlyStorageException::cannotWrite('createCollectionStatus');
    }

    public function deleteCollection(int $collectionId, ?int $status = null): void
    {
        throw ReadOnlyStorageException::cannotWrite('deleteCollection');
    }

    public function deleteBlockCollections(array $blockIds, ?int $status = null): void
    {
        throw ReadOnlyStorageException::cannotWrite('deleteBlockCollections');
    }

    public function deleteCollectionTranslation(Collection $collection, string $locale): Collection
    {
        throw ReadOnlyStorageException::cannotWrite('deleteCollectionTranslation');
    }

    public function addItem(Collection $collection, ItemCreateStruct $itemCreateStruct): Item
    {
        throw ReadOnlyStorageException::cannotWrite('addItem');
    }

    public function updateItem(Item $item, ItemUpdateStruct $itemUpdateStruct): Item
    {
        $itemRow = isset($item->id) && $item->status === Value::STATUS_DRAFT ? $this->gateway->loadItem($item->id) : null;
        $collectionRow = $itemRow !== null ? $this->gateway->loadCollection((int) $itemRow['collection_id']) : null;
        $blockRow = $collectionRow !== null ? $this->gateway->loadBlock((int) $collectionRow['block_id'], Gateway::STATUS_DRAFT) : null;

        if (
            $this->layoutWriter === null
            || $itemRow === null
            || $blockRow === null
            || !BlockSettings::isSupported($itemRow)
            || !BlockSettings::isSupported($blockRow)
        ) {
            throw ReadOnlyStorageException::cannotWrite('updateItem');
        }

        $blockId = (int) $blockRow['id'];
        $parameters = $this->gateway->loadBlockParameters([$blockId])[$blockId] ?? [];
        $itemRows = $this->gateway->loadBlockItems($blockId);
        $itemSettings = $this->blockSettings->getItemSettings($itemRows, $parameters);
        $settings = $itemSettings[$item->id];

        // A stored view type which cannot be used here is not shown, and must not be lost because of that
        if ($itemUpdateStruct->viewType !== null && $itemUpdateStruct->viewType !== (string) $item->viewType) {
            $settings['view_type'] = trim($itemUpdateStruct->viewType);
        }

        foreach ($itemUpdateStruct->config ?? [] as $configKey => $values) {
            $storedValues = $settings['config'][$configKey] ?? null;
            $settings['config'][$configKey] = $values + (is_array($storedValues) ? $storedValues : []);
        }

        if ($settings !== $itemSettings[$item->id]) {
            $itemSettings[$item->id] = $settings;
            $blockSettings = $this->blockSettings->getBlockSettings($blockRow, $parameters);

            $this->layoutWriter->updateBlockSettings(
                $blockRow,
                $blockRow['config'] === null ? $this->blockSettings->getBlockColumns($blockSettings) : [],
                [$item->id => $this->blockSettings->getItemColumns($settings)] + $this->blockSettings->getMissingItemColumns($itemRows, $itemSettings),
                $this->blockSettings->createCopy($blockSettings, $itemRows, $itemSettings),
            );
        }

        return $this->loadItem($item->id, $item->status);
    }

    public function moveItem(Item $item, int $position): Item
    {
        throw ReadOnlyStorageException::cannotWrite('moveItem');
    }

    public function switchItemPositions(Item $item1, Item $item2): void
    {
        throw ReadOnlyStorageException::cannotWrite('switchItemPositions');
    }

    public function deleteItem(Item $item): void
    {
        throw ReadOnlyStorageException::cannotWrite('deleteItem');
    }

    public function deleteItems(Collection $collection): Collection
    {
        throw ReadOnlyStorageException::cannotWrite('deleteItems');
    }

    public function addSlot(Collection $collection, SlotCreateStruct $slotCreateStruct): Slot
    {
        throw ReadOnlyStorageException::cannotWrite('addSlot');
    }

    public function updateSlot(Slot $slot, SlotUpdateStruct $slotUpdateStruct): Slot
    {
        throw ReadOnlyStorageException::cannotWrite('updateSlot');
    }

    public function deleteSlot(Slot $slot): void
    {
        throw ReadOnlyStorageException::cannotWrite('deleteSlot');
    }

    public function deleteSlots(Collection $collection): Collection
    {
        throw ReadOnlyStorageException::cannotWrite('deleteSlots');
    }

    public function createQuery(Collection $collection, QueryCreateStruct $queryCreateStruct): Query
    {
        throw ReadOnlyStorageException::cannotWrite('createQuery');
    }

    public function updateQueryTranslation(Query $query, string $locale, QueryTranslationUpdateStruct $translationUpdateStruct): Query
    {
        throw ReadOnlyStorageException::cannotWrite('updateQueryTranslation');
    }

    public function deleteCollectionQuery(Collection $collection): void
    {
        throw ReadOnlyStorageException::cannotWrite('deleteCollectionQuery');
    }

    /**
     * @param int|string $collectionId
     */
    private function findCollection($collectionId, int $status): ?Collection
    {
        $blockId = is_int($collectionId) ?
            ($collectionId < 0 ? -$collectionId : null) :
            UuidFactory::getId(UuidFactory::TYPE_BLOCK_COLLECTION, $collectionId);

        if ($blockId === null) {
            $numericId = is_int($collectionId) ? $collectionId : UuidFactory::getId(UuidFactory::TYPE_COLLECTION, $collectionId);
            $collectionRow = $numericId !== null ? $this->gateway->loadCollection($numericId) : null;
            if ($collectionRow === null) {
                return null;
            }

            $blockId = (int) $collectionRow['block_id'];
        }

        try {
            $collections = $this->loadCollections($this->blockHandler->loadBlock($blockId, $status));
        } catch (NotFoundException $e) {
            return null;
        }

        foreach ($collections as $collection) {
            if (in_array($collectionId, [$collection->id, $collection->uuid], true)) {
                return $collection;
            }
        }

        return null;
    }

    /**
     * Returns the view type of a single item, or null if it has none which can be used here.
     */
    private function getItemViewType(int $blockId, int $status, string $viewType): ?string
    {
        $blockRow = $viewType !== '' ? $this->gateway->loadBlock($blockId, $status) : null;
        if ($blockRow === null) {
            return null;
        }

        [, , $itemViewType] = $this->identifierMap->getBlockDefinition(
            (string) $blockRow['definition_identifier'],
            (string) $blockRow['view_type'],
            $viewType,
        );

        // Another view type is returned if the block does not have this one here
        return $itemViewType === $viewType ? $viewType : null;
    }

    private function findQuery(Collection $collection): ?Query
    {
        $source = $this->getSource(
            $collection->blockId,
            $collection->id > 0 ? $this->gateway->loadCollection($collection->id) : null,
        );

        if ($source['query_type'] === null) {
            return null;
        }

        $type = $this->identifierMap->getQueryType($source['query_type']);
        $queryType = $this->definitions->getQueryType($type);

        return Query::fromArray(
            [
                'id' => $source['query_id'],
                'uuid' => $source['query_id'] > 0 ?
                    UuidFactory::create(UuidFactory::TYPE_QUERY, $source['query_id']) :
                    UuidFactory::create(UuidFactory::TYPE_BLOCK_QUERY, $source['query_id']),
                'collectionId' => $collection->id,
                'collectionUuid' => $collection->uuid,
                'type' => $type,
                'status' => $collection->status,
                'isTranslatable' => $collection->isTranslatable,
                'mainLocale' => $collection->mainLocale,
                'alwaysAvailable' => $collection->alwaysAvailable,
                'availableLocales' => $collection->availableLocales,
                'parameters' => [
                    $collection->mainLocale => $queryType !== null ?
                        $this->parameterNormalizer->normalize($queryType, $source['parameters']) :
                        $source['parameters'],
                ],
            ],
        );
    }

    /**
     * @param array<string, mixed>|null $collectionRow
     */
    private function mapCollection(Block $block, ?array $collectionRow): Collection
    {
        $collectionId = $collectionRow !== null ? (int) $collectionRow['id'] : -$block->id;
        $source = $this->getSource($block->id, $collectionRow);

        return Collection::fromArray(
            [
                'id' => $collectionId,
                'uuid' => $collectionId > 0 ?
                    UuidFactory::create(UuidFactory::TYPE_COLLECTION, $collectionId) :
                    UuidFactory::create(UuidFactory::TYPE_BLOCK_COLLECTION, $collectionId),
                'blockId' => $block->id,
                'blockUuid' => $block->uuid,
                // Exponential does not use the status of the collection, only the one of the block
                'status' => $block->status,
                'offset' => $source['offset'],
                'limit' => $source['limit'] > 0 ? $source['limit'] : null,
                'isTranslatable' => false,
                'mainLocale' => $block->mainLocale,
                'alwaysAvailable' => true,
                'availableLocales' => [$block->mainLocale],
            ],
        );
    }

    /**
     * Returns where the items of the block come from.
     *
     * @param array<string, mixed>|null $collectionRow
     *
     * @return array{items: bool, query_type: string|null, query_id: int, parameters: array<string, mixed>, offset: int, limit: int}
     */
    private function getSource(int $blockId, ?array $collectionRow): array
    {
        $isDynamic = $collectionRow !== null && $collectionRow['collection_type'] === 'dynamic';
        $offset = (int) ($collectionRow['offset_value'] ?? 0);
        $limit = (int) ($collectionRow['limit_value'] ?? 0);

        $queryRow = $isDynamic ? $this->gateway->loadCollectionQuery((int) $collectionRow['id']) : null;
        if ($queryRow !== null) {
            $parameters = json_decode((string) $queryRow['parameters'], true);
            $parameters = is_array($parameters) ? $parameters : [];

            if (is_numeric($parameters['parent_location_id'] ?? null)) {
                $parameters['parent_location_id'] = $this->referenceResolver->resolveLocationId((int) $parameters['parent_location_id']);
            }

            return [
                // Exponential only puts the picked items between the results when the results start with the first one
                'items' => $offset === 0,
                'query_type' => (string) $queryRow['query_type'],
                'query_id' => (int) $queryRow['id'],
                'parameters' => $parameters,
                'offset' => $offset,
                'limit' => $limit > 0 ? $limit : (int) ($parameters['limit'] ?? 0),
            ];
        }

        $blockParameters = $this->gateway->loadBlockParameters([$blockId])[$blockId] ?? [];
        unset($blockParameters[BlockSettings::PARAMETER]);
        $parentId = (int) ($blockParameters['parent_node_id'] ?? 0);
        $queryType = trim((string) ($blockParameters['query_type'] ?? ''));

        if ($queryType === '') {
            $usesItems = $collectionRow !== null
                && !$isDynamic
                && $parentId <= 0
                && (int) ($blockParameters['node_id'] ?? 0) <= 0
                && count($this->gateway->loadCollectionItems((int) $collectionRow['id'])) > 0;

            $queryType = $usesItems ? 'manual' : 'children';
        }

        if ($queryType === 'manual' || (isset(self::BLOCK_QUERY_TYPES[$queryType]) && $parentId <= 0)) {
            return [
                'items' => $queryType === 'manual',
                'query_type' => null,
                'query_id' => 0,
                'parameters' => [],
                'offset' => $offset,
                'limit' => $limit,
            ];
        }

        $isSearch = isset(self::BLOCK_QUERY_TYPES[$queryType]);

        return [
            'items' => false,
            'query_type' => $isSearch ? 'exponential_content_search' : $queryType,
            'query_id' => -$blockId,
            'parameters' => $isSearch ? $this->getSearchParameters($queryType, $parentId, $blockParameters) : $blockParameters,
            'offset' => (int) ($blockParameters['offset'] ?? 0),
            'limit' => (int) ($blockParameters['limit'] ?? self::BLOCK_QUERY_LIMIT),
        ];
    }

    /**
     * Returns the parameters of the content search query which finds the same content as the query set in the
     * parameters of the block.
     *
     * @param array<string, string|null> $blockParameters
     *
     * @return array<string, mixed>
     */
    private function getSearchParameters(string $queryType, int $parentId, array $blockParameters): array
    {
        $sort = $queryType !== 'latest' ? explode(':', (string) ($blockParameters['sort'] ?? '')) : [''];
        $sortTypes = [
            'name' => 'content_name',
            'content_name' => 'content_name',
            'modified' => 'date_modified',
            'date_modified' => 'date_modified',
            'priority' => 'location_priority',
        ];

        $contentTypes = preg_split('/[\s,]+/', (string) ($blockParameters['class_filter'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
        $contentTypes = is_array($contentTypes) ? $contentTypes : [];

        return [
            'use_current_location' => false,
            'parent_location_id' => $parentId,
            'sort_type' => $sortTypes[trim($sort[0])] ?? 'date_published',
            'sort_direction' => trim($sort[1] ?? '') === 'asc' ? 'ascending' : 'descending',
            'query_type' => self::BLOCK_QUERY_TYPES[$queryType],
            'only_main_locations' => false,
            'filter_by_content_type' => count($contentTypes) > 0,
            'content_types' => array_map('strval', $contentTypes),
            'content_types_filter' => ($blockParameters['class_filter_type'] ?? '') === 'exclude' ? 'exclude' : 'include',
        ];
    }
}
