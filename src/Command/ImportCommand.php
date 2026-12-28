<?php

declare(strict_types=1);

namespace Lle\ImportBundle\Command;

use Lle\ImportBundle\Exception\HelperException;
use Lle\ImportBundle\Exception\ImportException;
use Lle\ImportBundle\Exception\ReaderException;
use Lle\ImportBundle\Service\ImportService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand('lle:import:import', description: 'Imports a csv, xls or xlsx file with one of the configs of lle_import.configs')]
class ImportCommand extends Command
{
    public function __construct(
        protected ImportService $importService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('path', InputArgument::REQUIRED)
            ->addArgument('config', InputArgument::REQUIRED)
            ->addOption('delete-after-import', mode: InputOption::VALUE_NONE);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $path = $input->getArgument('path');
        $config = $input->getArgument('config');
        $deleteAfterImport = $input->getOption('delete-after-import');

        try {
            $result = $this->importService->import($path, $config, $deleteAfterImport);
        } catch (ImportException | ReaderException | HelperException $exception) {
            // Expected errors (bad file, bad config, limit reached, invalid row): a message, not a stack trace.
            $output->writeln('<error>' . OutputFormatter::escape($exception->getMessage()) . '</error>');

            return Command::FAILURE;
        }

        $output->writeln($result . ' items imported');

        $skippedRows = $this->importService->getSkippedRows();
        if ($skippedRows) {
            $output->writeln('<comment>' . count($skippedRows) . ' rows skipped</comment>');
            foreach ($skippedRows as $skipped) {
                $output->writeln(
                    'Row ' . $skipped['row'] . ' (' . $skipped['config'] . '): '
                    . OutputFormatter::escape($skipped['reason']),
                    OutputInterface::VERBOSITY_VERBOSE
                );
            }
        }

        return Command::SUCCESS;
    }
}
