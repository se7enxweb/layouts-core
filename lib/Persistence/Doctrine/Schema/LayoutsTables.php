<?php

declare(strict_types=1);

namespace Netgen\Layouts\Persistence\Doctrine\Schema;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Sequence;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;

use function array_keys;
use function mb_ltrim;
use function sprintf;
use function str_starts_with;

/**
 * The tables of Exponential Platform Layouts in their current form, for every database.
 *
 * MySQL and MariaDB reach this form through the migrations. The other databases
 * get the tables in this form at once.
 *
 * The names of the indexes are unique among all tables, because PostgreSQL and
 * SQLite have one set of index names for the whole database.
 */
final class LayoutsTables
{
    /**
     * A question mark in front of the type of a column means that the column can be empty.
     */
    private const array TABLES = [
        'nglayouts_layout' => [
            'columns' => [
                'id' => 'integer', 'status' => 'integer', 'uuid' => 'uuid', 'type' => 'string', 'name' => 'string',
                'description' => 'text', 'created' => 'integer', 'modified' => 'integer', 'shared' => 'boolean',
                'main_locale' => 'string',
            ],
            'primary' => ['id', 'status'],
            'unique' => ['idx_ngl_layout_uuid' => ['uuid', 'status']],
            'indexes' => [
                'idx_ngl_layout_name' => ['name'],
                'idx_ngl_layout_type' => ['type'],
                'idx_ngl_layout_shared' => ['shared'],
            ],
        ],
        'nglayouts_layout_translation' => [
            'columns' => ['layout_id' => 'integer', 'status' => 'integer', 'locale' => 'string'],
            'primary' => ['layout_id', 'status', 'locale'],
            'foreign' => [
                'fk_ngl_layout_translation_layout' => [['layout_id', 'status'], 'nglayouts_layout'],
            ],
        ],
        'nglayouts_block' => [
            'columns' => [
                'id' => 'integer', 'status' => 'integer', 'uuid' => 'uuid', 'layout_id' => 'integer',
                'depth' => 'integer', 'path' => 'string', 'parent_id' => '?integer', 'placeholder' => '?string',
                'position' => '?integer', 'definition_identifier' => 'string', 'view_type' => 'string',
                'item_view_type' => 'string', 'name' => 'string', 'config' => 'text', 'translatable' => 'boolean',
                'main_locale' => 'string', 'always_available' => 'boolean',
            ],
            'primary' => ['id', 'status'],
            'unique' => ['idx_ngl_block_uuid' => ['uuid', 'status']],
            'indexes' => [
                'idx_ngl_block_layout' => ['layout_id', 'status'],
                'idx_ngl_parent_block' => ['parent_id', 'placeholder', 'status'],
            ],
            'foreign' => ['fk_ngl_block_layout' => [['layout_id', 'status'], 'nglayouts_layout']],
        ],
        'nglayouts_block_translation' => [
            'columns' => [
                'block_id' => 'integer', 'status' => 'integer', 'locale' => 'string', 'parameters' => 'text',
            ],
            'primary' => ['block_id', 'status', 'locale'],
            'foreign' => ['fk_ngl_block_translation_block' => [['block_id', 'status'], 'nglayouts_block']],
        ],
        'nglayouts_zone' => [
            'columns' => [
                'identifier' => 'string', 'layout_id' => 'integer', 'status' => 'integer',
                'root_block_id' => 'integer', 'linked_layout_uuid' => '?uuid', 'linked_zone_identifier' => '?string',
            ],
            'primary' => ['identifier', 'layout_id', 'status'],
            'indexes' => [
                'idx_ngl_zone_layout' => ['layout_id', 'status'],
                'idx_ngl_root_block' => ['root_block_id', 'status'],
                'idx_ngl_linked_zone' => ['linked_layout_uuid', 'linked_zone_identifier'],
            ],
            'foreign' => [
                'fk_ngl_zone_layout' => [['layout_id', 'status'], 'nglayouts_layout'],
                'fk_ngl_zone_block' => [['root_block_id', 'status'], 'nglayouts_block'],
            ],
        ],
        'nglayouts_collection' => [
            'columns' => [
                'id' => 'integer', 'status' => 'integer', 'uuid' => 'uuid', 'start' => 'integer',
                'length' => '?integer', 'translatable' => 'boolean', 'main_locale' => 'string',
                'always_available' => 'boolean',
            ],
            'primary' => ['id', 'status'],
            'unique' => ['idx_ngl_collection_uuid' => ['uuid', 'status']],
        ],
        'nglayouts_collection_translation' => [
            'columns' => ['collection_id' => 'integer', 'status' => 'integer', 'locale' => 'string'],
            'primary' => ['collection_id', 'status', 'locale'],
            'foreign' => [
                'fk_ngl_collection_translation_collection' => [['collection_id', 'status'], 'nglayouts_collection'],
            ],
        ],
        'nglayouts_collection_item' => [
            'columns' => [
                'id' => 'integer', 'status' => 'integer', 'uuid' => 'uuid', 'collection_id' => 'integer',
                'position' => 'integer', 'value' => '?string', 'value_type' => 'string', 'view_type' => '?string',
                'config' => 'text',
            ],
            'primary' => ['id', 'status'],
            'unique' => ['idx_ngl_collection_item_uuid' => ['uuid', 'status']],
            'indexes' => ['idx_ngl_collection_item_collection' => ['collection_id', 'status']],
            'foreign' => ['fk_ngl_item_collection' => [['collection_id', 'status'], 'nglayouts_collection']],
        ],
        'nglayouts_collection_query' => [
            'columns' => [
                'id' => 'integer', 'status' => 'integer', 'uuid' => 'uuid', 'collection_id' => 'integer',
                'type' => 'string',
            ],
            'primary' => ['id', 'status'],
            'unique' => ['idx_ngl_collection_query_uuid' => ['uuid', 'status']],
            'indexes' => ['idx_ngl_collection_query_collection' => ['collection_id', 'status']],
            'foreign' => ['fk_ngl_query_collection' => [['collection_id', 'status'], 'nglayouts_collection']],
        ],
        'nglayouts_collection_query_translation' => [
            'columns' => [
                'query_id' => 'integer', 'status' => 'integer', 'locale' => 'string', 'parameters' => 'text',
            ],
            'primary' => ['query_id', 'status', 'locale'],
            'foreign' => [
                'fk_ngl_query_translation_query' => [['query_id', 'status'], 'nglayouts_collection_query'],
            ],
        ],
        'nglayouts_collection_slot' => [
            'columns' => [
                'id' => 'integer', 'status' => 'integer', 'uuid' => 'uuid', 'collection_id' => 'integer',
                'position' => 'integer', 'view_type' => '?string',
            ],
            'primary' => ['id', 'status'],
            'unique' => ['idx_ngl_collection_slot_uuid' => ['uuid', 'status']],
            'indexes' => [
                'idx_ngl_collection_slot_collection' => ['collection_id', 'status'],
                'idx_ngl_collection_slot_position' => ['collection_id', 'position'],
            ],
            'foreign' => ['fk_ngl_slot_collection' => [['collection_id', 'status'], 'nglayouts_collection']],
        ],
        'nglayouts_block_collection' => [
            'columns' => [
                'block_id' => 'integer', 'block_status' => 'integer', 'collection_id' => 'integer',
                'collection_status' => 'integer', 'identifier' => 'string',
            ],
            'primary' => ['block_id', 'block_status', 'identifier'],
            'indexes' => [
                'idx_ngl_block_collection_block' => ['block_id', 'block_status'],
                'idx_ngl_block_collection_collection' => ['collection_id', 'collection_status'],
            ],
            'foreign' => [
                'fk_ngl_block_collection_block' => [['block_id', 'block_status'], 'nglayouts_block'],
                'fk_ngl_block_collection_collection' => [
                    ['collection_id', 'collection_status'], 'nglayouts_collection',
                ],
            ],
        ],
        'nglayouts_role' => [
            'columns' => [
                'id' => 'integer', 'status' => 'integer', 'uuid' => 'uuid', 'name' => 'string',
                'identifier' => 'string', 'description' => 'text',
            ],
            'primary' => ['id', 'status'],
            'unique' => ['idx_ngl_role_uuid' => ['uuid', 'status']],
            'indexes' => ['idx_ngl_role_identifier' => ['identifier']],
        ],
        'nglayouts_role_policy' => [
            'columns' => [
                'id' => 'integer', 'status' => 'integer', 'uuid' => 'uuid', 'role_id' => 'integer',
                'component' => '?string', 'permission' => '?string', 'limitations' => 'text',
            ],
            'primary' => ['id', 'status'],
            'unique' => ['idx_ngl_role_policy_uuid' => ['uuid', 'status']],
            'indexes' => [
                'idx_ngl_role_policy_role' => ['role_id', 'status'],
                'idx_ngl_policy_component' => ['component'],
                'idx_ngl_policy_component_permission' => ['component', 'permission'],
            ],
            'foreign' => ['fk_ngl_policy_role' => [['role_id', 'status'], 'nglayouts_role']],
        ],
        'nglayouts_rule' => [
            'columns' => [
                'id' => 'integer', 'status' => 'integer', 'uuid' => 'uuid', 'rule_group_id' => 'integer',
                'layout_uuid' => '?uuid', 'description' => 'text',
            ],
            'primary' => ['id', 'status'],
            'unique' => ['idx_ngl_rule_uuid' => ['uuid', 'status']],
            'indexes' => ['idx_ngl_related_layout' => ['layout_uuid']],
        ],
        'nglayouts_rule_data' => [
            'columns' => ['rule_id' => 'integer', 'enabled' => 'boolean', 'priority' => 'integer'],
            'primary' => ['rule_id'],
        ],
        'nglayouts_rule_target' => [
            'columns' => [
                'id' => 'integer', 'status' => 'integer', 'uuid' => 'uuid', 'rule_id' => 'integer',
                'type' => 'string', 'value' => '?text',
            ],
            'primary' => ['id', 'status'],
            'unique' => ['idx_ngl_rule_target_uuid' => ['uuid', 'status']],
            'indexes' => [
                'idx_ngl_rule_target_rule' => ['rule_id', 'status'],
                'idx_ngl_target_type' => ['type'],
            ],
            'foreign' => ['fk_ngl_target_rule' => [['rule_id', 'status'], 'nglayouts_rule']],
        ],
        'nglayouts_rule_condition' => [
            'columns' => [
                'id' => 'integer', 'status' => 'integer', 'uuid' => 'uuid', 'type' => 'string', 'value' => '?text',
            ],
            'primary' => ['id', 'status'],
            'unique' => ['idx_ngl_rule_condition_uuid' => ['uuid', 'status']],
        ],
        'nglayouts_rule_group' => [
            'columns' => [
                'id' => 'integer', 'status' => 'integer', 'uuid' => 'uuid', 'depth' => 'integer',
                'path' => 'string', 'parent_id' => '?integer', 'name' => 'string', 'description' => 'text',
            ],
            'primary' => ['id', 'status'],
            'unique' => ['idx_ngl_rule_group_uuid' => ['uuid', 'status']],
            'indexes' => ['idx_ngl_parent_rule_group' => ['parent_id']],
        ],
        'nglayouts_rule_group_data' => [
            'columns' => ['rule_group_id' => 'integer', 'enabled' => 'boolean', 'priority' => 'integer'],
            'primary' => ['rule_group_id'],
        ],
        'nglayouts_rule_condition_rule' => [
            'columns' => [
                'condition_id' => 'integer', 'condition_status' => 'integer', 'rule_id' => 'integer',
                'rule_status' => 'integer',
            ],
            'primary' => ['condition_id', 'condition_status'],
            'indexes' => ['idx_ngl_condition_rule_rule' => ['rule_id', 'rule_status']],
            'foreign' => [
                'fk_ngl_rule_condition_rule_rule_condition' => [
                    ['condition_id', 'condition_status'], 'nglayouts_rule_condition',
                ],
                'fk_ngl_rule_condition_rule_rule' => [['rule_id', 'rule_status'], 'nglayouts_rule'],
            ],
        ],
        'nglayouts_rule_condition_rule_group' => [
            'columns' => [
                'condition_id' => 'integer', 'condition_status' => 'integer', 'rule_group_id' => 'integer',
                'rule_group_status' => 'integer',
            ],
            'primary' => ['condition_id', 'condition_status'],
            'indexes' => ['idx_ngl_condition_rule_group_group' => ['rule_group_id', 'rule_group_status']],
            'foreign' => [
                'fk_ngl_rule_condition_rule_group_rule_condition' => [
                    ['condition_id', 'condition_status'], 'nglayouts_rule_condition',
                ],
                'fk_ngl_rule_condition_rule_group_rule_group' => [
                    ['rule_group_id', 'rule_group_status'], 'nglayouts_rule_group',
                ],
            ],
        ],
    ];

