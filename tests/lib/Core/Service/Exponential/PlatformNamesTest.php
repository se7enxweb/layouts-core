<?php

declare(strict_types=1);

namespace Netgen\Layouts\Tests\Core\Service\Exponential;

use Netgen\Layouts\API\Values\LayoutResolver\Rule;
use Netgen\Layouts\API\Values\LayoutResolver\RuleGroup;
use Netgen\Layouts\Layout\Resolver\Registry\ConditionTypeRegistry;
use Netgen\Layouts\Layout\Resolver\Registry\TargetTypeRegistry;
use Netgen\Layouts\Persistence\Doctrine\TransactionHandler;
use Netgen\Layouts\Persistence\Exponential\Gateway;
use Netgen\Layouts\Persistence\Exponential\RuleDraftStorage;
use Netgen\Layouts\Persistence\Exponential\UuidFactory;
use Netgen\Layouts\Persistence\TransactionHandlerInterface;
use Netgen\Layouts\Tests\Core\CoreTestCase;
use Netgen\Layouts\Tests\Persistence\Exponential\TestCaseTrait;
use Netgen\Layouts\Transfer\EntityHandler\RuleEntityHandler;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Uid\Uuid;

use function array_map;

/**
 * Edits layouts and mappings of Exponential Layouts in a database whose other tables have the names which the platform
 * gives them since version 5, such as "ibexa_content".
 */
#[CoversClass(Gateway::class)]
#[CoversClass(RuleDraftStorage::class)]
final class PlatformNamesTest extends CoreTestCase
{
    use RegistriesTrait;
    use TestCaseTrait {
        createLayoutHandler as protected;
        createBlockHandler as protected;
        createCollectionHandler as protected;
        createLayoutResolverHandler as protected;
    }

    private const string SHARED_UUID = 'aaaaaaaa-1111-5111-8000-1111111111aa';

    protected function setUp(): void
    {
        $this->createExponentialDatabase();
        $this->createPlatformTables();
        $this->dropTablesWithExponentialNames();

        parent::setUp();
    }

    protected function tearDown(): void
    {
        $this->closeExponentialDatabase();
    }

    public function testCreateLayout(): void
    {
        $struct = $this->layoutService->newLayoutCreateStruct($this->layoutTypeRegistry->getLayoutType('layout_2'), 'My layout', 'de_DE');

        self::assertSame('de_DE', $this->layoutService->createLayout($struct)->mainLocale);
    }

    public function testCreateMapping(): void
    {
        $draft = $this->layoutResolverService->createRule($this->layoutResolverService->newRuleCreateStruct(), $this->loadRootGroup());
        self::assertTrue($draft->isDraft);

        $this->addTarget($draft, '/recipes');

        $rule = $this->layoutResolverService->publishRule($draft);
        self::assertSame(UuidFactory::create(UuidFactory::TYPE_RULE, 9), $rule->id->toString());
        self::assertSame(['/recipes'], $this->getTargetValues($rule));
        self::assertSame(0, $this->countDrafts());
    }

    public function testEditAndPublishMapping(): void
    {
        $uuid = Uuid::fromString(UuidFactory::create(UuidFactory::TYPE_RULE, 8));
        $values = $this->getTargetValues($this->layoutResolverService->loadRule($uuid));

        $draft = $this->layoutResolverService->createRuleDraft($this->layoutResolverService->loadRule($uuid));
        foreach ($draft->targets as $target) {
            $this->layoutResolverService->deleteTarget($target);
        }

        $this->addTarget($this->layoutResolverService->loadRuleDraft($uuid), '/recipes');
        self::assertSame(1, $this->countDrafts());
        self::assertSame($values, $this->getTargetValues($this->layoutResolverService->loadRule($uuid)));

        $this->layoutResolverService->publishRule($this->layoutResolverService->loadRuleDraft($uuid));
        self::assertSame(['/recipes'], $this->getTargetValues($this->layoutResolverService->loadRule($uuid)));
        self::assertSame(0, $this->countDrafts());
    }

    public function testDiscardDraftOfMapping(): void
    {
        $uuid = Uuid::fromString(UuidFactory::create(UuidFactory::TYPE_RULE, 8));

        $this->layoutResolverService->discardRuleDraft(
            $this->layoutResolverService->createRuleDraft($this->layoutResolverService->loadRule($uuid)),
        );

        self::assertSame(0, $this->countDrafts());
    }

    public function testImportMapping(): void
    {
        $handler = new RuleEntityHandler($this->layoutResolverService, $this->targetTypeRegistry, $this->conditionTypeRegistry);

        $rule = $handler->importEntity(
            [
                'id' => 'eeeeeeee-1111-4111-8111-eeeeeeeeeeee',
                'rule_group_id' => RuleGroup::ROOT_UUID,
                'layout_id' => self::SHARED_UUID,
                'is_enabled' => true,
                'priority' => 77,
                'description' => '',
                'targets' => [['type' => 'ibexa_semantic_path_info', 'value' => '/recipes']],
                'conditions' => [],
            ],
            false,
        );

        self::assertTrue($rule->isPublished);
        self::assertSame(self::SHARED_UUID, $rule->layout?->id->toString());
        self::assertSame(['/recipes'], $this->getTargetValues($rule));
    }

    public function testContentAndLocationsAreFound(): void
    {
        self::assertTrue($this->gateway->contentExists(205));
        self::assertSame(205, $this->gateway->loadContentIdByRemoteId('media-o-1533'));

        /** @var array{node_id: int|string, main_node_id: int|string, contentobject_id: int|string, remote_id: string} $location */
        $location = $this->databaseConnection->fetchAssociative('SELECT * FROM ibexa_content_tree ORDER BY node_id ASC');
        self::assertSame((int) $location['node_id'], $this->gateway->loadLocationIdByRemoteId($location['remote_id']));
        self::assertSame((int) $location['main_node_id'], $this->gateway->loadMainLocationId((int) $location['contentobject_id']));
    }

    protected function createTargetTypeRegistry(): TargetTypeRegistry
    {
        $registry = $this->registries->get('target_type');
        self::assertInstanceOf(TargetTypeRegistry::class, $registry);

        return $registry;
    }

    protected function createConditionTypeRegistry(): ConditionTypeRegistry
    {
        $registry = $this->registries->get('condition_type');
        self::assertInstanceOf(ConditionTypeRegistry::class, $registry);

        return $registry;
    }

    protected function createTransactionHandler(): TransactionHandlerInterface
    {
        return new TransactionHandler($this->databaseConnection);
    }

    private function loadRootGroup(): RuleGroup
    {
        return $this->layoutResolverService->loadRuleGroup(Uuid::fromString(RuleGroup::ROOT_UUID));
    }

    private function addTarget(Rule $draft, string $path): void
    {
        $struct = $this->layoutResolverService->newTargetCreateStruct('ibexa_semantic_path_info');
        $struct->value = $path;
        $this->layoutResolverService->addTarget($draft, $struct);
    }

    /**
     * @return mixed[]
     */
    private function getTargetValues(Rule $rule): array
    {
        return array_map(static fn ($target): mixed => $target->value, [...$rule->targets]);
    }

    private function countDrafts(): int
    {
        return (int) $this->databaseConnection->fetchOne("SELECT COUNT(*) FROM ibexa_site_data WHERE name LIKE 'explayouts_rule_draft_%'");
    }
}
