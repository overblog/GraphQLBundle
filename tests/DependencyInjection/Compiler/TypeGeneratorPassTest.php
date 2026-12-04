<?php

declare(strict_types=1);

namespace Overblog\GraphQLBundle\Tests\DependencyInjection\Compiler;

use Overblog\GraphQLBundle\DependencyInjection\Compiler\TypeGeneratorPass;
use Overblog\GraphQLBundle\DependencyInjection\Compiler\TypeTaggedServiceMappingPass;
use Overblog\GraphQLBundle\Generator\TypeGenerator;
use Overblog\GraphQLBundle\Generator\TypesConfigPacker;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

use function sys_get_temp_dir;

final class TypeGeneratorPassTest extends TestCase
{
    private const PARAMETER = 'overblog_graphql_types.config';
    private const GENERATED_TYPES = [
        'App\\GraphQL\\QueryType' => [['alias' => 'Query', 'generated' => true]],
        'App\\GraphQL\\UserType' => [['alias' => 'User', 'generated' => true]],
    ];

    public function testTheTypesConfigurationParameterIsUsed(): void
    {
        $container = $this->createContainer();
        $container->setParameter(self::PARAMETER, self::typesConfig());

        (new TypeGeneratorPass())->process($container);

        $this->assertSame(self::GENERATED_TYPES, $container->findTaggedServiceIds(TypeTaggedServiceMappingPass::TAG_NAME));
    }

    public function testThePackedConfigurationOfTheGeneratorIsUsedWithoutTheParameter(): void
    {
        $container = $this->createContainer();
        $container->getDefinition(TypeGenerator::class)->replaceArgument(0, TypesConfigPacker::pack(self::typesConfig()));

        (new TypeGeneratorPass())->process($container);

        $this->assertSame(self::GENERATED_TYPES, $container->findTaggedServiceIds(TypeTaggedServiceMappingPass::TAG_NAME));
    }

    private function createContainer(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('overblog_graphql.class_namespace', 'App\\GraphQL');
        $container->setParameter('overblog_graphql.cache_dir', null);
        $container->setParameter('overblog_graphql.use_classloader_listener', true);
        $container->setParameter('overblog_graphql.cache_dir_permissions', null);
        $container->setParameter('kernel.cache_dir', sys_get_temp_dir().'/ogb-type-generator-pass');
        $container->register(TypeGenerator::class, TypeGenerator::class)
            ->setArguments(['%'.self::PARAMETER.'%', 'builder', 'dispatcher', 'options']);

        return $container;
    }

    private static function typesConfig(): array
    {
        $config = [];
        foreach (['Query', 'User'] as $name) {
            $config[$name] = [
                'type' => 'object',
                'class_name' => $name.'Type',
                'inherits' => [],
                'decorator' => false,
                'config' => ['name' => $name, 'fields' => ['id' => ['type' => 'ID!']], 'interfaces' => [], 'builders' => []],
            ];
        }

        return $config;
    }
}
