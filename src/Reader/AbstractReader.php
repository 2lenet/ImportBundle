<?php

declare(strict_types=1);

namespace Lle\ImportBundle\Reader;

use Lle\ImportBundle\Contracts\ReaderInterface;
use Lle\ImportBundle\Exception\ReaderException;

abstract class AbstractReader implements ReaderInterface
{
    /**
     * Names of the columns of the header, by position. A column without a name cannot be mapped: it is left out
     * (a trailing separator is common). Two columns with the same name cannot be told apart: it is an error,
     * instead of the second one silently replacing the first.
     *
     * @param array<int, mixed> $header
     * @return array<int, string>
     * @throws ReaderException
     */
    protected function getColumns(array $header): array
    {
        $columns = [];
        foreach ($header as $position => $name) {
            $name = trim((string)$name);
            if ($name === '') {
                continue;
            }

            if (in_array($name, $columns, true)) {
                throw new ReaderException('Import action: the column "' . $name . '" is in the header more than once');
            }

            $columns[$position] = $name;
        }

        if (!$columns) {
            throw new ReaderException('Import action: the header of the file is empty');
        }

        return $columns;
    }

    /**
     * @param array<int, string> $columns
     * @param array<int, mixed> $cells
     * @return array<string, mixed>
     */
    protected function combine(array $columns, array $cells): array
    {
        $row = [];
        foreach ($columns as $position => $name) {
            $row[$name] = $cells[$position] ?? '';
        }

        return $row;
    }
}
