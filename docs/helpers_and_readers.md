# Import helpers and readers

## Import helper

An import helper completes the entities and runs code around an import. Create a service which implements
`ImportHelperInterface` (it is tagged `import.helper` by autoconfiguration):

```php
<?php

namespace App\Import;

use Lle\ImportBundle\Contracts\ImportHelperInterface;

class ProductHelper implements ImportHelperInterface
{
    public function beforeImport(array $additionnalData = []): void
    {
        // Called once the file, the config and the reader are known to be usable.
    }

    public function completeData(object &$entity, array $data, array $additionnalData = []): void
    {
        // Called for each entity, after its mappings are set: $data is the row of the file.
    }

    public function afterImport(array $additionnalData = []): void
    {
        // Always called after beforeImport(), even if the import failed.
    }
}
```

Then give its class to the config:

```yaml
lle_import:
    configs:
        my_config:
            import_helper_service: App\Import\ProductHelper
```

`$additionnalData` is the array given to `ImportService::import()`.

## Reader

A reader turns a file into rows (`['column name' => value, ...]`). `CsvReader` and `ExcelReader` are provided. For
another format, create a service which implements `ReaderInterface` (it is tagged `import.reader` by
autoconfiguration):

```php
public function getSupportedMimeTypes(): array
{
    return ['application/json'];
}

public function read(string $path, array $options = []): iterable
{
    // yield one array per row
}
```

The reader is chosen from the mime type of the file, or by the `reader` option of the config (a mime type). When two
readers support the same mime type, the first one wins: give the tag a `priority` to choose. `$options` holds the
`options` of the config, and `max_rows` when a limit is set: stop reading early, or ignore it (the import refuses the
rows beyond it).
