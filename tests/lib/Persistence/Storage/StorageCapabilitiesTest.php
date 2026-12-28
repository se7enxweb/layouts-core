<?php

declare(strict_types=1);

namespace Netgen\Layouts\Tests\Persistence\Storage;

use Netgen\Layouts\Persistence\Storage\StorageCapabilities;
use Netgen\Layouts\Persistence\Storage\StorageSelector;
use Netgen\Layouts\Tests\Persistence\Exponential\TestCaseTrait;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Netgen\Layouts\Persistence\Storage\StorageCapabilities
 */
final class StorageCapabilitiesTest extends TestCase
{
    use TestCaseTrait;

    protected function setUp(): void
    {
        $this->createExponentialDatabase();
    }

    protected function tearDown(): void
    {
        $this->closeExponentialDatabase();
    }

    public function testPlatformStorageSupportsEverything(): void
    {
        $capabilities = $this->createCapabilities(StorageSelector::STORAGE_PLATFORM);

        self::assertFalse($capabilities->isLimited());
        self::assertTrue($capabilities->supports('nglayouts:block:add'));
        self::assertTrue($capabilities->supports('nglayouts:mapping:edit'));
        self::assertTrue($capabilities->supports('nglayouts:layout:edit_description'));
        self::assertFalse($capabilities->supports('nglayouts:layout:versions'));
        self::assertTrue($capabilities->supportsQueryType('ibexa_content_tags'));
        self::assertTrue($capabilities->supportsItemType('ibexa_content'));
    }

    /**
     * @dataProvider exponentialStorageDataProvider
     */
    public function testExponentialStorage(string $change, bool $isSupported): void
    {
        $capabilities = $this->createCapabilities(StorageSelector::STORAGE_EXPONENTIAL);

        self::assertTrue($capabilities->isLimited());
        self::assertSame($isSupported, $capabilities->supports($change));
    }

    public static function exponentialStorageDataProvider(): iterable
    {
        return [
            ['nglayouts:layout:edit', true],
            ['nglayouts:layout:clear_cache', true],
            ['nglayouts:block:edit', true],
            ['nglayouts:layout:add', false],
            ['nglayouts:layout:edit_description', false],
            ['nglayouts:layout:versions', false],
            ['nglayouts:collection:item_view_type', false],
            ['nglayouts:layout:delete', false],
            ['nglayouts:block:add', true],
            ['nglayouts:block:delete', true],
            ['nglayouts:block:restore', true],
            ['nglayouts:collection:edit', true],
            ['nglayouts:collection:items', true],
            ['nglayouts:layout:link_zone', false],
            ['nglayouts:mapping:edit', false],
            ['nglayouts:mapping:activate', false],
        ];
    }

    public function testListsOfExponential(): void
    {
        $capabilities = $this->createCapabilities(StorageSelector::STORAGE_EXPONENTIAL);

        self::assertTrue($capabilities->supportsQueryType('ibexa_content_search'));
        self::assertTrue($capabilities->supportsQueryType('content_by_topic'));
        self::assertFalse($capabilities->supportsQueryType('ibexa_content_tags'));
        self::assertTrue($capabilities->supportsQueryParameter('ibexa_content_search', 'query_type'));
        self::assertTrue($capabilities->supportsQueryParameter('content_by_topic', 'sort_type'));
        self::assertFalse($capabilities->supportsQueryParameter('content_by_topic', 'query_type'));
        self::assertTrue($capabilities->supportsItemType('ibexa_location'));
        self::assertFalse($capabilities->supportsItemType('ibexa_content'));
    }

    private function createCapabilities(string $storage): StorageCapabilities
    {
        return new StorageCapabilities(new StorageSelector($this->gateway, $storage), $this->gateway);
    }
}
