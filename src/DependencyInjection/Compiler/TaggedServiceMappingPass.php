<?php

declare(strict_types=1);

namespace Overblog\GraphQLBundle\DependencyInjection\Compiler;

use InvalidArgumentException;
use Overblog\GraphQLBundle\Resolver\AbstractResolver;
use ReflectionMethod;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\ServiceLocatorTagPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

use function array_flip;
use function array_replace;
use function array_unique;
use function array_values;
use function is_a;
use function is_string;
use function method_exists;
use function sprintf;

abstract class TaggedServiceMappingPass implements CompilerPassInterface
{
    private function getTaggedServiceMapping(ContainerBuilder $container, string $tagName): array
    {
        $serviceMapping = [];

        $taggedServices = $container->findTaggedServiceIds($tagName, true);
        $isType = TypeTaggedServiceMappingPass::TAG_NAME === $tagName;

        foreach ($taggedServices as $id => $tags) {
            foreach ($tags as $attributes) {
                $this->checkRequirements($id, $attributes);
                $attributes = self::resolveAttributes($attributes, $id, !$isType);
                $solutionID = $id;

                if (!$isType && '__invoke' !== $attributes['method']) {
                    $solutionID = sprintf('%s::%s', $id, $attributes['method']);
                }

                if (!isset($serviceMapping[$solutionID])) {
                    $serviceMapping[$solutionID] = $attributes;
                }

                if (isset($attributes['alias']) && $solutionID !== $attributes['alias']) {
                    $serviceMapping[$solutionID]['aliases'][] = $attributes['alias'];
                }
            }
        }

        return $serviceMapping;
    }

    public function process(ContainerBuilder $container): void
    {
        $mapping = $this->getTaggedServiceMapping($container, $this->getTagName());
        $resolverDefinition = $container->findDefinition($this->getResolverServiceID());

        if (!self::supportsCompiledSolutions($container, $resolverDefinition, 'setSolutionsLocator')) {
            // Not the resolver of the bundle (decorated or replaced), or one that customizes how
            // solutions are added: it gets one call per solution, as it always did.
            foreach ($mapping as $solutionID => $attributes) {
                $attributes['aliases'] = array_unique($attributes['aliases']);

                $resolverDefinition->addMethodCall(
                    'addSolution',
                    [$solutionID, new ServiceClosureArgument(new Reference($attributes['id'])), $attributes['aliases'], $attributes]
                );
            }

            return;
        }

        // Instead of one "addSolution" call (closure + arrays) per solution on every request, the whole
        // mapping is dumped as constant arrays and the services are fetched lazily from a locator.
        $services = [];
        $options = [];
        $aliasesMap = [];
        $reservedAliases = $this->getReservedAliases($resolverDefinition);
        $reservedIDs = [] === $reservedAliases ? [] : array_flip($reservedAliases);

        foreach ($mapping as $solutionID => $attributes) {
            if (isset($reservedIDs[$solutionID])) {
                continue;
            }

            $attributes['aliases'] = array_values(array_unique($attributes['aliases']));
            $serviceID = $attributes['id'];

            $services[$serviceID] = new Reference($serviceID);
            $options[$solutionID] = $attributes;
            foreach ($attributes['aliases'] as $alias) {
                if (!isset($reservedAliases[$alias])) {
                    $aliasesMap[$alias] = $solutionID;
                }
            }
        }

        if ([] === $options) {
            return;
        }

        $resolverDefinition->addMethodCall(
            'setSolutionsLocator',
            [ServiceLocatorTagPass::register($container, $services), $options, $aliasesMap]
        );
    }

    /**
     * Whether a resolver takes all the solutions known at compile time in one call: it is the resolver
     * of the bundle, or extends it without changing what addSolution() does.
     *
     * @internal
     */
    public static function supportsCompiledSolutions(ContainerBuilder $container, Definition $resolverDefinition, string $method): bool
    {
        $class = $container->getParameterBag()->resolveValue($resolverDefinition->getClass());

        if (!is_string($class) || !is_a($class, AbstractResolver::class, true) || !method_exists($class, $method)) {
            return false;
        }

        return AbstractResolver::class === (new ReflectionMethod($class, 'addSolution'))->getDeclaringClass()->getName();
    }

    protected function checkRequirements(string $id, array $tag): void
    {
        if (isset($tag['alias']) && !is_string($tag['alias'])) {
            throw new InvalidArgumentException(
                sprintf('Service tagged "%s" must have valid "alias" argument.', $id)
            );
        }
    }

    private static function resolveAttributes(array $attributes, string $id, bool $withMethod): array
    {
        $default = ['id' => $id, 'aliases' => []];
        if ($withMethod) {
            $default['method'] = '__invoke';
        }
        $attributes = array_replace($default, $attributes);

        return $attributes;
    }

    /**
     * Aliases that must not be attributed to a tagged service, with the id of the solution they belong
     * to: a tagged service with that id is not registered either.
     *
     * @return array<string, string> alias => solution id
     */
    protected function getReservedAliases(Definition $resolverDefinition): array
    {
        return [];
    }

    abstract protected function getTagName(): string;

    abstract protected function getResolverServiceID(): string;
}
