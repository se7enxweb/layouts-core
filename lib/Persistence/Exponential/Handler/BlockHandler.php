<?php

declare(strict_types=1);

namespace Netgen\Layouts\Persistence\Exponential\Handler;

use Netgen\Layouts\Block\BlockDefinitionInterface;
use Netgen\Layouts\Block\ContainerDefinitionInterface;
use Netgen\Layouts\Exception\NotFoundException;
use Netgen\Layouts\Exception\Persistence\ReadOnlyStorageException;
use Netgen\Layouts\Persistence\Exponential\BlockSettings;
use Netgen\Layouts\Persistence\Exponential\Definitions;
use Netgen\Layouts\Persistence\Exponential\Gateway;
use Netgen\Layouts\Persistence\Exponential\IdentifierMap;
use Netgen\Layouts\Persistence\Exponential\LayoutLoader;
use Netgen\Layouts\Persistence\Exponential\LayoutWriter;
use Netgen\Layouts\Persistence\Exponential\LocaleMapper;
use Netgen\Layouts\Persistence\Exponential\ParameterDenormalizer;
use Netgen\Layouts\Persistence\Exponential\ParameterNormalizer;
use Netgen\Layouts\Persistence\Exponential\ReferenceResolver;
use Netgen\Layouts\Persistence\Exponential\UuidFactory;
use Netgen\Layouts\Persistence\Handler\BlockHandlerInterface;
use Netgen\Layouts\Persistence\Values\Block\Block;
use Netgen\Layouts\Persistence\Values\Block\BlockCreateStruct;
use Netgen\Layouts\Persistence\Values\Block\BlockTranslationUpdateStruct;
use Netgen\Layouts\Persistence\Values\Block\BlockUpdateStruct;
use Netgen\Layouts\Persistence\Values\Layout\Layout;
use Netgen\Layouts\Persistence\Values\Value;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;

use function array_filter;
use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function count;
use function in_array;
use function is_array;
use function is_int;
use function is_numeric;
use function ksort;
use function mb_strtolower;
use function sort;
use function sprintf;
use function str_starts_with;
use function trim;

/**
 * Reads the blocks made in Exponential Layouts from its own tables.
 *
 * Exponential does not have root blocks: the blocks without a parent belong to the zone. The root block of the zone
 * is made up here, and its ID is the negative ID of the zone. Rows without a block definition, which are left over
 * from imported layouts, are not shown by Exponential and are left out.
 *
 * The name and the parameters in the main language of blocks in drafts can be changed. Other changes are refused.
 */
final class BlockHandler implements BlockHandlerInterface
{
    private Gateway $gateway;

    private LayoutLoader $layoutLoader;

    private IdentifierMap $identifierMap;

    private Definitions $definitions;

    private ParameterNormalizer $parameterNormalizer;

    private ReferenceResolver $referenceResolver;

    private LocaleMapper $localeMapper;

    private ?LayoutWriter $layoutWriter;

    private ParameterDenormalizer $parameterDenormalizer;

    private BlockSettings $blockSettings;

    public function __construct(
        Gateway $gateway,
        LayoutLoader $layoutLoader,
        IdentifierMap $identifierMap,
        Definitions $definitions,
        ParameterNormalizer $parameterNormalizer,
        ReferenceResolver $referenceResolver,
        LocaleMapper $localeMapper,
        ?LayoutWriter $layoutWriter = null,
        ?ParameterDenormalizer $parameterDenormalizer = null,
        ?BlockSettings $blockSettings = null
    ) {
        $this->gateway = $gateway;
        $this->layoutLoader = $layoutLoader;
        $this->identifierMap = $identifierMap;
        $this->definitions = $definitions;
        $this->parameterNormalizer = $parameterNormalizer;
        $this->referenceResolver = $referenceResolver;
        $this->localeMapper = $localeMapper;
        $this->layoutWriter = $layoutWriter;
        $this->parameterDenormalizer = $parameterDenormalizer ?? new ParameterDenormalizer($parameterNormalizer);
        $this->blockSettings = $blockSettings ?? new BlockSettings($gateway);
    }

