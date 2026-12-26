<?php

declare(strict_types=1);

namespace Overblog\GraphQLBundle\Tests\DependencyInjection\Compiler;

use Overblog\GraphQLBundle\DependencyInjection\Compiler\MutationTaggedServiceMappingTaggedPass;
use Overblog\GraphQLBundle\DependencyInjection\Compiler\QueryTaggedServiceMappingPass;
use Overblog\GraphQLBundle\DependencyInjection\Compiler\TaggedServiceMappingPass;
use Overblog\GraphQLBundle\Resolver\FluentResolverInterface;
use Overblog\GraphQLBundle\Resolver\QueryResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

use function array_column;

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
        yield 'subclass' => [PlainQueryResolver::class, 'setSolutionsLocator', true];
        yield 'subclass customizing addSolution()' => [RecordingQueryResolver::class, 'setSolutionsLocator', false];
        yield 'method the resolver does not have' => [QueryResolver::class, 'setSomethingElse', false];
        yield 'interface only' => [ForwardingResolver::class, 'setSolutionsLocator', false];
        yield 'unknown class' => ['App\\Missing\\Resolver', 'setSolutionsLocator', false];
        yield 'no class' => [null, 'setSolutionsLocator', false];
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
