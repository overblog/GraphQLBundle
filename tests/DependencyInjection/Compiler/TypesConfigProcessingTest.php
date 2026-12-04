<?php

declare(strict_types=1);

namespace Overblog\GraphQLBundle\Tests\DependencyInjection\Compiler;

use Overblog\GraphQLBundle\DependencyInjection\Compiler\ConfigParserPass;
use Overblog\GraphQLBundle\DependencyInjection\Compiler\PackTypesConfigPass;
use Overblog\GraphQLBundle\DependencyInjection\TypesConfiguration;
use Overblog\GraphQLBundle\Generator\TypeGenerator;
use Overblog\GraphQLBundle\Generator\TypesConfigPacker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Throwable;

use function array_keys;
use function array_slice;
use function count;
use function sprintf;

/**
 * The pass hands the types to the config tree in chunks, and their configuration straight to the
 * type generator: the result has to be what processing everything at once through a parameter gives.
 */
final class TypesConfigProcessingTest extends TestCase
{
    private const PARAMETER = 'overblog_graphql_types.config';

    public function testChunksGiveTheResultOfProcessingAllTypesAtOnce(): void
    {
        $types = self::types(250);
        // sanity check of the fixture: more than two chunks of 100 types, with inheritance across them
        $this->assertGreaterThan(200, count($types));

        $processed = (new ConfigParserPass())->processConfiguration([$types]);

        $this->assertSame(self::processAtOnce([$types]), $processed);
        // decorators are gone, the types are still in the order they were declared
        $this->assertArrayNotHasKey('Timestamped', $processed);
        $this->assertSame(['Type0', 'Enum0', 'Input0', 'Type1'], array_slice(array_keys($processed), 0, 4));
        // inherited from a decorator declared after every type using it
        $this->assertArrayHasKey('createdAt', $processed['Type249']['config']['fields']);
        $this->assertSame('Type249Type', $processed['Type249']['class_name']);
    }

    #[DataProvider('notChunkedConfigs')]
    public function testConfigurationsTheRootNodeHasToSeeAsAWholeAreProcessedAtOnce(array $configs): void
    {
        $this->assertSame(self::processAtOnce($configs), (new ConfigParserPass())->processConfiguration($configs));
    }

    public static function notChunkedConfigs(): iterable
    {
        $object = ['type' => 'object', 'config' => ['fields' => ['id' => ['type' => 'ID!']]]];

        yield 'no types' => [[[]]];
        yield 'no configuration' => [[]];
        yield 'key to normalize' => [[['foo-bar' => $object, 'Foo' => $object]]];
        yield 'key given by the name attribute' => [[['Foo' => $object, 'Bar' => ['name' => 'Renamed'] + $object]]];
        yield 'several configurations' => [[['Foo' => $object], ['Bar' => $object]]];
    }

    #[DataProvider('invalidConfigs')]
    public function testInvalidConfigurationIsReportedTheSameWay(array $configs): void
    {
        $expected = null;
        try {
            self::processAtOnce($configs);
        } catch (Throwable $expected) {
        }
        $this->assertNotNull($expected, 'The fixture is expected to be invalid.');

        try {
            (new ConfigParserPass())->processConfiguration($configs);
            $this->fail(sprintf('Expected "%s".', $expected->getMessage()));
        } catch (Throwable $e) {
            $this->assertSame($expected::class, $e::class);
            $this->assertSame($expected->getMessage(), $e->getMessage());
        }
    }

    public static function invalidConfigs(): iterable
    {
        $object = ['type' => 'object', 'config' => ['fields' => ['id' => ['type' => 'ID!']]]];
        $invalidTypes = [
            'unknown kind' => ['type' => 'fake', 'config' => []],
            'internal key' => ['type' => 'object', '_object_config' => []],
            'no fields' => ['type' => 'object', 'config' => ['fields' => []]],
            'unknown parent' => ['inherits' => ['Unknown']] + $object,
            'invalid class name' => ['class_name' => '1Type'] + $object,
            'not an array' => 'object',
        ];

        // in a chunk that is not the first one
        foreach ($invalidTypes as $name => $invalidType) {
            $types = self::types(150);
            $types['Type140'] = $invalidType;

            yield $name => [[$types]];
        }

        // keys the processors of the bundle do not support
        yield 'list of named types' => [[[['name' => 'Foo'] + $object, ['name' => 'Bar'] + $object]]];
        yield 'numeric keys' => [[[5 => ['name' => 'Foo'] + $object, 'Bar' => $object]]];
    }

    public function testConfigurationGoesStraightToTheGenerator(): void
    {
        $container = $this->createContainer();
        $container->setParameter('query.user.description', 'never used');
        // nothing the parameter bag would have to resolve
        $container->setParameter('overblog_graphql.config', self::bundleConfig('yaml'));

        (new ConfigParserPass())->process($container);

        $this->assertFalse($container->hasParameter(self::PARAMETER));
        $packed = $container->getDefinition(TypeGenerator::class)->getArgument(0);
        $this->assertTrue(TypesConfigPacker::isPacked($packed));

        $config = TypesConfigPacker::unpack($packed);
        $this->assertArrayHasKey('PageInfo', $config);
        $this->assertArrayNotHasKey('Query', $config);

        // the pass that packs resolved parameters has nothing left to do
        (new PackTypesConfigPass())->process($container);
        $this->assertSame($packed, $container->getDefinition(TypeGenerator::class)->getArgument(0));
    }

