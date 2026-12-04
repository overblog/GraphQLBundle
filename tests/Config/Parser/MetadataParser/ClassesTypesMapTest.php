<?php

declare(strict_types=1);

namespace Overblog\GraphQLBundle\Tests\Config\Parser\MetadataParser;

use ArrayAccess;
use ArrayObject;
use Countable;
use Overblog\GraphQLBundle\Config\Parser\MetadataParser\ClassesTypesMap;
use PHPUnit\Framework\TestCase;
use stdClass;

use function array_keys;

final class ClassesTypesMapTest extends TestCase
{
    public function testResolveTypeReturnsTheFirstRegisteredTypeOfAClass(): void
    {
        $map = $this->createMap();

        $this->assertSame('Thing', $map->resolveType(stdClass::class));
        $this->assertSame('ThingInput', $map->resolveType(stdClass::class, ['input']));
        $this->assertSame('Thing', $map->resolveType(stdClass::class, ['input', 'type']));
        $this->assertNull($map->resolveType(stdClass::class, ['enum']));
        $this->assertNull($map->resolveType(self::class));
        $this->assertSame(ArrayObject::class, $map->resolveClass('List'));
        $this->assertNull($map->resolveClass('Fake'));
    }

    public function testSearchOnlyLooksAtTheRequestedKindInRegistrationOrder(): void
    {
        $map = $this->createMap();
        $seen = [];

        $found = $map->searchClassesMapBy(function (string $gqlType, array $config) use (&$seen): bool {
            $seen[] = $gqlType;

            return ArrayAccess::class !== $config['class'];
        }, 'interface');

        $this->assertSame(['Countable', 'ArrayAccess', 'Traversable'], $seen);
        $this->assertSame(
            ['Countable' => ['class' => Countable::class, 'type' => 'interface'], 'Traversable' => ['class' => 'Traversable', 'type' => 'interface']],
            $found
        );
        $this->assertSame([], $map->searchClassesMapBy(fn () => true, 'union'));
        $this->assertSame(['Thing', 'List'], array_keys($map->searchClassesMapBy(fn () => true, 'type')));
    }

    public function testOverwrittenTypeKeepsItsPosition(): void
    {
        $map = $this->createMap();

        // "Thing" becomes an interface of another class: it is still the first entry of the map
        $map->addClassType('Thing', ArrayObject::class, 'interface');

        $this->assertSame(['Thing', 'ThingInput', 'Countable', 'List', 'ArrayAccess', 'Traversable'], array_keys($map->classesToArray()));
        $this->assertSame(['Thing', 'Countable', 'ArrayAccess', 'Traversable'], array_keys($map->searchClassesMapBy(fn () => true, 'interface')));
        $this->assertSame(['List'], array_keys($map->searchClassesMapBy(fn () => true, 'type')));
        $this->assertSame('ThingInput', $map->resolveType(stdClass::class));
        $this->assertSame('Thing', $map->resolveType(ArrayObject::class));
        $this->assertSame('List', $map->resolveType(ArrayObject::class, ['type']));
    }

    private function createMap(): ClassesTypesMap
    {
        $map = new ClassesTypesMap();
        $map->addClassType('Thing', stdClass::class, 'type');
        $map->addClassType('ThingInput', stdClass::class, 'input');
        $map->addClassType('Countable', Countable::class, 'interface');
        $map->addClassType('List', ArrayObject::class, 'type');
        $map->addClassType('ArrayAccess', ArrayAccess::class, 'interface');
        $map->addClassType('Traversable', 'Traversable', 'interface');

        return $map;
    }
}
