<?php

declare(strict_types=1);

namespace Netgen\Layouts\Tests\Persistence\Doctrine\Schema;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Netgen\Layouts\Persistence\Doctrine\Schema\LayoutsTables;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_filter;
use function array_values;
use function str_starts_with;

#[CoversClass(LayoutsTables::class)]
final class LayoutsTablesTest extends TestCase
{
    #[DataProvider('identityColumnsDataProvider')]
    public function testIdentityColumns(AbstractPlatform $platform, bool $hasIdentityColumns): void
    {
        $schema = LayoutsTables::createSchema($platform);

        foreach (LayoutsTables::getTableNames() as $tableName) {
            foreach ($schema->getTable($tableName)->getColumns() as $column) {
                self::assertSame($hasIdentityColumns && $column->getName() === 'id', $column->getAutoincrement());
            }
        }

        $rootGroups = array_values(
            array_filter(
                LayoutsTables::getCreateStatements($platform),
                static fn (string $sql): bool => str_starts_with($sql, 'INSERT INTO nglayouts_rule_group ('),
            ),
        );

        self::assertCount(1, $rootGroups);
        self::assertSame(!$hasIdentityColumns, str_starts_with($rootGroups[0], 'INSERT INTO nglayouts_rule_group (id, '));
    }

    /**
     * @return iterable<string, array{\Doctrine\DBAL\Platforms\AbstractPlatform, bool}>
     */
    public static function identityColumnsDataProvider(): iterable
    {
        yield 'MySQL' => [new MySQLPlatform(), false];

        yield 'PostgreSQL' => [new PostgreSQLPlatform(), false];

        yield 'SQLite' => [DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true])->getDatabasePlatform(), false];

        yield 'SQL Server' => [new SQLServerPlatform(), true];

        yield 'Oracle' => [new OraclePlatform(), true];
    }
}
