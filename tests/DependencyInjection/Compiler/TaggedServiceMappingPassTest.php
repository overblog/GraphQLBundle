<?php

declare(strict_types=1);

namespace Overblog\GraphQLBundle\Tests\DependencyInjection\Compiler;

use Overblog\GraphQLBundle\Definition\Builder\TypeFactory;
use Overblog\GraphQLBundle\DependencyInjection\Compiler\MutationTaggedServiceMappingTaggedPass;
use Overblog\GraphQLBundle\DependencyInjection\Compiler\QueryTaggedServiceMappingPass;
use Overblog\GraphQLBundle\DependencyInjection\Compiler\TaggedServiceMappingPass;
use Overblog\GraphQLBundle\DependencyInjection\Compiler\TypeGeneratorPass;
use Overblog\GraphQLBundle\DependencyInjection\Compiler\TypeTaggedServiceMappingPass;
use Overblog\GraphQLBundle\Generator\TypeGenerator;
use Overblog\GraphQLBundle\Resolver\FluentResolverInterface;
use Overblog\GraphQLBundle\Resolver\QueryResolver;
use Overblog\GraphQLBundle\Resolver\TypeResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

use function array_column;
use function array_keys;
use function sys_get_temp_dir;

/**
 * How the tagged services reach a resolver: in one call for the resolvers of the bundle, with one
 * addSolution() call each (as it always was) for any other one.
 */
final class TaggedServiceMappingPassTest extends TestCase
{
    public function testTheResolverOfTheBundleGetsAllSolutionsInOneCall(): void
    {
        $container = $this->createContainer(QueryResolver::class);

        $resolver = $this->compile($container);

        $this->assertSame(['setSolutionsLocator'], array_column($container->getDefinition(QueryResolver::class)->getMethodCalls(), 0));
        $this->assertInstanceOf(QueryResolver::class, $resolver);
        $this->assertSame('hello you', $resolver->resolve(['hello', ['you']]));
        $this->assertSame('bye you', $resolver->resolve(['bye', ['you']]));
        $this->assertSame('bye you', $resolver->resolve([Greeter::class.'::bye', ['you']]));
        $this->assertSame(['hello'], $resolver->getSolutionAliases(Greeter::class));
    }

    /**
     * A resolver extending the one of the bundle is told about every solution when it asks for it.
     */
    public function testAResolverCustomizingAddSolutionGetsOneCallPerSolution(): void
    {
        $container = $this->createContainer(RecordingQueryResolver::class);

        $resolver = $this->compile($container);

        $calls = $container->getDefinition(QueryResolver::class)->getMethodCalls();
        $this->assertSame(['addSolution', 'addSolution'], array_column($calls, 0));
        [$id, $factory, $aliases, $options] = $calls[0][1];
        $this->assertSame(Greeter::class, $id);
        $this->assertInstanceOf(ServiceClosureArgument::class, $factory);
        $this->assertSame(['hello'], $aliases);
        $this->assertSame(['id' => Greeter::class, 'aliases' => ['hello'], 'method' => '__invoke', 'alias' => 'hello'], $options);

        $this->assertInstanceOf(RecordingQueryResolver::class, $resolver);
        $this->assertSame([Greeter::class, Greeter::class.'::bye'], $resolver->added);
        $this->assertSame('hello you', $resolver->resolve(['hello', ['you']]));
        $this->assertSame('bye you', $resolver->resolve(['bye', ['you']]));
    }

    /**
     * The tagged services are mapped once the decorators are in place: the calls go to the decorator.
     */
    public function testADecoratorOnlyImplementingTheInterfaceGetsOneCallPerSolution(): void
    {
        $container = $this->createContainer(QueryResolver::class);
        $container->register(ForwardingResolver::class, ForwardingResolver::class)
            ->setDecoratedService(QueryResolver::class)
            ->setArguments([new Reference(ForwardingResolver::class.'.inner')]);

        $resolver = $this->compile($container);

        $this->assertInstanceOf(ForwardingResolver::class, $resolver);
        $this->assertSame([Greeter::class, Greeter::class.'::bye'], $resolver->added);
        $this->assertSame('hello you', $resolver->resolve(['hello', ['you']]));
        $this->assertSame('bye you', $resolver->resolve(['bye', ['you']]));
    }

