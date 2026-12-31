<?php

declare(strict_types=1);

namespace Netgen\Bundle\LayoutsBundle\Tests\Command;

use ArrayIterator;
use Netgen\Bundle\LayoutsBundle\Command\ImportCommand;
use Netgen\Layouts\API\Values\LayoutResolver\Rule;
use Netgen\Layouts\Persistence\Exponential\Gateway;
use Netgen\Layouts\Persistence\Exponential\LayoutTypeFilter;
use Netgen\Layouts\Persistence\Exponential\RowStorageInterface;
use Netgen\Layouts\Persistence\Storage\StorageCapabilities;
use Netgen\Layouts\Persistence\Storage\StorageSelector;
use Netgen\Layouts\Transfer\Input\ImporterInterface;
use Netgen\Layouts\Transfer\Input\Result\ErrorResult;
use Netgen\Layouts\Transfer\Input\Result\ResultInterface;
use Netgen\Layouts\Transfer\Input\Result\SkippedResult;
use Netgen\Layouts\Transfer\Input\Result\SuccessResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Uuid;

use function preg_replace;

#[CoversClass(ImportCommand::class)]
final class ImportCommandTest extends TestCase
{
    private const string FILE_UUID = 'aaaaaaaa-1111-4111-8111-aaaaaaaaaaaa';

    private const string NEW_UUID = 'bbbbbbbb-2222-4222-8222-bbbbbbbbbbbb';

    private string $storage = StorageSelector::STORAGE_PLATFORM;

    public function testImport(): void
    {
        $tester = $this->import('overwrite', $this->createSuccess(self::FILE_UUID), new SkippedResult('rule', ['id' => self::FILE_UUID], Uuid::fromString(self::FILE_UUID)));

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('Import completed successfully.', $this->getDisplay($tester));
        self::assertStringNotContainsString('in the file', $this->getDisplay($tester));
    }

    public function testRefusedEntityIsAFailure(): void
    {
        $tester = $this->import(
            'copy',
            new ErrorResult('rule', ['id' => self::FILE_UUID], Uuid::fromString(self::FILE_UUID), new RuntimeException('Refused for a reason.')),
            $this->createSuccess(self::FILE_UUID),
        );

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Refused for a reason.', $this->getDisplay($tester));
        self::assertStringContainsString('Import completed with errors.', $this->getDisplay($tester));
    }

    public function testNewUuidIsTold(): void
    {
        $tester = $this->import('overwrite', $this->createSuccess(self::NEW_UUID));

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('into rule UUID ' . self::NEW_UUID . ', it has the UUID ' . self::FILE_UUID . ' in the file', $this->getDisplay($tester));
        self::assertStringContainsString('will be created again', $this->getDisplay($tester));
    }

    public function testCopyIsExpectedToHaveANewUuid(): void
    {
        $tester = $this->import('copy', $this->createSuccess(self::NEW_UUID));

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringNotContainsString('will be created again', $this->getDisplay($tester));
    }

    public function testItemsWithoutContentAreTold(): void
    {
        $items = [
            ['id' => 'item-1', 'position' => 0, 'value' => 'known', 'value_type' => 'ibexa_location'],
            ['id' => 'item-2', 'position' => 3, 'value' => null, 'value_type' => 'ibexa_location'],
        ];
        $result = $this->createSuccess(self::FILE_UUID, ['zones' => ['main' => ['blocks' => [['collections' => ['default' => ['items' => $items]]]]]]]);

        $this->storage = StorageSelector::STORAGE_EXPONENTIAL;
        self::assertStringContainsString('have no content in the file, and were left out: 1', $this->getDisplay($this->import('copy', $result)));

        // The other storage has such items
        $this->storage = StorageSelector::STORAGE_PLATFORM;
        self::assertStringNotContainsString('were left out', $this->getDisplay($this->import('copy', $result)));
    }

    /**
     * @param array<string, mixed> $data
     */
    private function createSuccess(string $uuid, array $data = []): SuccessResult
    {
        return new SuccessResult('rule', ['id' => self::FILE_UUID] + $data, Uuid::fromString($uuid), new Rule());
    }

    private function import(string $mode, ResultInterface ...$results): CommandTester
    {
        $gateway = new Gateway(self::createStub(RowStorageInterface::class), new LayoutTypeFilter([]));
        $importer = self::createStub(ImporterInterface::class);
        $importer->method('importData')->willReturn(new ArrayIterator($results));

        $tester = new CommandTester(new ImportCommand($importer, new StorageCapabilities(new StorageSelector($gateway, $this->storage))));
        $tester->execute(['file' => __FILE__, '--mode' => $mode]);

        return $tester;
    }

    /**
     * The output has line breaks where the terminal ends.
     */
    private function getDisplay(CommandTester $tester): string
    {
        return (string) preg_replace('/[\s!]+/', ' ', $tester->getDisplay());
    }
}