    public function loadBlock($blockId, int $status): Block
    {
        $blockId = $blockId instanceof UuidInterface ? $blockId->toString() : $blockId;
        $block = $this->findBlock($blockId, $status);

        if ($block === null) {
            throw new NotFoundException('block', $blockId);
        }

        return $block;
    }

    public function blockExists($blockId, int $status): bool
    {
        $blockId = $blockId instanceof UuidInterface ? $blockId->toString() : $blockId;

        return $this->findBlock($blockId, $status) !== null;
    }

    public function loadLayoutBlocks(Layout $layout): array
    {
        $layoutRow = $this->layoutLoader->loadLayoutData($layout->id, $layout->status);
        if ($layoutRow === null) {
            return [];
        }

        $blocks = [];
        foreach ($this->layoutLoader->loadZoneGroups($layoutRow) as $zoneRows) {
            $rootBlock = $this->mapRootBlock($zoneRows, $layout);
            $blocks = [...$blocks, $rootBlock, ...$this->loadDescendants($rootBlock)];
        }

        return $blocks;
    }

    public function loadChildBlocks(Block $block, ?string $placeholder = null): array
    {
        $rows = $block->id < 0 ?
            $this->loadTopLevelRows($block) :
            $this->loadChildRows($block);

        if ($placeholder !== null) {
            $rows = array_values(
                array_filter($rows, static fn (array $row): bool => $row['placeholder'] === $placeholder),
            );
        }

        return $this->mapBlocks($rows, $block);
    }

    public function createBlock(BlockCreateStruct $blockCreateStruct, Layout $layout, ?Block $targetBlock = null, ?string $placeholder = null): Block
    {
        throw ReadOnlyStorageException::cannotWrite('createBlock');
    }

    public function createBlockTranslation(Block $block, string $locale, string $sourceLocale): Block
    {
        throw ReadOnlyStorageException::cannotWrite('createBlockTranslation');
    }

    public function updateBlock(Block $block, BlockUpdateStruct $blockUpdateStruct): Block
    {
        $row = $this->loadWritableRow($block);
        $storedBlock = $this->loadBlock($block->id, $block->status);

        if (
            ($blockUpdateStruct->viewType ?? $storedBlock->viewType) !== $storedBlock->viewType
            || ($blockUpdateStruct->itemViewType ?? $storedBlock->itemViewType) !== $storedBlock->itemViewType
        ) {
            throw ReadOnlyStorageException::cannotStore('the view type of a block cannot be changed here yet');
        }

        if (
            !BlockSettings::isSupported($row)
            && (($blockUpdateStruct->alwaysAvailable ?? $storedBlock->alwaysAvailable) !== $storedBlock->alwaysAvailable
            || ($blockUpdateStruct->isTranslatable ?? $storedBlock->isTranslatable) !== $storedBlock->isTranslatable)
        ) {
            throw ReadOnlyStorageException::cannotStore('blocks do not have a setting for availability of translations there');
        }

        $definition = $this->definitions->getBlockDefinition($storedBlock->definitionIdentifier);
        foreach ($blockUpdateStruct->config ?? [] as $configKey => $values) {
            $configDefinition = $definition !== null ? $definition->getConfigDefinitions()[$configKey] ?? null : null;
            $defaultValues = $configDefinition !== null ? $this->parameterNormalizer->normalize($configDefinition, []) : [];

            foreach ($values as $name => $value) {
                if (!BlockSettings::isSupported($row) && !$this->parameterDenormalizer->isSame($value, $defaultValues[$name] ?? null)) {
                    throw ReadOnlyStorageException::cannotStore(sprintf('blocks do not have the "%s" configuration there', $configKey));
                }
            }
        }

        $name = trim($blockUpdateStruct->name ?? $storedBlock->name);
        if ($name !== trim($storedBlock->name)) {
            $this->getLayoutWriter()->updateBlock($row, ['name' => $name]);
        }

        if (BlockSettings::isSupported($row)) {
            $this->updateSettings($row, $storedBlock, $blockUpdateStruct);
        }

        return $this->loadBlock($block->id, $block->status);
    }

