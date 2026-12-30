<?php

declare(strict_types=1);

namespace Netgen\Bundle\LayoutsBundle\DependencyInjection\CompilerPass;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Provides the locales configured in the CMS, and the names of its tables, to the storage which reads the tables of Exponential Layouts.
 */
final class ExponentialStoragePass implements CompilerPassInterface
{
    private const string SERVICE_NAME = 'netgen_layouts.persistence.exponential.locale_mapper';

    private const string CONVERSION_MAP = 'ibexa.locale.conversion_map';

    private const string TABLE_NAMES = 'netgen_layouts.persistence.exponential.table_names';

    /**
     * True if the platform uses the names of Exponential. Only versions which can share its database have the parameter.
     */
    private const string EXPONENTIAL_NAMES = 'ibexa.shared_database.exponential_names';

    public function process(ContainerBuilder $container): void
    {
        if ($container->has(self::SERVICE_NAME) && $container->hasParameter(self::CONVERSION_MAP)) {
            $container->findDefinition(self::SERVICE_NAME)->replaceArgument(2, '%' . self::CONVERSION_MAP . '%');
        }

        if ($container->has(self::TABLE_NAMES) && $container->hasParameter(self::EXPONENTIAL_NAMES)) {
            $container->findDefinition(self::TABLE_NAMES)->replaceArgument(1, '%' . self::EXPONENTIAL_NAMES . '%');
        }
    }
}
