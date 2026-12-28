<?php

declare(strict_types=1);

namespace Lle\ImportBundle\Tests\DependencyInjection;

use Lle\ImportBundle\DependencyInjection\Configuration;
use Lle\ImportBundle\Tests\Fixtures\Item;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;

class ConfigurationTest extends TestCase
{
    public function testValidConfigIsAccepted(): void
    {
        $config = $this->process([
            'item' => [
                'entity' => Item::class,
                'unique_key' => 'code',
                'mappings' => ['code' => 'Code', 'name' => ['First name', 'Last name']],
                'sub_mappings' => ['child' => 'child'],
            ],
            'child' => ['entity' => Item::class, 'mappings' => ['name' => 'Child']],
        ]);

        $this->assertSame(52428800, $config['max_file_size']);
        $this->assertSame(100000, $config['max_rows']);
        $this->assertNull($config['allowed_dir']);
    }

    /**
     * Audit S6/L10: a unique key which is not mapped cannot be read from the file.
     */
    public function testUniqueKeyMustBeOneOfTheMappings(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('"unique_key" must be one of the "mappings"');

        $this->process(['item' => ['entity' => Item::class, 'unique_key' => 'reference', 'mappings' => ['code' => 'Code']]]);
    }

    public function testSubMappingsMustNotLoop(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('refer to the config itself');

        $this->process([
            'a' => ['entity' => Item::class, 'mappings' => ['code' => 'A'], 'sub_mappings' => ['child' => 'b']],
            'b' => ['entity' => Item::class, 'mappings' => ['code' => 'B'], 'sub_mappings' => ['child' => 'a']],
        ]);
    }

    public function testEntityClassMustExist(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('does not exist');

        $this->process(['item' => ['entity' => 'App\\Entity\\Nope', 'mappings' => ['code' => 'Code']]]);
    }

    public function testMappingsAreRequired(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process(['item' => ['entity' => Item::class]]);
    }

    public function testMappingMustBeAColumnNameOrAListOfColumnNames(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('column name');

        $this->process(['item' => ['entity' => Item::class, 'mappings' => ['code' => ['nested' => ['Code']]]]]);
    }

    public function testSubMappingMustReferToADefinedConfig(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('"nope" in "sub_mappings" is not defined');

        $this->process([
            'item' => ['entity' => Item::class, 'mappings' => ['code' => 'Code'], 'sub_mappings' => ['child' => 'nope']],
        ]);
    }

    /**
     * @param array<string, array<string, mixed>> $configs
     * @return array<string, mixed>
     */
    private function process(array $configs): array
    {
        return (new Processor())->processConfiguration(new Configuration(), [['configs' => $configs]]);
    }
}
