<?php

declare(strict_types=1);

namespace Netgen\Layouts\Tests\Core\Service\Exponential;

use Netgen\Layouts\API\Values\Block\Block;
use Netgen\Layouts\Exception\RuntimeException;
use Netgen\Layouts\Layout\Registry\LayoutTypeRegistry;
use Netgen\Layouts\Layout\Type\LayoutType;
use Netgen\Layouts\Layout\Type\Zone;
use Netgen\Layouts\Persistence\Doctrine\TransactionHandler;
use Netgen\Layouts\Persistence\TransactionHandlerInterface;
use Netgen\Layouts\Tests\Core\CoreTestCase;
use Netgen\Layouts\Tests\Persistence\Exponential\TestCaseTrait;
use Netgen\Layouts\Transfer\EntityHandler\LayoutEntityHandler;
use PHPUnit\Framework\Attributes\CoversClass;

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

    protected function createTransactionHandler(): TransactionHandlerInterface
    {
        return new TransactionHandler($this->databaseConnection);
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
        $layoutType = LayoutType::fromArray(
            ['identifier' => 'layout_2', 'isEnabled' => true, 'zones' => ['main' => Zone::fromArray(['identifier' => 'main'])]],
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
                            [
                                'definition_identifier' => 'title',
                                'is_translatable' => true,
                                'is_always_available' => true,
                                'main_locale' => 'en_GB',
                                'available_locales' => $blockLocales,
                                'view_type' => 'title',
                                'item_view_type' => 'standard',
                                'name' => 'Title',
                                'placeholders' => [],
                                'parameters' => $parameters,
                                'configuration' => [],
                                'collections' => [],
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
