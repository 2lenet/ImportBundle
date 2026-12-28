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
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\PropertyAccess\PropertyAccess;

class ImportServiceTest extends TestCase
{
    private const CONFIG = 'item';

    /** @var string[] */
    private array $files = [];

    private EntityManagerInterface&MockObject $em;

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
            if (file_exists($file)) {
                unlink($file);
            }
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
        $service = $this->buildService(['unique_key' => 'code']);
        $service->import($this->csv("code,name,quantity\nA,Alpha,1\nA,Alpha bis,2\n"), self::CONFIG);

        $this->assertCount(1, array_unique(array_map('spl_object_id', $this->persisted)));
        $item = $this->persisted[0];
        $this->assertInstanceOf(Item::class, $item);
        $this->assertSame('Alpha bis', $item->name);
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
     */
    private function buildService(
        array $configOverrides = [],
        ?ImportHelperInterface $helper = null,
        array $extraConfigs = [],
    ): ImportService {
        $config = array_merge([
            'entity' => Item::class,
            // Forced so that the tests do not depend on what libmagic reports for a CSV file.
            'reader' => Reader::CSV,
            'mappings' => ['code' => 'code', 'name' => 'name', 'quantity' => 'quantity'],
        ], $configOverrides);

        return new ImportService(
            new ParameterBag(['lle_import.configs' => [self::CONFIG => $config] + $extraConfigs]),
            new Container(),
            $this->em,
            new Reader([new CsvReader(), new ExcelReader()]),
            new Helper($helper ? [$helper] : []),
            PropertyAccess::createPropertyAccessor(),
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

    private function csv(string $content): string
    {
        $path = (string)tempnam(sys_get_temp_dir(), 'lle_import_');
        file_put_contents($path, $content);
        $this->files[] = $path;

        return $path;
    }
}
