# Security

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
