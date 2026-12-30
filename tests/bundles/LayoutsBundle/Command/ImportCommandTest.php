<?php

declare(strict_types=1);

namespace Netgen\Bundle\LayoutsBundle\Tests\Command;

use ArrayIterator;
use Netgen\Bundle\LayoutsBundle\Command\ImportCommand;
use Netgen\Layouts\API\Values\LayoutResolver\Rule;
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

    private function createSuccess(string $uuid): SuccessResult
    {
        return new SuccessResult('rule', ['id' => self::FILE_UUID], Uuid::fromString($uuid), new Rule());
    }

    private function import(string $mode, ResultInterface ...$results): CommandTester
    {
        $importer = self::createStub(ImporterInterface::class);
        $importer->method('importData')->willReturn(new ArrayIterator($results));

        $tester = new CommandTester(new ImportCommand($importer));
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