    public function updateBlockTranslation(Block $block, string $locale, BlockTranslationUpdateStruct $translationUpdateStruct): Block
    {
        $row = $this->loadWritableRow($block);
        $storedBlock = $this->loadBlock($block->id, $block->status);
        $definition = $this->definitions->getBlockDefinition($storedBlock->definitionIdentifier);

        $changedValues = [];
        foreach ($translationUpdateStruct->parameters ?? [] as $name => $value) {
            $storedValue = $storedBlock->parameters[$locale][$name] ?? null;

            // The platform copies the values of untranslatable parameters to all translations. Exponential does not need the
            // copy, as it uses the value of the main language if there is no translation.
            if (
                $locale !== $storedBlock->mainLocale
                && $definition !== null
                && !$this->parameterDenormalizer->isTranslatable($definition, (string) $name)
                && $this->parameterDenormalizer->isSame($value, $storedBlock->parameters[$storedBlock->mainLocale][$name] ?? null)
            ) {
                continue;
            }

            if (
                $definition === null ?
                    !$this->parameterDenormalizer->isSame($value, $storedValue) :
                    $this->parameterDenormalizer->isChanged($definition, (string) $name, $value, $storedValue)
            ) {
                $changedValues[$name] = $value;
            }
        }

        if (count($changedValues) === 0) {
            return $storedBlock;
        }

        if ($definition === null) {
            throw ReadOnlyStorageException::cannotStore(sprintf('the block definition "%s" does not exist here', $storedBlock->definitionIdentifier));
        }

        if ($locale !== $storedBlock->mainLocale) {
            throw ReadOnlyStorageException::cannotStore('translations of blocks cannot be changed here yet');
        }

        $parameters = $this->parameterDenormalizer->denormalize($definition, $changedValues);

        // What is about to be stored has to be read as what was asked for, and nothing else may change with it
        $newValues = $this->normalizeParameters(
            $row,
            $definition,
            $parameters + ($this->gateway->loadBlockParameters([$block->id])[$block->id] ?? []),
        );

        foreach ($changedValues + $storedBlock->parameters[$locale] as $name => $value) {
            if (!$this->parameterDenormalizer->isSame($newValues[$name] ?? null, $value)) {
                throw ReadOnlyStorageException::cannotStore(sprintf('the value of "%s" cannot be stored without changing it', $name));
            }
        }

        $this->getLayoutWriter()->updateBlockParameters($row, $parameters);

        return $this->loadBlock($block->id, $block->status);
    }

    public function setMainTranslation(Block $block, string $mainLocale): Block
    {
        throw ReadOnlyStorageException::cannotWrite('setMainTranslation');
    }

    public function copyBlock(Block $block, Block $targetBlock, string $placeholder, ?int $position = null): Block
    {
        throw ReadOnlyStorageException::cannotWrite('copyBlock');
    }

    public function moveBlock(Block $block, Block $targetBlock, string $placeholder, int $position): Block
    {
        throw ReadOnlyStorageException::cannotWrite('moveBlock');
    }

    public function moveBlockToPosition(Block $block, int $position): Block
    {
        throw ReadOnlyStorageException::cannotWrite('moveBlockToPosition');
    }

    public function createBlockStatus(Block $block, int $newStatus): Block
    {
        throw ReadOnlyStorageException::cannotWrite('createBlockStatus');
    }

    public function restoreBlock(Block $block, int $fromStatus): Block
    {
        throw ReadOnlyStorageException::cannotWrite('restoreBlock');
    }

