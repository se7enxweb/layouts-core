<?php

declare(strict_types=1);

namespace Netgen\Layouts\Tests\Migrations\Doctrine;

use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Schema\Table;
use Doctrine\Migrations\Configuration\Connection\ExistingConnection;
use Doctrine\Migrations\Configuration\Migration\ConfigurationArray;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Exception\AbortMigration;
use Doctrine\Migrations\MigratorConfiguration;
use Doctrine\Migrations\Tools\Console\Command\VersionCommand;
use Netgen\Layouts\Persistence\Doctrine\Schema\LayoutsTables;
use Netgen\Layouts\Persistence\Doctrine\Schema\LayoutsTablesInspector;
use Netgen\Layouts\Tests\Persistence\Doctrine\DatabaseTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

use function array_filter;
use function array_map;
use function array_merge;
use function array_slice;
use function array_values;
use function basename;
use function count;
use function file_get_contents;
use function glob;
use function implode;
use function ksort;
use function mb_strtolower;
use function mb_trim;
use function preg_match;
use function preg_replace;
use function preg_split;
use function sort;
use function sprintf;
use function str_contains;
use function str_starts_with;

#[CoversClass(LayoutsTables::class)]
#[CoversClass(LayoutsTablesInspector::class)]
final class LayoutsMigrationsTest extends TestCase
{
    use DatabaseTrait;

    private const string RECORD_TABLE = 'nglayouts_migration_versions';

    private const string PACKAGE_DIR = __DIR__ . '/../../../..';

    protected function setUp(): void
    {
        $platform = $this->createDatabaseConnection()->getDatabasePlatform();

        if ($platform instanceof SQLServerPlatform || $platform instanceof OraclePlatform) {
            self::markTestSkipped('IdentityColumnsTest has the tests for SQL Server and Oracle.');
        }

        $this->dropTables();

        if ($this->databaseConnection->getDatabasePlatform() instanceof SQLitePlatform) {
            // The full-text table of Exponential in the same database: its columns have no type, Doctrine cannot read them
            $this->databaseConnection->executeStatement("CREATE VIRTUAL TABLE expaudit_event_fts USING fts5(search_text, content='expaudit_event', content_rowid='rowid', tokenize='trigram')");
        }
    }

    protected function tearDown(): void
    {
        $platform = $this->databaseConnection->getDatabasePlatform();

        if (!$platform instanceof SQLServerPlatform && !$platform instanceof OraclePlatform) {
            $this->dropTables();
        }

        $this->closeDatabase();
    }

    public function testMigrationsCreateTheTablesInAnEmptyDatabase(): void
    {
        self::assertNotSame([], $this->migrate());

        self::assertSame($this->getExpectedStructure(), $this->getStructure());
        self::assertSame($this->getVersions(), $this->getRecordedVersions());
        self::assertSame(1, (int) $this->databaseConnection->fetchOne('SELECT COUNT(*) FROM nglayouts_rule_group'));
        self::assertSame(1, (int) $this->databaseConnection->fetchOne('SELECT COUNT(*) FROM nglayouts_rule_group_data'));

        self::assertSame([], $this->migrate());
    }

    public function testMigrationsRunTogetherInOneTransaction(): void
    {
        $this->migrate(isAllOrNothing: true);

        self::assertSame($this->getVersions(), $this->getRecordedVersions());
        self::assertSame($this->getExpectedStructure(), $this->getStructure());
    }

    public function testInstallationFileHasTheSameTables(): void
    {
        $this->installFromFile();

        self::assertSame($this->getExpectedStructure(), $this->getStructure());
    }

    public function testInstallationFileForMySQLEqualsTheResultOfTheMigrations(): void
    {
        $this->skipUnlessMySQL();

        $this->installFromFile();
        $fromFile = $this->getMySQLDetails();
        self::assertSame($this->getVersions(), $this->getRecordedVersions());
        self::assertSame([], $this->migrate());

        $this->dropTables();
        $this->migrate();

        self::assertSame($fromFile, $this->getMySQLDetails());
    }

    public function testExistingTablesAreKept(): void
    {
        $this->skipOnMySQL();
        $this->installFromFile();
        $this->dropIndexes();
        $this->insertLayout();

        $statements = $this->migrate();

        self::assertCount($this->countIndexes(), $statements);
        self::assertSame([], array_filter($statements, static fn (string $sql): bool => !str_starts_with($sql, 'CREATE INDEX')));
        self::assertSame($this->getVersions(), $this->getRecordedVersions());
        self::assertSame($this->getExpectedStructure(), $this->getStructure());
        self::assertSame('Kept', $this->databaseConnection->fetchOne('SELECT name FROM nglayouts_layout'));

        self::assertSame([], $this->migrate());
    }

