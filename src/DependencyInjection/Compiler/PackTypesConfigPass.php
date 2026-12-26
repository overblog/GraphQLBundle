<?php

declare(strict_types=1);

namespace Overblog\GraphQLBundle\DependencyInjection\Compiler;

use Overblog\GraphQLBundle\Generator\TypeGenerator;
use Overblog\GraphQLBundle\Generator\TypesConfigPacker;
use Symfony\Component\DependencyInjection\Argument\ArgumentInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\ParameterNotFoundException;

use function is_array;
use function is_string;
use function preg_match;
use function str_contains;

/**
 * Hands the processed types configuration to the type generator in a packed form, instead of the
 * "overblog_graphql_types.config" parameter.
 *
 * The ConfigParserPass does it right away whenever it can (see self::pack()), the configuration is
 * then never a parameter. Otherwise this pass runs once the parameters are resolved and every pass
 * of the bundle (and usual application passes) had access to the parameter, and removes it from
 * the container that gets dumped.
 */
final class PackTypesConfigPass implements CompilerPassInterface
{
    private const PARAMETER = 'overblog_graphql_types.config';
    private const EXPOSE_PARAMETER = 'overblog_graphql.expose_types_config_parameter';

    /**
     * @see \Symfony\Component\DependencyInjection\ParameterBag\EnvPlaceholderParameterBag::get()
     */
    private const ENV_PLACEHOLDER_PATTERN = '/env_[a-f0-9]{16}_\w+_[a-f0-9]{32}/i';

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter(self::PARAMETER)) {
            return;
        }

        $config = $container->getParameter(self::PARAMETER);

        if (is_array($config)) {
            self::pack($container, $config, true);
        }
    }

    /**
     * Replaces the types configuration parameter by a packed argument of the type generator.
     *
     * Nothing is changed (and false returned) when the parameter was asked for, when something else
     * than the generator of the bundle relies on it, or when the configuration can not be packed:
     *  - it refers to a parameter that does not exist (yet)
     *  - it depends on environment variables, the container dumper has to see those
     *
     * @param bool $resolved whether the configuration went through the resolution of the parameter bag
     *
     * @internal
     */
    public static function pack(ContainerBuilder $container, array $config, bool $resolved): bool
    {
        if (!$container->hasDefinition(TypeGenerator::class)) {
            return false;
        }

        // the parameter is kept unless the application opts out (without the setting, as before)
        if (!$container->hasParameter(self::EXPOSE_PARAMETER) || $container->getParameter(self::EXPOSE_PARAMETER)) {
            return false;
        }

        $placeholder = '%'.self::PARAMETER.'%';
        $generator = $container->getDefinition(TypeGenerator::class);
        $argument = $generator->getArguments()[0] ?? null;

        // the generator was customized, or something else relies on the parameter: leave everything as is
        if ($placeholder !== $argument && !TypesConfigPacker::isPacked($argument)) {
            return false;
        }
        if (self::isUsed($container, $generator, $placeholder)) {
            return false;
        }

        $bag = $container->getParameterBag();
        $chunks = TypesConfigPacker::serializeChunks($config);

        if (!$resolved && self::contains($chunks, '%')) {
            // What the parameter bag does when it resolves a parameter: "%foo%" placeholders, then
            // escaped percent signs. Done here, the configuration does not depend on being a parameter.
            try {
                $config = $bag->unescapeValue($bag->resolveValue($config));
            } catch (ParameterNotFoundException $e) {
                // not defined at this point of the compilation: left to the parameter bag
                return false;
            }
            $chunks = TypesConfigPacker::serializeChunks($config);
        }

        // Placeholders of environment variables are replaced when the container is dumped, in what
        // the dumper can see. They carry the prefix of the bag that created them, which is not
        // necessarily the one of the container: recognized by their format.
        foreach ($chunks as $serialized) {
            if (str_contains($serialized, 'env_') && preg_match(self::ENV_PLACEHOLDER_PATTERN, $serialized)) {
                return false;
            }
        }

        $generator->replaceArgument(0, TypesConfigPacker::encode($chunks));
        $bag->remove(self::PARAMETER);

        return true;
    }

    /**
     * @param list<string> $chunks
     */
    private static function contains(array $chunks, string $needle): bool
    {
        foreach ($chunks as $serialized) {
            if (str_contains($serialized, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether something else than the type generator refers to the parameter.
     */
    private static function isUsed(ContainerBuilder $container, Definition $generator, string $placeholder): bool
    {
        foreach ($container->getDefinitions() as $definition) {
            if ($definition !== $generator && self::uses($definition, $placeholder)) {
                return true;
            }
        }

        foreach ($container->getAutoconfiguredInstanceof() as $definition) {
            if (self::uses($definition, $placeholder)) {
                return true;
            }
        }

        foreach ($container->getParameterBag()->all() as $name => $value) {
            if (self::PARAMETER !== $name && self::uses($value, $placeholder)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param mixed $value
     */
    private static function uses($value, string $placeholder): bool
    {
        if (is_string($value)) {
            return $value === $placeholder;
        }

        if (is_array($value)) {
            foreach ($value as $item) {
                if (self::uses($item, $placeholder)) {
                    return true;
                }
            }

            return false;
        }

        if ($value instanceof ArgumentInterface) {
            return self::uses($value->getValues(), $placeholder);
        }

        if ($value instanceof Definition) {
            return self::uses($value->getArguments(), $placeholder)
                || self::uses($value->getProperties(), $placeholder)
                || self::uses($value->getMethodCalls(), $placeholder)
                || self::uses($value->getFactory(), $placeholder)
                || self::uses($value->getConfigurator(), $placeholder)
                || self::uses($value->getBindings(), $placeholder)
                || self::uses($value->getInstanceofConditionals(), $placeholder);
        }

        return false;
    }
}
