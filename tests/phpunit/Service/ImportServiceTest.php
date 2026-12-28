<?php

declare(strict_types=1);

namespace Lle\ImportBundle\Tests\Service;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Lle\ImportBundle\Contracts\ImportHelperInterface;
use Lle\ImportBundle\Exception\ImportException;
use Lle\ImportBundle\Exception\ReaderException;
use Lle\ImportBundle\Helper\Helper;
use Lle\ImportBundle\Reader\CsvReader;
use Lle\ImportBundle\Reader\ExcelReader;
use Lle\ImportBundle\Reader\Reader;
use Lle\ImportBundle\Service\ImportService;
use Lle\ImportBundle\Tests\Fixtures\Invoice;
use Lle\ImportBundle\Tests\Fixtures\InvoiceLine;
use Lle\ImportBundle\Tests\Fixtures\Item;
use Psr\Log\LoggerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Validator\ValidatorInterface;

class ImportServiceTest extends TestCase
{
    private const CONFIG = 'item';

    /** @var string[] */
    private array $files = [];

    /** @var string[] */
    private array $dirs = [];

    private EntityManagerInterface&MockObject $em;

    /** @var EntityRepository<object>&MockObject */
    private EntityRepository&MockObject $repository;

    /** @var object[] */
    private array $persisted = [];

    protected function setUp(): void
    {
        $this->persisted = [];

        $this->repository = $this->createMock(EntityRepository::class);
        $this->em = $this->createMock(EntityManagerInterface::class);
        $this->em->method('getRepository')->willReturn($this->repository);
        $this->em->method('persist')->willReturnCallback(function (object $entity): void {
            $this->persisted[] = $entity;
        });
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (file_exists($file) || is_link($file)) {
                unlink($file);
            }
        }