    public function deleteBlock(Block $block): void
    {
        throw ReadOnlyStorageException::cannotWrite('deleteBlock');
    }

    public function deleteBlockTranslation(Block $block, string $locale): Block
    {
        throw ReadOnlyStorageException::cannotWrite('deleteBlockTranslation');
    }

    public function deleteLayoutBlocks(int $layoutId, ?int $status = null): void
    {
        throw ReadOnlyStorageException::cannotWrite('deleteLayoutBlocks');
    }

    public function deleteBlocks(array $blockIds, ?int $status = null): void
    {
        throw ReadOnlyStorageException::cannotWrite('deleteBlocks');
    }

    /**
     * @param int|string $blockId
     * @param int[] $visitedIds IDs of the blocks below the block, which guard against blocks nested in themselves
     */
    private function findBlock($blockId, int $status, array $visitedIds = []): ?Block
    {
        $exponentialStatus = LayoutLoader::getExponentialStatus($status);
        if ($exponentialStatus === null) {
            return null;
        }

        $zoneId = is_int($blockId) ?
            ($blockId < 0 ? -$blockId : null) :
            UuidFactory::getId(UuidFactory::TYPE_ZONE, $blockId);

        if ($zoneId !== null) {
            return $this->findRootBlock($zoneId, $status);
        }

        $numericId = is_int($blockId) ? $blockId : UuidFactory::getId(UuidFactory::TYPE_BLOCK, $blockId);

        $row = $numericId !== null ?
            $this->gateway->loadBlock($numericId, $exponentialStatus) :
            $this->gateway->loadBlockByUuid((string) $blockId, $exponentialStatus);

        if ($row === null || in_array((int) $row['id'], $visitedIds, true)) {
            return null;
        }

        $parentRow = (int) $row['parent_id'] > 0 ?
            $this->gateway->loadBlock((int) $row['parent_id'], $exponentialStatus) :
            null;

        $parentBlock = $parentRow !== null ?
            $this->findBlock((int) $parentRow['id'], $status, [...$visitedIds, (int) $row['id']]) :
            $this->findRootBlock((int) $row['zone_id'], $status);

        if ($parentBlock === null) {
            return null;
        }

        foreach ($this->loadChildBlocks($parentBlock) as $block) {
            if ($block->id === (int) $row['id']) {
                return $block;
            }
        }

        return null;
    }

    private function findRootBlock(int $zoneId, int $status): ?Block
    {
        $zoneRow = $this->gateway->loadZone($zoneId);
        if ($zoneRow === null || (int) $zoneRow['status'] !== LayoutLoader::getExponentialStatus($status)) {
            return null;
        }

        $layoutRow = $this->layoutLoader->loadLayoutData((int) $zoneRow['layout_id'], $status);
        if ($layoutRow === null) {
            return null;
        }

        foreach ($this->layoutLoader->loadZoneGroups($layoutRow) as $zoneRows) {
            if (in_array($zoneId, $this->getIds($zoneRows), true)) {
                return $this->mapRootBlock($zoneRows, $this->layoutLoader->mapLayouts([$layoutRow])[0]);
            }
        }

        return null;
    }

    /**
     * @return \Netgen\Layouts\Persistence\Values\Block\Block[]
     */
    private function loadDescendants(Block $block): array
    {
        $blocks = [];
        foreach ($this->loadChildBlocks($block) as $childBlock) {
            $blocks = [...$blocks, $childBlock, ...$this->loadDescendants($childBlock)];
        }

        return $blocks;
    }

