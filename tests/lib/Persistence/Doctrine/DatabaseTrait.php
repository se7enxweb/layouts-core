<?php

declare(strict_types=1);

namespace Netgen\Layouts\Tests\Persistence\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\DBAL\Types\Types;
use Netgen\Layouts\Exception\RuntimeException;
use Netgen\Layouts\Persistence\Doctrine\Schema\LayoutsTables;
use Netgen\Layouts\Persistence\Doctrine\Schema\LayoutsTablesInspector;

use function array_fill_keys;
use function array_keys;
use function array_map;
use function array_reverse;
use function array_values;
use function count;
use function explode;
use function file_exists;
use function file_get_contents;
use function getenv;
use function in_array;
use function is_string;
use function mb_rtrim;
use function preg_match;
use function sprintf;

trait DatabaseTrait
{
    final protected Connection $databaseConnection;

    private string $inMemoryDsn = 'sqlite:///:memory:';

    private string $databaseUri;

    private string $databaseServer;

    protected function provideFixturesPath(): string
    {
        return __DIR__ . '/../../../_fixtures';
    }

    private function insertDatabaseFixtures(?string $fixturesPath = null): void
    {
        /** @var array<string, array<int, array<string, mixed>>> $data */
        $data = require mb_rtrim($fixturesPath ?? $this->provideFixturesPath(), '/') . '/data.php';

        foreach ($data as $tableName => $tableData) {
            if (count($tableData) > 0) {
                foreach ($tableData as $tableRow) {
                    $values = array_fill_keys(array_keys($tableRow), '?');
                    $parameters = array_fill_keys(array_keys($tableRow), Types::STRING);

                    $this->databaseConnection
                        ->createQueryBuilder()
                        ->insert($tableName)
                        ->values($values)
                        ->setParameters(array_values($tableRow), $parameters)
                        ->executeStatement();
                }
            }
        }
    }

    private function createDatabaseConnection(): Connection
    {
        $this->databaseServer = 'sqlite';
        $this->databaseUri = $this->inMemoryDsn;

        $databaseUri = getenv('DATABASE');
        if (is_string($databaseUri) && $databaseUri !== '') {
            preg_match('/^(?<db>.+):\/+/', $databaseUri, $matches);

            if (isset($matches['db'])) {
                $this->databaseServer = $matches['db'];
                $this->databaseUri = $databaseUri;
            }
        }

        $dsnParser = new DsnParser([$this->databaseServer => 'pdo_' . $this->databaseServer]);
        $parameters = $dsnParser->parse($this->databaseUri);

        // SQL Server and Oracle need the drivers of the Exponential Platform, from the package "se7enxweb/doctrine-schema"
        /** @var class-string<\Doctrine\DBAL\Driver>|null $driverClass */
        $driverClass = match ($this->databaseServer) {
            'sqlsrv' => 'Ibexa\DoctrineSchema\Database\SqlServer\SqlServerDriver',
            'oci8' => 'Ibexa\DoctrineSchema\Database\Oracle\OracleDriver',
            default => null,
        };

        if ($driverClass !== null) {
            unset($parameters['driver']);
            $parameters['driverClass'] = $driverClass;
        }

        $this->databaseConnection = DriverManager::getConnection($parameters);

        return $this->databaseConnection;
    }

    private function createDatabase(?string $fixturesPath = null): void
    {
        if (!isset($this->databaseConnection)) {
            $this->createDatabaseConnection();
        }

        if ($fixturesPath === null && $this->hasTablesFromClass()) {
            $this->createTablesFromClass();
            $this->insertDatabaseFixtures();
            $this->setNextIds();

            return;
        }

        $schemaPath = $fixturesPath !== null ? $fixturesPath . '/schema' : null;

        $this->executeStatements('schema', $schemaPath);
        $this->insertDatabaseFixtures($fixturesPath);

        if ($this->databaseServer === 'pgsql') {
            $this->executeStatements('setval', $schemaPath);
        }
    }

    /**
     * Returns if the tests use the tables as the migrations create them, instead of a file with statements.
     */
    private function hasTablesFromClass(): bool
    {
        return in_array($this->databaseServer, ['sqlsrv', 'oci8'], true);
    }

    /**
     * Creates the tables once and empties them for each test, because creating them takes seconds on Oracle.
     */
    private function createTablesFromClass(): void
    {
        if (new LayoutsTablesInspector($this->databaseConnection)->hasNoTables()) {
            foreach (LayoutsTables::getCreateStatements($this->databaseConnection->getDatabasePlatform()) as $statement) {
                $this->databaseConnection->executeStatement($statement);
            }
        }

        foreach (array_reverse(LayoutsTables::getTableNames()) as $tableName) {
            $this->databaseConnection->executeStatement('DELETE FROM ' . $tableName);
        }
    }

    /**
     * The next ID is the one after the highest ID of the test data.
     */
    private function setNextIds(): void
    {
        foreach (LayoutsTables::getTableNames() as $tableName) {
            if (!in_array('id', LayoutsTables::getColumnNames($tableName), true)) {
                continue;
            }

            $highestId = (int) $this->databaseConnection->fetchOne('SELECT MAX(id) FROM ' . $tableName);

            $this->databaseConnection->executeStatement(
                $this->databaseServer === 'sqlsrv' ?
                    sprintf("DBCC CHECKIDENT ('%s', RESEED, %d)", $tableName, $highestId) :
                    sprintf('ALTER TABLE %s MODIFY (id GENERATED BY DEFAULT ON NULL AS IDENTITY (START WITH %d))', $tableName, $highestId + 1),
            );
        }
    }

    private function closeDatabase(): void
    {
        if ($this->databaseUri !== $this->inMemoryDsn) {
            $this->databaseConnection->close();
        }
    }

    private function executeStatements(string $fileName = 'schema', ?string $schemaPath = null): void
    {
        $schemaPath ??= __DIR__ . '/../../../_fixtures/schema';
        $fullPath = sprintf('%s/%s.%s.sql', $schemaPath, $fileName, $this->databaseServer);

        if (!file_exists($fullPath)) {
            throw new RuntimeException(sprintf('File "%s" does not exist.', $fullPath));
        }

        $schema = file_get_contents($fullPath);
        if (!is_string($schema)) {
            throw new RuntimeException(sprintf('File "%s" is not readable.', $fullPath));
        }

        foreach (array_map(mb_trim(...), explode(';', $schema)) as $sqlQuery) {
            if ($sqlQuery !== '') {
                $this->databaseConnection->executeQuery($sqlQuery);
            }
        }
    }
}
