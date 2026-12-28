# Upgrade from 2.0 to 2.1

ImportBundle 2.1 hardens the bundle (security audit, 2le/crudit#720): an import is now one transaction, it is bounded
(file size, rows), it checks the path of the file and the entities it writes, and it fixes `clear_entity`, which lost
data. Most changes need nothing from your application, but some of them can make an import fail where it used to
succeed. Read the [checklist](#checklist) first, then the [behavior changes](#behavior-changes-without-action).

The commands below are run from the root of your project.

## Checklist

### 1. Update PhpSpreadsheet

`phpoffice/phpspreadsheet` is now required as `^1.30.7 || ^5.10`: the versions before are touched by published security
advisories (SSRF, XSS, XML scanner bypass...). The lines 2.x, 3.x and 4.x are no longer accepted.

```bash
composer why phpoffice/phpspreadsheet
composer update phpoffice/phpspreadsheet
composer audit
```

If another package of your project pins an older version or the 2.x to 4.x lines, `composer update` explains the
conflict. `psr/log` is now required too (it is already installed with Symfony).

### 2. Fix your configuration

The configuration is checked when the container is compiled, so a wrong one fails at `cache:clear` instead of at the
import. Check `config/packages/lle_import.yaml`:

- `unique_key` must be one of the keys of `mappings`;
- `entity` must be an existing class;
- `mappings` is required, and each value is a column name or a list of column names;
- each value of `sub_mappings` must be the name of a config defined under `configs`.

```bash
cat config/packages/lle_import.yaml
bin/console cache:clear
```

### 3. Expect the entities to be validated

`validate` is `true` by default: when `symfony/validator` is installed, each imported entity is validated
(`#[Assert\...]`, `UniqueEntity`...) once its helper and sub mappings have completed it. A violation **stops the
import**, which is rolled back, with the row number and the first violations. Before, the constraints were not
checked at all.

Run your imports on a copy of your production data, and fix the data or the constraints. To keep the old behavior for a
config, set `validate: false`.

```bash
composer require symfony/validator   # if the entities must be validated and it is not installed yet
```

### 4. Check the limits

A file bigger than `max_file_size` (50 MiB by default) or with more than `max_rows` data rows (100 000 by default) is
refused, before anything is read for the size and with a rollback for the rows. Set the limit that suits you, globally
or per config; `0` means no limit.

```yaml
lle_import:
    max_file_size: 104857600
    max_rows: 500000
    configs:
        big_file:
            max_rows: 0
```

With `max_rows`, only the rows allowed (plus one, to tell that there are too many) are kept as cells from an Excel file.
The sheet is still parsed whole: `max_file_size` is the size of the compressed xlsx, so it does not bound the memory.

### 5. Check what `clear_entity` does

`clear_entity: true` now empties the table **once**, at the beginning of the import, in the transaction of the import.
Before, the table was emptied for every row, so that only the last batch of 1000 rows was kept when the file had more
than 1000 rows. The tables of the entities of the `sub_mappings` whose config has `clear_entity` are emptied too, once,
after the main one.

If you had worked around the old behavior (a second import, a helper which re-fills the table...), remove the
workaround.

`ImportService::create()` is public: a call to it **no longer empties anything**. Only `import()` does.

### 6. Update your import helpers (`ImportHelperInterface`)

- `beforeImport()` is called once the file, the config and the reader are known to be usable. A file with an
  unsupported format, an unknown reader or a missing helper no longer calls it.
- `afterImport()` is called **every time `beforeImport()` was called**, also when the import fails (the database is
  then rolled back). A helper which restores something in `afterImport()` (a disabled listener, a lock...) now works;
  one which assumes that the import succeeded (it sends a notification, it moves the file...) must be changed. The
  helper cannot tell from the arguments: do that in the code which calls `import()`, after it returns.
- Do not keep entities in a property of the helper from one row to another if you enable `clear_after_flush`
  (see the [new options](#new-options)).

```bash
grep -rn "ImportHelperInterface" src/
```

### 7. Check the paths given to `import()`

`ImportService::import()` and the command now work on the real path of the file (`realpath()`). They refuse:

- a stream wrapper (`phar://`, `file://`, `glob://`...) or a path with a null byte;
- a directory;
- with `allowed_dir`, a file whose real path (symbolic links resolved) is not inside that directory.

`--delete-after-import` (and the `$deleteAfterImport` argument) deletes the **real** path: for a symbolic link, the
target. If the file cannot be deleted, an `ImportException` is thrown after the import was committed.

If your code builds the path from user input, **change it**: move the uploaded file into a directory of yours and set
`allowed_dir` to that directory.

```yaml
lle_import:
    allowed_dir: '%kernel.project_dir%/var/import'
```

### 8. Update your own readers and subclasses

- A reader which implements `ReaderInterface` receives one more key in `$options` when a limit is set: `max_rows`
  (an integer). Ignore it, or use it to stop reading early. The import itself refuses the rows beyond it.
- `ExcelReader` throws a `ReaderException` (not a PhpSpreadsheet exception) when the file is not a readable xls or xlsx.
- The constructor of `ImportService` has two more optional arguments, `?ValidatorInterface $validator = null` and
  `?LoggerInterface $logger = null`, and **no longer takes the container** (the second argument, which was never used).
  A class which extends it must drop that argument in its `parent::__construct()` call; a service definition with
  positional arguments must remove `'@service_container'` and can add `'@?validator'` and `'@?logger'`.

```bash
grep -rn "extends ImportService\|implements ReaderInterface" src/
```

### 9. Check your files and your mappings

The header of the file is now checked against the config:

- **A mapped column which is not in the file stops the import** (before the first row is written, with the name of the
  column), for the config and for its `sub_mappings`. Before, the property was left empty for all the rows, with a PHP
  warning. Remove the mappings you do not use, or add the column to the file. The names are compared after the
  header cells are trimmed.
- **Two columns with the same name are refused.** Before, the second silently replaced the first.
- A column **without a name** in the header (a trailing separator) is ignored.

If your csv files use a separator other than `,` (the french Excel writes `;`), set it, it was never configurable
before:

```yaml
lle_import:
    configs:
        my_config:
            options:
                separator: ';'
```

A csv field is no longer read with `\` as an escape character (RFC 4180 has none). A field like `"C:\temp\"` is now a
normal field. If one of your files escapes a quote with a backslash (`\"`) instead of doubling it (`""`), it is no
longer read as before: export it again, or fix it.

```bash
grep -rn "mappings" -A6 config/packages/lle_import.yaml
```

## Behavior changes without action

- **One transaction.** The `clear_entity` deletion, all the rows and the last flush are in one transaction: an import
  which fails leaves the database as it was. The flush every 1000 rows is kept, inside that transaction.
- **Rows without a unique key are skipped.** Before, a row with an empty `unique_key` value found the first record with an
  empty key and overwrote it. Now it is skipped and listed in `getSkippedRows()`.
- **Repeated key.** Two rows with the same `unique_key` value in the same batch of 1000 now update the same entity,
  instead of creating two (or failing on a unique constraint).
- **Skipped rows are reported.** `ImportService::getSkippedRows()` returns the rows read but not imported (`row`,
  `config`, `reason`): empty unique key, or `only_update` without a record to update. The command prints their number,
  and the detail with `-v`.
- **The count is per import.** `import()` returns the number of items of this call. Before, a second call in the same
  process returned the sum of the two.
- **Excel files are read as data.** A cell with a formula gives its last calculated value (or nothing if the file has
  none), not the text of the formula. Only xls and xlsx files are accepted: an html, xml, ods or csv content sent to
  `ExcelReader` is refused. The workbook is freed at the end of the reading.
- **Csv files.** The UTF-8 BOM that Excel writes is skipped (it used to end up in the first column name, which was then
  never found). Blank lines are ignored, instead of stopping the import with a `ValueError`. A row shorter than the
  header is completed with empty values, a longer one is accepted if the extra cells are empty and refused (`ReaderException`)
  otherwise. An empty file gives 0 rows. An `encoding` that PHP cannot use as a stream filter (unknown filter, unknown
  charset) is now an error; before, the file was read without conversion. `fgetcsv()` is called with all its arguments,
  which removes the deprecation notice of PHP 8.4.
- **Rows are numbered from the first data row**, among the rows which were read: the blank lines of a csv file are not
  counted.
- **Values of the file are never `null`:** a missing or empty cell gives an empty string, and the cells are converted to
  strings before they are trimmed (no more PHP 8.1 deprecation on `trim(null)`).
- **A failed import detaches the entities.** After the rollback, `EntityManager::clear()` is called: the entities of
  the failed batch cannot be written by a later `flush()` (for example in your `afterImport()`). The entities you loaded
  yourself before calling `import()` are detached too. An error of `rollback()`, `clear()` or `afterImport()` never
  replaces the error of the import.
- **Unique keys are shared by entity.** Two configs which write the same entity class (buyer and seller, both people)
  share the entities of the batch: the same key is one record.
- **Csv files reported as `text/plain`** (most of the files with `;` as separator) are read by `CsvReader`: no need to
  set `reader: text/csv` any more. If your project has its own reader for `text/plain`, it now competes with
  `CsvReader` and the first one registered wins: give your reader's `import.reader` tag a `priority` (the readers
  are tried by decreasing priority; the `reader` option only names a mime type, it does not choose between two readers).
- **"0" is a value.** A cell containing `0` is now written to the property (before, it was ignored as if it were empty,
  as PHP considers `"0"` false): a quantity of 0 no longer keeps the old value of an existing record. An empty cell still
  leaves the property as it is.
- **`getHelper()` also finds a subclass.** `Helper::getHelper($class)` returns the helper of exactly that class if there
  is one, else a helper which extends it (a lazy proxy, for example).
- **A `sub_mappings` loop is refused** when the configuration is compiled (a config which is its own sub mapping, directly
  or through others, would be created without end).
- **The files of the bundle use `declare(strict_types=1)`.** A helper or a reader is not concerned, but the types of the
  public methods of the bundle are now strictly checked when they are called from the bundle.
- **`ext-iconv` is required** in `composer.json`: the `encoding` option of the csv reader relies on it.
- **The command prints errors, not stack traces.** A refused import writes the message and exits with status 1.
- **Imports are logged** through `psr/log` (config, file name, counts, duration, failure), without the content of the
  file, when a logger is available.
- **The command has a description** in `bin/console list`.

## New options

| Option | Default | Effect |
|---|---|---|
| `lle_import.allowed_dir` | none | The file must be inside this directory (real path). |
| `lle_import.max_file_size`, `configs.*.max_file_size` | 50 MiB | Largest file accepted, in bytes. `0`: no limit. |
| `lle_import.max_rows`, `configs.*.max_rows` | 100 000 | Largest number of data rows. `0`: no limit. |
| `configs.*.options.separator` | `,` | Separator of a csv file: one character. |
| `configs.*.options.excel_date_columns` | none | Names of the columns of an Excel file which hold dates: the number of days of the file is converted to `Y-m-d` (or `Y-m-d H:i:s` if it has a time). Without it, a date is a number, as before. |
| `configs.*.validate` | `true` | Validates the entities with `symfony/validator`, if installed. |
| `configs.*.clear_after_flush` | `false` | Calls `EntityManager::clear()` after each batch of 1000 rows. |

`clear_after_flush` detaches **every** entity of the entity manager, including those your application loaded before the
import, and those your helper keeps. Use it for an import run alone (a command), not in a web request which goes on
using its entities afterwards.

See the [Security](docs/security.md) page.