    public function testExistingTablesWithSomeRecordedMigrations(): void
    {
        $this->skipOnMySQL();
        $this->installFromFile();
        $this->dropIndexes();
        $this->record(array_slice($this->getVersions(), 0, 4));

        $this->migrate();

        self::assertSame($this->getVersions(), $this->getRecordedVersions());
        self::assertSame($this->getExpectedStructure(), $this->getStructure());
    }

    public function testRecordedMigrationsWithoutTables(): void
    {
        $this->skipOnMySQL();
        $this->record(array_slice($this->getVersions(), 0, 4));

        $this->migrate();

        self::assertSame($this->getVersions(), $this->getRecordedVersions());
        self::assertSame($this->getExpectedStructure(), $this->getStructure());
    }

    public function testIncompleteTablesAreNotChanged(): void
    {
        $this->skipOnMySQL();
        $this->installFromFile();
        $this->databaseConnection->executeStatement('DROP TABLE nglayouts_rule_group_data');
        $this->databaseConnection->executeStatement('ALTER TABLE nglayouts_layout DROP COLUMN description');
        $before = $this->getStructure();

        try {
            $this->migrate();
            self::fail('The migrations did not stop.');
        } catch (AbortMigration $exception) {
            self::assertStringContainsString('Missing: nglayouts_rule_group_data, nglayouts_layout.description.', $exception->getMessage());
        }

        self::assertSame([], $this->getRecordedVersions());
        self::assertSame($before, $this->getStructure());
    }

    public function testCompleteTablesWithoutRecordsAreNotChangedOnMySQL(): void
    {
        $this->skipUnlessMySQL();
        $this->installFromFile();
        $this->insertLayout();
        $this->databaseConnection->executeStatement('DROP TABLE ' . self::RECORD_TABLE);
        $before = $this->getMySQLDetails();

        $message = $this->getMessageOfTheStop();

        self::assertStringContainsString('exist already, but their migrations are not recorded. Nothing was changed.', $message);
        self::assertSame([], $this->getRecordedVersions());
        self::assertSame($before, $this->getMySQLDetails());
        self::assertSame([], $this->getTablesWithFormerNames());

        self::assertStringContainsString('doctrine:migrations:version --add --all --configuration=', $message);
        $this->recordAll((string) preg_replace('(^.* --configuration=)', '', $message));

        self::assertSame($this->getVersions(), $this->getRecordedVersions());
        self::assertSame([], $this->migrate());
        self::assertSame('Kept', $this->databaseConnection->fetchOne('SELECT name FROM nglayouts_layout'));
    }

    public function testIncompleteTablesWithoutRecordsAreNotChangedOnMySQL(): void
    {
        $this->skipUnlessMySQL();
        $this->installFromFile();
        $this->databaseConnection->executeStatement('DROP TABLE ' . self::RECORD_TABLE);
        $this->databaseConnection->executeStatement('DROP TABLE nglayouts_rule_condition_rule_group');
        $before = $this->getMySQLDetails();

        self::assertStringContainsString('Missing: nglayouts_rule_condition_rule_group.', $this->getMessageOfTheStop());

        self::assertSame([], $this->getRecordedVersions());
        self::assertSame($before, $this->getMySQLDetails());
        self::assertSame([], $this->getTablesWithFormerNames());
    }

    public function testTablesWithSomeRecordsAreNotChangedOnMySQL(): void
    {
        $this->skipUnlessMySQL();
        $this->installFromFile();
        $this->databaseConnection->executeStatement('DROP TABLE ' . self::RECORD_TABLE);
        // The next one would create a table first
        $recordedVersions = array_slice($this->getVersions(), 0, 6);
        $this->record($recordedVersions);
        $before = $this->getMySQLDetails();

        self::assertStringContainsString('their migrations are not recorded', $this->getMessageOfTheStop());

        self::assertSame($recordedVersions, $this->getRecordedVersions());
        self::assertSame($before, $this->getMySQLDetails());
        self::assertSame([], $this->getTablesWithFormerNames());
    }

