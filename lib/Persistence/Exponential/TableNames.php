<?php

declare(strict_types=1);

namespace Netgen\Layouts\Persistence\Exponential;

use Closure;
use Netgen\Layouts\Exception\Persistence\ReadOnlyStorageException;
use Psr\Log\LoggerInterface;

use function implode;
use function sprintf;

/**
 * Gives the names of the tables which Exponential and the platform have in common.
 *
 * Version 5 of the platform renamed them, so "ezcontentobject" is "ibexa_content" there. A table is asked for by its name
 * in Exponential. The columns which are used here have the same names in both.
 *
 * Languages, content and locations are in the tables which the platform uses: the platform tells their names since it can
 * share the database of Exponential. A version which does not tell them uses the new names whenever it has them, so the
 * table with the content decides. Tables of the other names can be left over, or belong to an Exponential whose content is
 * not that of the site, so it does not matter if they have rows.
 *
 * The site data is different, because Exponential itself reads and writes there. Its own table is used if there is one.
 *
 * @internal
 */
final class TableNames
{
    public const string LANGUAGES = 'ezcontent_language';

    public const string CONTENT = 'ezcontentobject';

    public const string LOCATIONS = 'ezcontentobject_tree';

    public const string SITE_DATA = 'ezsite_data';

    private const array PLATFORM_NAMES = [
        self::LANGUAGES => 'ibexa_content_language',
        self::CONTENT => 'ibexa_content',
        self::LOCATIONS => 'ibexa_content_tree',
        self::SITE_DATA => 'ibexa_site_data',
    ];

    /**
     * Names of the tables which were found, by the name in Exponential.
     *
     * @var array<string, string>
     */
    private array $names = [];

    /**
     * @var array<string, true>
     */
    private array $missingTables = [];

    /**
     * @param bool|null $exponentialNames If the platform uses the names of Exponential, null if it does not tell
     */
    public function __construct(
        private RowStorageInterface $rowStorage,
        private ?bool $exponentialNames = null,
        private ?LoggerInterface $logger = null,
    ) {}

    /**
     * Reads from the table, or returns null if the database does not have it.
     *
     * @param \Closure(string): array<int, array<string, mixed>> $read Gets the name of the table
     *
     * @return array<int, array<string, mixed>>|null
     */
    public function read(string $table, Closure $read): ?array
    {
        if (isset($this->missingTables[$table])) {
            return null;
        }

        foreach (isset($this->names[$table]) ? [$this->names[$table]] : $this->getPossibleNames($table) as $name) {
            $rows = $this->rowStorage->readIfTableExists(static fn (): array => $read($name));
            if ($rows !== null) {
                $this->names[$table] = $name;

                return $rows;
            }
        }

        unset($this->names[$table]);
        $this->missingTables[$table] = true;

        // Without site data there is just nothing to know about Exponential. The others are missed on the page.
        if ($table !== self::SITE_DATA) {
            $this->logger?->warning(
                sprintf('Layouts can be shown without parts which they refer to: %s.', $this->getMessage($table)),
                ['table' => $table],
            );
        }

        return null;
    }

    /**
     * Returns the name of a table which is needed to store something.
     *
     * @throws \Netgen\Layouts\Exception\Persistence\ReadOnlyStorageException If the database does not have the table
     */
    public function getExisting(string $table): string
    {
        if (!isset($this->names[$table])) {
            $column = $table === self::SITE_DATA ? 'name' : ($table === self::LOCATIONS ? 'node_id' : 'id');
            $this->read($table, fn (string $name): array => $this->rowStorage->find($name, [], [], 1, [$column]));
        }

        return $this->names[$table] ?? throw ReadOnlyStorageException::notSaved($this->getMessage($table));
    }

    /**
     * Looks again for tables which were missing.
     */
    public function reset(): void
    {
        $this->missingTables = [];
    }

    /**
     * @return string[]
     */
    private function getPossibleNames(string $table): array
    {
        // Other databases than those which are asked with SQL only have the names of Exponential
        if (!$this->rowStorage->canHavePlatformTables()) {
            return [$table];
        }

        if ($table === self::SITE_DATA) {
            return $this->exponentialNames === true ? [$table] : [$table, self::PLATFORM_NAMES[$table]];
        }

        return [$this->usesExponentialNames() ? $table : self::PLATFORM_NAMES[$table]];
    }

    private function usesExponentialNames(): bool
    {
        // Asked with a query, since a project can hide tables from the schema manager
        return $this->exponentialNames ?? $this->rowStorage->readIfTableExists(
            fn (): array => $this->rowStorage->find(self::PLATFORM_NAMES[self::CONTENT], [], [], 1, ['id']),
        ) === null;
    }

    private function getMessage(string $table): string
    {
        return sprintf('the database has no table "%s"', implode('" or "', $this->getPossibleNames($table)));
    }
}
