<?php

declare(strict_types=1);

namespace Overblog\GraphQLBundle\Definition;

use Closure;
use ReflectionFunction;

use function array_key_exists;
use function is_array;
use function is_callable;
use function is_iterable;
use function is_string;

/**
 * Defers the creation of field definitions until a field is actually used.
 *
 * Without it, the first access to any field of a type builds the definition objects (and
 * arguments) of all its fields. With PHP-FPM this is paid on every request, which is
 * significant for root types with dozens of fields while a query only uses a few of them.
 */
final class LazyFields
{
    /**
     * @param callable(): mixed $fields
     */
    public static function wrap(callable $fields): Closure
    {
        // what the wrapper was created from is only kept by the wrapper itself (see restore()): a static
        // map would keep every wrapped type alive on PHP < 8.3, as the original closure usually binds the type
        return static function () use ($fields) {
            $resolved = $fields();

            if (!is_iterable($resolved)) {
                // reported by the type, as without the wrapper
                return $resolved;
            }

            $lazyFields = [];
            foreach ($resolved as $name => $field) {
                if (!is_string($name)) {
                    // a list of fields carrying their names: there is no name to defer a field under
                    $lazyFields[] = $field;
                } elseif (is_array($field) && (!array_key_exists('name', $field) || $field['name'] === $name)) {
                    // only plain "name => config array" entries can be deferred safely
                    $lazyFields[$name] = static fn (): array => $field;
                } else {
                    $lazyFields[$name] = $field;
                }
            }

            return $lazyFields;
        };
    }

    /**
     * Gives back what wrap() was called with. Anything else is returned as it is.
     *
     * @param mixed $fields
     *
     * @return mixed
     */
    public static function restore($fields)
    {
        if (!$fields instanceof Closure) {
            return $fields;
        }

        $closure = new ReflectionFunction($fields);
        if (self::class !== $closure->getClosureScopeClass()?->getName()) {
            return $fields;
        }

        // the wrapper is the only closure of this class that captures "fields"
        $captured = $closure->getStaticVariables();

        return array_key_exists('fields', $captured) && is_callable($captured['fields']) ? $captured['fields'] : $fields;
    }

    /**
     * Gives back plain field configs from a (possibly lazy) list of fields.
     *
     * @param iterable<mixed> $fields
     *
     * @return array<mixed>
     */
    public static function unwrap(iterable $fields): array
    {
        $plainFields = [];
        foreach ($fields as $name => $field) {
            if ($field instanceof Closure) {
                $field = $field();
            }

            if (is_string($name)) {
                $plainFields[$name] = $field;
            } else {
                $plainFields[] = $field;
            }
        }

        return $plainFields;
    }
}