    public function testNothingStaysWhenTheFirstMigrationFails(): void
    {
        $this->skipOnMySQL();

        // The name of an index of Layouts is taken, so one of the statements fails after others have created tables
        $this->databaseConnection->executeStatement('CREATE TABLE ngbm_other (name VARCHAR(10))');
        $this->databaseConnection->executeStatement('CREATE INDEX idx_ngl_parent_rule_group ON ngbm_other (name)');

        try {
            $this->migrate();
            self::fail('The migrations did not stop.');
        } catch (DriverException $exception) {
            self::assertStringContainsString('idx_ngl_parent_rule_group', $exception->getMessage());
        }

        self::assertSame([], $this->getRecordedVersions());
        self::assertSame([], $this->getStructure());

        $this->databaseConnection->executeStatement('DROP TABLE ngbm_other');
        $this->migrate();

        self::assertSame($this->getExpectedStructure(), $this->getStructure());
        self::assertSame($this->getVersions(), $this->getRecordedVersions());
    }

    public function testTablesWithTheirFormerNamesAreNotChanged(): void
    {
        $this->skipOnMySQL();
        $this->databaseConnection->executeStatement('CREATE TABLE ngbm_layout (id INTEGER NOT NULL)');

        $this->expectException(AbortMigration::class);
        $this->migrate();
    }

    public function testMigrationsAreRecordedInATableWithAnotherName(): void
    {
        $this->installFromFile();
        $this->databaseConnection->executeStatement('DROP TABLE IF EXISTS ' . self::RECORD_TABLE);

        if ($this->isMySQL()) {
            $this->record($this->getVersions(), 'other_versions');
        }

        self::assertSame([], $this->migrate('other_versions'));
        self::assertSame($this->getVersions(), $this->getRecordedVersions('other_versions'));
        self::assertNotContains(self::RECORD_TABLE, $this->getTableNames());
    }

    public function testAnIndexWithAnotherNameIsNotCreatedAgain(): void
    {
        $this->skipOnMySQL();
        $this->installFromFile();
        $this->dropIndexes();
        $this->databaseConnection->executeStatement('CREATE INDEX my_own_index ON nglayouts_zone (root_block_id, status)');
        $this->databaseConnection->executeStatement('CREATE INDEX my_other_index ON nglayouts_layout (name, type)');
        $this->databaseConnection->executeStatement("CREATE INDEX my_partial_index ON nglayouts_rule_target (type) WHERE type = 'route'");
        $this->databaseConnection->executeStatement('CREATE INDEX my_expression_index ON nglayouts_role (LOWER(identifier))');

        $statements = implode("\n", $this->migrate());

        self::assertStringNotContainsString('idx_ngl_root_block', $statements);
        self::assertStringContainsString('idx_ngl_layout_name', $statements);
        self::assertStringContainsString('idx_ngl_target_type', $statements);
        self::assertStringContainsString('idx_ngl_role_identifier', $statements);
    }

    public function testTablesHiddenFromDoctrineAreFound(): void
    {
        $this->skipOnMySQL();
        $this->installFromFile();

        $filter = static fn (mixed $name): bool => preg_match('~^(?!nglayouts_(?!migration_versions$))~', (string) $name) === 1;
        $this->databaseConnection->getConfiguration()->setSchemaAssetsFilter($filter);

        self::assertSame([], $this->migrate());
        self::assertSame($this->getVersions(), $this->getRecordedVersions());
        self::assertSame($filter, $this->databaseConnection->getConfiguration()->getSchemaAssetsFilter());
    }

    public function testStatementsAreShownOnce(): void
    {
        $this->skipOnMySQL();

        $statements = $this->migrate(isDryRun: true);

        self::assertCount(1, array_filter($statements, static fn (string $sql): bool => str_starts_with($sql, 'CREATE TABLE nglayouts_layout ')));
        self::assertSame([], $this->getTableNames());

        $this->getDependencyFactory()->getMetadataStorage()->ensureInitialized();
        foreach ($statements as $statement) {
            // Doctrine adds a comment and the record of each migration
            if (str_starts_with($statement, '--') || str_contains($statement, self::RECORD_TABLE)) {
                continue;
            }

            $this->databaseConnection->executeStatement($statement);
        }

        self::assertSame($this->getExpectedStructure(), $this->getStructure());
    }

    public function testNewRowsGetTheNextId(): void
    {
        $this->migrate();

        if ($this->databaseConnection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            self::assertSame(2, (int) $this->databaseConnection->fetchOne("SELECT nextval('nglayouts_rule_group_id_seq')"));
        }

        $this->insertLayout();
        self::assertSame(1, (int) $this->databaseConnection->fetchOne('SELECT id FROM nglayouts_layout'));
    }

