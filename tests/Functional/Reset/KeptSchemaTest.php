<?php

declare(strict_types=1);

namespace Overblog\GraphQLBundle\Tests\Functional\Reset;

use Overblog\GraphQLBundle\Tests\Functional\TestCase;

/**
 * A long-running runtime keeps the kernel and resets its services before the next request
 * (Kernel::boot() does it when a booted kernel handles another main request).
 */
final class KeptSchemaTest extends TestCase
{
    public function testAKeptSchemaAnswersTheNextRequests(): void
    {
        $query = 'query { user { friends(first: 2) { totalCount edges { node { name } } } } }';
        $client = static::createClient(['test_case' => 'connection']);
        $client->disableReboot();

        $first = static::sendRequest($client, $query, true);
        $this->assertArrayNotHasKey('errors', $first);

        // the schema of this test app is not resettable: it is kept, and so are its types
        $this->assertSame($first, static::sendRequest($client, $query, true));
        $this->assertSame($first, static::sendRequest($client, $query, true));
    }
}