    /**
     * Two kinds of tagged services may be mapped to the same resolver.
     */
    public function testSeveralMappingsToOneResolverAreMerged(): void
    {
        $container = $this->createContainer(QueryResolver::class);
        $container->setAlias('overblog_graphql.mutation_resolver', QueryResolver::class)->setPublic(true);
        $container->register(Farewell::class, Farewell::class)
            ->addTag('overblog_graphql.mutation', ['alias' => 'farewell']);
        $container->addCompilerPass(new MutationTaggedServiceMappingTaggedPass(), PassConfig::TYPE_BEFORE_REMOVING);

        $resolver = $this->compile($container);

        $calls = $container->getDefinition(QueryResolver::class)->getMethodCalls();
        $this->assertSame(['setSolutionsLocator', 'setSolutionsLocator'], array_column($calls, 0));
        $this->assertSame('hello you', $resolver->resolve(['hello', ['you']]));
        $this->assertSame('bye you', $resolver->resolve(['bye', ['you']]));
        $this->assertSame('farewell you', $resolver->resolve(['farewell', ['you']]));
    }

    #[DataProvider('provideResolvers')]
    public function testWhichResolversGetTheirSolutionsInOneCall(?string $class, string $method, bool $expected): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('app.resolver.class', QueryResolver::class);
        $definition = $container->register('resolver', $class);

        $this->assertSame($expected, TaggedServiceMappingPass::supportsCompiledSolutions($container, $definition, $method));
    }

    public static function provideResolvers(): iterable
    {
        yield 'resolver of the bundle' => [QueryResolver::class, 'setSolutionsLocator', true];
        yield 'class given by a parameter' => ['%app.resolver.class%', 'setSolutionsLocator', true];
        yield 'type resolver of the bundle' => [TypeResolver::class, TypeTaggedServiceMappingPass::GENERATED_TYPES_METHOD, true];
        yield 'subclass' => [PlainQueryResolver::class, 'setSolutionsLocator', true];
        yield 'subclass customizing addSolution()' => [RecordingQueryResolver::class, 'setSolutionsLocator', false];
        yield 'resolver that is not a type resolver' => [QueryResolver::class, TypeTaggedServiceMappingPass::GENERATED_TYPES_METHOD, false];
        yield 'interface only' => [ForwardingResolver::class, 'setSolutionsLocator', false];
        yield 'unknown class' => ['App\\Missing\\Resolver', 'setSolutionsLocator', false];
        yield 'no class' => [null, 'setSolutionsLocator', false];
    }

    /**
     * A type resolver that is not the one of the bundle finds the generated types where they always
     * were: among the services tagged as types.
     */
    public function testGeneratedTypesAreTaggedServicesForAnotherTypeResolver(): void
    {
        $container = $this->createTypesContainer();
        $container->register(ForwardingResolver::class, ForwardingResolver::class)
            ->setDecoratedService(TypeResolver::class)
            ->setArguments([new Reference(ForwardingResolver::class.'.inner')])
            ->setPublic(true);
        $container->addCompilerPass(new TypeGeneratorPass(), PassConfig::TYPE_BEFORE_REMOVING);
        $container->addCompilerPass(new TypeTaggedServiceMappingPass(), PassConfig::TYPE_BEFORE_REMOVING);
        $container->compile();

        $calls = $container->getDefinition(ForwardingResolver::class)->getMethodCalls();
        $this->assertSame(['addSolution', 'addSolution'], array_column($calls, 0));
        // the tagged service first, the generated type last: it wins when both use the same alias
        $this->assertSame(['app.user_type', 'App\\GraphQL\\UserType'], [$calls[0][1][0], $calls[1][1][0]]);
        $this->assertSame(['User'], $calls[1][1][2]);
        $this->assertSame(['id' => 'App\\GraphQL\\UserType', 'aliases' => ['User'], 'alias' => 'User', 'generated' => true], $calls[1][1][3]);
    }

    public function testGeneratedTypesAreTaggedServicesOnDemand(): void
    {
        $container = $this->createTypesContainer();
        $container->setParameter('overblog_graphql.generated_types_as_services', true);
        $container->register('app.uses_a_type', stdClass::class)
            ->setArguments([new Reference('App\\GraphQL\\UserType')])
            ->setPublic(true);

        (new TypeGeneratorPass())->process($container);
        (new TypeTaggedServiceMappingPass())->process($container);

        $definition = $container->getDefinition('App\\GraphQL\\UserType');
        $this->assertEquals([new Reference(TypeFactory::class), 'create'], $definition->getFactory());
        $this->assertSame(['App\\GraphQL\\UserType'], $definition->getArguments());
        $this->assertSame([['alias' => 'User', 'generated' => true]], $definition->getTag(TypeTaggedServiceMappingPass::TAG_NAME));

        // the type resolver of the bundle still gets everything in one call
        $calls = $container->getDefinition(TypeResolver::class)->getMethodCalls();
        $this->assertSame(['setSolutionsLocator'], array_column($calls, 0));
        [, $options, $aliases] = $calls[0][1];
        $this->assertSame(['app.user_type', 'App\\GraphQL\\UserType'], array_keys($options));
        $this->assertSame(['User' => 'App\\GraphQL\\UserType'], $aliases);
    }

    /**
     * A service may have been registered with the class of a generated type as its id (services loaded
     * from a directory the types are generated in): the generated type always replaced it.
     */
    public function testAServiceNamedLikeAGeneratedTypeIsNotMapped(): void
    {
        $container = $this->createTypesContainer();
        $container->register('App\\GraphQL\\UserType', stdClass::class)
            ->addTag(TypeTaggedServiceMappingPass::TAG_NAME, ['alias' => 'Member']);

        (new TypeGeneratorPass())->process($container);
        (new TypeTaggedServiceMappingPass())->process($container);

        $calls = $container->getDefinition(TypeResolver::class)->getMethodCalls();
        $this->assertSame(['setGeneratedTypes', 'setSolutionsLocator'], array_column($calls, 0));
        $this->assertSame(['User' => 'App\\GraphQL\\UserType'], $calls[0][1][1]);
        [, $options, $aliases] = $calls[1][1];
        $this->assertSame(['app.user_type'], array_keys($options));
        $this->assertSame([], $aliases);
    }

    private function createContainer(string $resolverClass): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->register(QueryResolver::class, $resolverClass)->setPublic(true);
        $container->setAlias('overblog_graphql.query_resolver', QueryResolver::class)->setPublic(true);
        $container->register(Greeter::class, Greeter::class)
            ->addTag('overblog_graphql.query', ['alias' => 'hello'])
            ->addTag('overblog_graphql.query', ['alias' => 'bye', 'method' => 'bye']);
        $container->addCompilerPass(new QueryTaggedServiceMappingPass(), PassConfig::TYPE_BEFORE_REMOVING);

        return $container;
    }

    private function createTypesContainer(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('overblog_graphql.class_namespace', 'App\\GraphQL');
        $container->setParameter('overblog_graphql.cache_dir', null);
        $container->setParameter('overblog_graphql.use_classloader_listener', true);
        $container->setParameter('overblog_graphql.cache_dir_permissions', null);
        $container->setParameter('kernel.cache_dir', sys_get_temp_dir().'/ogb-tagged-service-mapping-pass');
        // the map of generated types is opt-in
        $container->setParameter('overblog_graphql.generated_types_as_services', false);
        $container->setParameter('overblog_graphql_types.config', ['User' => [
            'type' => 'object',
            'class_name' => 'UserType',
            'inherits' => [],
            'decorator' => false,
            'config' => ['name' => 'User', 'fields' => ['id' => ['type' => 'ID!']], 'interfaces' => [], 'builders' => []],
        ]]);
        $container->register(TypeFactory::class, stdClass::class);
        $container->register(TypeGenerator::class, stdClass::class);
        $container->register(TypeResolver::class, TypeResolver::class)->setPublic(true);
        $container->setAlias('overblog_graphql.type_resolver', TypeResolver::class)->setPublic(true);
        $container->register('app.user_type', stdClass::class)
            ->addTag(TypeTaggedServiceMappingPass::TAG_NAME, ['alias' => 'User']);

        return $container;
    }

    /**
     * @return QueryResolver|ForwardingResolver
     */
    private function compile(ContainerBuilder $container): FluentResolverInterface
    {
        $container->compile();
        /** @var QueryResolver|ForwardingResolver $resolver */
        $resolver = $container->get('overblog_graphql.query_resolver');

        return $resolver;
    }
}