    private function isMySQL(): bool
    {
        return $this->databaseConnection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
    }

    private function skipOnMySQL(): void
    {
        if ($this->isMySQL()) {
            self::markTestSkipped('MySQL and MariaDB run each migration.');
        }
    }

    private function skipUnlessMySQL(): void
    {
        if (!$this->isMySQL()) {
            self::markTestSkipped('Only MySQL and MariaDB run each migration.');
        }
    }

    private function getDependencyFactory(string $recordTable = self::RECORD_TABLE): DependencyFactory
    {
        return DependencyFactory::fromConnection(
            new ConfigurationArray(
                [
                    'migrations_paths' => ['Netgen\Layouts\Migrations\Doctrine' => self::PACKAGE_DIR . '/migrations/Doctrine'],
                    'table_storage' => ['table_name' => $recordTable],
                    'transactional' => false,
                ],
            ),
            new ExistingConnection($this->databaseConnection),
        );
    }

    /**
     * Runs all open migrations, and returns their statements.
     *
     * @return list<string>
     */
    private function migrate(string $recordTable = self::RECORD_TABLE, bool $isDryRun = false, bool $isAllOrNothing = false): array
    {
        $factory = $this->getDependencyFactory($recordTable);

        if (!$isDryRun) {
            $factory->getMetadataStorage()->ensureInitialized();
        }

        $plan = $factory->getMigrationPlanCalculator()->getPlanUntilVersion(
            $factory->getVersionAliasResolver()->resolveVersionAlias('latest'),
        );

        if (count($plan) === 0) {
            return [];
        }

        $migratorConfiguration = new MigratorConfiguration()->setDryRun($isDryRun)->setAllOrNothing($isAllOrNothing);
        $statements = [];
        foreach ($factory->getMigrator()->migrate($plan, $migratorConfiguration) as $queries) {
            foreach ($queries as $query) {
                $statements[] = $query->getStatement();
            }
        }

        return $statements;
    }

    /**
     * @param list<string> $versions
     */
    private function record(array $versions, string $recordTable = self::RECORD_TABLE): void
    {
        $this->getDependencyFactory($recordTable)->getMetadataStorage()->ensureInitialized();

        foreach ($versions as $version) {
            $this->databaseConnection->insert($recordTable, ['version' => $version]);
        }
    }

    private function getMessageOfTheStop(): string
    {
        try {
            $this->migrate();
        } catch (AbortMigration $exception) {
            return $exception->getMessage();
        }

        self::fail('The migrations did not stop.');
    }

    /**
     * Runs the command which the message names.
     */
    private function recordAll(string $configurationFile): void
    {
        $command = new VersionCommand($this->getDependencyFactory());
        $input = new ArrayInput(['--add' => true, '--all' => true, '--configuration' => $configurationFile]);
        $input->setInteractive(false);

        self::assertSame(0, $command->run($input, new NullOutput()));
    }

    /**
     * @return list<string>
     */
    private function getTablesWithFormerNames(): array
    {
        return array_values(
            array_filter($this->getTableNames(), static fn (string $name): bool => str_starts_with($name, 'ngbm_')),
        );
    }

    /**
     * @return list<string>
     */
    private function getVersions(): array
    {
        $versions = [];
        foreach ((array) glob(self::PACKAGE_DIR . '/migrations/Doctrine/Version*.php') as $file) {
            $versions[] = 'Netgen\Layouts\Migrations\Doctrine\\' . basename((string) $file, '.php');
        }

        self::assertCount(11, $versions);

        return $versions;
    }

    /**
     * @return list<string>
     */
    private function getRecordedVersions(string $recordTable = self::RECORD_TABLE): array
    {
        $versions = $this->databaseConnection->fetchFirstColumn('SELECT version FROM ' . $recordTable);
        sort($versions);

        return $versions;
    }

    /**
     * Creates the tables as the installers do.
     */
    private function installFromFile(): void
    {
        $platform = $this->databaseConnection->getDatabasePlatform();
        $file = match (true) {
            $platform instanceof AbstractMySQLPlatform => 'resources/data/schema.mysql.sql',
            $platform instanceof PostgreSQLPlatform => 'resources/data/schema.pgsql.sql',
            default => 'tests/_fixtures/schema/schema.sqlite.sql',
        };

        $sql = (string) file_get_contents(self::PACKAGE_DIR . '/' . $file);
        foreach ((array) preg_split('(;\s*$)m', $sql) as $statement) {
            if (mb_trim((string) $statement) !== '') {
                $this->databaseConnection->executeStatement((string) $statement);
            }
        }
    }

