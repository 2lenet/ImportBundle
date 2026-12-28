<?php

declare(strict_types=1);

namespace Lle\ImportBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use Lle\ImportBundle\Contracts\ImportHelperInterface;
use Lle\ImportBundle\Contracts\ReaderInterface;
use Lle\ImportBundle\Exception\ImportException;
use Lle\ImportBundle\Exception\ReaderException;
use Lle\ImportBundle\Helper\Helper;
use Lle\ImportBundle\Reader\Reader;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

class ImportService
{
    protected array $configurations = [];

    protected int $nbLinesImported = 0;

    protected ?string $allowedDir = null;

    /**
     * Entities created or found by this import since the last flush, by entity class + unique key and by its value (two
     * configs of the same entity share them, as they share the table): the
     * repository cannot find the ones which are not flushed yet, so a key repeated in a batch would create twice.
     *
     * @var array<string, array<string, object>>
     */
    protected array $pendingEntities = [];

    protected int $maxFileSize = 52428800;

    protected int $maxRows = 100000;

    /** Number of the data row being read (the first row after the header is 1). */
    protected int $currentRow = 0;

    /**
     * Rows which were read but not imported, with the reason.
     *
     * @var list<array{row: int, config: string, reason: string}>
     */
    protected array $skippedRows = [];

    public function __construct(
        protected ParameterBagInterface $parameterBag,
        protected EntityManagerInterface $em,
        protected Reader $reader,
        protected Helper $helper,
        protected PropertyAccessorInterface $propertyAccessor,
        protected ?ValidatorInterface $validator = null,
        protected ?LoggerInterface $logger = null,
    ) {
        /** @var array $config */
        $config = $this->parameterBag->get('lle_import.configs');
        $this->configurations = $config;

        if ($this->parameterBag->has('lle_import.allowed_dir')) {
            $allowedDir = $this->parameterBag->get('lle_import.allowed_dir');
            $this->allowedDir = is_string($allowedDir) && $allowedDir !== '' ? $allowedDir : null;
        }

        foreach (['maxFileSize' => 'max_file_size', 'maxRows' => 'max_rows'] as $property => $parameter) {
            if ($this->parameterBag->has('lle_import.' . $parameter)) {
                $this->$property = (int)$this->parameterBag->get('lle_import.' . $parameter);
            }
        }
    }

    /**
     * @throws ImportException
     * @throws ReaderException
     */
    public function import(
        string $path,
        string $configName,
        bool $deleteAfterImport = false,
        array $additionnalData = []
    ): int {
        $path = $this->resolvePath($path);
        $this->checkFileIsReadable($path);
        $this->checkConfigExists($configName);

        $config = $this->configurations[$configName];
        $importHelper = $this->getImportHelperService($config);

        $maxFileSize = (int)($config['max_file_size'] ?? $this->maxFileSize);
        $maxRows = (int)($config['max_rows'] ?? $this->maxRows);
        if ($maxFileSize > 0 && filesize($path) > $maxFileSize) {
            throw new ImportException('The file is bigger than the allowed ' . $maxFileSize . ' bytes.');
        }

        $options = [];
        if (array_key_exists('options', $config) && $config['options']) {
            $options = $config['options'];
        }
        if ($maxRows > 0) {
            $options['max_rows'] = $maxRows;
        }

        // Everything that can be refused is resolved before the helper is told that an import starts.
        // The rows are read lazily: nothing is read from the file before the loop below.
        $reader = $this->getReader($config);
        $rows = $reader ? $reader->read($path, $options) : $this->reader->read($path, $options);

        $this->nbLinesImported = 0;
        $this->currentRow = 0;
        $this->skippedRows = [];
        $this->pendingEntities = [];

        $logContext = ['config' => $configName, 'file' => basename($path)];
        $startedAt = microtime(true);
        $this->logger?->info('Import started.', $logContext);
        if (!$this->validator && ($config['validate'] ?? true)) {
            $this->logger?->notice('Import: symfony/validator is not available, the entities are not validated.');
        }

        $importHelper?->beforeImport($additionnalData);

        $failure = null;
        try {
            $this->em->beginTransaction();

            try {
                $this->clearEntities($config);

                $lastFlushAt = 0;
                foreach ($rows as $row) {
                    ++$this->currentRow;
                    if ($maxRows > 0 && $this->currentRow > $maxRows) {
                        throw new ImportException('The file has more than the allowed ' . $maxRows . ' rows.');
                    }
                    if ($this->currentRow === 1) {
                        $this->checkColumns($row, $configName);
                    }

                    $this->create($row, $configName, additionnalData: $additionnalData);

                    if (
                        $this->nbLinesImported > 0
                        && $this->nbLinesImported % 1000 === 0
                        && $this->nbLinesImported !== $lastFlushAt
                    ) {
                        $lastFlushAt = $this->nbLinesImported;
                        $this->em->flush();
                        $this->pendingEntities = [];

                        if (!empty($config['clear_after_flush'])) {
                            // The imported entities are not needed any more: without this, they all stay in memory.
                            $this->em->clear();
                        }
                    }
                }

                $this->em->flush();
                $this->em->commit();
            } catch (\Throwable $exception) {
                $this->rollback();
                $this->logger?->error(
                    'Import failed and was rolled back: ' . $exception->getMessage(),
                    $logContext + ['row' => $this->currentRow, 'exception' => $exception]
                );

                throw $exception;
            }
        } catch (\Throwable $exception) {
            $failure = $exception;
        }

        // The helper is always told that the import is over, but its own failure must not hide the one of the import.
        try {
            $importHelper?->afterImport($additionnalData);
        } catch (\Throwable $exception) {
            if ($failure === null) {
                throw $exception;
            }

            $this->logger?->error('Import: afterImport() failed: ' . $exception->getMessage(), $logContext);
        }

        if ($failure !== null) {
            throw $failure;
        }

        $this->logger?->info('Import finished.', $logContext + [
            'imported' => $this->nbLinesImported,
            'skipped' => count($this->skippedRows),
            'duration_ms' => (int)((microtime(true) - $startedAt) * 1000),
        ]);
        foreach ($this->skippedRows as $skipped) {
            $this->logger?->warning('Import: row ' . $skipped['row'] . ' skipped: ' . $skipped['reason'], $logContext);
        }

        if ($deleteAfterImport && (!is_writable(dirname($path)) || !unlink($path))) {
            throw new ImportException(
                'The file was imported (' . $this->nbLinesImported . ' items) but could not be deleted.'
            );
        }

        return $this->nbLinesImported;
    }

