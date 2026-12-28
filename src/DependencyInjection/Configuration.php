<?php

namespace Lle\ImportBundle\DependencyInjection;

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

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
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('entity')->isRequired()->cannotBeEmpty()->end()
                            ->scalarNode('unique_key')->end()
                            ->booleanNode('clear_entity')->defaultFalse()->end()
                            ->booleanNode('only_update')->defaultFalse()->end()
                            ->integerNode('max_file_size')->min(0)->end()
                            ->integerNode('max_rows')->min(0)->end()
                            ->booleanNode('clear_after_flush')->defaultFalse()->end()
                            ->scalarNode('import_helper_service')->end()
                            ->scalarNode('reader')->end()
                            ->arrayNode('mappings')
                                ->requiresAtLeastOneElement()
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
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();

        return $treeBuilder;
    }
}
