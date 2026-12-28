<?php

declare(strict_types=1);

namespace Netgen\Layouts\Persistence\Storage;

use Netgen\Layouts\Persistence\Exponential\Handler\CollectionHandler;
use Netgen\Layouts\Persistence\Exponential\IdentifierMap;

use function count;
use function in_array;

/**
 * Tells the administration interface which changes the storage of the layouts can take, so it does not offer the others.
 *
 * Changes are named as the permissions which they need. The handlers refuse what is not supported in any case.
 */
final class StorageCapabilities
{
    /**
     * Changes which cannot be made (yet) to layouts stored by Exponential.
     */
    private const NOT_SUPPORTED_BY_EXPONENTIAL = [
        'nglayouts:layout:add',
        'nglayouts:layout:delete',
        'nglayouts:layout:edit_description',
        'nglayouts:layout:link_zone',
        'nglayouts:mapping:edit',
        'nglayouts:mapping:edit_group',
        'nglayouts:mapping:activate',
        'nglayouts:mapping:activate_group',
        'nglayouts:mapping:delete',
        'nglayouts:mapping:reorder',
    ];

    private StorageSelector $storageSelector;

    public function __construct(StorageSelector $storageSelector)
    {
        $this->storageSelector = $storageSelector;
    }

    /**
     * Returns if some changes have to be made in Exponential.
     */
    public function isLimited(): bool
    {
        return $this->storageSelector->useExponential();
    }

    /**
     * Returns if a list can be filled by the query.
     */
    public function supportsQueryType(string $queryType): bool
    {
        return !$this->isLimited() || IdentifierMap::getCollectionQueryType($queryType) !== null;
    }

    /**
     * Returns if the parameter of the query can have more than one value.
     */
    public function supportsQueryParameter(string $queryType, string $parameterName): bool
    {
        return !$this->isLimited() || count(IdentifierMap::getCollectionQueryValues($queryType)[$parameterName] ?? [true, false]) > 1;
    }

    /**
     * Returns if items of the type can be picked for a list.
     */
    public function supportsItemType(string $valueType): bool
    {
        return !$this->isLimited() || $valueType === CollectionHandler::ITEM_VALUE_TYPE;
    }

    public function supports(string $change): bool
    {
        return !in_array($change, self::NOT_SUPPORTED_BY_EXPONENTIAL, true) || !$this->isLimited();
    }
}
