<?php

declare(strict_types=1);

namespace Netgen\Layouts\Persistence\Storage;

use Netgen\Layouts\Persistence\Exponential\Gateway;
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
    private const LAYOUT_VERSIONS = 'nglayouts:layout:versions';

    private const LAYOUT_DESCRIPTION = 'nglayouts:layout:edit_description';

    private const ITEM_VIEW_TYPE = 'nglayouts:collection:item_view_type';

    /**
     * Changes which cannot be made (yet) to layouts stored by Exponential.
     */
    private const NOT_SUPPORTED_BY_EXPONENTIAL = [
        'nglayouts:layout:add',
        'nglayouts:layout:delete',
        'nglayouts:layout:link_zone',
        'nglayouts:mapping:edit',
        'nglayouts:mapping:edit_group',
        'nglayouts:mapping:activate',
        'nglayouts:mapping:activate_group',
        'nglayouts:mapping:delete',
        'nglayouts:mapping:reorder',
    ];

    private StorageSelector $storageSelector;

    private ?Gateway $gateway;

    public function __construct(StorageSelector $storageSelector, ?Gateway $gateway = null)
    {
        $this->storageSelector = $storageSelector;
        $this->gateway = $gateway;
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
        // These depend on the version of the extension
        if ($change === self::LAYOUT_VERSIONS) {
            return $this->isLimited() && $this->gateway !== null && $this->gateway->hasLayoutVersions();
        }

        // The description and the settings of blocks and items came with the same version
        if (in_array($change, [self::LAYOUT_DESCRIPTION, self::ITEM_VIEW_TYPE], true)) {
            return !$this->isLimited() || ($this->gateway !== null && $this->gateway->hasLayoutDescription());
        }

        return !in_array($change, self::NOT_SUPPORTED_BY_EXPONENTIAL, true) || !$this->isLimited();
    }
}
