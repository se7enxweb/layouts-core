<?php

declare(strict_types=1);

namespace Netgen\Layouts\Migrations\Doctrine;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\Migrations\AbstractMigration as BaseAbstractMigration;
use Netgen\Layouts\Persistence\Doctrine\Schema\LayoutsTables;
use Netgen\Layouts\Persistence\Doctrine\Schema\LayoutsTablesInspector;
use WeakReference;

use function dirname;
use function implode;
use function sprintf;

abstract class AbstractMigration extends BaseAbstractMigration
{
    /**
     * The connection for which the statements creating the tables were already returned. When the statements
     * are only shown or written to a file, the tables do not exist yet for the migrations which follow.
     *
     * @var \WeakReference<\Doctrine\DBAL\Connection>|null
     */
    private static ?WeakReference $connectionWithStatements = null;

    protected function isMySQL(): bool
    {
        return $this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
    }

    /**
     * Brings the tables to their current form at once.
     *
     * The migrations up to 1.3 change tables step by step on MySQL and MariaDB. On other databases the tables
     * never had an earlier form: either they exist in the current form, then nothing is done and Doctrine
     * records the migration, or they do not exist, then the first migration creates them.
     */
    protected function useCurrentTables(bool $isFirst = false): void
    {
        $inspector = new LayoutsTablesInspector($this->connection);

        if ($inspector->hasNoTables()) {
            if ($isFirst || self::$connectionWithStatements?->get() !== $this->connection) {
                self::$connectionWithStatements = WeakReference::create($this->connection);

                foreach (LayoutsTables::getCreateStatements($this->connection->getDatabasePlatform()) as $statement) {
                    $this->addSql($statement);
                }
            }

            return;
        }

        $this->abortIfIncomplete($inspector);
    }

    protected function abortIfIncomplete(LayoutsTablesInspector $inspector): void
    {
        $missingParts = $inspector->getMissingParts();

        $this->abortIf(
            $missingParts !== [],
            sprintf(
                'The database has some tables of Exponential Platform Layouts, but not all of them in their current form. Nothing was changed. Missing: %s.',
                implode(', ', $missingParts),
            ),
        );
    }

    /**
     * Stops before the first statement on MySQL and MariaDB when the tables have their current names already.
     *
     * The migrations up to 1.0 change tables with the former names. They would fail in the middle, because
     * the current names are taken, and MySQL does not take back a change of a table.
     */
    protected function abortIfCurrentTablesExist(): void
    {
        $inspector = new LayoutsTablesInspector($this->connection);

        if (!$inspector->hasCurrentTables()) {
            return;
        }

        $this->abortIfIncomplete($inspector);

        $this->abortIf(
            true,
            sprintf(
                'The tables of Exponential Platform Layouts exist already, but their migrations are not recorded. Nothing was changed. Record them with: php bin/console doctrine:migrations:version --add --all --configuration=%s',
                dirname(__DIR__) . '/doctrine.yaml',
            ),
        );
    }

    protected function abortIfNotMySQL(): void
    {
        $this->abortIf(!$this->isMySQL(), 'This migration can only be taken back on MySQL and MariaDB.');
    }
}
