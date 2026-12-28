<?php

namespace Lle\ImportBundle\Reader;

use Lle\ImportBundle\Contracts\ReaderInterface;
use Lle\ImportBundle\Exception\ReaderException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Exception as SpreadsheetReaderException;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;

class ExcelReader implements ReaderInterface
{
    public function getSupportedMimeTypes(): array
    {
        return [Reader::XLS, Reader::XLSX];
    }

    public function read(string $path, array $options = []): \Generator
    {
        // With "max_rows", only the rows up to the header, the data rows and one more (so that the import can
        // tell that the file is too long) are loaded: the memory used does not depend on the size of the sheet.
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
                    $header[] = $cell->getValue();
                }

                break;
            }

            $nbHeaders = count($header);
            foreach ($sheet->getRowIterator(2) as $key => $row) {
                if ($key > $sheet->getHighestDataRow()) {
                    break;
                }

                $data = [];
                foreach ($row->getCellIterator() as $cell) {
                    $data[] = $cell->getValue();

                    if (count($data) === $nbHeaders) {
                        break;
                    }
                }

                yield array_combine($header, $data);
            }
        } finally {
            // The worksheets and their cells reference each other: without this, the memory is not freed.
            $spreadsheet->disconnectWorksheets();
        }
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