    /**
     * Returns the blocks which Exponential shows directly in the zone (or in all zones shown by the root block).
     *
     * @return array<int, array<string, mixed>>
     */
    private function loadTopLevelRows(Block $rootBlock): array
    {
        $zoneRow = $this->gateway->loadZone(-$rootBlock->id);
        $layoutRow = $zoneRow !== null ? $this->layoutLoader->loadLayoutData((int) $zoneRow['layout_id'], $rootBlock->status) : null;
        if ($zoneRow === null || $layoutRow === null) {
            return [];
        }

        $zoneRows = $this->layoutLoader->loadZoneGroups($layoutRow)[
            $this->identifierMap->getZone((string) $layoutRow['layout_type'], (string) $zoneRow['identifier'])
        ] ?? [$zoneRow];

        $topLevelRows = [];
        foreach ($zoneRows as $groupZoneRow) {
            $sourceZoneRow = count($zoneRows) > 1 ?
                $this->layoutLoader->loadLinkedZone($groupZoneRow) ?? $groupZoneRow :
                $groupZoneRow;

            $rows = $this->gateway->loadZoneBlocks([(int) $sourceZoneRow['id']], (int) $sourceZoneRow['status']);

            $parentIds = [];
            foreach ($rows as $row) {
                if ((string) $row['definition_identifier'] !== '') {
                    $parentIds[(int) $row['id']] = true;
                }
            }

            foreach ($rows as $row) {
                if ((string) $row['definition_identifier'] !== '' && !isset($parentIds[(int) $row['parent_id']])) {
                    $row['placeholder'] = 'root';
                    $topLevelRows[] = $row;
                }
            }
        }

        return $this->numberPositions($topLevelRows);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function loadChildRows(Block $block): array
    {
        $rows = $this->gateway->loadChildBlocks($block->id, (int) LayoutLoader::getExponentialStatus($block->status));

        $definition = $this->definitions->getBlockDefinition($block->definitionIdentifier);
        $placeholders = $definition instanceof ContainerDefinitionInterface ? $definition->getPlaceholders() : [];

        foreach ($rows as &$row) {
            if (count($placeholders) > 0 && !in_array($row['placeholder'], $placeholders, true)) {
                $row['placeholder'] = array_values($placeholders)[0];
            }
        }

        return $this->numberPositions($rows);
    }

    /**
     * Positions of blocks can have gaps in Exponential, while the platform counts them from zero.
     *
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<int, array<string, mixed>>
     */
    private function numberPositions(array $rows): array
    {
        $placeholders = [];
        foreach ($rows as $row) {
            $placeholders[(string) $row['placeholder']][] = $row;
        }

        ksort($placeholders);

        $numberedRows = [];
        foreach ($placeholders as $placeholderRows) {
            foreach ($placeholderRows as $position => $row) {
                $numberedRows[] = ['position' => $position] + $row;
            }
        }

        return $numberedRows;
    }

    /**
     * @param non-empty-list<array<string, mixed>> $zoneRows
     */
    private function mapRootBlock(array $zoneRows, Layout $layout): Block
    {
        $zoneId = (int) $zoneRows[0]['id'];

        return Block::fromArray(
            [
                'id' => -$zoneId,
                'uuid' => UuidFactory::create(UuidFactory::TYPE_ZONE, $zoneId),
                'layoutId' => $layout->id,
                'layoutUuid' => $layout->uuid,
                'depth' => 0,
                'path' => '/' . -$zoneId . '/',
                'parentId' => null,
                'parentUuid' => null,
                'placeholder' => null,
                'position' => null,
                'definitionIdentifier' => '',
                'viewType' => '',
                'itemViewType' => '',
                'name' => '',
                'isTranslatable' => false,
                'mainLocale' => $layout->mainLocale,
                'alwaysAvailable' => true,
                'status' => $layout->status,
                'config' => [],
                'parameters' => [$layout->mainLocale => []],
                'availableLocales' => [$layout->mainLocale],
            ],
        );
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     *
     * @return \Netgen\Layouts\Persistence\Values\Block\Block[]
     */
    private function mapBlocks(array $rows, Block $parentBlock): array
    {
        $blockIds = $this->getIds($rows);
        $parameters = $this->gateway->loadBlockParameters($blockIds);
        $translations = $this->gateway->loadBlockTranslations($blockIds);

        return array_map(
            fn (array $row): Block => $this->mapBlock(
                $row,
                $parentBlock,
                $parameters[(int) $row['id']] ?? [],
                $translations[(int) $row['id']] ?? [],
            ),
            $rows,
        );
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, string|null> $parameters
     * @param array<string, array<string, string>> $translations
     */
    private function mapBlock(array $row, Block $parentBlock, array $parameters, array $translations): Block
    {
        $blockId = (int) $row['id'];

        [$identifier, $viewType, $itemViewType] = $this->identifierMap->getBlockDefinition(
            (string) $row['definition_identifier'],
            (string) $row['view_type'],
            (string) ($row['item_view_type'] ?? ''),
        );

        $definition = $this->definitions->getBlockDefinition($identifier);
        $mainLocale = $parentBlock->mainLocale;

        $settings = $this->blockSettings->getBlockSettings($row, $parameters);
        unset($parameters[BlockSettings::PARAMETER]);

        $blockParameters = [$mainLocale => $this->normalizeParameters($row, $definition, $parameters)];
        $translatedLocales = array_map([$this->localeMapper, 'getLocale'], array_map('strval', array_keys($translations)));

        // A block which is not translatable is shown in the main language everywhere
        foreach ($settings['translatable'] ? $translations : [] as $languageCode => $translatedParameters) {
            $locale = $this->localeMapper->getLocale($languageCode);
            if ($locale === $mainLocale) {
                continue;
            }

            // A parameter without a translation is shown in the main language
            $blockParameters[$locale] = ($definition !== null ?
                $this->parameterNormalizer->normalizeStored($definition, $translatedParameters) :
                $translatedParameters) + $blockParameters[$mainLocale];
        }

        // The blocks in a container which is not shown in the main language are loaded without it
        foreach ($parentBlock->alwaysAvailable ? [] : $parentBlock->availableLocales as $locale) {
            $blockParameters[$locale] ??= $blockParameters[$mainLocale];
        }

        ksort($blockParameters);

        $availableLocales = array_values(array_unique([$mainLocale, ...array_map('strval', array_keys($blockParameters))]));
        sort($availableLocales);

        $uuid = mb_strtolower((string) ($row['uuid'] ?? ''));
        $uuid = Uuid::isValid($uuid) ? $uuid : UuidFactory::create(UuidFactory::TYPE_BLOCK, $blockId);

        // It does not matter if a block which is not translatable is translated
        $alwaysAvailable = $settings['always_available'] || !$settings['translatable'];

        $this->blockSettings->remember(
            $uuid,
            $parentBlock->status,
            ['config' => $settings['config'], 'locales' => $alwaysAvailable ? null : [$mainLocale, ...$translatedLocales]],
        );

        return Block::fromArray(
            [
                'id' => $blockId,
                'uuid' => $uuid,
                'layoutId' => $parentBlock->layoutId,
                'layoutUuid' => $parentBlock->layoutUuid,
                'depth' => $parentBlock->depth + 1,
                'path' => $parentBlock->path . $blockId . '/',
                'parentId' => $parentBlock->id,
                'parentUuid' => $parentBlock->uuid,
                'placeholder' => (string) $row['placeholder'],
                'position' => (int) $row['position'],
                'definitionIdentifier' => $identifier,
                'viewType' => $viewType,
                'itemViewType' => $itemViewType,
                'name' => (string) $row['name'],
                'isTranslatable' => $settings['translatable'] && count($availableLocales) > 1,
                'mainLocale' => $mainLocale,
                'alwaysAvailable' => $alwaysAvailable,
                'status' => $parentBlock->status,
                'config' => $settings['config'],
                'parameters' => $blockParameters,
                'availableLocales' => $availableLocales,
            ],
        );
    }

    /**
     * Returns the values of the parameters in the main language, as the platform sees them.
     *
     * @param array<string, mixed> $row
     * @param array<string, string|null> $parameters
     *
     * @return array<string, mixed>
     */
    private function normalizeParameters(array $row, ?BlockDefinitionInterface $definition, array $parameters): array
    {
        if (str_starts_with((string) $row['definition_identifier'], 'exp_component_') && is_numeric($parameters['content'] ?? null)) {
            $parameters['content'] = (string) $this->referenceResolver->resolveComponentContentId((int) $parameters['content']);
        }

        return $definition !== null ? $this->parameterNormalizer->normalize($definition, $parameters) : $parameters;
    }

    /**
     * Stores the configuration and the availability of the block, if they are changed.
     *
     * @param array<string, mixed> $row
     */
    private function updateSettings(array $row, Block $storedBlock, BlockUpdateStruct $blockUpdateStruct): void
    {
        $parameters = $this->gateway->loadBlockParameters([$storedBlock->id])[$storedBlock->id] ?? [];
        $storedSettings = $this->blockSettings->getBlockSettings($row, $parameters);
        $settings = $storedSettings;

        $definition = $this->definitions->getBlockDefinition($storedBlock->definitionIdentifier);
        $configDefinitions = $definition !== null ? $definition->getConfigDefinitions() : [];

        foreach ($blockUpdateStruct->config ?? [] as $configKey => $values) {
            $storedValues = is_array($settings['config'][$configKey] ?? null) ? $settings['config'][$configKey] : [];
            $defaultValues = isset($configDefinitions[$configKey]) ? $this->parameterNormalizer->normalize($configDefinitions[$configKey], []) : [];

            // The platform sends all values, only those which differ from what is read without them are of interest
            foreach ($values as $name => $value) {
                if (!$this->parameterDenormalizer->isSame($value, $storedValues[$name] ?? $defaultValues[$name] ?? null)) {
                    $settings['config'][$configKey] = $values + $storedValues;

                    break;
                }
            }
        }

        $alwaysAvailable = $blockUpdateStruct->alwaysAvailable ?? $storedBlock->alwaysAvailable;
        if ($alwaysAvailable !== $storedBlock->alwaysAvailable) {
            $settings['always_available'] = $alwaysAvailable;
        }

        $isTranslatable = $blockUpdateStruct->isTranslatable ?? $storedBlock->isTranslatable;
        if ($isTranslatable !== $storedBlock->isTranslatable) {
            $settings['translatable'] = $isTranslatable;
        }

        if ($settings === $storedSettings) {
            return;
        }

        $itemRows = $this->gateway->loadBlockItems($storedBlock->id);
        $itemSettings = $this->blockSettings->getItemSettings($itemRows, $parameters);

        $this->getLayoutWriter()->updateBlockSettings(
            $row,
            $this->blockSettings->getBlockColumns($settings),
            $this->blockSettings->getMissingItemColumns($itemRows, $itemSettings),
            $this->blockSettings->createCopy($settings, $itemRows, $itemSettings),
        );
    }

    /**
     * Returns the row of the block if the block belongs to a draft.
     *
     * Blocks of a linked zone can be shown together with the blocks of the draft, but they belong to the published
     * shared layout and must never be changed from another layout.
     *
     * @return array<string, mixed>
     */
    private function loadWritableRow(Block $block): array
    {
        $row = $block->id > 0 && $block->status === Value::STATUS_DRAFT ?
            $this->gateway->loadBlock($block->id, Gateway::STATUS_DRAFT) :
            null;

        if ($row === null || (int) $row['layout_id'] !== $block->layoutId) {
            throw ReadOnlyStorageException::cannotStore('only blocks which belong to the draft can be changed');
        }

        return $row;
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

    /**
     * The layout writer is missing only if the container was compiled by a version which could not write yet, as it is
     * while the cache is cleared after an update.
     */
    private function getLayoutWriter(): LayoutWriter
    {
        if ($this->layoutWriter === null) {
            throw ReadOnlyStorageException::cannotStore('the application was updated and its cache is not cleared yet');
        }

        return $this->layoutWriter;
    }
}
