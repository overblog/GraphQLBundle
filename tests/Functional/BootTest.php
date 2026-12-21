<?php

declare(strict_types=1);

namespace Overblog\GraphQLBundle\Tests\Functional;

use Overblog\GraphQLBundle\Connection\__DEFINITIONS__\QueryType;

use function class_exists;

final class BootTest extends TestCase
{
    public function testBootAppKernel(): void
    {
        $kernel = $this->createKernel();
        $kernel->boot();

        $this->assertTrue($kernel->isBooted());
    }

    public function testBootDoesNotInstantiateTheTypeGenerator(): void
    {
        // the first boot builds the container and compiles the types, which needs the generator
        $kernel = $this->createKernel(['test_case' => 'connection']);
        $kernel->boot();
        $kernel->shutdown();

        $kernel = $this->createKernel(['test_case' => 'connection']);
        $kernel->boot();
        $container = $kernel->getContainer();

        $this->assertFalse($container->initialized('overblog_graphql.cache_compiler'));
        $this->assertTrue(class_exists(QueryType::class));
        $this->assertFalse($container->initialized('overblog_graphql.cache_compiler'));

        $kernel->shutdown();
    }
}
