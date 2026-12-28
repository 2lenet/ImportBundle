<?php

declare(strict_types=1);

namespace Lle\ImportBundle\Tests\Reader;

use Lle\ImportBundle\Exception\ReaderException;
use Lle\ImportBundle\Reader\CsvReader;
use PHPUnit\Framework\TestCase;

class CsvReaderTest extends TestCase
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
        $rows = $this->readAll("code,name\nA,Alpha\nB,Beta\n");

        $this->assertSame([
            ['code' => 'A', 'name' => 'Alpha'],
            ['code' => 'B', 'name' => 'Beta'],
        ], $rows);
    }

    /**
     * Audit Q1: an Excel "CSV UTF-8" export starts with a BOM, which ends up in the first header name.
     */
    public function testUtf8BomIsNotPartOfTheFirstHeader(): void
    {
        $rows = $this->readAll("\xEF\xBB\xBFcode,name\nA,Alpha\n");

        $this->assertSame([['code' => 'A', 'name' => 'Alpha']], $rows);
    }

    /**
     * Audit Q1: fgetcsv() returns [null] for a blank line, array_combine() then throws a ValueError.
     */
    public function testBlankLineIsSkipped(): void
    {
        $rows = $this->readAll("code,name\nA,Alpha\n\nB,Beta\n");

        $this->assertSame([
            ['code' => 'A', 'name' => 'Alpha'],
            ['code' => 'B', 'name' => 'Beta'],
        ], $rows);
    }

    public function testBomIsSkippedBeforeAQuotedHeader(): void
    {
        $rows = $this->readAll("\xEF\xBB\xBF\"code\",\"name\"\nA,Alpha\n");

        $this->assertSame([['code' => 'A', 'name' => 'Alpha']], $rows);
    }

    public function testSeparatorCanBeChosen(): void
    {
        $rows = $this->readAll("code;name\nA;Alpha, Beta\n", ['separator' => ';']);

        $this->assertSame([['code' => 'A', 'name' => 'Alpha, Beta']], $rows);
    }

    public function testSeparatorMustBeOneCharacter(): void
    {
        $this->expectException(ReaderException::class);

        $this->readAll("code\nA\n", ['separator' => ';;']);
    }

    /**
     * Audit Q1: there is no escape character: a field which ends with a backslash is a normal field.
     */
    public function testFieldEndingWithABackslashIsRead(): void
    {
        $rows = $this->readAll('code,path' . "\n" . 'A,"C:\temp\"' . "\n" . 'B,"D:\"' . "\n");

        $this->assertSame([['code' => 'A', 'path' => 'C:\temp\\'], ['code' => 'B', 'path' => 'D:\\']], $rows);
    }

    public function testColumnsWithoutNameAreLeftOut(): void
    {
        $rows = $this->readAll("code,name,\nA,Alpha,x\n");

        $this->assertSame([['code' => 'A', 'name' => 'Alpha']], $rows);
    }

    /**
     * Audit Q2: two columns with the same name cannot be told apart.
     */
    public function testDuplicateColumnNameIsRefused(): void
    {
        $this->expectException(ReaderException::class);
        $this->expectExceptionMessage('"code" is in the header more than once');

        $this->readAll("code,name,code\nA,Alpha,B\n");
    }

    public function testShortRowIsCompletedWithEmptyValues(): void
    {
        $rows = $this->readAll("code,name,qty\nA,Alpha\n");

        $this->assertSame([['code' => 'A', 'name' => 'Alpha', 'qty' => '']], $rows);
    }

    public function testRowWithEmptyExtraCellsIsAccepted(): void
    {
        $rows = $this->readAll("code,name\nA,Alpha,,\n");

        $this->assertSame([['code' => 'A', 'name' => 'Alpha']], $rows);
    }

    public function testRowWithDataBeyondTheHeaderIsRefused(): void
    {
        $this->expectException(ReaderException::class);
        $this->expectExceptionMessage('more columns than the header');

        $this->readAll("code,name\nA,Alpha,extra\n");
    }

    public function testUnknownEncodingFilterIsRefused(): void
    {
        $this->expectException(ReaderException::class);
        $this->expectExceptionMessage('is not available');

        $this->readAll("code\nA\n", ['encoding' => 'convert.nope']);
    }

    public function testEncodingFilterConvertsTheFile(): void
    {
        $rows = $this->readAll("code,name\nA,\xC9t\xE9\n", ['encoding' => 'convert.iconv.ISO-8859-1/UTF-8']);

        $this->assertSame([['code' => 'A', 'name' => 'Été']], $rows);
    }

    public function testEmptyFileGivesNoRow(): void
    {
        $this->assertSame([], $this->readAll(''));
    }

    /**
     * @param array<string, mixed> $options
     * @return array<int, array<string, string|null>>
     */
    private function readAll(string $content, array $options = []): array
    {
        $path = (string)tempnam(sys_get_temp_dir(), 'lle_import_');
        file_put_contents($path, $content);
        $this->files[] = $path;

        /** @var array<int, array<string, string|null>> $rows */
        $rows = iterator_to_array((new CsvReader())->read($path, $options), false);

        return $rows;
    }
}
