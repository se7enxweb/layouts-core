<?php

declare(strict_types=1);

namespace Netgen\Layouts\Migrations\Doctrine;

use Doctrine\DBAL\Schema\Schema;
use Netgen\Layouts\Persistence\Doctrine\Schema\LayoutsTablesInspector;

/**
 * Creates the indexes which tables made by an earlier installer do not have on PostgreSQL, SQLite and other databases.
 *
 * On PostgreSQL, nobody can write to a table while one of its indexes is created.
 */
final class Version010400 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Creates missing indexes. MySQL and MariaDB have them already.';
    }

    public function up(Schema $schema): void
    {
        if ($this->isMySQL()) {
            return;
        }

        $inspector = new LayoutsTablesInspector($this->connection);

        if ($inspector->hasNoTables()) {
            // Only when the statements are shown or written to a file: the tables are created with their indexes
            $this->useCurrentTables();

            return;
        }

        $this->abortIfIncomplete($inspector);

        foreach ($inspector->getMissingIndexStatements() as $statement) {
            $this->addSql($statement);
        }
    }

    /**
     * The indexes stay, because nobody can tell which of them were there before.
     */
    public function down(Schema $schema): void {}
}
