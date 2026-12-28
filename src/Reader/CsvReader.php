<?php

declare(strict_types=1);

namespace Lle\ImportBundle\Reader;

use Lle\ImportBundle\Exception\ReaderException;

class CsvReader extends AbstractReader
{
    private const BOM = "\xEF\xBB\xBF";

    public function getSupportedMimeTypes(): array
    {
        // libmagic reports most csv files (with ";" or tab as separator for example) as text/plain.
        return [Reader::CSV, 'text/plain'];
    }

    public function read(string $path, array $options = []): \Generator
    {
        $separator = $options['separator'] ?? ',';
        if (!is_string($separator) || strlen($separator) !== 1) {
            throw new ReaderException('Import action: the csv separator must be one character');
        }

        $file = fopen($path, 'r');
        if (!$file) {
            throw new ReaderException('Import action: an error occurred while opening file: ' . $path);
        }

        try {
            // The BOM which Excel writes in a "CSV UTF-8" file is not part of the first header. It is skipped
            // before the first read: fgetcsv() would not see the quote which follows it.
            if (fread($file, 3) !== self::BOM) {
                rewind($file);
            }

            if (array_key_exists('encoding', $options)) {
                // PHP emits a warning when the filter is unknown or cannot be built (unknown charset): it is
                // reported below as a ReaderException, whatever the error handler does with warnings.
                if (!@stream_filter_append($file, (string)$options['encoding'], STREAM_FILTER_READ)) {
                    throw new ReaderException(
                        'Import action: the stream filter "' . $options['encoding'] . '" for the encoding is not available'
                    );
                }
            }

            // The escape character is empty: RFC 4180 has none, and the default "\" breaks the fields which
            // end with a backslash (and is deprecated in PHP 8.4 when it is not given).
            $header = fgetcsv($file, null, $separator, '"', '');
            if ($header === false) {
                return;
            }

            $columns = $this->getColumns($header);
            $nbHeaders = count($header);

            while (($cells = fgetcsv($file, null, $separator, '"', '')) !== false) {
                // A blank line is read as a single null field.
                if ($cells === [null]) {
                    continue;
                }

                if (count($cells) > $nbHeaders && array_filter(array_slice($cells, $nbHeaders), static fn (?string $cell): bool => $cell !== null && $cell !== '')) {
                    throw new ReaderException('Import action: a row has more columns than the header');
                }

                yield $this->combine($columns, $cells);
            }
        } finally {
            fclose($file);
        }
    }
}
