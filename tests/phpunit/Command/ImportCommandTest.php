<?php

declare(strict_types=1);

namespace Lle\ImportBundle\Tests\Command;

use Lle\ImportBundle\Command\ImportCommand;
use Lle\ImportBundle\Exception\ImportException;
use Lle\ImportBundle\Service\ImportService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

class ImportCommandTest extends TestCase
{
    public function testItPrintsTheNumberOfImportedItems(): void
    {
        $service = $this->createMock(ImportService::class);
        $service->method('import')->willReturn(12);
        $service->method('getSkippedRows')->willReturn([]);

        $tester = new CommandTester(new ImportCommand($service));
        $status = $tester->execute(['path' => 'file.csv', 'config' => 'item']);

        $this->assertSame(Command::SUCCESS, $status);
        $this->assertStringContainsString('12 items imported', $tester->getDisplay());
        $this->assertStringNotContainsString('skipped', $tester->getDisplay());
    }

    public function testItReportsTheSkippedRows(): void
    {
        $service = $this->createMock(ImportService::class);
        $service->method('import')->willReturn(1);
        $service->method('getSkippedRows')->willReturn([
            ['row' => 4, 'config' => 'item', 'reason' => 'the unique key "code" is empty'],
        ]);

        $tester = new CommandTester(new ImportCommand($service));
        $tester->execute(['path' => 'file.csv', 'config' => 'item'], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]);

        $this->assertStringContainsString('1 rows skipped', $tester->getDisplay());
        $this->assertStringContainsString('Row 4 (item): the unique key "code" is empty', $tester->getDisplay());
    }

    /**
     * Audit L9: an expected error is a message and an exit code, not a stack trace.
     */
    public function testItPrintsTheMessageAndFailsWhenTheImportIsRefused(): void
    {
        $service = $this->createMock(ImportService::class);
        $service->method('import')->willThrowException(new ImportException('The file has more than the allowed 2 rows.'));

        $tester = new CommandTester(new ImportCommand($service));
        $status = $tester->execute(['path' => 'file.csv', 'config' => 'item']);

        $this->assertSame(Command::FAILURE, $status);
        $this->assertStringContainsString('The file has more than the allowed 2 rows.', $tester->getDisplay());
        $this->assertStringNotContainsString('Stack trace', $tester->getDisplay());
    }
}