    public function testPlaceholdersAreResolvedBeforeTheConfigurationIsPacked(): void
    {
        $container = $this->createContainer();
        $container->setParameter('query.user.description', '100% the current user');
        $container->setParameter('overblog_graphql.config', self::bundleConfig('packing'));

        (new ConfigParserPass())->process($container);

        // whether the parameter exists does not depend on what the types contain
        $this->assertFalse($container->hasParameter(self::PARAMETER));
        $config = TypesConfigPacker::unpack($container->getDefinition(TypeGenerator::class)->getArgument(0));
        $this->assertSame('100% the current user', $config['Query']['config']['fields']['user']['description']);
        $this->assertSame('@=query("user", args)', $config['Query']['config']['fields']['user']['resolve']);
    }

    public function testConfigurationReferringToAParameterDefinedLaterIsLeftToTheParameterBag(): void
    {
        $container = $this->createContainer();
        $container->setParameter('overblog_graphql.config', self::bundleConfig('packing'));

        (new ConfigParserPass())->process($container);

        $placeholder = '%'.self::PARAMETER.'%';
        $this->assertSame($placeholder, $container->getDefinition(TypeGenerator::class)->getArgument(0));
        /** @var array<string, mixed> $config */
        $config = $container->getParameterBag()->get(self::PARAMETER);
        $this->assertSame('%query.user.description%', $config['Query']['config']['fields']['user']['description']);

        // once resolved (what the container does between the two passes), it is packed like any other
        $container->setParameter('query.user.description', '100% the current user');
        $container->getParameterBag()->resolve();
        (new PackTypesConfigPass())->process($container);

        $this->assertFalse($container->hasParameter(self::PARAMETER));
        $config = TypesConfigPacker::unpack($container->getDefinition(TypeGenerator::class)->getArgument(0));
        $this->assertSame('100% the current user', $config['Query']['config']['fields']['user']['description']);
        $this->assertSame('@=query("user", args)', $config['Query']['config']['fields']['user']['resolve']);
    }

    public function testConfigurationStaysAParameterOnDemand(): void
    {
        $container = $this->createContainer();
        $container->setParameter('overblog_graphql.expose_types_config_parameter', true);
        $container->setParameter('overblog_graphql.config', self::bundleConfig('yaml'));

        (new ConfigParserPass())->process($container);

        /** @var array<string, mixed> $config */
        $config = $container->getParameter(self::PARAMETER);
        $this->assertArrayHasKey('PageInfo', $config);
        $this->assertSame('%'.self::PARAMETER.'%', $container->getDefinition(TypeGenerator::class)->getArgument(0));
    }

    private function createContainer(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.bundles', []);
        $container->setParameter('kernel.debug', false);
        // packing is opt-in
        $container->setParameter('overblog_graphql.expose_types_config_parameter', false);
        $container->setParameter(self::PARAMETER, []);
        $container->register(TypeGenerator::class, TypeGenerator::class)
            ->setArguments(['%'.self::PARAMETER.'%', 'builder', 'dispatcher', 'options']);

        return $container;
    }

    /**
     * The built-in types (relay) of the bundle, plus the types of the given mapping directory.
     */
    private static function bundleConfig(string $mapping): array
    {
        $types = 'packing' === $mapping ? [['types' => ['yaml'], 'dir' => __DIR__.'/../mapping/packing']] : [];

        return ['definitions' => ['mappings' => ['types' => $types]], 'doctrine' => ['types_mapping' => []]];
    }

    private static function processAtOnce(array $configs): array
    {
        return (new Processor())->processConfiguration(new TypesConfiguration(), $configs);
    }

    /**
     * @return array<string, array> $count objects, enums and inputs, and the decorators they rely on
     */
    private static function types(int $count): array
    {
        $types = [];
        for ($i = 0; $i < $count; ++$i) {
            $types['Type'.$i] = [
                'type' => 'object',
                'inherits' => 0 === $i % 3 ? ['Timestamped'] : [],
                'config' => [
                    'description' => 'Type '.$i,
                    'interfaces' => ['Node'],
                    'fields' => [
                        'id' => 'ID!',
                        'status' => ['type' => 'Enum'.$i, 'deprecationReason' => 0 === $i % 2 ? 'Too old.' : null],
                        'next' => ['type' => 'Type'.(($i + 1) % $count), 'args' => ['input' => ['type' => 'Input'.$i.'!']]],
                    ],
                ],
            ];
            $types['Enum'.$i] = ['type' => 'enum', 'config' => ['values' => ['ON' => 1, 'OFF' => ['value' => 0, 'description' => 'Disabled']]]];
            $types['Input'.$i] = ['type' => 'input-object', 'config' => ['fields' => ['limit' => ['type' => 'Int', 'defaultValue' => $i]]]];
        }
        $types['Node'] = ['type' => 'interface', 'config' => ['fields' => ['id' => 'ID!'], 'resolveType' => '@=query("node_type", value)']];
        $types['Timestamped'] = [
            'type' => 'object',
            'decorator' => true,
            'heirs' => ['Type1'],
            'config' => ['fields' => ['createdAt' => ['type' => 'String!'], 'updatedAt' => 'String']],
        ];

        return $types;
    }
}
