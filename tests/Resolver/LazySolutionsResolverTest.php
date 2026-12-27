<?php

declare(strict_types=1);

namespace Overblog\GraphQLBundle\Tests\Resolver;

use GraphQL\Type\Definition\ObjectType;
use Overblog\GraphQLBundle\Resolver\QueryResolver;
use Overblog\GraphQLBundle\Resolver\TypeResolver;
use Overblog\GraphQLBundle\Resolver\UnresolvableException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Symfony\Component\DependencyInjection\ServiceLocator;

use function array_keys;

/**
 * Solutions registered through a service locator (how the compiled container declares them).
 */
final class LazySolutionsResolverTest extends TestCase
{
    /** @var array<string, int> */
    private array $instantiations = [];

    public function testSolutionsAreInstantiatedOnDemandAndOnlyOnce(): void
    {
        $resolver = $this->createTypeResolver();

        $this->assertSame([], $this->instantiations);
        $this->assertTrue($resolver->hasSolution('TotoService'));
        $this->assertTrue($resolver->hasSolution('foo'));
        $this->assertFalse($resolver->hasSolution('Fake'));
        $this->assertSame([], $this->instantiations);

        $toto = $resolver->resolve('Toto');
        $this->assertInstanceOf(ObjectType::class, $toto);
        $this->assertSame(['TotoService' => 1], $this->instantiations);

        $this->assertSame($toto, $resolver->resolve('foo'));
        $this->assertSame($toto, $resolver->getSolution('TotoService'));
        $this->assertSame(['TotoService' => 1], $this->instantiations);
    }

    public function testAliasesAndOptions(): void
    {
        $resolver = $this->createTypeResolver();

        $this->assertSame(['Toto' => 'TotoService', 'foo' => 'TotoService', 'Tata' => 'TataService'], $resolver->getAliases());
        $this->assertSame(['Toto', 'foo'], $resolver->getSolutionAliases('TotoService'));
        $this->assertSame(['id' => 'TotoService', 'aliases' => ['Toto', 'foo']], $resolver->getSolutionOptions('foo'));
        $this->assertSame([], $resolver->getSolutionOptions('Fake'));
        $this->assertSame([], $this->instantiations);
    }

    public function testGetSolutionsLoadsEverything(): void
    {
        $resolver = $this->createTypeResolver();
        $resolver->addSolution('Runtime', fn () => new ObjectType(['name' => 'Runtime', 'fields' => []]), ['rt']);

        $solutions = $resolver->getSolutions();

        $this->assertSame(['TotoService', 'TataService', 'Runtime'], array_keys($solutions));
        $this->assertSame(['TotoService' => 1, 'TataService' => 1], $this->instantiations);
        $this->assertSame($solutions['Runtime'], $resolver->resolve('rt'));
    }

    public function testRuntimeSolutionsTakePrecedence(): void
    {
        $resolver = $this->createTypeResolver();
        $override = new ObjectType(['name' => 'Override', 'fields' => []]);
        $resolver->addSolution('TotoService', fn () => $override, ['Toto'], ['custom' => true]);

        $this->assertSame($override, $resolver->getSolution('Toto'));
        $this->assertSame(['custom' => true], $resolver->getSolutionOptions('Toto'));
        $this->assertSame([], $this->instantiations);
    }

    public function testUnknownTypeStillThrows(): void
    {
        $this->expectException(UnresolvableException::class);
        $this->createTypeResolver()->resolve('Fake');
    }

    public function testProxyResolverUsesServiceIdAndMethodOptions(): void
    {
        $service = new class() {
            public function hello(string $name): string
            {
                return 'hello '.$name;
            }

            public function __invoke(): string
            {
                return 'invoked';
            }
        };
        $locator = new ServiceLocator(['app.service' => fn () => $service]);

        $resolver = new QueryResolver();
        $resolver->setSolutionsLocator(
            $locator,
            [
                'app.service::hello' => ['id' => 'app.service', 'aliases' => ['say_hello'], 'method' => 'hello'],
                'app.service' => ['id' => 'app.service', 'aliases' => [], 'method' => '__invoke'],
            ],
            ['say_hello' => 'app.service::hello']
        );

        $this->assertSame('hello bob', $resolver->resolve(['say_hello', ['bob']]));
        $this->assertSame('hello bob', $resolver->resolve(['app.service::hello', ['bob']]));
        $this->assertSame('invoked', $resolver->resolve('app.service'));
        $this->assertSame($service, $resolver->getSolution('say_hello'));
    }

    public function testNullSolutionIsNotLoadedTwice(): void
    {
        $calls = 0;
        $resolver = new QueryResolver();
        $resolver->setSolutionsLocator(
            new ServiceLocator(['nullable' => function () use (&$calls) {
                ++$calls;

                return null;
            }]),
            ['nullable' => ['id' => 'nullable', 'aliases' => [], 'method' => '__invoke']]
        );

        $this->assertTrue($resolver->hasSolution('nullable'));
        $this->assertNull($resolver->getSolution('nullable'));
        $this->assertNull($resolver->getSolution('nullable'));
        $this->assertSame(1, $calls);
    }

