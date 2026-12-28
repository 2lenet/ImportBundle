<?php

declare(strict_types=1);

namespace Lle\ImportBundle\Tests\Fixtures;

class Invoice
{
    public ?string $number = null;

    public ?InvoiceLine $line = null;

    public ?InvoiceLine $secondLine = null;
}