    /**
     * @return list<string>
     */
    public static function getTableNames(): array
    {
        return array_keys(self::TABLES);
    }

    /**
     * @return list<string>
     */
    public static function getColumnNames(string $tableName): array
    {
        return array_keys(self::TABLES[$tableName]['columns']);
    }

    /**
     * The indexes which are neither the primary key nor unique.
     *
     * @return array<string, list<string>> the columns, by the name of the index
     */
    public static function getIndexes(string $tableName): array
    {
        return self::TABLES[$tableName]['indexes'] ?? [];
    }

    /**
     * The statements which create the tables with the root group of the rules, in their order.
     *
     * @return list<string>
     */
    public static function getCreateStatements(AbstractPlatform $platform): array
    {
        $statements = [];

        if ($platform instanceof PostgreSQLPlatform) {
            foreach (self::TABLES as $tableName => $definition) {
                if (isset($definition['columns']['id'])) {
                    // The root group of the rules has the ID 1
                    $nextId = $tableName === 'nglayouts_rule_group' ? 2 : 1;
                    $statements[] = $platform->getCreateSequenceSQL(new Sequence($tableName . '_id_seq', 1, $nextId));
                }
            }
        }

        foreach (self::createSchema($platform)->toSql($platform) as $statement) {
            $statements[] = $statement;
        }

        // An identity column does not count an ID written by hand, so the root group takes the first one of the new table
        $statements[] = self::hasIdentityColumns($platform) ?
            "INSERT INTO nglayouts_rule_group (status, uuid, depth, path, parent_id, name, description) VALUES (1, '00000000-0000-0000-0000-000000000000', 0, '/1/', NULL, 'Root', '')" :
            "INSERT INTO nglayouts_rule_group (id, status, uuid, depth, path, parent_id, name, description) VALUES (1, 1, '00000000-0000-0000-0000-000000000000', 0, '/1/', NULL, 'Root', '')";
        $statements[] = sprintf(
            'INSERT INTO nglayouts_rule_group_data (rule_group_id, enabled, priority) VALUES (1, %s, 0)',
            $platform instanceof PostgreSQLPlatform ? 'TRUE' : '1',
        );

        return $statements;
    }

