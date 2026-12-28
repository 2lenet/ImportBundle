# ImportBundle

Imports a `.csv`, `.xls` or `.xlsx` file into Doctrine entities, from the command line or from your own code.

Upgrading from 2.0: see [UPGRADE-2.1.md](UPGRADE-2.1.md).

## Usage

```
bin/console lle:import:import /path/to/file.csv my_config [--delete-after-import]
```

```php
$count = $importService->import($path, 'my_config', deleteAfterImport: false, additionnalData: []);
$skipped = $importService->getSkippedRows(); // [['row' => 4, 'config' => 'my_config', 'reason' => '...'], ...]
```

## Configuration

```yaml
lle_import:
    allowed_dir: '%kernel.project_dir%/var/import'  # optional, see "Security"
    max_file_size: 52428800                         # bytes, default 50 MiB, 0 = no limit
    max_rows: 100000                                # data rows, default 100 000, 0 = no limit
    configs:
        my_config:
            entity: App\Entity\Product
            unique_key: reference            # optional, must be one of the mappings: update instead of create
            mappings:                        # entity property: column of the file (or list of columns, concatenated)
                reference: 'Reference'
                name: ['First name', 'Last name']
            sub_mappings:                    # entity property: name of another config, for a related entity
                category: category_config
            only_update: false               # never create, only update the records found with unique_key
            clear_entity: false              # empties the table (and those of the sub mappings) before the import
            clear_after_flush: false         # detaches all the entities of the entity manager after each batch of 1000
            validate: true                   # checks the constraints of the entities (needs symfony/validator)
            # max_file_size: 104857600      # overrides the global one (an integer: leave the line out to keep the global)
            # max_rows: 500000               # overrides the global one
            import_helper_service: App\Import\ProductHelper  # class of a service implementing ImportHelperInterface
            # reader: 'text/csv'            # mime type of a reader, to force it instead of guessing from the content
            options:
                separator: ';'                                # csv: one character (default ',')
                encoding: 'convert.iconv.ISO-8859-1/UTF-8'    # csv: name of a PHP stream filter
                excel_sheet_name: 'Products'                  # xls, xlsx: sheet to read (default: the first one)
                excel_date_columns: ['Delivery date']         # xls, xlsx: columns whose number of days is a date
```

The first row of the file is the header: the names of its columns are what `mappings` refers to. Columns without a name
are ignored, two columns with the same name are refused. Rows made only of empty cells are ignored. A mapped column which
is not in the file, an invalid row (see `validate`), a file which is too big or has too many rows stop the import.

### What an import does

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

## Security

The bundle has no route and no access control: **who may start an import is up to your application.**

- **Never give `import()` a path built from user input.** Move an uploaded file to a directory of yours first. Set
  `allowed_dir`: the real path of the file (symbolic links resolved) must then be inside it. Stream wrappers
  (`phar://`, `file://`...) and directories are always refused.
- `--delete-after-import` deletes the file once it is imported, and fails if it cannot.
- `max_file_size` and `max_rows` bound the time an import can take, and the memory of a csv import. An xlsx file is a
  compressed archive: `max_file_size` is the size **compressed**, and the sheet is parsed whole before `max_rows` keeps
  the first rows, so a small xlsx can still use a lot of memory (about 500 MB for 100 000 rows in a 1.3 MB file).
  For files sent by users you do not trust, prefer csv, or keep `max_file_size` low.
- The imported values are stored as they are. A cell which starts with `=`, `+`, `-` or `@` can become a formula
  when your application exports the data to CSV or Excel: neutralise it at the export.
- `validate` runs the constraints of the entities (`#[Assert\...]`), which an import does not go through otherwise.
  Setters are called with the raw string of the file: a setter which expects a hashed or prepared value must not be a
  mapping target (use a helper).
- `clear_entity` deletes with a DQL `DELETE`: no lifecycle event, no cascade, no soft delete. Do not combine two
  imports of the same config at the same time.
- Imports are logged (config, file name, counts, duration, failure) through `psr/log`, without the content of the file.
