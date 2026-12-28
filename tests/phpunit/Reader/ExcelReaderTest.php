<?php

declare(strict_types=1);

namespace Lle\ImportBundle\Tests\Reader;

use Lle\ImportBundle\Exception\ReaderException;
use Lle\ImportBundle\Reader\ExcelReader;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\TestCase;

class ExcelReaderTest extends TestCase
{
    /** @var string[] */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (file_exists($file)) {
                unlink($file);
            }
        }
    }

    public function testReadsRowsIndexedByHeader(): void
    {
        $path = $this->xlsx([['code', 'name'], ['A', 'Alpha'], ['B', 'Beta']]);

        $rows = iterator_to_array((new ExcelReader())->read($path), false);

        $this->assertSame([
            ['code' => 'A', 'name' => 'Alpha'],
            ['code' => 'B', 'name' => 'Beta'],
        ], $rows);
    }

    /**
     * Audit S4: with max_rows, only one row more than that is loaded, whatever the size of the sheet.
     */
    public function testRowsBeyondMaxRowsPlusOneAreNotLoaded(): void
    {
        $rows = [['code']];
        for ($i = 1; $i <= 50; $i++) {
            $rows[] = ["C$i"];
        }
        $path = $this->xlsx($rows);

        $read = iterator_to_array((new ExcelReader())->read($path, ['max_rows' => 3]), false);

        $this->assertSame([['code' => 'C1'], ['code' => 'C2'], ['code' => 'C3'], ['code' => 'C4']], $read);
    }

    /**
     * Audit S2/L1: a formula cell gives its result, never the formula text.
     */
    public function testFormulaCellGivesItsResultAndNotTheFormula(): void
    {
        $path = $this->xlsx([['code', 'total'], ['A', '=1+1']]);

        $rows = iterator_to_array((new ExcelReader())->read($path), false);

        $this->assertEquals([['code' => 'A', 'total' => 2]], $rows);
    }

    /**
     * Audit S2: PhpSpreadsheet must not guess another format (html, xml, gnumeric...) from the content.
     */
    public function testContentWhichIsNotXlsNorXlsxIsRefused(): void
    {
        $path = $this->file('<html><body><table><tr><td>code</td></tr><tr><td>A</td></tr></table></body></html>');

        $this->expectException(ReaderException::class);

        iterator_to_array((new ExcelReader())->read($path), false);
    }

    public function testCsvContentIsRefused(): void
    {
        $path = $this->file("code,name\nA,Alpha\n");

        $this->expectException(ReaderException::class);

        iterator_to_array((new ExcelReader())->read($path), false);
    }

    public function testDuplicateColumnNameIsRefused(): void
    {
        $path = $this->xlsx([['code', 'name', 'code'], ['A', 'Alpha', 'B']]);

        $this->expectException(ReaderException::class);
        $this->expectExceptionMessage('"code" is in the header more than once');

        iterator_to_array((new ExcelReader())->read($path), false);
    }

    public function testColumnsWithoutNameAreLeftOut(): void
    {
        $path = $this->xlsx([['code', null, 'name'], ['A', 'x', 'Alpha']]);

        $rows = iterator_to_array((new ExcelReader())->read($path), false);

        $this->assertSame([['code' => 'A', 'name' => 'Alpha']], $rows);
    }

    /**
     * Audit Q2: a date is a number of days in the file, which is read as data only.
     */
    public function testDateColumnsAreConverted(): void
    {
        $path = $this->xlsx([['code', 'day', 'moment'], ['A', 45123, 45123.5]]);

        $rows = iterator_to_array(
            (new ExcelReader())->read($path, ['excel_date_columns' => ['day', 'moment']]),
            false
        );

        $this->assertSame([['code' => 'A', 'day' => '2023-07-16', 'moment' => '2023-07-16 12:00:00']], $rows);
    }

    public function testNumbersAreLeftAloneWithoutDateColumns(): void
    {
        $path = $this->xlsx([['code', 'day'], ['A', 45123]]);

        $rows = iterator_to_array((new ExcelReader())->read($path), false);

        $this->assertEquals([['code' => 'A', 'day' => 45123]], $rows);
    }

    /**
     * @param array<int, array<int, mixed>> $rows
     */
    private function xlsx(array $rows): string
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getActiveSheet()->fromArray($rows);

        $path = (string)tempnam(sys_get_temp_dir(), 'lle_import_');
        $this->files[] = $path;
        (new Xlsx($spreadsheet))->save($path);

        return $path;
    }

    private function file(string $content): string
    {
        $path = (string)tempnam(sys_get_temp_dir(), 'lle_import_');
        file_put_contents($path, $content);
        $this->files[] = $path;

        return $path;
    }
}
