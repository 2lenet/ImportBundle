# Configuration

Create `config/packages/lle_import.yaml`:

```yaml
lle_import:
    allowed_dir: '%kernel.project_dir%/var/import'  # optional, see docs/security.md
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
