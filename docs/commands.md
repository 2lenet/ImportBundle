# Commands

## Import a file

```bash
bin/console lle:import:import /path/to/file.csv my_config [--delete-after-import]
```

| Argument / option | |
|---|---|
| `path` | The csv, xls or xlsx file. It must be a local regular file, inside `allowed_dir` when it is set. |
| `config` | The name of a config of `lle_import.configs`. |
| `--delete-after-import` | Deletes the file once it is imported. The command fails if it cannot. |

The command prints the number of items imported and, when rows were skipped, their number (`-v` for the detail).
A refused import (bad file, bad config, limit reached, invalid row) prints its message and exits with status 1.
