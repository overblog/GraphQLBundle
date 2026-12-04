<?php

declare(strict_types=1);

namespace Overblog\GraphQLBundle\ExpressionLanguage;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\ExpressionLanguage\ExpressionFunctionProviderInterface;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage as BaseExpressionLanguage;
use Symfony\Component\ExpressionLanguage\Lexer;
use Symfony\Component\ExpressionLanguage\SyntaxError;
use Symfony\Component\ExpressionLanguage\Token;

use function array_merge;
use function strlen;
use function substr;

final class ExpressionLanguage extends BaseExpressionLanguage
{
    // TODO (murtukov): make names conditional
    public const KNOWN_NAMES = ['value', 'args', 'context', 'info', 'object', 'validator', 'errors', 'childrenComplexity', 'typeName', 'fieldName'];
    public const EXPRESSION_TRIGGER = '@=';

    /**
     * Size of the parser cache when none is configured.
     */
    private const MAX_CACHED_EXPRESSIONS = 256;

    public array $globalNames = [];

    /**
     * @param iterable<ExpressionFunctionProviderInterface> $providers
     */
    public function __construct(?CacheItemPoolInterface $cache = null, iterable $providers = [])
    {
        // The default cache of the component keeps every parsed expression for as long as this object
        // lives. Types are generated from thousands of expressions on big schemas, nearly all of them
        // different: only the most recently used ones are worth keeping.
        // @phpstan-ignore-next-line (providers are an array before Symfony 6.1)
        parent::__construct($cache ?? new ArrayAdapter(0, true, 0, self::MAX_CACHED_EXPRESSIONS), $providers);
    }

    public function addGlobalName(string $index, string $name): void
    {
        $this->globalNames[$index] = $name;
    }

    public function getGlobalNames(): array
    {
        return array_values($this->globalNames);
    }

    /**
     * @param string|Expression $expression
     * @param array             $names
     */
    public function compile($expression, $names = []): string
    {
        return parent::compile($expression, array_merge($names, $this->globalNames));
    }

    /**
     * Checks if expression string containst specific variable.
     *
     * Argument can be either an Expression object or a string with or
     * without a prefix
     *
     * @param string            $name       - name of the searched variable (needle)
     * @param string|Expression $expression - expression to search in (haystack)
     *
     * @throws SyntaxError
     */
    public static function expressionContainsVar(string $name, $expression): bool
    {
        foreach (static::extractExpressionVarNames($expression) as $varName) {
            if ($name === $varName) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param string|Expression $expression - expression to search in (haystack)
     *
     * @throws SyntaxError
     */
    public static function extractExpressionVarNames($expression): iterable
    {
        if ($expression instanceof Expression) {
            $expression = $expression->__toString();
        } elseif (self::stringHasTrigger($expression)) {
            $expression = self::unprefixExpression($expression);
        }

        /** @var string $expression */
        $stream = (new Lexer())->tokenize($expression);
        $current = &$stream->current;
        $isProperty = false;
        $varNames = [];

        while (!$stream->isEOF()) {
            if ('.' === $current->value) {
                $isProperty = true;
            } elseif (Token::NAME_TYPE === $current->type) {
                if (!$isProperty) {
                    $name = $current->value;
                    // Also check that it's not a function's name
                    $stream->next();
                    if ('(' !== $current->value) {
                        $varNames[] = $name;
                    }
                    continue;
                }
                $isProperty = false;
            }

            $stream->next();
        }

        return $varNames;
    }

    /**
     * Checks if value is a string and has the expression trigger prefix.
     *
     * @param mixed $value
     */
    public static function isStringWithTrigger($value): bool
    {
        if (is_string($value)) {
            return self::stringHasTrigger($value);
        }

        return false;
    }

    /**
     * Checks if a string has the expression trigger prefix.
     */
    public static function stringHasTrigger(string $maybeExpression): bool
    {
        return str_starts_with($maybeExpression, self::EXPRESSION_TRIGGER);
    }

    /**
     * Removes the expression trigger prefix from a string. If no prefix found,
     * returns the initial string.
     *
     * @param string $expression - String expression with a trigger prefix
     *
     * @return string
     */
    public static function unprefixExpression(string $expression)
    {
        $string = substr($expression, strlen(self::EXPRESSION_TRIGGER)) ?: '';

        return '' !== $string ? $string : $expression;
    }
}