    public function testSeveralRegistrationsAreMerged(): void
    {
        $resolver = $this->createTypeResolver();
        $resolver->setSolutionsLocator(
            new ServiceLocator([
                'OtherService' => fn () => new ObjectType(['name' => 'Other', 'fields' => []]),
                'NewTataService' => fn () => new ObjectType(['name' => 'Tata', 'fields' => []]),
            ]),
            [
                'OtherService' => ['id' => 'OtherService', 'aliases' => ['Other']],
                'NewTataService' => ['id' => 'NewTataService', 'aliases' => ['Tata']],
            ],
            ['Other' => 'OtherService', 'Tata' => 'NewTataService']
        );

        // the solutions registered first are still there
        $this->assertSame('Toto', $resolver->resolve('foo')->toString());
        $this->assertSame(['id' => 'TataService', 'aliases' => ['Tata']], $resolver->getSolutionOptions('TataService'));
        $this->assertSame('Other', $resolver->resolve('Other')->toString());
        // an alias belongs to the solution registered last with it
        $this->assertSame($resolver->getSolution('NewTataService'), $resolver->resolve('Tata'));
        $this->assertSame(['TotoService' => 1], $this->instantiations);

        $this->assertSame(['TotoService', 'TataService', 'OtherService', 'NewTataService'], array_keys($resolver->getSolutions()));
        $this->assertSame(
            ['Toto' => 'TotoService', 'foo' => 'TotoService', 'Tata' => 'NewTataService', 'Other' => 'OtherService'],
            $resolver->getAliases()
        );
    }

    public function testASolutionRegisteredAgainReplacesTheFirstOne(): void
    {
        $options = fn (string $serviceId) => ['app.query' => ['id' => $serviceId, 'aliases' => ['say'], 'method' => '__invoke']];

        $resolver = new QueryResolver();
        $resolver->setSolutionsLocator(new ServiceLocator(['first' => fn () => fn () => 'first']), $options('first'), ['say' => 'app.query']);
        $this->assertSame('first', $resolver->resolve('say'));

        $resolver->setSolutionsLocator(new ServiceLocator(['second' => fn () => fn () => 'second']), $options('second'), ['say' => 'app.query']);
        $this->assertSame('second', $resolver->resolve('say'));
        $this->assertSame('second', $resolver->resolve('app.query'));
    }

    /**
     * As with addSolution() calls only: the last registration of an id or of an alias wins.
     */
    public function testTheLastRegistrationWins(): void
    {
        $early = new ObjectType(['name' => 'Early', 'fields' => []]);

        $resolver = new TypeResolver();
        $resolver->addSolution('TotoService', fn () => $early, ['Early']);
        $resolver->addSolution('app.early', fn () => $early, ['Tata', 'Kept']);
        $this->assertSame($early, $resolver->getSolution('TotoService'));

        $resolver->setSolutionsLocator(
            new ServiceLocator([
                'TotoService' => fn () => new ObjectType(['name' => 'Toto', 'fields' => []]),
                'TataService' => fn () => new ObjectType(['name' => 'Tata', 'fields' => []]),
            ]),
            [
                'TotoService' => ['id' => 'TotoService', 'aliases' => ['Toto']],
                'TataService' => ['id' => 'TataService', 'aliases' => ['Tata']],
            ],
            ['Toto' => 'TotoService', 'Tata' => 'TataService']
        );

        $this->assertSame('Toto', $resolver->getSolution('TotoService')->name);
        $this->assertSame(['id' => 'TotoService', 'aliases' => ['Toto']], $resolver->getSolutionOptions('TotoService'));
        $this->assertSame('Tata', $resolver->getSolution('Tata')->name);
        // what was registered before and not replaced is kept
        $this->assertSame($early, $resolver->getSolution('Kept'));
        $this->assertSame($early, $resolver->getSolution('app.early'));

        $late = new ObjectType(['name' => 'Late', 'fields' => []]);
        $resolver->addSolution('TataService', fn () => $late, ['Toto']);

        $this->assertSame($late, $resolver->getSolution('TataService'));
        $this->assertSame($late, $resolver->getSolution('Toto'));
        $this->assertSame($late, $resolver->getSolution('Tata'));
    }

