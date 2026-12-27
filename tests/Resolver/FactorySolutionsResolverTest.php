<?php

declare(strict_types=1);

namespace Overblog\GraphQLBundle\Tests\Resolver;

use GraphQL\Type\Definition\ObjectType;
use Overblog\GraphQLBundle\Definition\Builder\TypeFactory;
use Overblog\GraphQLBundle\Definition\ConfigProcessor;
use Overblog\GraphQLBundle\Definition\GraphQLServices;
use Overblog\GraphQLBundle\Resolver\TypeResolver;
use Overblog\GraphQLBundle\Resolver\UnresolvableException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;

use function array_keys;
use function substr;

/**
 * Solutions created on demand by a single factory (how the compiled container declares the generated types).
 */
final class FactorySolutionsResolverTest extends TestCase
{
    /** @var array<string, int> */
    private array $instantiations = [];

    public function testSolutionsAreCreatedOnDemandAndOnlyOnce(): void
    {
        $resolver = $this->createTypeResolver();

        $this->assertTrue($resolver->hasSolution('Toto'));
        $this->assertTrue($resolver->hasSolution('App\\TotoType'));
        $this->assertFalse($resolver->hasSolution('Fake'));
        $this->assertSame([], $this->instantiations);

        $toto = $resolver->resolve('Toto');
        $this->assertInstanceOf(ObjectType::class, $toto);
        $this->assertSame('Toto', $toto->name);
        $this->assertSame(['App\\TotoType' => 1], $this->instantiations);

        // by alias, by id, and through the resolver cache: always the same instance
        $this->assertSame($toto, $resolver->resolve('Toto'));
        $this->assertSame($toto, $resolver->getSolution('Toto'));
        $this->assertSame($toto, $resolver->getSolution('App\\TotoType'));
        $this->assertSame(['App\\TotoType' => 1], $this->instantiations);
    }

    public function testAliasesAndOptions(): void
    {
        $resolver = $this->createTypeResolver();

        $this->assertSame(['Toto' => 'App\\TotoType', 'Tata' => 'App\\TataType'], $resolver->getAliases());
        $this->assertSame(['Toto'], $resolver->getSolutionAliases('App\\TotoType'));
        $this->assertSame([], $resolver->getSolutionAliases('Fake'));

        $expected = ['id' => 'App\\TataType', 'aliases' => ['Tata'], 'alias' => 'Tata', 'generated' => true];
        $this->assertSame($expected, $resolver->getSolutionOptions('Tata'));
        $this->assertSame($expected, $resolver->getSolutionOptions('App\\TataType'));
        $this->assertSame([], $resolver->getSolutionOptions('Fake'));
        $this->assertSame([], $this->instantiations);
    }

    public function testGetSolutionsLoadsEverything(): void
    {
        $resolver = $this->createTypeResolver();
        $resolver->setSolutionsLocator(
            new ServiceLocator(['app.custom_type' => fn () => new ObjectType(['name' => 'Custom', 'fields' => []])]),
            ['app.custom_type' => ['id' => 'app.custom_type', 'aliases' => ['Custom']]],
            ['Custom' => 'app.custom_type']
        );
        $resolver->addSolution('Runtime', fn () => new ObjectType(['name' => 'Runtime', 'fields' => []]), ['rt']);

        $solutions = $resolver->getSolutions();

        $this->assertSame(['app.custom_type', 'App\\TotoType', 'App\\TataType', 'Runtime'], array_keys($solutions));
        $this->assertSame(['App\\TotoType' => 1, 'App\\TataType' => 1], $this->instantiations);
        $this->assertSame($solutions['App\\TataType'], $resolver->resolve('Tata'));
        $this->assertSame($solutions['app.custom_type'], $resolver->resolve('Custom'));
        $this->assertSame(
            ['Custom' => 'app.custom_type', 'rt' => 'Runtime', 'Toto' => 'App\\TotoType', 'Tata' => 'App\\TataType'],
            $resolver->getAliases()
        );
    }

    public function testRuntimeSolutionsTakePrecedence(): void
    {
        $resolver = $this->createTypeResolver();
        $override = new ObjectType(['name' => 'Override', 'fields' => []]);
        $resolver->addSolution('app.override', fn () => $override, ['Toto'], ['custom' => true]);

        $this->assertSame($override, $resolver->getSolution('Toto'));
        $this->assertSame(['custom' => true], $resolver->getSolutionOptions('Toto'));
        $this->assertSame(['Toto'], $resolver->getSolutionAliases('app.override'));
        // the alias now belongs to the runtime solution
        $this->assertSame([], $resolver->getSolutionAliases('App\\TotoType'));
        $this->assertSame([], $this->instantiations);

        // the generated one is still reachable by its id
        $this->assertNotSame($override, $resolver->getSolution('App\\TotoType'));
        $this->assertSame(['App\\TotoType' => 1], $this->instantiations);
    }

    /**
     * As with addSolution() calls only: the last registration of an id or of an alias wins.
     */
    public function testSolutionsRegisteredBeforeTheFactoryAreReplaced(): void
    {
        $early = new ObjectType(['name' => 'Early', 'fields' => []]);

        $resolver = new TypeResolver();
        $resolver->addSolution('App\\TotoType', fn () => $early, ['Early']);
        $resolver->addSolution('app.early', fn () => $early, ['Tata', 'Kept']);
        $resolver->setSolutionsFromFactory(
            fn (string $id) => new ObjectType(['name' => substr($id, 4, -4), 'fields' => []]),
            ['Toto' => 'App\\TotoType', 'Tata' => 'App\\TataType'],
            ['generated' => true]
        );

        $this->assertSame('Toto', $resolver->getSolution('App\\TotoType')->name);
        $this->assertSame('Toto', $resolver->getSolution('Toto')->name);
        $this->assertSame('Tata', $resolver->getSolution('Tata')->name);
        $this->assertSame(['Tata'], $resolver->getSolutionAliases('App\\TataType'));
        $this->assertTrue($resolver->getSolutionOptions('Tata')['generated']);
        // what was registered before and not replaced is kept
        $this->assertSame($early, $resolver->getSolution('Kept'));
        $this->assertSame(['Kept'], $resolver->getSolutionAliases('app.early'));
    }

