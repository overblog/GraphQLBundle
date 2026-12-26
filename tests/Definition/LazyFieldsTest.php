<?php

declare(strict_types=1);

namespace Overblog\GraphQLBundle\Tests\Definition;

use Closure;
use GraphQL\Type\Definition\FieldDefinition;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;
use Overblog\GraphQLBundle\Definition\Argument;
use Overblog\GraphQLBundle\Definition\ArgumentFactory;
use Overblog\GraphQLBundle\Definition\LazyFields;
use Overblog\GraphQLBundle\Event\Events;
use Overblog\GraphQLBundle\Event\TypeLoadedEvent;
use Overblog\GraphQLBundle\EventListener\TypeDecoratorListener;
use Overblog\GraphQLBundle\Resolver\ResolverMap;
use Overblog\GraphQLBundle\Resolver\TypeResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Throwable;
use WeakReference;

use function array_keys;
use function gc_collect_cycles;

final class LazyFieldsTest extends TestCase
{
    public function testWrapDefersPlainFieldConfigsOnly(): void
    {
        $definition = new FieldDefinition(['name' => 'object', 'type' => Type::string()]);
        $fields = [
            'plain' => ['type' => Type::string()],
            'named' => ['name' => 'named', 'type' => Type::int()],
            'renamed' => ['name' => 'other', 'type' => Type::int()],
            'type' => Type::boolean(),
            'object' => $definition,
            ['name' => 'indexed', 'type' => Type::id()],
        ];

        $lazy = LazyFields::wrap(fn () => $fields)();

        $this->assertSame(array_keys($fields), array_keys($lazy));
        $this->assertInstanceOf(Closure::class, $lazy['plain']);
        $this->assertInstanceOf(Closure::class, $lazy['named']);
        $this->assertSame($fields['plain'], $lazy['plain']());
        $this->assertSame($fields['renamed'], $lazy['renamed']);
        $this->assertSame($fields['type'], $lazy['type']);
        $this->assertSame($definition, $lazy['object']);
        $this->assertSame($fields[0], $lazy[0]);

        $this->assertSame($fields, LazyFields::unwrap($lazy));
    }

    public function testTypeBehavesTheSameWithLazyFields(): void
    {
        $fields = fn () => [
            'id' => ['type' => Type::nonNull(Type::id())],
            'name' => ['type' => Type::string(), 'args' => ['upper' => ['type' => Type::boolean()]], 'description' => 'The name'],
            'other' => ['name' => 'renamed', 'type' => Type::int()],
        ];
        $eager = new ObjectType(['name' => 'Eager', 'fields' => $fields]);
        $lazy = new ObjectType(['name' => 'Lazy', 'fields' => LazyFields::wrap($fields)]);

        $this->assertSame($eager->getFieldNames(), $lazy->getFieldNames());
        $this->assertTrue($lazy->hasField('name'));
        $this->assertTrue($lazy->hasField('renamed'));
        $this->assertFalse($lazy->hasField('other'));
        $this->assertNull($lazy->findField('unknown'));
        $this->assertSame('The name', $lazy->getField('name')->description);
        $this->assertSame('upper', $lazy->getField('name')->args[0]->name);
        $this->assertSame((string) $eager->getField('id')->getType(), (string) $lazy->getField('id')->getType());
        $lazy->assertValid();
    }

    public function testFieldConfigsAreOnlyTurnedIntoDefinitionsWhenUsed(): void
    {
        $resolver = new TypeResolver();
        $resolver->addSolution('Foo', fn () => new ObjectType([
            'name' => 'Foo',
            'fields' => fn () => [
                'used' => ['type' => Type::string()],
                // would throw if its definition was built
                'unused' => ['type' => Type::string(), 'args' => 'not an array'],
            ],
        ]));

        /** @var ObjectType $type */
        $type = $resolver->resolve('Foo');

        $this->assertTrue($type->hasField('unused'));
        $this->assertSame('used', $type->getField('used')->name);
    }

    /**
     * Whatever a type accepts as fields gives the same fields once wrapped.
     */
    #[DataProvider('provideFields')]
    public function testAnyKindOfFieldsGivesTheSameType(callable $fields): void
    {
        $describe = static function (callable $fields): array {
            try {
                return (new ObjectType(['name' => 'Foo', 'fields' => $fields]))->getFieldNames();
            } catch (Throwable $e) {
                return [$e::class, $e->getMessage()];
            }
        };

        $this->assertSame($describe($fields), $describe(LazyFields::wrap($fields)));
    }

