<?php

declare(strict_types=1);

namespace Overblog\GraphQLBundle\Tests\Generator;

use InvalidArgumentException;
use Overblog\GraphQLBundle\Generator\TypesConfigPacker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TypesConfigPackerTest extends TestCase
{
    public function testRoundTrip(): void
    {
        $config = [
            'Query' => [
                'type' => 'object',
                'class_name' => 'QueryType',
                'decorator' => false,
                'config' => [
                    'description' => "Multi\nline \"quoted\" \0 binary and unicode: \u{1F680}",
                    'fields' => [
                        'answer' => ['type' => 'Int!', 'resolve' => '@=query("answer", args)', 'args' => ['precision' => ['type' => 'Float', 'defaultValue' => 0.5]]],
                        'flags' => ['type' => '[Boolean]', 'defaultValue' => [true, false, null]],
                    ],
                ],
            ],
            42 => ['type' => 'enum', 'config' => ['values' => ['A' => ['value' => 1], 'B' => ['value' => '1']]]],
        ];

        $packed = TypesConfigPacker::pack($config);

        $this->assertMatchesRegularExpression('#^[zs]:[A-Za-z0-9+/=]+$#', $packed);
        $this->assertTrue(TypesConfigPacker::isPacked($packed));
        $this->assertSame($config, TypesConfigPacker::unpack($packed));

        $empty = TypesConfigPacker::pack([]);
        $this->assertTrue(TypesConfigPacker::isPacked($empty));
        $this->assertSame([], TypesConfigPacker::unpack($empty));
    }

    public function testTypesArePackedInIndependentChunks(): void
    {
        $config = [];
        for ($i = 0; $i < 2 * TypesConfigPacker::TYPES_PER_CHUNK + 1; ++$i) {
            $config['Type'.$i] = ['type' => 'object', 'class_name' => 'Type'.$i.'Type', 'config' => ['fields' => ['id' => ['type' => 'ID!']]]];
        }

        $packed = TypesConfigPacker::pack($config);

        $this->assertMatchesRegularExpression('#^[zs]:[A-Za-z0-9+/=]+(,[zs]:[A-Za-z0-9+/=]+){2}$#', $packed);
        $this->assertSame($config, TypesConfigPacker::unpack($packed));

        $sizes = [];
        $names = [];
        foreach (TypesConfigPacker::unpackChunks($packed) as $chunk) {
            $sizes[] = count($chunk);
            $names = array_merge($names, array_keys($chunk));
        }
        $this->assertSame([TypesConfigPacker::TYPES_PER_CHUNK, TypesConfigPacker::TYPES_PER_CHUNK, 1], $sizes);
        $this->assertSame(array_keys($config), $names);

        // what the passes look at before encoding
        $serialized = TypesConfigPacker::serializeChunks($config);
        $this->assertCount(3, $serialized);
        $this->assertSame($packed, TypesConfigPacker::encode($serialized));
        $this->assertSame(array_slice($config, 0, TypesConfigPacker::TYPES_PER_CHUNK, true), unserialize($serialized[0]));
    }

    #[DataProvider('notPackedValues')]
    public function testIsPacked(mixed $value): void
    {
        $this->assertFalse(TypesConfigPacker::isPacked($value));
    }

    public static function notPackedValues(): iterable
    {
        yield 'array' => [['Foo' => ['type' => 'object']]];
        yield 'null' => [null];
        yield 'empty string' => [''];
        yield 'parameter placeholder' => ['%overblog_graphql_types.config%'];
        yield 'unknown format' => ['x:AAAA'];
    }

    public function testPlainPayloadIsSupported(): void
    {
        $config = ['Foo' => ['type' => 'object']];

        $this->assertSame($config, TypesConfigPacker::unpack('s:'.base64_encode(serialize($config))));
    }

    public function testPackedConfigurationIsSmallerThanItsExport(): void
    {
        $config = [];
        for ($i = 0; $i < 200; ++$i) {
            $config['Type'.$i] = ['type' => 'object', 'class_name' => 'Type'.$i.'Type', 'config' => ['fields' => ['id' => ['type' => 'ID!'], 'name' => ['type' => 'String']]]];
        }

        $this->assertLessThan(strlen(var_export($config, true)) / 4, strlen(TypesConfigPacker::pack($config)));
    }

    #[DataProvider('corruptedPayloads')]
    public function testCorruptedPayload(string $packed): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The packed types configuration is corrupted.');

        TypesConfigPacker::unpack($packed);
    }

    public static function corruptedPayloads(): iterable
    {
        yield 'empty' => [''];
        yield 'unknown format' => ['x:'.base64_encode(serialize([]))];
        yield 'not base64' => ['s:***'];
        yield 'not deflated' => ['z:'.base64_encode('nope')];
        yield 'not serialized' => ['s:'.base64_encode('nope')];
        yield 'not an array' => ['s:'.base64_encode(serialize('string'))];
        yield 'corrupted chunk' => ['s:'.base64_encode(serialize(['Foo' => []])).',s:'.base64_encode('nope')];
        yield 'empty chunk' => ['s:'.base64_encode(serialize(['Foo' => []])).','];
    }
}
