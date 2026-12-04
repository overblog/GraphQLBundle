<?php

declare(strict_types=1);

namespace Overblog\GraphQLBundle\Tests\ExpressionLanguage;

use Overblog\GraphQLBundle\ExpressionLanguage\ExpressionLanguage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage as BaseExpressionLanguage;

final class ExpressionLanguageTest extends TestCase
{
    public function testDefaultParserCacheOnlyKeepsRecentExpressions(): void
    {
        $expressionLanguage = new ExpressionLanguage();

        for ($i = 0; $i < 300; ++$i) {
            $this->assertSame('('.$i.' + $value)', $expressionLanguage->compile($i.' + value', ['value']));
        }
        // parsed again once evicted, with the same result
        $this->assertSame('(0 + $value)', $expressionLanguage->compile('0 + value', ['value']));

        $cache = (new ReflectionProperty(BaseExpressionLanguage::class, 'cache'))->getValue($expressionLanguage);
        $this->assertInstanceOf(ArrayAdapter::class, $cache);
        $this->assertCount(256, $cache->getValues());
    }

    public function testConfiguredParserCacheIsUsedAsIs(): void
    {
        $cache = new ArrayAdapter();
        $expressionLanguage = new ExpressionLanguage($cache);

        for ($i = 0; $i < 300; ++$i) {
            $expressionLanguage->compile($i.' + value', ['value']);
        }

        $this->assertCount(300, $cache->getValues());
    }

    /**
     * @param Expression|string $expression
     */
    #[DataProvider('expressionContainsVarProvider')]
    public function testExpressionContainsVar($expression, bool $expectedResult): void
    {
        $result = ExpressionLanguage::expressionContainsVar('validator', $expression);

        $this->assertSame($expectedResult, $result);
    }

    /**
     * @param Expression|string $expression
     */
    #[DataProvider('extractExpressionVarNamesProvider')]
    public function testExtractExpressionVarNames($expression, array $expectedResult): void
    {
        $result = ExpressionLanguage::extractExpressionVarNames($expression);

        $this->assertSame($expectedResult, $result);
    }

    public static function expressionContainsVarProvider(): iterable
    {
        yield ["@=test('default', 15.6, validator)", true];
        yield ["@=validator('default', 15.6)", false];
        yield ["validator('default', validator(), 15.6)", false];
        yield [new Expression("validator('default', validator(), 15.6)"), false];
        yield [new Expression('validator'), true];
        yield ['toto.validator', false];
        yield ['toto . validator', false];
        yield ['toto.test && validator', true];
        yield ['toto . test && validator', true];
    }

    public static function extractExpressionVarNamesProvider(): iterable
    {
        yield ['@=a + b - c', ['a', 'b', 'c']];
        yield ['f()', []];
        yield ['a.c + b', ['a', 'b']];
        yield ['(a.c) + b - d', ['a', 'b', 'd']];
        yield ['a && b && c', ['a', 'b', 'c']];
    }
}
