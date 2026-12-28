<?php

declare(strict_types=1);

namespace Lle\ImportBundle\Reader;

use Lle\ImportBundle\Contracts\ReaderInterface;
use Lle\ImportBundle\Exception\ReaderException;

class Reader
{
    public const string CSV = 'text/csv';
    public const string XLS = 'application/vnd.ms-excel';
    public const string XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    public function __construct(
        protected iterable $readers,
    ) {
    }

    /**
     * @throws ReaderException
     */
    public function read(string $path, array $options = []): iterable
    {
        return $this->getReader((string)mime_content_type($path))->read($path, $options);
    }

    /**
     * @throws ReaderException
     */
    public function getReader(string $format): ReaderInterface
    {
        /** @var ReaderInterface $reader */
        foreach ($this->readers as $reader) {
            if (in_array($format, $reader->getSupportedMimeTypes())) {
                return $reader;
            }
        }

        throw new ReaderException('Import reader: format ' . $format . ' is not supported');
    }
}