    public static function createSchema(AbstractPlatform $platform): Schema
    {
        $schema = new Schema();

        foreach (self::TABLES as $tableName => $definition) {
            $table = $schema->createTable($tableName);

            foreach ($definition['columns'] as $columnName => $type) {
                self::addColumn($table, $columnName, $type, $platform);
            }

            $table->setPrimaryKey($definition['primary']);

            foreach ($definition['unique'] ?? [] as $indexName => $columnNames) {
                $table->addUniqueIndex($columnNames, $indexName);
            }

            foreach ($definition['indexes'] ?? [] as $indexName => $columnNames) {
                $table->addIndex($columnNames, $indexName);
            }

            foreach ($definition['foreign'] ?? [] as $foreignKeyName => [$columnNames, $foreignTableName]) {
                $table->addForeignKeyConstraint($foreignTableName, $columnNames, ['id', 'status'], [], $foreignKeyName);
            }

            // Doctrine DBAL 3 adds an index of its own for a foreign key which only the primary key covers
            foreach ($table->getIndexes() as $index) {
                if (!$index->isPrimary() && !isset($definition['unique'][$index->getName()]) && !isset($definition['indexes'][$index->getName()])) {
                    $table->dropIndex($index->getName());
                }
            }
        }

        return $schema;
    }

    /**
     * Returns if new IDs come from the column itself, as in the tables of the Exponential Platform on these databases.
     */
    private static function hasIdentityColumns(AbstractPlatform $platform): bool
    {
        return $platform instanceof SQLServerPlatform || $platform instanceof OraclePlatform;
    }

    private static function addColumn(Table $table, string $columnName, string $type, AbstractPlatform $platform): void
    {
        $options = ['notnull' => !str_starts_with($type, '?')];
        $type = mb_ltrim($type, '?');

        if ($type === 'string') {
            $options['length'] = 255;
        } elseif ($type === 'uuid') {
            $options['length'] = 36;
            $options['fixed'] = true;
        } elseif ($columnName === 'id' && $platform instanceof PostgreSQLPlatform) {
            $options['default'] = sprintf("nextval('%s_id_seq')", $table->getName());
        } elseif ($columnName === 'id' && self::hasIdentityColumns($platform)) {
            $options['autoincrement'] = true;
        }

        $table->addColumn($columnName, $type === 'uuid' ? Types::STRING : $type, $options);
    }
}
