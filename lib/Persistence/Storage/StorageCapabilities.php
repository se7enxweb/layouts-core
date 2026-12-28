<?php

declare(strict_types=1);

namespace Netgen\Layouts\Persistence\Storage;

use Netgen\Layouts\Persistence\Exponential\Gateway;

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

    /**
     * Changes which cannot be made (yet) to layouts stored by Exponential.
     */
    private const NOT_SUPPORTED_BY_EXPONENTIAL = [
        'nglayouts:layout:add',
        'nglayouts:layout:delete',
        'nglayouts:layout:link_zone',
        'nglayouts:block:add',
        'nglayouts:block:delete',
        'nglayouts:block:reorder',
        'nglayouts:block:restore',
        'nglayouts:block:edit_view_type',
        'nglayouts:block:translate',
        'nglayouts:collection:edit',
        'nglayouts:collection:items',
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

    public function supports(string $change): bool
    {
        // These depend on the version of the extension
        if ($change === self::LAYOUT_VERSIONS) {
            return $this->isLimited() && $this->gateway !== null && $this->gateway->hasLayoutVersions();
        }

        if ($change === self::LAYOUT_DESCRIPTION) {
            return !$this->isLimited() || ($this->gateway !== null && $this->gateway->hasLayoutDescription());
        }

        return !in_array($change, self::NOT_SUPPORTED_BY_EXPONENTIAL, true) || !$this->isLimited();
    }
}