        foreach ($this->dirs as $dir) {
            chmod($dir, 0755);
            foreach (glob($dir . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
    }

    /**
     * Audit S1: the DELETE of clear_entity must run once per import, not once per row.
     */
    public function testClearEntityIsExecutedOnlyOnce(): void
    {
        $query = $this->createMock(Query::class);
        $query->expects($this->once())->method('execute');

        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->method('delete')->willReturnSelf();
        $queryBuilder->method('getQuery')->willReturn($query);

        $this->repository->expects($this->once())->method('createQueryBuilder')->willReturn($queryBuilder);

        $lines = ["code,name,quantity"];
        for ($i = 1; $i <= 1500; $i++) {
            $lines[] = "C$i,Name $i,1";
        }

        $service = $this->buildService(['clear_entity' => true]);

        $this->assertSame(1500, $service->import($this->csv(implode("\n", $lines) . "\n"), self::CONFIG));
    }

    /**
     * Audit S1: the entities of the sub mappings are emptied too, once each, main entity first.
     */
    public function testClearEntityAlsoEmptiesSubMappingEntitiesOnce(): void
    {
        $query = $this->createMock(Query::class);
        $query->expects($this->exactly(2))->method('execute');

        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->method('delete')->willReturnSelf();
        $queryBuilder->method('getQuery')->willReturn($query);

        $this->repository->expects($this->exactly(2))->method('createQueryBuilder')->willReturn($queryBuilder);

        $classes = [];
        $this->em = $this->createMock(EntityManagerInterface::class);
        $this->em->method('getRepository')->willReturnCallback(
            function (string $class) use (&$classes): EntityRepository {
                $classes[] = $class;

                return $this->repository;
            }
        );

        $service = $this->buildService(
            [
                'entity' => Invoice::class,
                'clear_entity' => true,
                'mappings' => ['number' => 'number'],
                'sub_mappings' => ['line' => 'line'],
            ],
            extraConfigs: [
                'line' => [
                    'entity' => InvoiceLine::class,
                    'clear_entity' => true,
                    'mappings' => ['label' => 'label'],
                ],
            ],
        );

        $service->import($this->csv("number,label\nF1,L1\nF2,L2\nF3,L3\n"), self::CONFIG);

        $deleted = array_values(array_filter(
            array_unique($classes),
            fn (string $class): bool => in_array($class, [Invoice::class, InvoiceLine::class], true),
        ));
        $this->assertSame([Invoice::class, InvoiceLine::class], $deleted);
    }

    public function testImportIsCommittedInOneTransaction(): void
    {
        $this->em->expects($this->once())->method('beginTransaction');
        $this->em->expects($this->once())->method('commit');
        $this->em->expects($this->never())->method('rollback');

        $this->buildService()->import($this->csv("code,name,quantity\nA,Alpha,1\n"), self::CONFIG);
    }

    /**
     * Audit S1/S5: a failing import must not leave an emptied table behind.
     */
    public function testImportIsRolledBackWhenItFails(): void
    {
        $this->em->expects($this->once())->method('beginTransaction');
        $this->em->expects($this->never())->method('commit');
        $this->em->expects($this->once())->method('rollback');

        $calls = ['before' => 0, 'after' => 0];
        $helper = $this->buildHelper($calls, new \RuntimeException('boom'));
        $service = $this->buildService(['import_helper_service' => $helper::class], $helper);

        $this->expectException(\RuntimeException::class);

        $service->import($this->csv("code,name,quantity\nA,Alpha,1\n"), self::CONFIG);
    }

    /**
     * Audit S3: a directory is not a file.
     */
    public function testDirectoryIsRefused(): void
    {
        $service = $this->buildService();

        $this->expectException(ImportException::class);

        $service->import($this->tempDir(), self::CONFIG);
    }

    /**
     * Audit S3: stream wrappers are refused, even those which answer to is_file() (file://, phar://...).
     */
    public function testStreamWrapperPathIsRefused(): void
    {
        $service = $this->buildService();
        $path = 'file://' . $this->csv("code,name,quantity\nA,Alpha,1\n");

        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('is not a local file');

        $service->import($path, self::CONFIG);
    }

    public function testFileOutsideTheAllowedDirectoryIsRefused(): void
    {
        $service = $this->buildService(allowedDir: $this->tempDir());

        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('outside of the allowed import directory');

        $service->import($this->csv("code,name,quantity\nA,Alpha,1\n"), self::CONFIG);
    }

    public function testFileInsideTheAllowedDirectoryIsImported(): void
    {
        $dir = $this->tempDir();
        $service = $this->buildService(allowedDir: $dir);

        $this->assertSame(1, $service->import($this->csvIn($dir, "code,name,quantity\nA,Alpha,1\n"), self::CONFIG));
    }

    /**
     * Audit S3: the check is made on the real path, a symbolic link cannot get out of the allowed directory.
     */
    public function testSymbolicLinkLeavingTheAllowedDirectoryIsRefused(): void
    {
        $dir = $this->tempDir();
        $link = $dir . '/link.csv';
        if (!symlink($this->csv("code,name,quantity\nA,Alpha,1\n"), $link)) {
            $this->markTestSkipped('Symbolic links are not available.');
        }
        $this->files[] = $link;

        $service = $this->buildService(allowedDir: $dir);

        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('outside of the allowed import directory');

        $service->import($link, self::CONFIG);
    }

    public function testFileIsDeletedAfterImport(): void
    {
        $path = $this->csv("code,name,quantity\nA,Alpha,1\n");

        $this->buildService()->import($path, self::CONFIG, true);

        $this->assertFileDoesNotExist($path);
    }

    /**
     * Audit S3: a deletion which fails is reported, so that a file which is still there is not imported twice.
     */
    public function testFailedDeletionIsReported(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('A read-only directory does not stop root.');
        }

        $dir = $this->tempDir();
        $path = $this->csvIn($dir, "code,name,quantity\nA,Alpha,1\n");
        chmod($dir, 0555);

        try {
            $this->buildService()->import($path, self::CONFIG, true);
            $this->fail('An ImportException was expected.');
        } catch (ImportException $exception) {
            $this->assertStringContainsString('could not be deleted', $exception->getMessage());
        }

        $this->assertFileExists($path);
    }

    /**
     * Audit S4: a file which is too big is refused before anything is read.
     */
    public function testFileBiggerThanMaxFileSizeIsRefused(): void
    {
        $this->em->expects($this->never())->method('beginTransaction');

        $service = $this->buildService(['max_file_size' => 10]);

        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('bigger than the allowed');

        $service->import($this->csv("code,name,quantity\nA,Alpha,1\n"), self::CONFIG);
    }

    /**
     * Audit S4: a file which has too many rows is refused, and the import is rolled back.
     */
    public function testFileWithMoreRowsThanMaxRowsIsRefusedAndRolledBack(): void
    {
        $this->em->expects($this->never())->method('commit');
        $this->em->expects($this->once())->method('rollback');

        $service = $this->buildService(['max_rows' => 2]);

        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('more than the allowed 2 rows');

        $service->import($this->csv("code,name,quantity\nA,a,1\nB,b,2\nC,c,3\n"), self::CONFIG);
    }

    public function testFileWithExactlyMaxRowsIsImported(): void
    {
        $service = $this->buildService(['max_rows' => 2]);

        $this->assertSame(2, $service->import($this->csv("code,name,quantity\nA,a,1\nB,b,2\n"), self::CONFIG));
    }

    public function testMaxRowsOfTheConfigOverridesTheGlobalOne(): void
    {
        $content = "code,name,quantity\nA,a,1\nB,b,2\nC,c,3\n";

        $this->assertSame(
            3,
            $this->buildService(['max_rows' => 0], parameters: ['lle_import.max_rows' => 1])
                ->import($this->csv($content), self::CONFIG)
        );

        $this->expectException(ImportException::class);

        $this->buildService(parameters: ['lle_import.max_rows' => 1])->import($this->csv($content), self::CONFIG);
    }

    /**
     * Audit S4: with clear_after_flush, the entity manager is emptied after each batch of 1000.
     */
    public function testEntityManagerIsClearedAfterEachBatchWhenAsked(): void
    {
        $this->em->expects($this->exactly(2))->method('clear');

        $this->buildService(['clear_after_flush' => true])->import($this->csv($this->rows(2500)), self::CONFIG);
    }

    public function testEntityManagerIsNotClearedByDefault(): void
    {
        $this->em->expects($this->never())->method('clear');

        $this->buildService()->import($this->csv($this->rows(2500)), self::CONFIG);
    }

    /**
     * Audit Q3: "0" is falsy, so it was never written.
     */
    public function testZeroIsImported(): void
    {
        $service = $this->buildService();
        $service->import($this->csv("code,name,quantity\nA,Alpha,0\n"), self::CONFIG);

        $this->assertCount(1, $this->persisted);
        $item = $this->persisted[0];
        $this->assertInstanceOf(Item::class, $item);
        $this->assertSame('0', $item->quantity);
    }

    /**
     * Audit Q4: a mapped column that is not in the file must be refused, not silently ignored.
     */
    public function testMissingColumnIsRefused(): void
    {
        $service = $this->buildService();

        $this->expectException(ImportException::class);

        $service->import($this->csv("code,name\nA,Alpha\n"), self::CONFIG);
    }

    public function testMissingColumnIsNamedInTheMessage(): void
    {
        $service = $this->buildService();

        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('The file has no column "quantity"');

        $service->import($this->csv("code,name\nA,Alpha\n"), self::CONFIG);
    }

    /**
     * Audit Q4: the columns of the sub mappings are required too, from the first row.
     */
    public function testMissingColumnOfASubMappingIsRefused(): void
    {
        $service = $this->buildService(
            [
                'entity' => Invoice::class,
                'mappings' => ['number' => 'number'],
                'sub_mappings' => ['line' => 'line'],
            ],
            extraConfigs: ['line' => ['entity' => InvoiceLine::class, 'mappings' => ['label' => 'label']]],
        );

        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('The file has no column "label"');

        $service->import($this->csv("number\nF1\n"), self::CONFIG);
    }

    public function testListOfColumnsMappedToOnePropertyIsChecked(): void
    {
        $service = $this->buildService(['mappings' => ['name' => ['first', 'last']]]);

        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('The file has no column "last"');

        $service->import($this->csv("first\nA\n"), self::CONFIG);
    }

    /**
     * Audit S6: a row with an empty unique key must not be matched with (and overwrite) another record.
     */
    public function testRowWithEmptyUniqueKeyIsSkipped(): void
    {
        $this->repository->expects($this->never())->method('findOneBy');

        $service = $this->buildService(['unique_key' => 'code']);
        $service->import($this->csv("code,name,quantity\n,Alpha,1\n"), self::CONFIG);

        $this->assertSame([], $this->persisted);
    }

    /**
     * Audit S6: two rows with the same key in one file must update one entity, not create two.
     */
    public function testSameUniqueKeyTwiceInOneFileCreatesOneEntity(): void
    {
        // The second row finds the entity of the first one without asking the repository, which cannot see it yet.
        $this->repository->expects($this->once())->method('findOneBy');

        $service = $this->buildService(['unique_key' => 'code']);
        $service->import($this->csv("code,name,quantity\nA,Alpha,1\nA,Alpha bis,2\n"), self::CONFIG);

        $this->assertCount(1, array_unique(array_map('spl_object_id', $this->persisted)));
        $item = $this->persisted[0];
        $this->assertInstanceOf(Item::class, $item);
        $this->assertSame('Alpha bis', $item->name);
    }

    /**
     * Audit S6: once flushed, the entities are found in the repository, not kept in memory.
     */
    public function testUniqueKeyOfAnAlreadyFlushedBatchIsLookedUpInTheRepository(): void
    {
        $this->repository->expects($this->exactly(1001))->method('findOneBy');

        $service = $this->buildService(['unique_key' => 'code']);

        $this->assertSame(
            1001,
            $service->import($this->csv($this->rows(1000) . "C1,Again,9\n"), self::CONFIG)
        );
    }

    public function testUniqueKeyWhichIsNotAMappingIsRefused(): void
    {
        $service = $this->buildService(['unique_key' => 'reference']);

        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('"unique_key" must be one of the "mappings"');

        $service->import($this->csv("code,name,quantity\nA,Alpha,1\n"), self::CONFIG);
    }

    /**
     * Audit S7: the constraints of the entity are checked, and a violation stops and rolls back the import.
     */
    public function testInvalidEntityStopsAndRollsBackTheImport(): void
    {
        $validator = $this->createMock(ValidatorInterface::class);
        $validator->method('validate')->willReturn(new ConstraintViolationList([
            new ConstraintViolation('This value is too long.', null, [], null, 'name', 'x'),
        ]));

        $this->em->expects($this->never())->method('commit');
        $this->em->expects($this->once())->method('rollback');

        $service = $this->buildService(validator: $validator);

        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('Row 1, config "item": name: This value is too long.');

        $service->import($this->csv("code,name,quantity\nA,a,1\nB,b,2\n"), self::CONFIG);
    }

    public function testValidationCanBeDisabledForAConfig(): void
    {
        $validator = $this->createMock(ValidatorInterface::class);
        $validator->expects($this->never())->method('validate');

        $service = $this->buildService(['validate' => false], validator: $validator);

        $this->assertSame(1, $service->import($this->csv("code,name,quantity\nA,a,1\n"), self::CONFIG));
    }

    public function testValidEntitiesAreImported(): void
    {
        $validator = $this->createMock(ValidatorInterface::class);
        $validator->expects($this->exactly(2))->method('validate')->willReturn(new ConstraintViolationList());

        $service = $this->buildService(validator: $validator);

        $this->assertSame(2, $service->import($this->csv("code,name,quantity\nA,a,1\nB,b,2\n"), self::CONFIG));
    }

    /**
     * Audit S7: the rows which are read but not imported are reported, with their number and the reason.
     */
    public function testSkippedRowsAreReported(): void
    {
        $service = $this->buildService(['unique_key' => 'code']);
        $service->import($this->csv("code,name,quantity\nA,a,1\n,b,2\nC,c,3\n,d,4\n"), self::CONFIG);

        $this->assertSame([
            ['row' => 2, 'config' => 'item', 'reason' => 'the unique key "code" is empty'],
            ['row' => 4, 'config' => 'item', 'reason' => 'the unique key "code" is empty'],
        ], $service->getSkippedRows());
    }

    public function testRowsWithoutRecordToUpdateAreReportedWithOnlyUpdate(): void
    {
        $service = $this->buildService(['unique_key' => 'code', 'only_update' => true]);
        $service->import($this->csv("code,name,quantity\nA,a,1\n"), self::CONFIG);

        $this->assertSame(
            [['row' => 1, 'config' => 'item', 'reason' => 'no existing record to update (only_update)']],
            $service->getSkippedRows()
        );
    }

    /**
     * Audit S7: an import leaves a trace, without the content of the file.
     */
    public function testImportIsLogged(): void
    {
        $messages = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('info')->willReturnCallback(function (string $message, array $context) use (&$messages): void {
            $messages[$message] = $context;
        });

        $this->buildService(logger: $logger)->import($this->csv("code,name,quantity\nA,secret,1\n"), self::CONFIG);

        $this->assertArrayHasKey('Import started.', $messages);
        $this->assertSame(1, $messages['Import finished.']['imported']);
        $this->assertStringNotContainsString('secret', (string)json_encode($messages));
    }

    public function testFailedImportIsLoggedAsAnError(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with(
            $this->stringContains('Import failed and was rolled back'),
            $this->callback(fn (array $context): bool => $context['config'] === self::CONFIG)
        );

        $service = $this->buildService(['max_rows' => 1], logger: $logger);

        $this->expectException(ImportException::class);

        $service->import($this->csv("code,name,quantity\nA,a,1\nB,b,2\n"), self::CONFIG);
    }

    /**
     * Audit S5: the counter belongs to one import, not to the service instance.
     */
    public function testReturnedCountIsNotCumulativeBetweenImports(): void
    {
        $service = $this->buildService();
        $content = "code,name,quantity\nA,Alpha,1\nB,Beta,2\n";

        $this->assertSame(2, $service->import($this->csv($content), self::CONFIG));
        $this->assertSame(2, $service->import($this->csv($content), self::CONFIG));
    }

    /**
     * Audit S5: a reader which cannot be resolved is refused before the helper is told that an import starts.
     */
    public function testHelperIsNotStartedWhenTheReaderCannotBeResolved(): void
    {
        $calls = ['before' => 0, 'after' => 0];
        $helper = $this->buildHelper($calls);

        $service = $this->buildService(['reader' => 'unknown/type', 'import_helper_service' => $helper::class], $helper);

        try {
            $service->import($this->csv("code,name,quantity\nA,Alpha,1\n"), self::CONFIG);
            $this->fail('A ReaderException was expected.');
        } catch (ReaderException) {
        }

        $this->assertSame(0, $calls['before']);
        $this->assertSame(0, $calls['after']);
    }

    /**
     * The entities of the batch which failed must not be written by a later flush (a helper's afterImport(), or the
     * code which called the import).
     */
    public function testEntitiesOfAFailedImportAreForgottenByTheEntityManager(): void
    {
        $this->em->expects($this->once())->method('rollback');
        $this->em->expects($this->once())->method('clear');

        $service = $this->buildService(['max_rows' => 1]);

        $this->expectException(ImportException::class);

        $service->import($this->csv("code,name,quantity\nA,a,1\nB,b,2\n"), self::CONFIG);
    }

    /**
     * After a failed commit there is no transaction to roll back: that error must not replace the real one.
     */
    public function testFailedRollbackDoesNotHideTheErrorOfTheImport(): void
    {
        $this->em->method('commit')->willThrowException(new \RuntimeException('deferred constraint'));
        $this->em->method('rollback')->willThrowException(new \LogicException('There is no active transaction.'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error');
        $logger->expects($this->once())->method('warning')->with($this->stringContains('rollback failed'));
        $service = $this->buildService(logger: $logger);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('deferred constraint');

        $service->import($this->csv("code,name,quantity\nA,a,1\n"), self::CONFIG);
    }

    public function testFailureOfAfterImportDoesNotHideTheErrorOfTheImport(): void
    {
        $helper = new class () implements ImportHelperInterface {
            public function completeData(object &$entity, array $data, array $additionnalData = []): void
            {
            }

            public function beforeImport(array $additionnalData = []): void
            {
            }

            public function afterImport(array $additionnalData = []): void
            {
                throw new \LogicException('EntityManager is closed.');
            }
        };
        $service = $this->buildService(['max_rows' => 1, 'import_helper_service' => $helper::class], $helper);

        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('more than the allowed 1 rows');

        $service->import($this->csv("code,name,quantity\nA,a,1\nB,b,2\n"), self::CONFIG);
    }

    public function testFailureOfAfterImportIsReportedWhenTheImportSucceeded(): void
    {
        $helper = new class () implements ImportHelperInterface {
            public function completeData(object &$entity, array $data, array $additionnalData = []): void
            {
            }

            public function beforeImport(array $additionnalData = []): void
            {
            }

            public function afterImport(array $additionnalData = []): void
            {
                throw new \LogicException('after failed');
            }
        };
        $service = $this->buildService(['import_helper_service' => $helper::class], $helper);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('after failed');

        $service->import($this->csv("code,name,quantity\nA,a,1\n"), self::CONFIG);
    }

    /**
     * Audit S6: two configs which write the same entity share the entities of the batch (buyer and seller are both
     * people): the same person twice in a row is one record.
     */
    public function testConfigsOfTheSameEntityShareTheirPendingEntities(): void
    {
        $service = $this->buildService(
            [
                'entity' => Invoice::class,
                'mappings' => ['number' => 'number'],
                'sub_mappings' => ['line' => 'buyer', 'secondLine' => 'seller'],
            ],
            extraConfigs: [
                'buyer' => ['entity' => InvoiceLine::class, 'unique_key' => 'label', 'mappings' => ['label' => 'buyer']],
                'seller' => ['entity' => InvoiceLine::class, 'unique_key' => 'label', 'mappings' => ['label' => 'seller']],
            ],
        );

        $service->import($this->csv("number,buyer,seller\n1,Bob,Bob\n"), self::CONFIG);

        $lines = array_filter($this->persisted, static fn (object $entity): bool => $entity instanceof InvoiceLine);
        $this->assertCount(1, array_unique(array_map('spl_object_id', $lines)));
    }

    /**
     * Audit S5: afterImport() must run whenever beforeImport() ran, here when the import fails mid-way.
     */
    public function testAfterImportIsCalledWhenTheImportFails(): void
    {
        $calls = ['before' => 0, 'after' => 0];
        $helper = $this->buildHelper($calls, new \RuntimeException('boom'));

        $service = $this->buildService(['import_helper_service' => $helper::class], $helper);

        try {
            $service->import($this->csv("code,name,quantity\nA,Alpha,1\n"), self::CONFIG);
            $this->fail('A RuntimeException was expected.');
        } catch (\RuntimeException) {
        }

        $this->assertSame(1, $calls['before']);
        $this->assertSame(1, $calls['after']);
    }

    /**
     * @param array<string, mixed> $configOverrides
     * @param array<string, array<string, mixed>> $extraConfigs
     * @param array<string, mixed> $parameters
     */
    private function buildService(
        array $configOverrides = [],
        ?ImportHelperInterface $helper = null,
        array $extraConfigs = [],
        ?string $allowedDir = null,
        array $parameters = [],
        ?ValidatorInterface $validator = null,
        ?LoggerInterface $logger = null,
    ): ImportService {
        $config = array_merge([
            'entity' => Item::class,
            // Forced so that the tests do not depend on what libmagic reports for a CSV file.
            'reader' => Reader::CSV,
            'mappings' => ['code' => 'code', 'name' => 'name', 'quantity' => 'quantity'],
        ], $configOverrides);

        return new ImportService(
            new ParameterBag(
                ['lle_import.configs' => [self::CONFIG => $config] + $extraConfigs]
                + ($allowedDir !== null ? ['lle_import.allowed_dir' => $allowedDir] : [])
                + $parameters,
            ),
            $this->em,
            new Reader([new CsvReader(), new ExcelReader()]),
            new Helper($helper ? [$helper] : []),
            PropertyAccess::createPropertyAccessor(),
            $validator,
            $logger,
        );
    }

    /**
     * @param array{before: int, after: int} $calls
     */
    private function buildHelper(array &$calls, ?\Throwable $completeDataFailure = null): ImportHelperInterface
    {
        $helper = $this->createMock(ImportHelperInterface::class);
        $helper->method('beforeImport')->willReturnCallback(function () use (&$calls): void {
            $calls['before']++;
        });
        $helper->method('afterImport')->willReturnCallback(function () use (&$calls): void {
            $calls['after']++;
        });
        if ($completeDataFailure) {
            $helper->method('completeData')->willThrowException($completeDataFailure);
        }

        return $helper;
    }

    private function rows(int $count): string
    {
        $lines = ['code,name,quantity'];
        for ($i = 1; $i <= $count; $i++) {
            $lines[] = "C$i,Name $i,1";
        }

        return implode("\n", $lines) . "\n";
    }

    private function tempDir(): string
    {
        $path = (string)tempnam(sys_get_temp_dir(), 'lle_import_dir_');
        unlink($path);
        mkdir($path);
        $this->dirs[] = $path;

        return realpath($path) ?: $path;
    }

    private function csvIn(string $dir, string $content): string
    {
        $path = $dir . '/import.csv';
        file_put_contents($path, $content);

        return $path;
    }

    private function csv(string $content): string
    {
        $path = (string)tempnam(sys_get_temp_dir(), 'lle_import_');
        file_put_contents($path, $content);
        $this->files[] = $path;

        return $path;
    }
}
