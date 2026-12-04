<?php

declare(strict_types=1);

namespace Overblog\GraphQLBundle\Tests\Functional\DocumentCache;

use Overblog\GraphQLBundle\Executor\Executor;
use Overblog\GraphQLBundle\Request\Executor as RequestExecutor;
use Overblog\GraphQLBundle\Tests\Functional\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;

use function array_filter;
use function array_map;
use function is_array;
use function json_decode;
use function unserialize;

final class DocumentCacheTest extends TestCase
{
    private const QUERY_WITH_LIMIT = 'query { user { friends(first: 1) { edges { node { name } } } } }';
    private const QUERY_WITHOUT_LIMIT = 'query { user { friends { edges { node { name } } } } }';

    protected function setUp(): void
    {
        parent::setUp();
        static::bootKernel(['test_case' => 'documentCache']);
    }

    public function testDocumentIsCachedAndResultIsStable(): void
    {
        $this->assertCount(0, $this->cachedDocuments());

        // stored when it comes a second time
        $first = static::executeGraphQLRequest(self::QUERY_WITH_LIMIT);
        $this->assertArrayNotHasKey('errors', $first);
        $this->assertCount(0, $this->cachedDocuments());

        $this->assertSame($first, static::executeGraphQLRequest(self::QUERY_WITH_LIMIT));
        $this->assertCount(1, $this->cachedDocuments());

        $this->assertSame($first, static::executeGraphQLRequest(self::QUERY_WITH_LIMIT));
        $this->assertCount(1, $this->cachedDocuments());
    }

    public function testVariableDependentRulesStillRunOnCacheHit(): void
    {
        $expected = ['errors' => [['message' => 'Max query complexity should be 10 but got 54.']]];

        // The document itself is valid, so it gets cached; the complexity rule must reject it every time.
        for ($i = 0; $i < 3; ++$i) {
            $this->assertSame($expected, static::executeGraphQLRequest(self::QUERY_WITHOUT_LIMIT));
        }
        $this->assertCount(1, $this->cachedDocuments());

        $query = 'query ($first: Int) { user { friends(first: $first) { edges { node { name } } } } }';
        for ($i = 0; $i < 3; ++$i) {
            $this->assertArrayNotHasKey('errors', static::executeGraphQLRequest($query, [], null, ['first' => 1]));
        }
        $this->assertCount(2, $this->cachedDocuments());

        // the same document, served from the cache, is too complex without the variable
        $this->assertSame($expected, static::executeGraphQLRequest($query));
        $this->assertArrayNotHasKey('errors', static::executeGraphQLRequest($query, [], null, ['first' => 1]));
    }

    public function testInvalidDocumentsAreNotCached(): void
    {
        foreach (['query { user { unknownField } }', 'query { user { '] as $query) {
            $first = static::executeGraphQLRequest($query);
            $this->assertArrayHasKey('errors', $first);
            $this->assertSame($first, static::executeGraphQLRequest($query));
            $this->assertSame($first, static::executeGraphQLRequest($query));
        }

        $this->assertCount(0, $this->cachedDocuments());
    }

    /**
     * Documents validated against the schemas of a build of the container are not reused by another one.
     */
    public function testTheBuildOfTheContainerIsTheNamespace(): void
    {
        $container = static::getContainer();
        /** @var RequestExecutor $requestExecutor */
        $requestExecutor = $container->get('overblog_graphql.request_executor');
        $executor = (fn () => $this->executor)->call($requestExecutor);

        $this->assertInstanceOf(Executor::class, $executor);
        $this->assertNotSame('', $container->getParameter('container.build_id'));
        $this->assertSame($container->getParameter('container.build_id'), (fn () => $this->cacheNamespace)->call($executor));
        // no field is hidden from anybody in this schema
        $this->assertTrue((fn () => $this->cacheValidation)->call($executor));
    }

    /**
     * A field hidden by a "public" expression exists for some users only: what validation said for one
     * of them must not be reused for another one.
     */
    public function testFieldsHiddenFromAUserAreStillRejectedForThisUser(): void
    {
        $testCase = 'documentCachePublic';
        $query = 'query { object { name privateData } }';
        $expected = ['data' => ['object' => ['name' => 'His name', 'privateData' => 'ThisIsPrivate']]];

        static::ensureKernelShutdown();
        static::bootKernel(['test_case' => $testCase]);
        /** @var FilesystemAdapter $pool */
        $pool = static::getContainer()->get('app.graphql_document_cache');
        $pool->clear();

        for ($i = 0; $i < 3; ++$i) {
            $this->assertResponse($query, $expected, self::USER_ADMIN, $testCase);
        }

        for ($i = 0; $i < 2; ++$i) {
            $response = json_decode((string) static::query($query, self::USER_RYAN, $testCase)->getResponse()->getContent(), true);
            $this->assertSame('Cannot query field "privateData" on type "ObjectWithPrivateField".', $response['errors'][0]['message']);
            $this->assertArrayNotHasKey('data', $response);
        }

        $this->assertResponse($query, $expected, self::USER_ADMIN, $testCase);

        // the document was served from the cache all along: only what validation says is not kept
        /** @var RequestExecutor $requestExecutor */
        $requestExecutor = static::getContainer()->get('overblog_graphql.request_executor');
        $executor = (fn () => $this->executor)->call($requestExecutor);
        $this->assertFalse((fn () => $this->cacheValidation)->call($executor));
        $documents = 0;
        foreach ((fn () => $this->scanHashDir($this->directory))->call($pool) as $file) {
            ++$documents;
        }
        $this->assertSame(1, $documents);
    }

    private function cachedDocuments(): array
    {
        /** @var ArrayAdapter $cache */
        $cache = static::getContainer()->get('app.graphql_document_cache');
        // the array adapter also tracks misses (as null values)
        $entries = array_map(static fn ($value) => null === $value ? null : unserialize($value), $cache->getValues());

        return array_filter($entries, static fn ($value) => is_array($value));
    }
}
