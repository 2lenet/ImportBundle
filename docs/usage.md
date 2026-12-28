# Usage

## From the command line

See [Commands](commands.md).

```bash
bin/console lle:import:import /path/to/file.csv my_config [--delete-after-import]
```

## From your code

```php
// $importService is Lle\ImportBundle\Service\ImportService, injected by autowiring
$count = $importService->import($path, 'my_config', deleteAfterImport: false, additionnalData: []);
$skipped = $importService->getSkippedRows(); // [['row' => 4, 'config' => 'my_config', 'reason' => '...'], ...]
```

## What an import does

- The whole import (the `clear_entity` deletion, the rows, the last flush) is one transaction: if it fails, nothing is
  changed. Flushes are made every 1000 rows inside that transaction.
- `ImportHelperInterface::beforeImport()` is called once the file, the config and the reader are known to be usable,
  and `afterImport()` is always called after it, even if the import fails.
- A row whose `unique_key` is empty is skipped. Rows skipped (and why) are listed by `getSkippedRows()`, shown by the
  command (`-v` for the detail) and logged. An entry whose `config` is a sub mapping means that the row itself was
  imported and only that related entity was skipped.
- When the import fails, the entities of the failed batch are detached from the entity manager (`clear()`), so that no
  later `flush()` writes them. If you hold entities of your own while you call `import()`, reload them afterwards.
- A csv file is accepted when PHP reports it as `text/csv` or `text/plain` (which is what it reports for most csv files,
  with `;` as separator for example).
- The values are strings: the entity properties written by an import must accept a string.
- Excel formulas are read as the last value calculated by the spreadsheet application, never evaluated.