    public function create(
        array $row,
        string $configName,
        ?string $subPropertyKey = null,
        ?object $previousEntity = null,
        array $additionnalData = []
    ): void {
        $this->checkConfigExists($configName);
        $this->checkConfigEntityExists($this->configurations[$configName]);
        $this->checkConfigMappingsExists($this->configurations[$configName]);

        $config = $this->configurations[$configName];
        $mappings = $config['mappings'];

        if (!$this->hasValue($mappings, $row)) {
            return;
        }

        $uniqueKey = !empty($config['unique_key']) ? (string)$config['unique_key'] : null;
        $uniqueKeyValue = '';
        if ($uniqueKey !== null) {
            $uniqueKeyValue = $this->getUniqueKeyValue($uniqueKey, $mappings, $row, $configName);
            if ($uniqueKeyValue === '') {
                return;
            }
        }

        $entity = $this->findOrCreateEntity($config, $uniqueKey, $uniqueKeyValue, $configName);
        if (!$entity) {
            return;
        }

        if ($subPropertyKey !== null) {
            $this->propertyAccessor->setValue($previousEntity, $subPropertyKey, $entity);
        }

        $this->hydrate($entity, $mappings, $row);
        $this->em->persist($entity);

        if ($uniqueKey !== null) {
            $this->pendingEntities[$config['entity'] . '::' . $uniqueKey][$uniqueKeyValue] = $entity;
        }

        $this->getImportHelperService($config)?->completeData($entity, $row, $additionnalData);

        if ($subPropertyKey === null) {
            $this->nbLinesImported++;
        }

        foreach ($config['sub_mappings'] ?? [] as $subProperty => $subConfigName) {
            $this->create($row, $subConfigName, (string)$subProperty, $entity, $additionnalData);
        }

        $this->validateEntity($entity, $configName, $config);
    }

