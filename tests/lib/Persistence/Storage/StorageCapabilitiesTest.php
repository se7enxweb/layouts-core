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
            ['nglayouts:layout:delete', false],
            ['nglayouts:block:add', false],
            ['nglayouts:block:delete', false],
            ['nglayouts:block:restore', false],
            ['nglayouts:collection:edit', false],
            ['nglayouts:mapping:edit', false],
            ['nglayouts:mapping:activate', false],
        ];
    }

    private function createCapabilities(string $storage): StorageCapabilities
    {
        return new StorageCapabilities(new StorageSelector($this->gateway, $storage), $this->gateway);
    }
}