    private function insertLayout(): void
    {
        $row = [
            'status' => 1, 'uuid' => '81168ed3-86f9-55ea-b153-101f96f2c136', 'type' => 'layout_1', 'name' => 'Kept',
            'description' => '', 'created' => 1, 'modified' => 1, 'shared' => '0', 'main_locale' => 'en',
        ];

        if (!$this->isMySQL() && !$this->databaseConnection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            $row['id'] = 1;
        }

        $this->databaseConnection->insert('nglayouts_layout', $row);
    }

    private function countIndexes(): int
    {
        return count(array_merge(...array_map(LayoutsTables::getIndexes(...), LayoutsTables::getTableNames())));
    }

    private function dropIndexes(): void
    {
        foreach (LayoutsTables::getTableNames() as $tableName) {
            foreach (LayoutsTables::getIndexes($tableName) as $indexName => $columnNames) {
                $this->databaseConnection->executeStatement('DROP INDEX ' . $indexName);
            }
        }
    }

    private function dropTables(): void
    {
        $this->databaseConnection->getConfiguration()->setSchemaAssetsFilter(static fn (): bool => true);

        $tableNames = $this->getTableNames();
        $isPostgreSQL = $this->databaseConnection->getDatabasePlatform() instanceof PostgreSQLPlatform;

        if ($this->isMySQL()) {
            $this->databaseConnection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        } elseif (!$isPostgreSQL) {
            $this->databaseConnection->executeStatement('PRAGMA foreign_keys = OFF');
        }

        foreach ($tableNames as $tableName) {
            $this->databaseConnection->executeStatement('DROP TABLE ' . $tableName . ($isPostgreSQL ? ' CASCADE' : ''));
        }

        if ($isPostgreSQL) {
            foreach (LayoutsTables::getTableNames() as $tableName) {
                $this->databaseConnection->executeStatement(sprintf('DROP SEQUENCE IF EXISTS %s_id_seq', $tableName));
            }
        }

        if ($this->isMySQL()) {
            $this->databaseConnection->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    /**
     * @return list<string>
     */
    private function getTableNames(): array
    {
        return array_values(
            array_filter(
                array_map(mb_strtolower(...), $this->databaseConnection->createSchemaManager()->listTableNames()),
                static fn (string $name): bool => str_starts_with($name, 'nglayouts_') || str_starts_with($name, 'ngbm_') || $name === 'other_versions',
            ),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function getStructure(): array
    {
        $structure = [];
        foreach ($this->getTableNames() as $tableName) {
            if ($tableName !== self::RECORD_TABLE && str_starts_with($tableName, 'nglayouts_')) {
                $structure[$tableName] = $this->describeTable($this->databaseConnection->createSchemaManager()->introspectTable($tableName));

                if ($this->databaseConnection->getDatabasePlatform() instanceof SQLitePlatform) {
                    $structure[$tableName]['indexes'] = $this->getSQLiteIndexes($tableName);
                } elseif ($this->databaseConnection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
                    $structure[$tableName]['indexes'] = $this->getPostgreSQLIndexes($tableName);
                } else {
                    $structure[$tableName]['indexes'] = $this->describeIndexes(
                        $this->databaseConnection->createSchemaManager()->listTableIndexes($tableName),
                    );
                }
            }
        }

        ksort($structure);

        return $structure;
    }

    /**
     * Doctrine adds an index for a foreign key which only the primary key covers when it reads a table.
     *
     * @return list<string>
     */
    private function getPostgreSQLIndexes(string $tableName): array
    {
        $indexes = $this->databaseConnection->fetchFirstColumn(
            <<<'SQL'
            SELECT CASE WHEN i.indisprimary THEN 'primary ' WHEN i.indisunique THEN 'unique ' ELSE 'index ' END
                || string_agg(a.attname, ',' ORDER BY k.position)
            FROM pg_index i
            CROSS JOIN LATERAL unnest(i.indkey) WITH ORDINALITY AS k (number, position)
            INNER JOIN pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = k.number
            WHERE i.indrelid = to_regclass(?)
            GROUP BY i.indexrelid, i.indisprimary, i.indisunique
            SQL,
            [$tableName],
        );
        sort($indexes);

        return $indexes;
    }

    /**
     * Doctrine does not return the unique rules which are part of a table on SQLite.
     *
     * @return list<string>
     */
    private function getSQLiteIndexes(string $tableName): array
    {
        $indexes = [];
        foreach ($this->databaseConnection->fetchAllAssociative(sprintf("SELECT * FROM pragma_index_list('%s')", $tableName)) as $index) {
            $columns = $this->databaseConnection->fetchFirstColumn(
                sprintf("SELECT name FROM pragma_index_info('%s') ORDER BY seqno", $index['name']),
            );
            $kind = $index['origin'] === 'pk' ? 'primary' : ((int) $index['unique'] === 1 ? 'unique' : 'index');
            $indexes[] = $kind . ' ' . implode(',', $columns);
        }

        if ($indexes === [] || !str_starts_with(implode("\n", $indexes), 'primary') && !str_contains(implode("\n", $indexes), "\nprimary")) {
            // A key of one integer column has no index of its own
            $columns = $this->databaseConnection->fetchFirstColumn(sprintf("SELECT name FROM pragma_table_info('%s') WHERE pk > 0 ORDER BY pk", $tableName));
            $indexes[] = 'primary ' . implode(',', $columns);
        }

        sort($indexes);

        return $indexes;
    }

    /**
     * @return array<string, mixed>
     */
    private function getExpectedStructure(): array
    {
        $schema = LayoutsTables::createSchema($this->databaseConnection->getDatabasePlatform());

        $structure = [];
        foreach (LayoutsTables::getTableNames() as $tableName) {
            $structure[$tableName] = $this->describeTable($schema->getTable($tableName));
        }

        ksort($structure);

        return $structure;
    }

    /**
     * @return array{columns: array<string, bool>, indexes: list<string>, foreignKeys: list<string>}
     */
    private function describeTable(Table $table): array
    {
        $columns = [];
        foreach ($table->getColumns() as $column) {
            $columns[mb_strtolower($column->getName())] = $column->getNotnull();
        }

        $foreignKeys = [];
        foreach ($table->getForeignKeys() as $foreignKey) {
            $foreignKeys[] = sprintf(
                '%s -> %s %s',
                implode(',', $foreignKey->getUnquotedLocalColumns()),
                $foreignKey->getForeignTableName(),
                implode(',', $foreignKey->getUnquotedForeignColumns()),
            );
        }

        sort($foreignKeys);

        return ['columns' => $columns, 'indexes' => $this->describeIndexes($table->getIndexes()), 'foreignKeys' => $foreignKeys];
    }

    /**
     * @param array<\Doctrine\DBAL\Schema\Index> $tableIndexes
     *
     * @return list<string>
     */
    private function describeIndexes(array $tableIndexes): array
    {
        $indexes = [];
        foreach ($tableIndexes as $index) {
            $kind = $index->isPrimary() ? 'primary' : ($index->isUnique() ? 'unique' : 'index');
            $indexes[] = $kind . ' ' . implode(',', $index->getUnquotedColumns());
        }

        sort($indexes);

        return $indexes;
    }

    /**
     * Everything MySQL and MariaDB know about the tables, except the character set, which is the one of the database.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function getMySQLDetails(): array
    {
        $condition = "table_schema = DATABASE() AND table_name LIKE 'nglayouts%' AND table_name <> '" . self::RECORD_TABLE . "'";

        return [
            'columns' => $this->databaseConnection->fetchAllAssociative(
                'SELECT table_name, ordinal_position, column_name, column_type, is_nullable, column_default, extra'
                . ' FROM information_schema.columns WHERE ' . $condition . ' ORDER BY table_name, ordinal_position',
            ),
            'indexes' => $this->databaseConnection->fetchAllAssociative(
                'SELECT table_name, index_name, seq_in_index, column_name, non_unique, sub_part'
                . ' FROM information_schema.statistics WHERE ' . $condition . ' ORDER BY table_name, index_name, seq_in_index',
            ),
            'foreignKeys' => $this->databaseConnection->fetchAllAssociative(
                'SELECT table_name, constraint_name, ordinal_position, column_name, referenced_table_name, referenced_column_name'
                . ' FROM information_schema.key_column_usage WHERE ' . $condition . ' AND referenced_table_name IS NOT NULL'
                . ' ORDER BY table_name, constraint_name, ordinal_position',
            ),
            'groups' => $this->databaseConnection->fetchAllAssociative('SELECT * FROM nglayouts_rule_group'),
            'groupData' => $this->databaseConnection->fetchAllAssociative('SELECT * FROM nglayouts_rule_group_data'),
        ];
    }
}
