<?php

declare(strict_types=1);

namespace Lle\ImportBundle\DependencyInjection;

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;

class Configuration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('lle_import');
        $rootNode = $treeBuilder->getRootNode();
        /** @phpstan-ignore-next-line */
        $rootNode
            ->children()
                ->scalarNode('allowed_dir')->defaultNull()->end()
                // 0 means no limit. A config can override them with its own "max_file_size" and "max_rows".
                ->integerNode('max_file_size')->min(0)->defaultValue(52428800)->end()
                ->integerNode('max_rows')->min(0)->defaultValue(100000)->end()
                ->arrayNode('configs')
                    ->useAttributeAsKey('name')
                    ->requiresAtLeastOneElement()
                    ->validate()
                        ->ifTrue(static fn (array $configs): bool => self::findUnknownSubConfig($configs) !== null)
                        ->then(static function (array $configs): array {
                            throw new InvalidConfigurationException(
                                'Config "' . self::findUnknownSubConfig($configs) . '" in "sub_mappings" is not defined.'
                            );
                        })
                    ->end()
                    ->validate()
                        ->ifTrue(static fn (array $configs): bool => self::findCycle($configs) !== null)
                        ->then(static function (array $configs): array {
                            throw new InvalidConfigurationException(
                                'The "sub_mappings" of config "' . self::findCycle($configs) . '" refer to the config itself.'
                            );
                        })
                    ->end()
                    ->arrayPrototype()
                        ->validate()
                            ->ifTrue(
                                static fn (array $config): bool => isset($config['unique_key'])
                                    && !array_key_exists($config['unique_key'], $config['mappings'])
                            )
                            ->thenInvalid('"unique_key" must be one of the "mappings".')
                        ->end()
                        ->children()
                            ->scalarNode('entity')
                                ->isRequired()
                                ->cannotBeEmpty()
                                ->validate()
                                    ->ifTrue(static fn (mixed $class): bool => !is_string($class) || !class_exists($class))
                                    ->thenInvalid('Entity class %s does not exist.')
                                ->end()
                            ->end()
                            ->scalarNode('unique_key')->end()
                            ->booleanNode('clear_entity')->defaultFalse()->end()
                            ->booleanNode('only_update')->defaultFalse()->end()
                            ->integerNode('max_file_size')->min(0)->end()
                            ->integerNode('max_rows')->min(0)->end()
                            ->booleanNode('clear_after_flush')->defaultFalse()->end()
                            ->booleanNode('validate')->defaultTrue()->end()
                            ->scalarNode('import_helper_service')->end()
                            ->scalarNode('reader')->end()
                            ->arrayNode('mappings')
                                ->isRequired()
                                ->requiresAtLeastOneElement()
                                ->validate()
                                    ->ifTrue(static fn (array $mappings): bool => !self::areColumns($mappings))
                                    ->thenInvalid('Each mapping must be a column name, or a list of column names.')
                                ->end()
                                ->variablePrototype()
                                ->end()
                            ->end()
                            ->arrayNode('sub_mappings')
                                ->variablePrototype()
                                ->end()
                            ->end()
                            ->arrayNode('options')
                                ->children()
                                    ->scalarNode('encoding')->end()
                                    ->scalarNode('excel_sheet_name')->end()
                                    ->scalarNode('separator')
                                        ->validate()
                                            ->ifTrue(static fn (mixed $separator): bool => !is_string($separator) || strlen($separator) !== 1)
                                            ->thenInvalid('The csv separator must be one character.')
                                        ->end()
                                    ->end()
                                    ->arrayNode('excel_date_columns')
                                        ->scalarPrototype()->end()
                                    ->end()
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();

        return $treeBuilder;
    }

    /**
     * @param array<mixed> $mappings
     */
    private static function areColumns(array $mappings): bool
    {
        foreach ($mappings as $columns) {
            if (is_array($columns)) {
                if ($columns === [] || $columns !== array_filter($columns, 'is_string')) {
                    return false;
                }
            } elseif (!is_string($columns)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, array<string, mixed>> $configs
     */
    private static function findUnknownSubConfig(array $configs): ?string
    {
        foreach ($configs as $config) {
            foreach ((array)($config['sub_mappings'] ?? []) as $subConfigName) {
                if (!is_string($subConfigName) || !array_key_exists($subConfigName, $configs)) {
                    return (string)(is_scalar($subConfigName) ? $subConfigName : '?');
                }
            }
        }

        return null;
    }

    /**
     * A config which is its own sub mapping, directly or through others, would be created without end.
     *
     * @param array<string, array<string, mixed>> $configs
     */
    private static function findCycle(array $configs): ?string
    {
        foreach (array_keys($configs) as $name) {
            if (self::reaches((string)$name, (string)$name, $configs, [])) {
                return (string)$name;
            }
        }

        return null;
    }

    /**
     * @param array<string, array<string, mixed>> $configs
     * @param string[] $visited
     */
    private static function reaches(string $from, string $target, array $configs, array $visited): bool
    {
        foreach ((array)($configs[$from]['sub_mappings'] ?? []) as $subConfigName) {
            if (!is_string($subConfigName) || in_array($subConfigName, $visited, true)) {
                continue;
            }
            if ($subConfigName === $target || self::reaches($subConfigName, $target, $configs, [...$visited, $subConfigName])) {
                return true;
            }
        }

        return false;
    }
}
