<?php

declare(strict_types=1);

namespace Netgen\Layouts\Tests\Persistence\Exponential;

use InvalidArgumentException;
use Netgen\Layouts\Persistence\Exponential\Gateway;
use Netgen\Layouts\Persistence\Exponential\LayoutTypeFilter;
use Netgen\Layouts\Persistence\Exponential\RowStorageInterface;
use Netgen\Layouts\Persistence\Exponential\SqlRowStorage;
use Netgen\Layouts\Persistence\Storage\StorageSelector;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function array_column;
use function array_map;
use function count;
use function strval;

#[CoversClass(SqlRowStorage::class)]
#[CoversClass(StorageSelector::class)]
final class SqlRowStorageTest extends TestCase
{
    use TestCaseTrait;

    protected function setUp(): void
    {
        $this->createExponentialDatabase();

        foreach ([['a_1', 3], ['ab1', 1], ['b', 2]] as [$action, $created]) {
            $this->rowStorage->insert('ezpending_actions', ['param' => '1', 'action' => $action, 'created' => $created]);
        }
    }

    protected function tearDown(): void
    {
        $this->closeExponentialDatabase();
    }

    public function testFind(): void
    {
        self::assertSame(['a_1', 'ab1', 'b'], $this->findActions([], ['action' => 'ASC']));
        self::assertSame(['a_1', 'b'], $this->findActions([], ['created' => 'DESC'], 2));
        self::assertSame(['b'], $this->findActions(['action' => 'b', 'created' => 2]));
        self::assertSame([], $this->findActions(['action' => 'b', 'created' => 1]));
        self::assertSame(['ab1', 'b'], $this->findActions(['created' => ['in' => [1, 2]]], ['action' => 'ASC']));
        self::assertSame(['a_1', 'b'], $this->findActions(['action' => ['in' => ['b', 'a_1', 'c']]], ['action' => 'ASC']));
        self::assertSame(['ab1'], $this->findActions(['created' => ['lt' => 2]]));
    }

    public function testFindByPrefix(): void
    {
        // The underscore stands for any character, as the interface says
        self::assertSame(['a_1', 'ab1'], $this->findActions(['action' => ['prefix' => 'a_']], ['action' => 'ASC']));
    }

    public function testNullFindsRowsWithoutValue(): void
    {
        $this->rowStorage->update('ezpending_actions', ['action' => ['in' => ['a_1', 'b']]], ['param' => null]);

        self::assertSame(['a_1', 'b'], $this->findActions(['param' => null], ['action' => 'ASC']));
        self::assertSame(['b'], $this->findActions(['param' => null, 'created' => 2]));

        $this->rowStorage->update('ezpending_actions', ['param' => null, 'created' => 2], ['param' => '7']);
        self::assertSame(['b'], $this->findActions(['param' => '7']));

        $this->rowStorage->delete('ezpending_actions', ['param' => null]);
        self::assertSame(['ab1', 'b'], $this->findActions([], ['action' => 'ASC']));
    }

    public function testFindSomeColumns(): void
    {
        $row = $this->rowStorage->find('ezpending_actions', ['action' => 'b'], [], null, ['action'])[0];

        self::assertSame(['action' => 'b'], $row);
    }

    public function testFindWithUnknownOperator(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The operator "like" is not known.');

        $this->rowStorage->find('ezpending_actions', ['action' => ['like' => 'b']]);
    }

    public function testFindDistinctAndHighest(): void
    {
        self::assertCount(1, $this->rowStorage->findDistinct('ezpending_actions', 'param'));
        self::assertSame(3, $this->rowStorage->findHighest('ezpending_actions', 'created', ['param' => '1']));
        self::assertSame(0, $this->rowStorage->findHighest('ezpending_actions', 'created', ['param' => '2']));
    }

    public function testUpdateAndDelete(): void
    {
        $this->rowStorage->update('ezpending_actions', ['created' => ['in' => [1, 2]]], ['param' => '5']);
        self::assertSame(['ab1', 'b'], $this->findActions(['param' => '5'], ['action' => 'ASC']));

        $this->rowStorage->lock('ezpending_actions', ['param' => '5'], 'created');
        self::assertSame(['ab1', 'b'], $this->findActions(['param' => '5'], ['action' => 'ASC']));

        $this->rowStorage->delete('ezpending_actions', ['param' => '5']);
        self::assertSame(['a_1'], $this->findActions());
    }

    public function testEveryRowIsNeverDeleted(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Refused to delete every row of "ezpending_actions".');

        $this->rowStorage->delete('ezpending_actions', []);
    }

    public function testTransactional(): void
    {
        try {
            $this->rowStorage->transactional(
                function (): void {
                    self::assertTrue($this->rowStorage->isTransactionActive());
                    $this->rowStorage->transactional(
                        function (): void {
                            $this->rowStorage->delete('ezpending_actions', ['action' => 'b']);
                        },
                    );

                    throw new RuntimeException('Refused');
                },
            );
            self::fail('The exception was lost');
        } catch (RuntimeException $e) {
            self::assertSame('Refused', $e->getMessage());
        }

        self::assertFalse($this->rowStorage->isTransactionActive());
        self::assertCount(3, $this->findActions());
    }

    public function testTransactionGoesOnAfterMissingTable(): void
    {
        $this->rowStorage->transactional(
            function (): void {
                $this->rowStorage->delete('ezpending_actions', ['action' => 'b']);

                self::assertNull($this->rowStorage->readIfTableExists(fn (): array => $this->rowStorage->find('no_such_table')));

                $rows = $this->rowStorage->readIfTableExists(fn (): array => $this->rowStorage->find('ezpending_actions'));
                self::assertSame(2, count($rows ?? []));
            },
        );

        self::assertCount(2, $this->findActions());
    }

    public function testDatabaseWithoutPlatformTablesIsNotAsked(): void
    {
        self::assertTrue($this->rowStorage->canHavePlatformTables());

        $rowStorage = $this->createMock(RowStorageInterface::class);
        $rowStorage->method('canHavePlatformTables')->willReturn(false);
        $rowStorage->expects(self::never())->method('find');
        $rowStorage->expects(self::never())->method('readIfTableExists');

        $gateway = new Gateway($rowStorage, new LayoutTypeFilter([]));

        self::assertFalse($gateway->hasPlatformLayouts());
        self::assertTrue(new StorageSelector($gateway)->useExponential());
    }

    /**
     * @param array<string, mixed> $conditions
     * @param array<string, string> $order
     *
     * @return string[]
     */
    private function findActions(array $conditions = [], array $order = [], ?int $limit = null): array
    {
        return array_map(strval(...), array_column($this->rowStorage->find('ezpending_actions', $conditions, $order, $limit), 'action'));
    }
}