    /**
     * A row with no value in any of the mapped columns is an empty line of the file.
     *
     * @param array<string, string|string[]> $mappings
     */
    protected function hasValue(array $mappings, array $row): bool
    {
        foreach ($mappings as $columns) {
            if ($this->getValue($columns, $row) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * A row without a key cannot be told from another one: it would overwrite the first record which has an empty
     * key, and all the rows without key would end up on that same record. It is skipped (empty string returned).
     *
     * @param array<string, string|string[]> $mappings
     * @throws ImportException
     */
    protected function getUniqueKeyValue(string $uniqueKey, array $mappings, array $row, string $configName): string
    {
        if (!array_key_exists($uniqueKey, $mappings)) {
            throw new ImportException('Config "' . $configName . '": "unique_key" must be one of the "mappings".');
        }

        $value = $this->getValue($mappings[$uniqueKey], $row);
        if ($value === '') {
            $this->skipRow($configName, 'the unique key "' . $uniqueKey . '" is empty');
        }

        return $value;
    }

    /**
     * The entity of the row: the one of the same batch, else the one of the database, else a new one.
     * With "only_update", a row which has no existing entity is skipped (null returned).
     */
    protected function findOrCreateEntity(array $config, ?string $uniqueKey, string $uniqueKeyValue, string $configName): ?object
    {
        /** @var class-string $entityClassName */
        $entityClassName = $config['entity'];

        $entity = null;
        if ($uniqueKey !== null) {
            $entity = $this->pendingEntities[$entityClassName . '::' . $uniqueKey][$uniqueKeyValue]
                ?? $this->em->getRepository($entityClassName)->findOneBy([$uniqueKey => $uniqueKeyValue]);
        }

        if ($entity) {
            return $entity;
        }

        if (!empty($config['only_update'])) {
            $this->skipRow($configName, 'no existing record to update (only_update)');

            return null;
        }

        return new $entityClassName();
    }

    /**
     * An empty cell leaves the property as it is. "0" is a value.
     *
     * @param array<string, string|string[]> $mappings
     */
    protected function hydrate(object $entity, array $mappings, array $row): void
    {
        foreach ($mappings as $property => $columns) {
            $value = $this->getValue($columns, $row);
            if ($value !== '') {
                $this->propertyAccessor->setValue($entity, $property, $value);
            }
        }
    }

    /**
     * Cancels the import. The entities of the batch which failed are still known to the entity manager: they are
     * forgotten, else the next flush (a helper's afterImport(), or the code which called the import) would write them.
     * Each step may fail (no transaction is active after a failed commit, the entity manager is closed after a failed
     * flush): none of them may replace the error of the import.
     */
    protected function rollback(): void
    {
        try {
            $this->em->rollback();
        } catch (\Throwable $exception) {
            $this->logger?->warning('Import: the rollback failed: ' . $exception->getMessage(), ['exception' => $exception]);
        }

        try {
            $this->em->clear();
        } catch (\Throwable $exception) {
            $this->logger?->warning('Import: clear() failed: ' . $exception->getMessage(), ['exception' => $exception]);
        }

        $this->pendingEntities = [];
    }

    /**
     * The keys of a row are the names of the columns of the header: a column which is mapped and is not in the file
     * is refused at the first row, instead of leaving the property empty for all the rows.
     *
     * @throws ImportException
     */
    protected function checkColumns(array $row, string $configName): void
    {
        $missing = array_values(array_diff($this->getMappedColumns($configName), array_map('strval', array_keys($row))));
        if ($missing) {
            throw new ImportException(
                'The file has no column "' . implode('", "', $missing) . '" (config "' . $configName . '").'
            );
        }
    }

    /**
     * @param string[] $alreadySeen
     * @return string[]
     */
    protected function getMappedColumns(string $configName, array &$alreadySeen = []): array
    {
        if (in_array($configName, $alreadySeen, true)) {
            return [];
        }
        $alreadySeen[] = $configName;

        $this->checkConfigExists($configName);
        $config = $this->configurations[$configName];

        $columns = [];
        foreach ($config['mappings'] ?? [] as $keys) {
            foreach ((array)$keys as $key) {
                $columns[] = (string)$key;
            }
        }
        foreach ($config['sub_mappings'] ?? [] as $subConfigName) {
            $columns = array_merge($columns, $this->getMappedColumns($subConfigName, $alreadySeen));
        }

        return array_values(array_unique($columns));
    }

    /**
     * Rows of the last import which were read but not imported, with the reason.
     *
     * @return list<array{row: int, config: string, reason: string}>
     */
    public function getSkippedRows(): array
    {
        return $this->skippedRows;
    }

    protected function skipRow(string $configName, string $reason): void
    {
        $this->skippedRows[] = ['row' => $this->currentRow, 'config' => $configName, 'reason' => $reason];
    }

    /**
     * An import writes the entities without going through a form: the constraints of the entity are checked here,
     * after the helper and the sub mappings have completed it. A violation stops the import, which is rolled back.
     *
     * @throws ImportException
     */
    protected function validateEntity(object $entity, string $configName, array $config): void
    {
        if (!$this->validator || ($config['validate'] ?? true) === false) {
            return;
        }

        $violations = $this->validator->validate($entity);
        if (count($violations) === 0) {
            return;
        }

        $messages = [];
        foreach ($violations as $violation) {
            if (count($messages) === 5) {
                $messages[] = '...';

                break;
            }

            $messages[] = $violation->getPropertyPath() . ': ' . $violation->getMessage();
        }

        throw new ImportException(
            'Row ' . $this->currentRow . ', config "' . $configName . '": ' . implode('; ', $messages)
        );
    }

    /**
     * Empties the table of the config entity, then those of its sub mappings, once per import.
     * The main entity goes first: it holds the foreign key to its sub entities.
     *
     * @param string[] $alreadyCleared
     */
    protected function clearEntities(array $config, array &$alreadyCleared = []): void
    {
        /** @var class-string $entityClassName */
        $entityClassName = $config['entity'];

        if (
            array_key_exists('clear_entity', $config)
            && $config['clear_entity']
            && !in_array($entityClassName, $alreadyCleared, true)
        ) {
            $alreadyCleared[] = $entityClassName;
            $this->em->getRepository($entityClassName)->createQueryBuilder('root')->delete()->getQuery()->execute();
        }

        if (array_key_exists('sub_mappings', $config) && $config['sub_mappings']) {
            foreach ($config['sub_mappings'] as $subConfigName) {
                $this->checkConfigExists($subConfigName);
                $this->clearEntities($this->configurations[$subConfigName], $alreadyCleared);
            }
        }
    }

    /**
     * @throws ImportException
     */
    public function checkFileExists(string $path): void
    {
        if (!is_file($path)) {
            throw new ImportException('File "' . $path . '" does not exist.');
        }
    }

    /**
     * Returns the real path of a local regular file, which is the one used for the rest of the import
     * (and deleted by --delete-after-import). Stream wrappers (phar://, file://, glob://...) and null bytes are
     * refused, directories are not files, and with the "allowed_dir" option the real path (symbolic links
     * resolved) must be inside that directory.
     *
     * @throws ImportException
     */
    public function resolvePath(string $path): string
    {
        if (str_contains($path, '://') || str_contains($path, "\0")) {
            throw new ImportException('File "' . str_replace("\0", '', $path) . '" is not a local file.');
        }

        $this->checkFileExists($path);

        $realPath = realpath($path);
        if ($realPath === false) {
            throw new ImportException('File "' . $path . '" does not exist.');
        }

        if ($this->allowedDir !== null) {
            $allowedDir = realpath($this->allowedDir);
            if ($allowedDir === false || !str_starts_with($realPath, rtrim($allowedDir, '/\\') . DIRECTORY_SEPARATOR)) {
                throw new ImportException('File "' . $path . '" is outside of the allowed import directory.');
            }
        }

        return $realPath;
    }

    /**
     * @throws ImportException
     */
    public function checkFileIsReadable(string $path): void
    {
        if (!is_readable($path)) {
            throw new ImportException('File "' . $path . '" is not readable.');
        }
    }

    /**
     * @throws ImportException
     */
    public function checkConfigExists(string $config): void
    {
        if (!array_key_exists($config, $this->configurations)) {
            throw new ImportException('Config "' . $config . '" does not exist.');
        }
    }

    /**
     * @throws ImportException
     */
    public function checkConfigEntityExists(array $config): void
    {
        if (!array_key_exists('entity', $config)) {
            throw new ImportException('Config "entity" must be defined.');
        }
    }

    /**
     * @throws ImportException
     */
    public function checkConfigMappingsExists(array $config): void
    {
        if (!array_key_exists('mappings', $config)) {
            throw new ImportException('Config "mappings" must be defined.');
        }
    }

    /**
     * @throws ImportException
     */
    public function getImportHelperService(array $config): ?ImportHelperInterface
    {
        if (array_key_exists('import_helper_service', $config) && $config['import_helper_service']) {
            return $this->helper->getHelper($config['import_helper_service']);
        }

        return null;
    }

    /**
     * @throws ImportException
     */
    public function getReader(array $config): ?ReaderInterface
    {
        if (array_key_exists('reader', $config) && $config['reader']) {
            return $this->reader->getReader($config['reader']);
        }

        return null;
    }

    public function getValue(mixed $keys, array $row): string
    {
        if (!is_array($keys)) {
            return trim((string)($row[$keys] ?? ''));
        }

        $value = '';
        foreach ($keys as $key) {
            $value .= trim((string)($row[$key] ?? ''));
        }

        return $value;
    }
}