    public function testASolutionThatFailedToLoadIsNotHandedOutAfterwards(): void
    {
        $resolver = new class() extends QueryResolver {
            public int $failures = 1;
            public array $loaded = [];

            protected function onLoadSolution($solution): void
            {
                if ($this->failures-- > 0) {
                    throw new RuntimeException('Listener failed.');
                }

                $this->loaded[] = $solution;
            }
        };
        $resolver->setSolutionsLocator(
            new ServiceLocator(['app.query' => fn () => new stdClass()]),
            ['app.query' => ['id' => 'app.query', 'aliases' => [], 'method' => '__invoke']]
        );

        try {
            $resolver->getSolution('app.query');
            $this->fail('The failure must be reported.');
        } catch (RuntimeException $e) {
            $this->assertSame('Listener failed.', $e->getMessage());
        }

        // loaded again, and announced this time
        $solution = $resolver->getSolution('app.query');
        $this->assertInstanceOf(stdClass::class, $solution);
        $this->assertSame([$solution], $resolver->loaded);
        $this->assertSame($solution, $resolver->getSolution('app.query'));
        $this->assertCount(1, $resolver->loaded);
    }

    public function testASolutionHiddenByHasSolutionIsNotLoaded(): void
    {
        $resolver = new class() extends QueryResolver {
            public function hasSolution(string $id): bool
            {
                return 'app.hidden' !== $id && parent::hasSolution($id);
            }
        };
        $resolver->setSolutionsLocator(
            new ServiceLocator([
                'app.hidden' => fn () => $this->fail('A hidden solution must not be instantiated.'),
                'app.query' => fn () => 'query',
            ]),
            [
                'app.hidden' => ['id' => 'app.hidden', 'aliases' => ['hidden'], 'method' => '__invoke'],
                'app.query' => ['id' => 'app.query', 'aliases' => [], 'method' => '__invoke'],
            ],
            ['hidden' => 'app.hidden']
        );

        $this->assertNull($resolver->getSolution('app.hidden'));
        $this->assertNull($resolver->getSolution('hidden'));
        $this->assertSame(['app.query' => 'query'], $resolver->getSolutions());
    }

    /**
     * A resolver overriding addSolution() gets one call per solution instead of a locator.
     */
    public function testARuntimeSolutionHiddenByHasSolutionIsNotLoaded(): void
    {
        $resolver = new class() extends QueryResolver {
            public function addSolution(string $id, callable $factory, array $aliases = [], array $options = []): self
            {
                parent::addSolution($id, $factory, $aliases, $options);

                return $this;
            }

            public function hasSolution(string $id): bool
            {
                return 'app.hidden' !== $id && parent::hasSolution($id);
            }
        };
        $resolver->addSolution('app.hidden', fn () => $this->fail('A hidden solution must not be instantiated.'), ['hidden']);
        $resolver->addSolution('app.query', fn () => 'query');

        $this->assertNull($resolver->getSolution('app.hidden'));
        $this->assertNull($resolver->getSolution('hidden'));
        $this->assertSame(['app.query' => 'query'], $resolver->getSolutions());
    }

    /**
     * @param array<string, string> $aliases
     * @param array<string, string> $expected
     */
    #[DataProvider('idsThatAreAliasesProvider')]
    public function testGetSolutionsIsKeyedByTheResolvedId(array $aliases, array $expected): void
    {
        $compiled = new QueryResolver();
        $compiled->setSolutionsLocator(
            new ServiceLocator(['a' => fn () => 'A', 'b' => fn () => 'B']),
            ['a' => ['id' => 'a', 'aliases' => []], 'b' => ['id' => 'b', 'aliases' => []]],
            $aliases
        );

        $runtime = new QueryResolver();
        $runtime->addSolution('a', fn () => 'A', array_keys($aliases, 'a', true));
        $runtime->addSolution('b', fn () => 'B', array_keys($aliases, 'b', true));

        $this->assertEquals($expected, $compiled->getSolutions());
        $this->assertEquals($expected, $runtime->getSolutions());
    }

    /**
     * @return iterable<string, array{array<string, string>, array<string, string>}>
     */
    public static function idsThatAreAliasesProvider(): iterable
    {
        yield 'no alias' => [[], ['a' => 'A', 'b' => 'B']];
        yield 'the id of a is an alias of b' => [['a' => 'b'], ['b' => 'B']];
        yield 'each id is an alias of the other' => [['a' => 'b', 'b' => 'a'], ['a' => 'A', 'b' => 'B']];
    }

    private function createTypeResolver(): TypeResolver
    {
        $factory = function (string $id, string $name) {
            return function () use ($id, $name) {
                $this->instantiations[$id] = ($this->instantiations[$id] ?? 0) + 1;

                return new ObjectType(['name' => $name, 'fields' => []]);
            };
        };

        $resolver = new TypeResolver();
        $resolver->setSolutionsLocator(
            new ServiceLocator([
                'TotoService' => $factory('TotoService', 'Toto'),
                'TataService' => $factory('TataService', 'Tata'),
            ]),
            [
                'TotoService' => ['id' => 'TotoService', 'aliases' => ['Toto', 'foo']],
                'TataService' => ['id' => 'TataService', 'aliases' => ['Tata']],
            ],
            ['Toto' => 'TotoService', 'foo' => 'TotoService', 'Tata' => 'TataService']
        );

        return $resolver;
    }
}
