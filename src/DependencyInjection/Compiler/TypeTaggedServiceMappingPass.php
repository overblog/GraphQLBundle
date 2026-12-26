<?php

declare(strict_types=1);

namespace Overblog\GraphQLBundle\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\Definition;

final class TypeTaggedServiceMappingPass extends TaggedServiceMappingPass
{
    public const TAG_NAME = 'overblog_graphql.type';

    /**
     * Method of the type resolver the generated types are registered with (see TypeGeneratorPass).
     */
    public const GENERATED_TYPES_METHOD = 'setGeneratedTypes';

    /**
     * A generated type has always won over a tagged type service using the same alias (it used to be
     * registered last): keep it that way now that generated types are not tagged services anymore.
     */
    protected function getReservedAliases(Definition $resolverDefinition): array
    {
        foreach ($resolverDefinition->getMethodCalls() as [$method, $arguments]) {
            if (self::GENERATED_TYPES_METHOD === $method) {
                return $arguments[1] ?? [];
            }
        }

        return [];
    }

    protected function getTagName(): string
    {
        return self::TAG_NAME;
    }

    protected function getResolverServiceID(): string
    {
        return 'overblog_graphql.type_resolver';
    }
}
