<?php

declare(strict_types=1);

namespace Lle\ImportBundle\Tests\Reader;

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

    /**
     * @return array<int, array<string, string|null>>
     */
    private function readAll(string $content): array
    {
        $path = (string)tempnam(sys_get_temp_dir(), 'lle_import_');
        file_put_contents($path, $content);
        $this->files[] = $path;

        /** @var array<int, array<string, string|null>> $rows */
        $rows = iterator_to_array((new CsvReader())->read($path), false);

        return $rows;
    }
}
