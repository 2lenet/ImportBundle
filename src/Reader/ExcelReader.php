<?php

declare(strict_types=1);

namespace Lle\ImportBundle\Reader;

use Lle\ImportBundle\Exception\ReaderException;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Exception as SpreadsheetReaderException;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Shared\Date;

class ExcelReader extends AbstractReader
{
    public function getSupportedMimeTypes(): array
    {
        return [Reader::XLS, Reader::XLSX];
    }

    public function read(string $path, array $options = []): \Generator
    {
        // With "max_rows", only the rows up to the header, the data rows and one more (so that the import can
        // tell that the file is too long) are kept as cells. The sheet is still parsed whole by PhpSpreadsheet: this
        // bounds the cells in memory, not the memory used to read the file.
        $maxRows = isset($options['max_rows']) ? (int)$options['max_rows'] : 0;

        try {
            // Only the formats announced by getSupportedMimeTypes(): without this list, PhpSpreadsheet guesses
            // the format from the content (html, xml, gnumeric, ods...), whatever the reader was chosen.
            $reader = IOFactory::createReader(
                IOFactory::identify($path, [IOFactory::READER_XLSX, IOFactory::READER_XLS])
            );
            $reader->setReadDataOnly(true);
            if ($maxRows > 0) {
                $reader->setReadFilter($this->createRowFilter($maxRows + 2));
            }

            $spreadsheet = $reader->load($path);
        } catch (SpreadsheetReaderException $exception) {
            throw new ReaderException('Import action: the file is not a readable xls or xlsx file', 0, $exception);
        }

        try {
            if (array_key_exists('excel_sheet_name', $options)) {
                $sheet = $spreadsheet->getSheetByName($options['excel_sheet_name']);
                if (!$sheet) {
                    throw new ReaderException(
                        'Import action: sheet name ' . $options['excel_sheet_name'] . ' not found'
                    );
                }
            } else {
                $sheet = $spreadsheet->getSheet($spreadsheet->getFirstSheetIndex());
            }

            $header = [];
            foreach ($sheet->getRowIterator() as $row) {
                foreach ($row->getCellIterator() as $cell) {
                    $header[] = $this->getCellValue($cell);
                }

                break;
            }

            $columns = $this->getColumns($header);
            $nbHeaders = count($header);
            $dateColumns = array_intersect((array)($options['excel_date_columns'] ?? []), $columns);
            $highestRow = $sheet->getHighestDataRow();

            foreach ($sheet->getRowIterator(2) as $key => $row) {
                if ($key > $highestRow) {
                    break;
                }

                $cells = [];
                foreach ($row->getCellIterator() as $cell) {
                    $cells[] = $this->getCellValue($cell);

                    if (count($cells) === $nbHeaders) {
                        break;
                    }
                }

                $data = $this->combine($columns, $cells);
                foreach ($dateColumns as $name) {
                    $data[$name] = $this->formatDate($data[$name]);
                }

                yield $data;
            }
        } finally {
            // The worksheets and their cells reference each other: without this, the memory is not freed.
            $spreadsheet->disconnectWorksheets();
        }
    }

    /**
     * The value of a formula cell is the result that the file stores, never the formula: getValue() would give
     * "=1+1", and getCalculatedValue() would run the formulas of the file. A file without stored result gives null.
     */
    private function getCellValue(Cell $cell): mixed
    {
        if ($cell->getDataType() === DataType::TYPE_FORMULA) {
            return $cell->getOldCalculatedValue();
        }

        return $cell->getValue();
    }

    /**
     * A date of a spreadsheet is a number of days since 1900, and the file is read as data only: the format of the
     * cell, which says that it is a date, is not known. The columns of "excel_date_columns" are converted.
     */
    private function formatDate(mixed $value): mixed
    {
        if (!is_numeric($value)) {
            return $value;
        }

        $date = Date::excelToDateTimeObject((float)$value);

        return $date->format((float)$value === floor((float)$value) ? 'Y-m-d' : 'Y-m-d H:i:s');
    }

    private function createRowFilter(int $lastRow): IReadFilter
    {
        return new class ($lastRow) implements IReadFilter {
            public function __construct(private readonly int $lastRow)
            {
            }

            /**
             * @param string $columnAddress
             * @param int $row
             * @param string $worksheetName
             */
            public function readCell($columnAddress, $row, $worksheetName = ''): bool
            {
                return $row <= $this->lastRow;
            }
        };
    }
}
