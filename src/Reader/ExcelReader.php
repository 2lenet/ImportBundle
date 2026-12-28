<?php

namespace Lle\ImportBundle\Reader;

use Lle\ImportBundle\Contracts\ReaderInterface;
use Lle\ImportBundle\Exception\ReaderException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Exception as SpreadsheetReaderException;
use PhpOffice\PhpSpreadsheet\Reader\IReader;

class ExcelReader implements ReaderInterface
{
    public function getSupportedMimeTypes(): array
    {
        return [Reader::XLS, Reader::XLSX];
    }

    public function read(string $path, array $options = []): \Generator
    {
        try {
            // Only the formats announced by getSupportedMimeTypes(): without this list, PhpSpreadsheet guesses
            // the format from the content (html, xml, gnumeric, ods...), whatever the reader was chosen.
            $spreadsheet = IOFactory::load(
                $path,
                IReader::READ_DATA_ONLY,
                [IOFactory::READER_XLSX, IOFactory::READER_XLS],
            );
        } catch (SpreadsheetReaderException $exception) {
            throw new ReaderException('Import action: the file is not a readable xls or xlsx file', 0, $exception);
        }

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
    }
}
