<?php

declare(strict_types=1);

namespace Overblog\GraphQLBundle\Tests\Resolver;

use GraphQL\Type\Definition\ObjectType;
use Overblog\GraphQLBundle\Definition\ConfigProcessor;
use Overblog\GraphQLBundle\Definition\GraphQLServices;
use Overblog\GraphQLBundle\Definition\Type\GeneratedTypeInterface;

/**
 * Has the constructor of the types written by the type generator.
 */
final class GeneratedStubType extends ObjectType implements GeneratedTypeInterface
{
    // the constructor of a generated type, which does not need all of its arguments
    // @phpstan-ignore-next-line
    public function __construct(ConfigProcessor $configProcessor, GraphQLServices $services)
    {
        parent::__construct($configProcessor->process(['name' => 'Stub', 'fields' => []]));
    }
}
