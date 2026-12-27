<?php

declare(strict_types=1);

namespace Netgen\Layouts\Tests\Persistence\Storage;

use Netgen\Layouts\Persistence\Storage\StorageSelector;
use Netgen\Layouts\Tests\Persistence\Exponential\TestCaseTrait;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Netgen\Layouts\Persistence\Exponential\Gateway
 * @covers \Netgen\Layouts\Persistence\Exponential\LayoutTypeFilter
 * @covers \Netgen\Layouts\Persistence\Storage\StorageSelector
 */
final class StorageSelectorTest extends TestCase
{
    use TestCaseTrait;

    protected function setUp(): void
    {
        $this->createExponentialDatabase();
        $this->databaseConnection->executeStatement('DROP TABLE IF EXISTS nglayouts_layout');
    }

    protected function tearDown(): void
    {
        $this->databaseConnection->executeStatement('DROP TABLE IF EXISTS nglayouts_layout');
        $this->closeExponentialDatabase();
    }

    public function testExponentialIsUsedWithoutPlatformTables(): void
    {
        self::assertTrue((new StorageSelector($this->gateway))->useExponential());
    }

    public function testExponentialIsUsedWithEmptyPlatformTables(): void
    {
        $this->createPlatformTable();

        self::assertTrue((new StorageSelector($this->gateway))->useExponential());
    }

    public function testPlatformLayoutsAlwaysWin(): void
    {
        $this->createPlatformTable();
        $this->databaseConnection->executeStatement('INSERT INTO nglayouts_layout (id) VALUES (1)');

        self::assertFalse((new StorageSelector($this->gateway))->useExponential());
    }

    public function testPlatformIsUsedWithoutExponentialTables(): void
    {
        $this->databaseConnection->executeStatement('DROP TABLE explayouts_layout');

        self::assertFalse((new StorageSelector($this->gateway))->useExponential());
    }

    public function testPlatformIsUsedWithEmptyExponentialTables(): void
    {
        $this->databaseConnection->executeStatement('DELETE FROM explayouts_layout');

        self::assertFalse((new StorageSelector($this->gateway))->useExponential());
    }

    public function testAdministrationLayoutsAreNotLayoutsOfTheSite(): void
    {
        $this->databaseConnection->executeStatement("DELETE FROM explayouts_layout WHERE layout_type <> 'admin_3col'");

        self::assertFalse((new StorageSelector($this->gateway))->useExponential());
    }

    public function testMissingTableDoesNotBreakTheTransaction(): void
    {
        $this->databaseConnection->beginTransaction();

        try {
            self::assertTrue((new StorageSelector($this->gateway))->useExponential());
            self::assertCount(6, $this->databaseConnection->fetchAllAssociative('SELECT id FROM explayouts_layout'));
        } finally {
            $this->databaseConnection->rollBack();
        }
    }

    public function testAnswerIsKeptUntilReset(): void
    {
        $selector = new StorageSelector($this->gateway);
        self::assertTrue($selector->useExponential());

        $this->createPlatformTable();
        $this->databaseConnection->executeStatement('INSERT INTO nglayouts_layout (id) VALUES (1)');
        self::assertTrue($selector->useExponential());

        $selector->reset();
        self::assertFalse($selector->useExponential());
    }

    private function createPlatformTable(): void
    {
        $this->databaseConnection->executeStatement('CREATE TABLE nglayouts_layout (id INTEGER NOT NULL)');
    }
}
