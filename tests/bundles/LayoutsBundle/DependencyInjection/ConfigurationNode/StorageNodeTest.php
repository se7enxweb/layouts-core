<?php

declare(strict_types=1);

namespace Netgen\Bundle\LayoutsBundle\Tests\DependencyInjection\ConfigurationNode;

use Matthias\SymfonyConfigTest\PhpUnit\ConfigurationTestCaseTrait;
use Netgen\Bundle\LayoutsBundle\DependencyInjection\Configuration;
use Netgen\Bundle\LayoutsBundle\DependencyInjection\ConfigurationNode\StorageNode;
use Netgen\Bundle\LayoutsBundle\DependencyInjection\NetgenLayoutsExtension;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\ConfigurationInterface;

#[CoversClass(Configuration::class)]
#[CoversClass(StorageNode::class)]
final class StorageNodeTest extends TestCase
{
    use ConfigurationTestCaseTrait;

    #[DataProvider('storageDataProvider')]
    public function testStorageSettings(string $storage): void
    {
        $this->assertProcessedConfigurationEquals([['storage' => $storage]], ['storage' => $storage], 'storage');
    }

    /**
     * @return iterable<array{string}>
     */
    public static function storageDataProvider(): iterable
    {
        yield ['auto'];

        yield ['exponential'];

        yield ['platform'];
    }

    public function testDefaultStorageSettings(): void
    {
        $this->assertProcessedConfigurationEquals([[]], ['storage' => 'auto'], 'storage');
    }

    public function testUnknownStorageIsRefused(): void
    {
        $this->assertConfigurationIsInvalid([['storage' => 'unknown']], '/netgen_layouts.storage/', true);
    }

    protected function getConfiguration(): ConfigurationInterface
    {
        return new Configuration(new NetgenLayoutsExtension());
    }
}
