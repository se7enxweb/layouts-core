<?php

declare(strict_types=1);

namespace Netgen\Bundle\LayoutsAdminBundle\Tests\Form\App\Extension;

use Netgen\Bundle\LayoutsAdminBundle\Form\App\Extension\StorageCapabilitiesExtension;
use Netgen\Layouts\API\Values\Block\Block;
use Netgen\Layouts\Layout\Form\EditType as LayoutEditType;
use Netgen\Layouts\Persistence\Storage\StorageCapabilities;
use Netgen\Layouts\Persistence\Storage\StorageSelector;
use Netgen\Layouts\Tests\Persistence\Exponential\TestCaseTrait;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\Forms;
use Symfony\Component\Yaml\Yaml;

/**
 * @covers \Netgen\Bundle\LayoutsAdminBundle\Form\App\Extension\StorageCapabilitiesExtension
 */
final class StorageCapabilitiesExtensionTest extends TestCase
{
    use TestCaseTrait;

    protected function setUp(): void
    {
        $this->createExponentialDatabase();
    }

    protected function tearDown(): void
    {
        $this->closeExponentialDatabase();
    }

    public function testPlatformStorageDisablesNothing(): void
    {
        $builder = $this->buildForm(StorageSelector::STORAGE_PLATFORM, ['query' => 'query']);

        foreach (['name', 'description', 'view_type', 'item_view_type', 'offset', 'limit', 'parameters'] as $field) {
            self::assertFalse($builder->get($field)->getDisabled(), $field);
        }
    }

    public function testFieldsWhichExponentialCannotStoreAreDisabled(): void
    {
        $builder = $this->buildForm(StorageSelector::STORAGE_EXPONENTIAL, ['block' => $this->createBlock('en')]);

        foreach (['description', 'view_type', 'item_view_type', 'offset', 'limit'] as $field) {
            self::assertTrue($builder->get($field)->getDisabled(), $field);
        }

        self::assertFalse($builder->get('name')->getDisabled());
        self::assertFalse($builder->get('parameters')->get('title')->getDisabled());
    }

    public function testQueryParametersAreDisabled(): void
    {
        $builder = $this->buildForm(StorageSelector::STORAGE_EXPONENTIAL, ['query' => 'query']);

        self::assertTrue($builder->get('parameters')->get('title')->getDisabled());
    }

    public function testParametersOfTranslationsAreDisabled(): void
    {
        $builder = $this->buildForm(StorageSelector::STORAGE_EXPONENTIAL, ['block' => $this->createBlock('hr')]);

        self::assertTrue($builder->get('parameters')->get('title')->getDisabled());
    }

    public function testDisabledFieldKeepsItsValue(): void
    {
        $form = $this->buildForm(StorageSelector::STORAGE_EXPONENTIAL, [])->getForm();
        $form->submit(['name' => 'New name', 'view_type' => 'new']);

        self::assertSame('New name', $form->getData()['name']);
        self::assertSame('old', $form->getData()['view_type']);
    }

    /**
     * Symfony 3.4 supports a single form type for each extension.
     */
    public function testEveryFormTypeHasAService(): void
    {
        $services = Yaml::parseFile(
            __DIR__ . '/../../../../../../bundles/LayoutsAdminBundle/Resources/config/services/forms.yaml',
        )['services'];

        $extendedTypes = [];
        foreach ($services as $service) {
            if ($service['class'] === StorageCapabilitiesExtension::class) {
                $extension = new StorageCapabilitiesExtension(
                    new StorageCapabilities(new StorageSelector($this->gateway, StorageSelector::STORAGE_AUTO)),
                    $service['arguments'][1],
                );

                self::assertSame($extension->getExtendedType(), $service['tags'][0]['extended_type']);
                $extendedTypes[] = $extension->getExtendedType();
            }
        }

        self::assertSame(StorageCapabilitiesExtension::getExtendedTypes(), $extendedTypes);
    }

    private function createBlock(string $locale): Block
    {
        return Block::fromArray(['locale' => $locale, 'mainLocale' => 'en']);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function buildForm(string $storage, array $options): FormBuilderInterface
    {
        $builder = Forms::createFormFactory()->createBuilder(FormType::class, ['name' => 'Name', 'view_type' => 'old']);
        foreach (['name', 'description', 'view_type', 'item_view_type', 'offset', 'limit'] as $field) {
            $builder->add($field, TextType::class);
        }

        $builder->add($builder->create('parameters', FormType::class)->add('title', TextType::class));

        $extension = new StorageCapabilitiesExtension(
            new StorageCapabilities(new StorageSelector($this->gateway, $storage)),
            LayoutEditType::class,
        );
        $extension->buildForm($builder, $options);

        return $builder;
    }
}
