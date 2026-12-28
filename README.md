<h1 align="center">ImportBundle</h1>

<p align="center">
    <a href="https://github.com/2lenet/ImportBundle/actions" target="_blank">
        <img src="https://github.com/2lenet/ImportBundle/actions/workflows/phpstan.yml/badge.svg?branch=main" alt="PHPStan status">
    </a>
    <a href="https://github.com/2lenet/ImportBundle/actions" target="_blank">
        <img src="https://github.com/2lenet/ImportBundle/actions/workflows/phpunit.yml/badge.svg?branch=main" alt="PHPUnit status">
    </a>
    <a href="https://github.com/2lenet/ImportBundle/actions" target="_blank">
        <img src="https://github.com/2lenet/ImportBundle/actions/workflows/validate.yml/badge.svg?branch=main" alt="PHPCS status">
    </a>
</p>

Symfony bundle that imports a `.csv`, `.xls` or `.xlsx` file into Doctrine entities, from the command line or from
your own code: you describe the mapping between the columns of the file and the properties of your entities, the
bundle does the rest in one transaction.

## Installation

```bash
composer require 2lenet/import-bundle
```

## Setting up

Check that the bundle is registered in `config/bundles.php`:

```php
Lle\ImportBundle\LleImportBundle::class => ['all' => true],
```

Then describe your imports in `config/packages/lle_import.yaml` (see [Configuration](docs/configuration.md)) and run:

```bash
bin/console lle:import:import /path/to/file.csv my_config
```

## Upgrade

- From 2.0 to 2.1: see [UPGRADE-2.1.md](UPGRADE-2.1.md).

## Recipes

- [Configuration](docs/configuration.md)
- [Usage (command, PHP, what an import does)](docs/usage.md)
- [List of available commands](docs/commands.md)
- [Import helpers and custom readers](docs/helpers_and_readers.md)
- [Security](docs/security.md)
