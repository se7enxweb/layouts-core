<?php

declare(strict_types=1);

namespace Netgen\Bundle\LayoutsAdminBundle\Form\App\Extension;

use Netgen\Layouts\API\Values\Block\Block;
use Netgen\Layouts\Block\Form\ContentEditType;
use Netgen\Layouts\Block\Form\DesignEditType;
use Netgen\Layouts\Block\Form\FullEditType;
use Netgen\Layouts\Collection\Form\CollectionEditType;
use Netgen\Layouts\Collection\Form\QueryEditType;
use Netgen\Layouts\Layout\Form\EditType as LayoutEditType;
use Netgen\Layouts\Persistence\Storage\StorageCapabilities;
use Symfony\Component\Form\AbstractTypeExtension;
use Symfony\Component\Form\FormBuilderInterface;

use function array_keys;

/**
 * Disables the fields which the storage of the layouts cannot store. Disabled fields keep their value.
 *
 * Symfony 3.4 supports a single form type for each extension, so there is one service for each of the types.
 */
final class StorageCapabilitiesExtension extends AbstractTypeExtension
{
    /**
     * Fields by the change which they make.
     */
    private const FIELDS = [
        'description' => 'nglayouts:layout:edit_description',
        'view_type' => 'nglayouts:block:edit_view_type',
        'item_view_type' => 'nglayouts:block:edit_view_type',
        'offset' => 'nglayouts:collection:edit',
        'limit' => 'nglayouts:collection:edit',
    ];

    private StorageCapabilities $storageCapabilities;

    private string $extendedType;

    public function __construct(StorageCapabilities $storageCapabilities, string $extendedType)
    {
        $this->storageCapabilities = $storageCapabilities;
        $this->extendedType = $extendedType;
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $fields = self::FIELDS;

        if (isset($options['query'])) {
            $fields['parameters'] = 'nglayouts:collection:edit';
        }

        $block = $options['block'] ?? null;
        if ($block instanceof Block && $block->getLocale() !== $block->getMainLocale()) {
            $fields['parameters'] = 'nglayouts:block:translate';
        }

        foreach (array_keys($fields) as $field) {
            if ($builder->has($field) && !$this->storageCapabilities->supports($fields[$field])) {
                $this->disable($builder->get($field));
            }
        }
    }

    public function getExtendedType(): string
    {
        return $this->extendedType;
    }

    public static function getExtendedTypes(): iterable
    {
        return [
            LayoutEditType::class,
            ContentEditType::class,
            DesignEditType::class,
            FullEditType::class,
            CollectionEditType::class,
            QueryEditType::class,
        ];
    }

    private function disable(FormBuilderInterface $builder): void
    {
        $builder->setDisabled(true);

        foreach ($builder->all() as $child) {
            $this->disable($child);
        }
    }
}
