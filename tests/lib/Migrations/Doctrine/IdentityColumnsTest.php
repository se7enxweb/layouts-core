<?php

declare(strict_types=1);

namespace Netgen\Layouts\Tests\Migrations\Doctrine;

use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\Migrations\Configuration\Connection\ExistingConnection;
use Doctrine\Migrations\Configuration\Migration\ConfigurationArray;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\MigratorConfiguration;
use Netgen\Layouts\Persistence\Doctrine\Schema\LayoutsTables;
use Netgen\Layouts\Persistence\Doctrine\Schema\LayoutsTablesInspector;
use Netgen\Layouts\Tests\Persistence\Doctrine\DatabaseTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function array_map;
use function array_reverse;
use function count;
use function in_array;
use function mb_strtolower;

/**
 * The migrations on the databases where new IDs come from the column itself.
 */
#[CoversClass(LayoutsTables::class)]
#[CoversClass(LayoutsTablesInspector::class)]
final class IdentityColumnsTest extends TestCase
{
    use DatabaseTrait;

    private const string RECORD_TABLE = 'nglayouts_migration_versions';

    protected function setUp(): void
    {
        $platform = $this->createDatabaseConnection()->getDatabasePlatform();

        if (!$platform instanceof SQLServerPlatform && !$platform instanceof OraclePlatform) {
            self::markTestSkipped('Test only runs on SQL Server and Oracle.');
        }

        $this->dropTables();
    }

    protected function tearDown(): void
    {
        $platform = $this->databaseConnection->getDatabasePlatform();

        if ($platform instanceof SQLServerPlatform || $platform instanceof OraclePlatform) {
            $this->dropTables();
        }

        $this->closeDatabase();
    }

    public function testMigrationsCreateTheTables(): void
    {
        self::assertGreaterThan(0, $this->migrate());

        $inspector = new LayoutsTablesInspector($this->databaseConnection);
        self::assertSame([], $inspector->getMissingParts());
        self::assertSame([], $inspector->getMissingIndexStatements());

        self::assertSame(0, $this->migrate());
    }

    public function testNewRowsGetTheNextId(): void
    {
        $this->migrate();

        self::assertSame(1, (int) $this->databaseConnection->fetchOne('SELECT id FROM nglayouts_rule_group'));
        self::assertSame(1, (int) $this->databaseConnection->fetchOne('SELECT rule_group_id FROM nglayouts_rule_group_data'));

        $row = [
            'status' => 1, 'uuid' => '81168ed3-86f9-55ea-b153-101f96f2c136', 'depth' => 1, 'path' => '/1/2/',
            'parent_id' => 1, 'name' => 'Group', 'description' => '',
        ];

        $this->databaseConnection->insert('nglayouts_rule_group', $row);
        $groupId = (int) $this->databaseConnection->lastInsertId();
        self::assertSame(2, $groupId);

        // The draft of a group has the ID of the group
        $this->databaseConnection->insert('nglayouts_rule_group', ['id' => 2, 'status' => 0] + $row);
        $this->databaseConnection->insert('nglayouts_rule_group', ['uuid' => '91168ed3-86f9-55ea-b153-101f96f2c136'] + $row);

        // Oracle takes an ID from the counter also for a row which has one, so an ID can be left out
        $newId = (int) $this->databaseConnection->lastInsertId();
        self::assertGreaterThan(2, $newId);
        self::assertSame(
            '91168ed3-86f9-55ea-b153-101f96f2c136',
            $this->databaseConnection->fetchOne('SELECT uuid FROM nglayouts_rule_group WHERE id = ?', [$newId]),
        );
    }

    public function testMissingIndexIsCreatedAgain(): void
    {
        $this->migrate();
        $platform = $this->databaseConnection->getDatabasePlatform();
        $this->databaseConnection->executeStatement($platform->getDropIndexSQL('idx_ngl_layout_name', 'nglayouts_layout'));

        $inspector = new LayoutsTablesInspector($this->databaseConnection);
        $statements = $inspector->getMissingIndexStatements();
        self::assertCount(1, $statements);

        $this->databaseConnection->executeStatement($statements[0]);
        self::assertSame([], $inspector->getMissingIndexStatements());
    }

    /**
     * Runs all open migrations, and returns the number of their statements.
     */
    private function migrate(): int
    {
        $factory = DependencyFactory::fromConnection(
            new ConfigurationArray(
                [
                    'migrations_paths' => ['Netgen\Layouts\Migrations\Doctrine' => __DIR__ . '/../../../../migrations/Doctrine'],
                    'table_storage' => ['table_name' => self::RECORD_TABLE],
                    'transactional' => false,
                ],
            ),
            new ExistingConnection($this->databaseConnection),
        );

        $factory->getMetadataStorage()->ensureInitialized();
        $plan = $factory->getMigrationPlanCalculator()->getPlanUntilVersion(
            $factory->getVersionAliasResolver()->resolveVersionAlias('latest'),
        );

        if (count($plan) === 0) {
            return 0;
        }

        $statementCount = 0;
        foreach ($factory->getMigrator()->migrate($plan, new MigratorConfiguration()) as $queries) {
            $statementCount += count($queries);
        }

        return $statementCount;
    }

    private function dropTables(): void
    {
        $existingTables = array_map(mb_strtolower(...), $this->databaseConnection->createSchemaManager()->listTableNames());

        foreach ([...array_reverse(LayoutsTables::getTableNames()), self::RECORD_TABLE] as $tableName) {
            if (in_array($tableName, $existingTables, true)) {
                $this->databaseConnection->executeStatement('DROP TABLE ' . $tableName);
            }
        }
    }
}
