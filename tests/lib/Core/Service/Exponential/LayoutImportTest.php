<?php

declare(strict_types=1);

namespace Netgen\Layouts\Tests\Core\Service\Exponential;

use Netgen\Layouts\API\Values\Block\Block;
use Netgen\Layouts\API\Values\Collection\Collection;
use Netgen\Layouts\API\Values\Collection\Query;
use Netgen\Layouts\Collection\Item\ItemDefinition;
use Netgen\Layouts\Collection\QueryType\QueryType;
use Netgen\Layouts\Collection\Registry\ItemDefinitionRegistry;
use Netgen\Layouts\Collection\Registry\QueryTypeRegistry;
use Netgen\Layouts\Exception\RuntimeException;
use Netgen\Layouts\Item\CmsItem;
use Netgen\Layouts\Item\CmsItemInterface;
use Netgen\Layouts\Item\NullCmsItem;
use Netgen\Layouts\Layout\Registry\LayoutTypeRegistry;
use Netgen\Layouts\Layout\Type\LayoutType;
use Netgen\Layouts\Layout\Type\Zone;
use Netgen\Layouts\Parameters\ParameterDefinition;
use Netgen\Layouts\Parameters\ParameterType;
use Netgen\Layouts\Persistence\Doctrine\TransactionHandler;
use Netgen\Layouts\Persistence\Exponential\Definitions;
use Netgen\Layouts\Persistence\Storage\StorageCapabilities;
use Netgen\Layouts\Persistence\Storage\StorageSelector;
use Netgen\Layouts\Persistence\TransactionHandlerInterface;
use Netgen\Layouts\Tests\Core\CoreTestCase;
use Netgen\Layouts\Tests\Persistence\Exponential\TestCaseTrait;
use Netgen\Layouts\Tests\Stubs\Container;
use Netgen\Layouts\Transfer\EntityHandler\LayoutEntityHandler;
use PHPUnit\Framework\Attributes\CoversClass;

use function json_decode;

use const JSON_THROW_ON_ERROR;

/**
 * Imports layouts into the storage of Exponential, where the draft of a layout has all languages of the site. These are
 * English and German here.
 */
#[CoversClass(LayoutEntityHandler::class)]
final class LayoutImportTest extends CoreTestCase
{
    use RegistriesTrait;
    use TestCaseTrait {
        createLayoutHandler as protected;
        createBlockHandler as protected;
        createCollectionHandler as protected;
        createLayoutResolverHandler as protected;
        createDefinitions as private createCommonDefinitions;
    }

    private const string LAYOUT_UUID = 'eeeeeeee-1111-4111-8111-eeeeeeeeeeee';

    protected function setUp(): void
    {
        $this->createExponentialDatabase();

        parent::setUp();
    }

    protected function tearDown(): void
    {
        $this->closeExponentialDatabase();
    }

    public function testLayoutWithoutTheOtherLanguagesOfTheSite(): void
    {
        $block = $this->import(['en_GB'], ['en_GB'], ['en_GB' => ['title' => 'Title', 'tag' => 'h2']]);

        self::assertSame('Title', $block->getParameter('title')->value);
        self::assertSame([], $this->loadTranslations());
    }

    public function testLayoutWithAnotherLanguage(): void
    {
        $this->import(
            ['de_DE', 'en_GB'],
            ['de_DE', 'en_GB'],
            ['en_GB' => ['title' => 'Title', 'tag' => 'h2'], 'de_DE' => ['title' => 'Titel', 'tag' => 'h2']],
        );

        self::assertSame(['Titel'], $this->loadTranslations());
    }

    public function testBlockWithoutALanguageOfItsLayout(): void
    {
        $this->import(['de_DE', 'en_GB'], ['en_GB'], ['en_GB' => ['title' => 'Title', 'tag' => 'h2']]);

        self::assertSame([], $this->loadTranslations());
    }

    public function testMissingTranslationOfBlockIsStillAnError(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Could not find locale "de_DE" in the given block data');

        $this->import(['de_DE', 'en_GB'], ['de_DE', 'en_GB'], ['en_GB' => ['title' => 'Title', 'tag' => 'h2']]);
    }

    public function testItems(): void
    {
        $collection = $this->importList(['items' => [$this->getItemData(0, 'known')]]);

        self::assertCount(1, $collection->items);
        self::assertSame(152, $collection->getItem(0)?->value);
    }

    public function testItemOfMissingContentIsRefused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The site does not have the content with the remote ID "unknown" (ibexa_location) for the item "item-1" of a list, at position 1');