final class Greeter
{
    public function __invoke(string $who): string
    {
        return 'hello '.$who;
    }

    public function bye(string $who): string
    {
        return 'bye '.$who;
    }
}

final class Farewell
{
    public function __invoke(string $who): string
    {
        return 'farewell '.$who;
    }
}

final class PlainQueryResolver extends QueryResolver
{
}

final class RecordingQueryResolver extends QueryResolver
{
    public array $added = [];

    public function addSolution(string $id, callable $factory, array $aliases = [], array $options = []): self
    {
        $this->added[] = $id;
        parent::addSolution($id, $factory, $aliases, $options);

        return $this;
    }
}

final class ForwardingResolver implements FluentResolverInterface
{
    public array $added = [];
    private FluentResolverInterface $inner;

    public function __construct(FluentResolverInterface $inner)
    {
        $this->inner = $inner;
    }

    public function resolve($input)
    {
        return $this->inner->resolve($input);
    }

    public function addSolution(string $id, callable $factory, array $aliases = [], array $options = []): self
    {
        $this->added[] = $id;
        $this->inner->addSolution($id, $factory, $aliases, $options);

        return $this;
    }

    public function getSolution(string $id)
    {
        return $this->inner->getSolution($id);
    }

    public function getSolutions(): array
    {
        return $this->inner->getSolutions();
    }

    public function getSolutionAliases(string $id): array
    {
        return $this->inner->getSolutionAliases($id);
    }

    public function getSolutionOptions(string $id)
    {
        return $this->inner->getSolutionOptions($id);
    }
}