    /**
     * A tagged service may use the class of a generated type as its id: the alias still leads to the generated type.
     */
    public function testAnAliasOfTheFactoryLeadsToTheFactory(): void
    {
        $resolver = $this->createTypeResolver();
        $resolver->setSolutionsLocator(
            new ServiceLocator(['App\\TotoType' => fn () => new ObjectType(['name' => 'Service', 'fields' => []])]),
            ['App\\TotoType' => ['id' => 'App\\TotoType', 'aliases' => ['Service']]],
            ['Service' => 'App\\TotoType']
        );

        $this->assertSame('Toto', $resolver->resolve('Toto')->toString());
        $this->assertSame(['App\\TotoType' => 1], $this->instantiations);
    }

    public function testFactoryCanBeReplaced(): void
    {
        $resolver = $this->createTypeResolver();
        $first = $resolver->getSolution('Toto');

        $resolver->setSolutionsFromFactory(
            fn (string $id) => new ObjectType(['name' => 'Other', 'fields' => []]),
            ['Toto' => 'App\\TotoType']
        );

        $this->assertFalse($resolver->hasSolution('Tata'));
        $this->assertNotSame($first, $resolver->getSolution('Toto'));
        $this->assertSame(['id' => 'App\\TotoType', 'aliases' => ['Toto'], 'alias' => 'Toto'], $resolver->getSolutionOptions('Toto'));
    }

    public function testUnknownTypeStillThrows(): void
    {
        $this->expectException(UnresolvableException::class);
        $this->createTypeResolver()->resolve('Fake');
    }

    public function testGeneratedTypesAreCreatedByTheTypeFactory(): void
    {
        $factoryCalls = 0;
        $typeFactory = new TypeFactory(new ConfigProcessor([]), new GraphQLServices([]));

        $resolver = new TypeResolver();
        $resolver->setGeneratedTypes(
            static function () use (&$factoryCalls, $typeFactory): TypeFactory {
                ++$factoryCalls;

                return $typeFactory;
            },
            ['Stub' => GeneratedStubType::class]
        );

        // registering the types neither needs the factory nor loads a class
        $this->assertSame(0, $factoryCalls);
        $this->assertTrue($resolver->hasSolution('Stub'));
        $this->assertSame(
            ['id' => GeneratedStubType::class, 'aliases' => ['Stub'], 'alias' => 'Stub', 'generated' => true],
            $resolver->getSolutionOptions('Stub')
        );

        $type = $resolver->resolve('Stub');

        $this->assertInstanceOf(GeneratedStubType::class, $type);
        $this->assertSame($type, $resolver->resolve('Stub'));
        // counted by the factory, which phpstan does not follow
        // @phpstan-ignore-next-line
        $this->assertSame(1, $factoryCalls);
    }

    public function testASolutionHiddenByHasSolutionIsNotCreated(): void
    {
        $resolver = new class() extends TypeResolver {
            public function hasSolution(string $id): bool
            {
                return 'App\\TotoType' !== $id && parent::hasSolution($id);
            }
        };
        $this->registerTypes($resolver);

        $this->assertNull($resolver->getSolution('Toto'));
        $this->assertNull($resolver->getSolution('App\\TotoType'));
        $this->assertSame(['App\\TataType'], array_keys($resolver->getSolutions()));
        $this->assertSame(['App\\TataType' => 1], $this->instantiations);
    }

    public function testGetSolutionsIsKeyedByTheResolvedId(): void
    {
        $resolver = $this->createTypeResolver();
        $custom = new ObjectType(['name' => 'Custom', 'fields' => []]);
        // replaces a generated type by using its id as an alias
        $resolver->addSolution('app.custom', fn () => $custom, ['App\\TotoType']);

        $solutions = $resolver->getSolutions();

        $this->assertSame(['app.custom', 'App\\TataType'], array_keys($solutions));
        $this->assertSame($custom, $solutions['app.custom']);
        $this->assertSame(['App\\TataType' => 1], $this->instantiations);
    }

    public function testRegisteringTheTypesAgainForgetsTheFormerOnes(): void
    {
        $resolver = $this->createTypeResolver();
        $resolver->getSolution('Toto');
        $resolver->setSolutionsFromFactory(
            fn (string $id): ObjectType => new ObjectType(['name' => 'Other', 'fields' => []]),
            ['Other' => 'App\\OtherType']
        );

        $this->assertFalse($resolver->hasSolution('App\\TotoType'));
        $this->assertNull($resolver->getSolution('App\\TotoType'));
        $this->assertSame(['App\\OtherType'], array_keys($resolver->getSolutions()));
    }

    private function createTypeResolver(): TypeResolver
    {
        $resolver = new TypeResolver();
        $this->registerTypes($resolver);

        return $resolver;
    }

    private function registerTypes(TypeResolver $resolver): void
    {
        $resolver->setSolutionsFromFactory(
            function (string $id): ObjectType {
                $this->instantiations[$id] = ($this->instantiations[$id] ?? 0) + 1;

                // "App\TotoType" => "Toto"
                return new ObjectType(['name' => substr($id, 4, -4), 'fields' => []]);
            },
            ['Toto' => 'App\\TotoType', 'Tata' => 'App\\TataType'],
            ['generated' => true]
        );
    }
}