        $this->importList(['items' => [$this->getItemData(0, 'known'), $this->getItemData(1, 'unknown')]]);
    }

    /**
     * The site from which the file comes did not have the content any more, and did not show the item.
     */
    public function testItemWithoutContentInTheFileIsLeftOut(): void
    {
        $collection = $this->importList(['items' => [$this->getItemData(0, 'known'), $this->getItemData(3, null)], 'query' => $this->getQueryData(false, 'known')]);

        self::assertCount(1, $collection->items);
        self::assertSame(152, $collection->getItem(0)?->value);
        self::assertTrue($collection->hasQuery);
    }

    public function testQuery(): void
    {
        $collection = $this->importList(['query' => $this->getQueryData(false, 'known')]);

        self::assertSame(152, $collection->query?->getParameter('parent_location_id')->value);
    }

    public function testQueryWithMissingContentIsRefused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The site does not have the content with the remote ID "unknown", which a query uses in "parent_location_id"');

        $this->importList(['query' => $this->getQueryData(false, 'unknown')]);
    }

    public function testMissingContentWhichIsNotUsedIsNoError(): void
    {
        self::assertTrue($this->importList(['query' => $this->getQueryData(true, 'unknown')])->hasQuery);
    }

    /**
     * The file has no values for the parts of a filter which is switched off, also not for the required ones.
     */
    public function testQueryWithoutFilter(): void
    {
        $query = $this->importList(['query' => $this->getFilterData(false, null, null)])->query;

        self::assertInstanceOf(Query::class, $query);
        self::assertFalse($query->getParameter('filter_by_content_type')->value);
        self::assertSame(152, $query->getParameter('parent_location_id')->value);
        self::assertNull($this->loadLastQueryParameters()['content_types_filter']);
    }

    public function testQueryWithFilter(): void
    {
        $query = $this->importList(['query' => $this->getFilterData(true, ['ng_article'], 'exclude')])->query;

        self::assertInstanceOf(Query::class, $query);
        self::assertTrue($query->getParameter('filter_by_content_type')->value);
        self::assertSame(['ng_article'], $query->getParameter('content_types')->value);
        self::assertSame('exclude', $query->getParameter('content_types_filter')->value);
    }

    protected function createItemDefinitionRegistry(): ItemDefinitionRegistry
    {
        return new ItemDefinitionRegistry(['ibexa_location' => ItemDefinition::fromArray(['valueType' => 'ibexa_location', 'configDefinitions' => []])]);
    }

    /**
     * The type of the location finds it by its remote ID, as the one which comes with the content kernel.
     */
    protected function createQueryTypeRegistry(): QueryTypeRegistry
    {
        $locationType = new class extends ParameterType {
            public static function getIdentifier(): string
            {
                return 'ibexa_location';
            }

            public function import(ParameterDefinition $parameterDefinition, mixed $value): ?int
            {
                return $value === 'known' ? 152 : null;
            }

            protected function getValueConstraints(ParameterDefinition $parameterDefinition, mixed $value): array
            {
                return [];
            }
        };

        return new QueryTypeRegistry(
            [
                'ibexa_content_search' => QueryType::fromArray(
                    [
                        'type' => 'ibexa_content_search',
                        'isEnabled' => true,
                        'parameterDefinitions' => $this->createParameterDefinitions(
                            [
                                'use_current_location' => [
                                    new ParameterType\Compound\BooleanType(),
                                    ['reverse' => true],
                                    false,
                                    ['parent_location_id' => $locationType],
                                ],
                                'filter_by_content_type' => [
                                    new ParameterType\Compound\BooleanType(),
                                    [],
                                    false,
                                    [
                                        'content_types' => [new ParameterType\ChoiceType(), ['multiple' => true, 'options' => ['Article' => 'ng_article', 'News' => 'ng_news']]],
                                        'content_types_filter' => [new ParameterType\ChoiceType(), ['options' => ['Include' => 'include', 'Exclude' => 'exclude']], 'include', [], true],
                                    ],
                                ],
                            ],
                        ),
                    ],
                ),
            ],
        );
    }

    protected function createTransactionHandler(): TransactionHandlerInterface
    {
        return new TransactionHandler($this->databaseConnection);
    }

    /**
     * The storage reads the parameters of a query by the same definitions as the import.
     */
    private function createDefinitions(): Definitions
    {
        $this->createCommonDefinitions();

        $this->registries = new Container(
            [
                'layout_type' => $this->registries->get('layout_type'),
                'block_definition' => $this->registries->get('block_definition'),
                'query_type' => $this->createQueryTypeRegistry(),
                'target_type' => $this->registries->get('target_type'),
                'condition_type' => $this->registries->get('condition_type'),
            ],
        );

        return new Definitions($this->registries);
    }

    /**
     * Imports a layout with one block, and returns the published block.
     *
     * @param string[] $layoutLocales
     * @param string[] $blockLocales
     * @param array<string, array<string, mixed>> $parameters
     */
    private function import(array $layoutLocales, array $blockLocales, array $parameters): Block
    {
        return $this->importLayout(
            $layoutLocales,
            [
                'definition_identifier' => 'title',
                'available_locales' => $blockLocales,
                'view_type' => 'title',
                'name' => 'Title',
                'parameters' => $parameters,
                'collections' => [],
            ],
        );
    }

    /**
     * Imports a layout with one list, and returns what the published list shows.
     *
     * @param array<string, mixed> $collection
     */
    private function importList(array $collection): Collection
    {
        return $this->importLayout(
            ['en_GB'],
            [
                'definition_identifier' => 'list',
                'available_locales' => ['en_GB'],
                'view_type' => 'list',
                'name' => 'List',
                'parameters' => ['en_GB' => []],
                'collections' => ['default' => $collection + ['main_locale' => 'en_GB', 'offset' => 0, 'limit' => null, 'items' => [], 'slots' => [], 'query' => null]],
            ],
        )->getCollection('default');
    }

    /**
     * @return array<string, mixed>
     */
    private function getItemData(int $position, ?string $remoteId): array
    {
        return ['id' => 'item-' . $position, 'position' => $position, 'value' => $remoteId, 'value_type' => 'ibexa_location', 'view_type' => null, 'configuration' => []];
    }

    /**
     * @return array<string, mixed>
     */
    private function getQueryData(bool $useCurrentLocation, string $remoteId): array
    {
        return ['query_type' => 'ibexa_content_search', 'parameters' => ['en_GB' => ['use_current_location' => $useCurrentLocation, 'parent_location_id' => $remoteId]]];
    }

    /**
     * @param string[]|null $contentTypes
     *
     * @return array<string, mixed>
     */
    private function getFilterData(bool $isActive, ?array $contentTypes, ?string $filter): array
    {
        return [
            'query_type' => 'ibexa_content_search',
            'parameters' => [
                'en_GB' => [
                    'use_current_location' => false,
                    'parent_location_id' => 'known',
                    'filter_by_content_type' => $isActive,
                    'content_types' => $contentTypes,
                    'content_types_filter' => $filter,
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function loadLastQueryParameters(): array
    {
        $parameters = json_decode(
            (string) $this->databaseConnection->fetchOne('SELECT parameters FROM explayouts_collection_query ORDER BY id DESC LIMIT 1'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        self::assertIsArray($parameters);

        return $parameters;
    }

    /**
     * @param string[] $layoutLocales
     * @param array<string, mixed> $block
     */
    private function importLayout(array $layoutLocales, array $block): Block
    {
        $layoutType = LayoutType::fromArray(
            ['identifier' => 'layout_2', 'isEnabled' => true, 'zones' => ['main' => Zone::fromArray(['identifier' => 'main'])]],
        );

        $this->cmsItemLoaderStub->method('loadByRemoteId')->willReturnCallback(
            static fn (int|string $remoteId, string $valueType): CmsItemInterface => $remoteId === 'known' ?
                CmsItem::fromArray(['value' => 152, 'remoteId' => $remoteId, 'valueType' => $valueType]) :
                new NullCmsItem($valueType),
        );

        $handler = new LayoutEntityHandler(
            $this->blockService,
            $this->collectionService,
            $this->layoutService,
            $this->blockDefinitionRegistry,
            new LayoutTypeRegistry(['layout_2' => $layoutType]),
            $this->itemDefinitionRegistry,
            $this->queryTypeRegistry,
            $this->cmsItemLoaderStub,
            new StorageCapabilities(new StorageSelector($this->gateway, StorageSelector::STORAGE_EXPONENTIAL), $this->gateway, $this->identifierMap),
        );

        $layout = $handler->importEntity(
            [
                'id' => self::LAYOUT_UUID,
                'type_identifier' => 'layout_2',
                'name' => 'Imported',
                'description' => '',
                'main_locale' => 'en_GB',
                'available_locales' => $layoutLocales,
                'is_shared' => false,
                'zones' => [
                    'main' => [
                        'identifier' => 'main',
                        'linked_zone' => null,
                        'blocks' => [
                            $block + [
                                'is_translatable' => true,
                                'is_always_available' => true,
                                'main_locale' => 'en_GB',
                                'item_view_type' => 'standard',
                                'placeholders' => [],
                                'configuration' => [],
                            ],
                        ],
                    ],
                ],
            ],
            true,
        );

        self::assertTrue($layout->isPublished);
        self::assertSame(self::LAYOUT_UUID, $layout->id->toString());

        $blocks = $this->blockService->loadZoneBlocks($layout->getZone('main'));
        self::assertCount(1, $blocks);
        self::assertInstanceOf(Block::class, $blocks[0]);

        return $blocks[0];
    }

    /**
     * Returns the German titles which were added to those of the fixtures.
     *
     * @return mixed[]
     */
    private function loadTranslations(): array
    {
        return $this->databaseConnection->fetchFirstColumn(
            'SELECT t.value FROM explayouts_block_parameter_translation t'
            . ' INNER JOIN explayouts_block b ON b.id = t.block_id INNER JOIN explayouts_layout l ON l.id = b.layout_id'
            . " WHERE l.identifier = 'eeeeeeee111141118111eeeeeeeeeeee' AND t.name = 'title' AND t.language_code = 'ger-DE'",
        );
    }
}
