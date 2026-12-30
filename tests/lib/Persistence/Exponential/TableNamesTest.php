<?php

declare(strict_types=1);

namespace Netgen\Layouts\Tests\Persistence\Exponential;

use Closure;
use Netgen\Layouts\Exception\Persistence\ReadOnlyStorageException;
use Netgen\Layouts\Persistence\Exponential\Gateway;
use Netgen\Layouts\Persistence\Exponential\LayoutTypeFilter;
use Netgen\Layouts\Persistence\Exponential\LocaleMapper;
use Netgen\Layouts\Persistence\Exponential\RowStorageInterface;
use Netgen\Layouts\Persistence\Exponential\RuleDraftStorage;
use Netgen\Layouts\Persistence\Exponential\TableNames;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[CoversClass(Gateway::class)]
#[CoversClass(LocaleMapper::class)]
#[CoversClass(RuleDraftStorage::class)]
#[CoversClass(TableNames::class)]
final class TableNamesTest extends TestCase
{
    use TestCaseTrait;

    private const array EXPONENTIAL_NAMES = ['ezcontent_language', 'ezcontentobject', 'ezcontentobject_tree', 'ezsite_data'];

    private const array PLATFORM_NAMES = ['ibexa_content_language', 'ibexa_content', 'ibexa_content_tree', 'ibexa_site_data'];

    protected function setUp(): void
    {
        $this->createExponentialDatabase();
    }

    protected function tearDown(): void
    {
        $this->closeExponentialDatabase();
    }

    /**
     * @param string[] $expectedNames
     */
    #[DataProvider('provideNamesCases')]
    public function testNames(bool $hasExponentialTables, bool $hasPlatformTables, ?bool $exponentialNames, array $expectedNames): void
    {
        if ($hasPlatformTables) {
            $this->createPlatformTables();
        }

        if (!$hasExponentialTables) {
            $this->dropTablesWithExponentialNames();
        }

        $tableNames = new TableNames($this->rowStorage, $exponentialNames);

        self::assertSame(
            $expectedNames,
            [
                $tableNames->getExisting(TableNames::LANGUAGES),
                $tableNames->getExisting(TableNames::CONTENT),
                $tableNames->getExisting(TableNames::LOCATIONS),
                $tableNames->getExisting(TableNames::SITE_DATA),
            ],
        );
    }

    /**
     * @return iterable<string, array{bool, bool, bool|null, string[]}>
     */
    public static function provideNamesCases(): iterable
    {
        // The platform has its own tables, but Exponential writes its site data into the one it knows
        $ownTables = ['ibexa_content_language', 'ibexa_content', 'ibexa_content_tree', 'ezsite_data'];

        yield 'Exponential, not told' => [true, false, null, self::EXPONENTIAL_NAMES];

        yield 'Exponential, told' => [true, false, true, self::EXPONENTIAL_NAMES];

        yield 'platform, not told' => [false, true, null, self::PLATFORM_NAMES];

        yield 'platform, told' => [false, true, false, self::PLATFORM_NAMES];

        yield 'both, not told' => [true, true, null, $ownTables];

        yield 'both, the platform uses its own' => [true, true, false, $ownTables];

        yield 'both, the platform uses those of Exponential' => [true, true, true, self::EXPONENTIAL_NAMES];
    }

    public function testRowsDoNotDecide(): void
    {
        $this->createPlatformTables();
        $this->databaseConnection->executeStatement('DELETE FROM ibexa_content');
        $this->databaseConnection->executeStatement("UPDATE ibexa_content_language SET locale = 'fre-FR' WHERE id = 2");

        self::assertSame(['fre-FR', 'ger-DE'], $this->createGateway()->loadLanguageCodes());
        self::assertSame(['eng-GB', 'ger-DE'], $this->createGateway(true)->loadLanguageCodes());
        self::assertFalse($this->createGateway()->contentExists(205));
        self::assertTrue($this->createGateway(true)->contentExists(205));
    }

    public function testMissingTablesAreAnErrorWhenSomethingIsStored(): void
    {
        $this->dropTablesWithExponentialNames();
        $gateway = $this->createGateway();

        $this->assertRefused(static fn () => new LocaleMapper($gateway, 'en')->getLanguageCode('en_GB'), '"ezcontent_language"');

        $drafts = new RuleDraftStorage($this->rowStorage, $gateway);
        $this->assertRefused(static fn () => $drafts->save(2, []), '"ezsite_data" or "ibexa_site_data"');
        $this->assertRefused(static fn () => $drafts->delete(2), '"ezsite_data" or "ibexa_site_data"');
        $this->assertRefused(static fn () => $drafts->lock(2), '"ezsite_data" or "ibexa_site_data"');
    }

    public function testMissingTablesAreLoggedOnceWhenLayoutsAreShown(): void
    {
        $this->dropTablesWithExponentialNames();

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->exactly(3))->method('warning');
        $gateway = $this->createGateway(null, $logger);

        self::assertSame('en', new LocaleMapper($gateway, 'en')->getLocale(''));
        self::assertNull($gateway->loadLanguageCodes());
        self::assertNull($gateway->loadContentIdByRemoteId('media-o-1533'));
        self::assertFalse($gateway->contentExists(205));
        self::assertNull($gateway->loadLocationIdByRemoteId('media-n-744'));
        self::assertNull($gateway->loadMainLocationId(300));

        // It is normal that Exponential has not written anything
        self::assertSame([], $gateway->loadSharedSettings());
        self::assertFalse($gateway->hasSiteData('explayouts_server_sync'));
    }

    public function testMissingTablesAreLookedForAgainAfterReset(): void
    {
        $this->createPlatformTables();
        $this->databaseConnection->executeStatement('ALTER TABLE ibexa_content_language RENAME TO renamed_language');
        $gateway = $this->createGateway();
        self::assertNull($gateway->loadLanguageCodes());

        $this->databaseConnection->executeStatement('ALTER TABLE renamed_language RENAME TO ibexa_content_language');
        self::assertNull($gateway->loadLanguageCodes());

        $gateway->reset();
        self::assertSame(['eng-GB', 'ger-DE'], $gateway->loadLanguageCodes());
    }

    public function testDatabaseWithoutPlatformTables(): void
    {
        $rowStorage = self::createStub(RowStorageInterface::class);
        $rowStorage->method('canHavePlatformTables')->willReturn(false);
        $rowStorage->method('readIfTableExists')->willReturn([]);

        $tableNames = new TableNames($rowStorage, false);
        self::assertSame('ezcontent_language', $tableNames->getExisting(TableNames::LANGUAGES));
        self::assertSame('ezsite_data', $tableNames->getExisting(TableNames::SITE_DATA));
    }

    private function createGateway(?bool $exponentialNames = null, ?LoggerInterface $logger = null): Gateway
    {
        return new Gateway(
            $this->rowStorage,
            new LayoutTypeFilter([]),
            null,
            new TableNames($this->rowStorage, $exponentialNames, $logger),
        );
    }

    /**
     * @param \Closure(): mixed $change
     */
    private function assertRefused(Closure $change, string $message): void
    {
        try {
            $change();
            self::fail('The change was not refused.');
        } catch (ReadOnlyStorageException $e) {
            self::assertStringContainsString('the database has no table ' . $message, $e->getMessage());
        }
    }
}