    public static function provideFields(): iterable
    {
        yield 'map' => [fn () => ['a' => ['type' => Type::string()], 'b' => ['type' => Type::int()]]];
        yield 'list of named fields' => [fn () => [['name' => 'a', 'type' => Type::string()], ['name' => 'b', 'type' => Type::int()]]];
        yield 'name differing from the key' => [fn () => ['x' => ['name' => 'a', 'type' => Type::string()]]];
        yield 'explicit null name' => [fn () => ['a' => ['name' => null, 'type' => Type::string()]]];
        yield 'types and definitions' => [fn () => ['a' => Type::string(), 'b' => new FieldDefinition(['name' => 'b', 'type' => Type::int()])]];
        yield 'already lazy field' => [fn () => ['a' => fn () => ['type' => Type::string()]]];
        yield 'generator' => [function () {
            yield 'a' => ['type' => Type::string()];
            yield 'b' => ['type' => Type::string()];
        }];
        yield 'generator repeating its keys' => [function () {
            yield from [['name' => 'a', 'type' => Type::string()], ['name' => 'b', 'type' => Type::string()]];
            yield from [['name' => 'c', 'type' => Type::string()]];
        }];
        yield 'not iterable' => [fn () => null];
        yield 'numeric name' => [fn () => ['1' => ['type' => Type::string()]]];
        yield 'list without names' => [fn () => [['type' => Type::string()]]];
    }

    public function testUnwrapKeepsEveryField(): void
    {
        $fields = (function () {
            yield from [['name' => 'a'], fn () => ['name' => 'b']];
            yield from [['name' => 'c']];
            yield 'd' => fn () => ['type' => 'String'];
        })();

        $this->assertSame([['name' => 'a'], ['name' => 'b'], ['name' => 'c'], 'd' => ['type' => 'String']], LazyFields::unwrap($fields));
    }

    public function testRestoreGivesBackWhatWasWrapped(): void
    {
        $fields = fn () => ['a' => ['type' => Type::string()]];
        $wrapper = LazyFields::wrap($fields);

        $this->assertNotSame($fields, $wrapper);
        $this->assertSame($fields, LazyFields::restore($wrapper));
        $this->assertSame($fields, LazyFields::restore($fields));
        $this->assertSame(['a' => []], LazyFields::restore(['a' => []]));

        $invokable = new class() {
            public function __invoke(): array
            {
                return [];
            }
        };
        $this->assertSame($invokable, LazyFields::restore(LazyFields::wrap($invokable)));
    }

    /**
     * A type instance outliving the type resolver (kept in a static property, while the kernel is booted
     * again in the same process) is loaded once per resolver: listeners must find its fields as they
     * left them, not the deferred ones.
     */
    public function testATypeLoadedTwiceIsDecoratedTwice(): void
    {
        $type = new ObjectType(['name' => 'Shared', 'fields' => fn () => ['a' => ['type' => Type::string()]]]);
        $resolverMap = new class() extends ResolverMap {
            protected function map(): array
            {
                return ['Shared' => ['a' => fn () => 'from the map']];
            }
        };

        foreach (['first kernel', 'second kernel'] as $kernel) {
            $seen = null;
            $listener = new TypeDecoratorListener(new ArgumentFactory(Argument::class));
            $listener->addSchemaResolverMaps('default', [$resolverMap]);
            $dispatcher = new EventDispatcher();
            $dispatcher->addListener(Events::TYPE_LOADED, function (TypeLoadedEvent $event) use (&$seen): void {
                /** @var ObjectType $loaded */
                $loaded = $event->getType();
                $fieldsConfig = $loaded->config['fields'];
                $this->assertIsCallable($fieldsConfig);
                $seen = $fieldsConfig();
            }, 10);
            $dispatcher->addListener(Events::TYPE_LOADED, [$listener, 'onTypeLoaded']);

            $resolver = new TypeResolver();
            $resolver->setDispatcher($dispatcher);
            $resolver->setCurrentSchemaName('default');
            $resolver->addSolution('Shared', fn () => $type);

            $this->assertSame($type, $resolver->resolve('Shared'), $kernel);
            // plain field configs for the listeners
            $this->assertIsArray($seen, $kernel);
            $this->assertIsArray($seen['a'], $kernel);
            // deferred ones for the type
            $fieldsConfig = $type->config['fields'];
            $this->assertIsCallable($fieldsConfig, $kernel);
            $fields = $fieldsConfig();
            $this->assertIsArray($fields, $kernel);
            $this->assertInstanceOf(Closure::class, $fields['a'], $kernel);
            $this->assertIsCallable($fields['a']()['resolve'], $kernel);
        }
    }

    public function testNonClosureFieldsAreLeftUntouched(): void
    {
        $fields = ['a' => ['type' => Type::string()]];
        $resolver = new TypeResolver();
        $resolver->addSolution('Foo', fn () => new ObjectType(['name' => 'Foo', 'fields' => $fields]));

        /** @var ObjectType $type */
        $type = $resolver->resolve('Foo');

        $this->assertSame($fields, $type->config['fields']);
    }

    /**
     * A type usually builds its fields in a closure bound to itself: wrapping that closure must not keep
     * the type alive once nothing else refers to it (it did on PHP < 8.3 with a static map).
     */
    public function testAWrappedTypeIsFreedOnceNothingRefersToIt(): void
    {
        $type = new class() {
            /** @var array<string, mixed> */
            public array $config = [];

            public function __construct()
            {
                $this->config['fields'] = LazyFields::wrap(fn (): array => ['name' => ['type' => $this]]);
            }
        };
        $reference = WeakReference::create($type);

        unset($type);
        gc_collect_cycles();

        $this->assertNull($reference->get());
    }
}
