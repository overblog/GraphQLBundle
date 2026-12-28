<?php

declare(strict_types=1);

namespace Overblog\GraphQLBundle\Tests\Executor;

use GraphQL\Executor\ExecutionResult;
use GraphQL\Executor\Promise\Adapter\SyncPromiseAdapter;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;
use GraphQL\Type\Schema;
use GraphQL\Validator\DocumentValidator;
use GraphQL\Validator\QueryValidationContext;
use GraphQL\Validator\Rules\DisableIntrospection;
use GraphQL\Validator\Rules\QueryComplexity;
use GraphQL\Validator\Rules\QueryDepth;
use GraphQL\Validator\Rules\QuerySecurityRule;
use GraphQL\Validator\Rules\ValidationRule;
use Overblog\GraphQLBundle\Definition\Type\ExtensibleSchema;
use Overblog\GraphQLBundle\Executor\Executor;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\CacheItem;

use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function is_array;
use function microtime;
use function round;
use function str_repeat;
use function strlen;
use function unserialize;

final class ExecutorDocumentCacheTest extends TestCase
{
    private const QUERY = "query Q(\$name: String = \"world\") {\n  hello(name: \$name)\n  nested { leaf ...F }\n}\nfragment F on Nested { other @include(if: true) }";

    private ArrayAdapter $cache;
    private SyncPromiseAdapter $promiseAdapter;

    protected function setUp(): void
    {
        $this->cache = new ArrayAdapter();
        $this->promiseAdapter = new SyncPromiseAdapter();
    }

    protected function tearDown(): void
    {
        /** @var QueryDepth $queryDepth */
        $queryDepth = DocumentValidator::getRule(QueryDepth::class);
        $queryDepth->setMaxQueryDepth(QuerySecurityRule::DISABLED);
        /** @var QueryComplexity $queryComplexity */
        $queryComplexity = DocumentValidator::getRule(QueryComplexity::class);
        $queryComplexity->setMaxQueryComplexity(QuerySecurityRule::DISABLED);
        DocumentValidator::addRule(new DisableIntrospection(DisableIntrospection::DISABLED));
    }

    public function testSameResultWithAndWithoutCache(): void
    {
        $schema = $this->createSchema();
        $expected = $this->executeToArray(new Executor(), $schema, self::QUERY, ['name' => 'bob']);
        $this->assertSame(['data' => ['hello' => 'hello bob', 'nested' => ['leaf' => 'leaf', 'other' => 'other']]], $expected);

        $executor = new Executor($this->cache, 'ns');

        // a document is only stored when it comes a second time
        $this->assertSame($expected, $this->executeToArray($executor, $schema, self::QUERY, ['name' => 'bob']));
        $this->assertSame([1], array_values($this->entries()));
        $this->assertSame($expected, $this->executeToArray($executor, $schema, self::QUERY, ['name' => 'bob']));
        $this->assertCount(1, $this->cachedDocuments());

        // cache hits, including with other variables
        $this->assertSame($expected, $this->executeToArray($executor, $schema, self::QUERY, ['name' => 'bob']));
        $this->assertSame('hello world', $this->executeToArray($executor, $schema, self::QUERY)['data']['hello']);
        $this->assertCount(1, $this->entries());

        // every pool has to accept the key
        $this->assertMatchesRegularExpression('/^ogb_[0-9a-f]{60}$/', (string) array_keys($this->entries())[0]);
    }

    public function testValidationIsSkippedOnCacheHit(): void
    {
        $schema = $this->createSchema();
        $executor = new Executor($this->cache, 'ns');
        $query = '{ hello }';

        $this->warm($executor, $schema, $query);
        $this->assertSame(['data' => ['hello' => 'hello world']], $this->executeToArray($executor, $schema, $query));

        // "hello" does not exist in this schema: only a skipped validation lets the document through
        $otherSchema = (new ExtensibleSchema(['query' => new ObjectType(['name' => 'Query', 'fields' => ['bye' => Type::string()]])]))->setName('default');
        $this->assertSame(['data' => []], $this->executeToArray($executor, $otherSchema, $query));

        // ... which is why the namespace and the schema name are part of the key
        $otherExecutor = new Executor($this->cache, 'other-ns');
        $otherSchema->setName('other');
        for ($i = 0; $i < 3; ++$i) {
            $result = $this->execute($otherExecutor, $otherSchema->setName('default'), $query);
            $this->assertSame('Cannot query field "hello" on type "Query".', $result->errors[0]->getMessage());
            $result = $this->execute($executor, $otherSchema->setName('other'), $query);
            $this->assertSame('Cannot query field "hello" on type "Query".', $result->errors[0]->getMessage());
        }
    }

    public function testValidationIsNotCachedWhenDisabledOrNotApplicable(): void
    {
        $query = '{ hello }';
        $schema = $this->createSchema();
        $otherSchema = (new ExtensibleSchema(['query' => new ObjectType(['name' => 'Query', 'fields' => ['bye' => Type::string()]])]))->setName('default');

        // validation caching disabled: the parsed document is reused but still validated
        $executor = new Executor($this->cache, 'ns', false);
        $this->warm($executor, $schema, $query);
        $this->assertCount(1, $this->cachedDocuments());
        $this->assertSame([], $this->execute($executor, $schema, $query)->errors);
        $this->assertCount(1, $this->execute($executor, $otherSchema, $query)->errors);

        // nothing tells when the schemas change: same
        $executor = new Executor($this->cache);
        $this->warm($executor, $schema, $query);
        $this->assertCount(2, $this->cachedDocuments());
        $this->assertCount(1, $this->execute($executor, $otherSchema, $query)->errors);

        // schema not built by the bundle (no name): same
        $executor = new Executor($this->cache, 'ns2');
        $plainSchema = new Schema(['query' => new ObjectType(['name' => 'Query', 'fields' => ['hello' => ['type' => Type::string(), 'resolve' => fn () => 'hi']]])]);
        $this->warm($executor, $plainSchema, $query);
        $this->assertCount(3, $this->cachedDocuments());
        $this->assertCount(1, $this->execute($executor, new Schema(['query' => $otherSchema->getQueryType()]), $query)->errors);

        // explicit validation rules given by the caller: same
        $executor = new Executor($this->cache, 'ns3');
        $rules = DocumentValidator::defaultRules();
        for ($i = 0; $i < 3; ++$i) {
            $this->assertSame([], $executor->execute($this->promiseAdapter, $schema, $query, null, null, null, null, null, $rules)->errors);
        }
        $this->assertCount(4, $this->cachedDocuments());
        $this->assertCount(1, $executor->execute($this->promiseAdapter, $otherSchema, $query, null, null, null, null, null, $rules)->errors);
    }

    public function testInvalidDocumentsAreNotCached(): void
    {
        $schema = $this->createSchema();
        /** @var QueryComplexity $queryComplexity */
        $queryComplexity = DocumentValidator::getRule(QueryComplexity::class);
        $queryComplexity->setMaxQueryComplexity(1);

        foreach ([true, false] as $validation) {
            $executor = new Executor($this->cache, 'ns', $validation);

            // unknown field, syntax error, missing selection, over the complexity limit and unknown field
            foreach (['{ unknown }', '{ hello ', '{ nested }', '{ hello nested { leaf other unknown } }'] as $query) {
                $expected = $this->executeToArray(new Executor(), $schema, $query);
                $this->assertArrayHasKey('errors', $expected);

                for ($i = 0; $i < 4; ++$i) {
                    $this->assertSame($expected, $this->executeToArray($executor, $schema, $query), $query);
                }
            }
        }

        // They are all known not to be worth another look, with and without validation cached: a
        // document is only stored once it passed the rules that depend on the schema.
        $this->assertCount(8, array_filter($this->entries(), static fn ($value) => 0 === $value));
        $this->assertCount(0, $this->cachedDocuments());
        $this->assertCount(8, $this->entries());
    }

    /**
     * A request is made of operations and fragments. Anything else is left to validation, every time.
     */
    public function testDocumentsWithTypeSystemDefinitionsAreNotCached(): void
    {
        $schema = $this->createSchema();
        $query = '{ hello } extend schema { mutation: Mutation } type Mutation { noop: String }';
        $expected = $this->executeToArray(new Executor(), $schema, $query);
        $this->assertStringContainsString('not executable', $expected['errors'][0]['message']);

        foreach ([true, false] as $validation) {
            $executor = new Executor($this->cache, 'ns', $validation);
            for ($i = 0; $i < 4; ++$i) {
                $this->assertSame($expected, $this->executeToArray($executor, $schema, $query));
            }
        }

        $this->assertSame([0, 0], array_values($this->entries()));
    }

    public function testErrorLocationsArePreservedOnCacheHit(): void
    {
        $schema = $this->createSchema();
        $query = "{\n  hello\n    fail\n}";
        $expected = $this->executeToArray(new Executor(), $schema, $query);
        $this->assertSame([['line' => 3, 'column' => 5]], $expected['errors'][0]['locations']);

        $executor = new Executor($this->cache, 'ns');
        for ($i = 0; $i < 4; ++$i) {
            $this->assertSame($expected, $this->executeToArray($executor, $schema, $query));
        }
        $this->assertCount(1, $this->cachedDocuments());

        // variable coercion errors are located too
        $query = 'query ($name: String!) { hello(name: $name) }';
        $expected = $this->executeToArray(new Executor(), $schema, $query);
        $this->assertArrayHasKey('locations', $expected['errors'][0]);
        for ($i = 0; $i < 4; ++$i) {
            $this->assertSame($expected, $this->executeToArray($executor, $schema, $query));
        }
        $this->assertCount(2, $this->cachedDocuments());
    }

    public function testSecurityRulesArePartOfTheCacheKey(): void
    {
        $schema = $this->createSchema();
        $executor = new Executor($this->cache, 'ns');
        $deep = '{ nested { nested { nested { leaf } } } }';

        // validated and cached without depth limit
        $this->warm($executor, $schema, $deep);
        $this->assertSame([], $this->execute($executor, $schema, $deep)->errors);
        $this->assertCount(1, $this->cachedDocuments());

        // the limit changes the key: the document is validated again, rejected and not cached
        /** @var QueryDepth $queryDepth */
        $queryDepth = DocumentValidator::getRule(QueryDepth::class);
        $queryDepth->setMaxQueryDepth(1);
        for ($i = 0; $i < 4; ++$i) {
            $errors = $this->execute($executor, $schema, $deep)->errors;
            $this->assertCount(1, $errors);
            $this->assertSame(QueryDepth::maxQueryDepthErrorMessage(1, 2), $errors[0]->getMessage());
        }
        $this->assertCount(1, $this->cachedDocuments());

        // a document within the limit is cached under the limited key
        $this->warm($executor, $schema, '{ nested { leaf } }');
        $this->assertCount(2, $this->cachedDocuments());

        // no limit again: the first entry is back
        $queryDepth->setMaxQueryDepth(QuerySecurityRule::DISABLED);
        $this->assertSame([], $this->execute($executor, $schema, $deep)->errors);
        $this->assertCount(3, $this->entries());
    }

    public function testIntrospectionBeingDisabledIsPartOfTheCacheKey(): void
    {
        $schema = $this->createSchema();
        $executor = new Executor($this->cache, 'ns');
        $query = '{ __schema { queryType { name } } }';

        $this->warm($executor, $schema, $query);
        $this->assertSame([], $this->execute($executor, $schema, $query)->errors);

        DocumentValidator::addRule(new DisableIntrospection(DisableIntrospection::ENABLED));
        for ($i = 0; $i < 4; ++$i) {
            $errors = $this->execute($executor, $schema, $query)->errors;
            $this->assertCount(1, $errors);
            $this->assertSame(DisableIntrospection::introspectionDisabledMessage(), $errors[0]->getMessage());
        }

        // what was validated while it was forbidden is not served once it is allowed again, and conversely
        $this->warm($executor, $schema, '{ hello }');
        DocumentValidator::addRule(new DisableIntrospection(DisableIntrospection::DISABLED));
        $this->assertSame([], $this->execute($executor, $schema, $query)->errors);
        $this->assertCount(2, $this->cachedDocuments());
        $this->assertCount(3, $this->entries());
    }

    /**
     * The complexity of a document depends on the variables it comes with.
     */
    public function testQueryComplexityIsCheckedOnEveryRequest(): void
    {
        $schema = $this->createSchema();
        $executor = new Executor($this->cache, 'ns');
        $query = 'query ($count: Int = 1) { counted(count: $count) }';
        /** @var QueryComplexity $queryComplexity */
        $queryComplexity = DocumentValidator::getRule(QueryComplexity::class);
        $queryComplexity->setMaxQueryComplexity(10);

        $this->warm($executor, $schema, $query, ['count' => 2]);

        $this->assertSame(['data' => ['counted' => 5]], $this->executeToArray($executor, $schema, $query, ['count' => 5]));
        $this->assertSame(5, $queryComplexity->getQueryComplexity());

        $expected = $this->executeToArray(new Executor(), $schema, $query, ['count' => 50]);
        $this->assertSame(QueryComplexity::maxQueryComplexityErrorMessage(10, 50), $expected['errors'][0]['message']);
        $this->assertSame($expected, $this->executeToArray($executor, $schema, $query, ['count' => 50]));
        $this->assertSame(['data' => ['counted' => 1]], $this->executeToArray($executor, $schema, $query));
        $this->assertCount(1, $this->entries());
    }

    /**
     * Without a limit, the rule checks nothing: it still tells about the last document, as it always did.
     */
    public function testQueryComplexityWithoutLimitIsLeftInTheSameStateOnCacheHit(): void
    {
        $schema = $this->createSchema();
        $executor = new Executor($this->cache, 'ns');
        $query = 'query ($count: Int = 1) { counted(count: $count) }';
        /** @var QueryComplexity $queryComplexity */
        $queryComplexity = DocumentValidator::getRule(QueryComplexity::class);

        $this->warm($executor, $schema, $query, ['count' => 2]);

        // what another document left behind
        $queryComplexity->setMaxQueryComplexity(100);
        $this->execute(new Executor(), $schema, $query, ['count' => 7]);
        $this->assertSame(7, $queryComplexity->getQueryComplexity());
        $queryComplexity->setMaxQueryComplexity(QuerySecurityRule::DISABLED);

        $this->assertSame(['data' => ['counted' => 5]], $this->executeToArray($executor, $schema, $query, ['count' => 5]));
        $this->assertSame(0, $queryComplexity->getQueryComplexity());
        $this->assertSame(['count' => 5], $queryComplexity->getRawVariableValues());
    }

    public function testCustomRulesRunOnEveryRequest(): void
    {
        $rule = new class() extends ValidationRule {
            public int $calls = 0;

            public function getVisitor(QueryValidationContext $context): array
            {
                ++$this->calls;

                return [];
            }
        };
        // a rule of the application that looks like one that can be switched off
        $securityRule = new class() extends QuerySecurityRule {
            public int $calls = 0;

            public function getVisitor(QueryValidationContext $context): array
            {
                ++$this->calls;

                return [];
            }

            protected function isEnabled(): bool
            {
                return false;
            }
        };
        DocumentValidator::addRule($rule);
        DocumentValidator::addRule($securityRule);

        try {
            $schema = $this->createSchema();
            $executor = new Executor($this->cache, 'ns');
            for ($i = 1; $i <= 4; ++$i) {
                $this->assertSame([], $this->execute($executor, $schema, '{ hello }')->errors);
                $this->assertSame([$i, $i], [$rule->calls, $securityRule->calls]);
            }
            $this->assertCount(1, $this->cachedDocuments());
        } finally {
            DocumentValidator::removeRule($rule);
            DocumentValidator::removeRule($securityRule);
        }
    }

    public function testLongDocumentsAreNotCached(): void
    {
        $schema = $this->createSchema();
        $executor = new Executor($this->cache, 'ns', true, null, 64);
        $long = '{ hello '.str_repeat(' ', 56).'}';
        $short = '{ hello '.str_repeat(' ', 55).'}';
        $this->assertSame([65, 64], [strlen($long), strlen($short)]);

        $this->warm($executor, $schema, $long);
        $this->assertSame(['data' => ['hello' => 'hello world']], $this->executeToArray($executor, $schema, $long));
        $this->assertCount(0, $this->entries());

        $this->warm($executor, $schema, $short);
        $this->assertCount(1, $this->cachedDocuments());
    }

    public function testCorruptedCacheEntryFallsBackToParsing(): void
    {
        $schema = $this->createSchema();
        $executor = new Executor($this->cache, 'ns');
        $this->warm($executor, $schema, '{ hello }');
        $document = $this->cachedDocuments();
        $this->assertCount(1, $document);

        foreach ([['kind' => 'Nope'], ['kind' => 'Name', 'value' => 'hello'], ['kind' => 'Document'], 'garbage', 12.5] as $garbage) {
            $this->cache->save($this->cache->getItem((string) array_keys($document)[0])->set($garbage));

            $this->assertSame(['data' => ['hello' => 'hello world']], $this->executeToArray($executor, $schema, '{ hello }'));
            $this->assertSame(['data' => ['hello' => 'hello world']], $this->executeToArray($executor, $schema, '{ hello }'));
            // and the entry is a document again
            $this->assertEquals($document, $this->cachedDocuments());
        }
    }

    public function testEntriesExpire(): void
    {
        $schema = $this->createSchema();
        $pool = new RecordingArrayAdapter();

        $executor = new Executor($pool, 'ns', true, 3600);
        $this->warm($executor, $schema, '{ hello }');
        $this->execute($executor, $schema, '{ unknown }');
        $this->execute($executor, $schema, '{ unknown }');
        // seen once, the document, seen once, not valid
        $this->assertSame([1, 'document', 1, 0], $pool->saved);
        $this->assertSame([600, 3600, 600, 600], $pool->lifetimes);

        // the lifetime of the pool by default, and nothing outlives what was asked for
        $pool->saved = $pool->lifetimes = [];
        $this->warm(new Executor($pool, 'ns2'), $schema, '{ hello }');
        $this->warm(new Executor($pool, 'ns3', true, 30), $schema, '{ hello }');
        $this->assertSame([600, null, 30, 30], $pool->lifetimes);
    }

    /**
     * A pool that does not work must not prevent from executing documents.
     */
    public function testAFailingPoolIsNotInTheWay(): void
    {
        $schema = $this->createSchema();
        $expected = ['data' => ['hello' => 'hello world']];
        $logger = new class() extends AbstractLogger {
            public array $logs = [];

            /**
             * @param mixed             $level
             * @param string|Stringable $message
             */
            public function log($level, $message, array $context = []): void
            {
                $this->logs[] = [$level, (string) $message, $context['exception']->getMessage()];
            }
        };

        // it cannot be read
        $pool = new RecordingArrayAdapter();
        $pool->failOnRead = true;
        $executor = new Executor($pool, 'ns', true, null, 16384, $logger);
        $this->assertSame($expected, $this->executeToArray($executor, $schema, '{ hello }'));
        $this->assertSame([['warning', 'The GraphQL document cache could not be read.', 'Read failure.']], $logger->logs);

        // it cannot be written
        $logger->logs = [];
        $pool = new RecordingArrayAdapter();
        $pool->failOnWrite = true;
        $executor = new Executor($pool, 'ns', true, null, 16384, $logger);
        $this->assertSame($expected, $this->executeToArray($executor, $schema, '{ hello }'));
        $this->assertSame([['warning', 'The GraphQL document cache could not be written.', 'Write failure.']], $logger->logs);

        // it cannot be created: told once, never asked again
        $logger->logs = [];
        $creations = 0;
        $executor = new Executor(static function () use (&$creations): void {
            ++$creations;

            throw new RuntimeException('APCu is not enabled.');
        }, 'ns', true, null, 16384, $logger);
        for ($i = 0; $i < 3; ++$i) {
            $this->assertSame($expected, $this->executeToArray($executor, $schema, '{ hello }'));
        }
        $this->assertSame(1, $creations);
        $this->assertSame([['warning', 'The GraphQL document cache is not available, documents are not cached.', 'APCu is not enabled.']], $logger->logs);

        // and nobody has to listen
        $executor = new Executor(static fn () => throw new RuntimeException('APCu is not enabled.'), 'ns');
        $this->assertSame($expected, $this->executeToArray($executor, $schema, '{ hello }'));
    }

    public function testThePoolIsOnlyCreatedWhenADocumentIsExecuted(): void
    {
        $creations = 0;
        $executor = new Executor(function () use (&$creations): ArrayAdapter {
            ++$creations;

            return $this->cache;
        }, 'ns');
        $this->assertSame(0, $creations);

        $this->warm($executor, $this->createSchema(), '{ hello }');
        // counted by the closure, which phpstan does not follow
        // @phpstan-ignore-next-line
        $this->assertSame(1, $creations);
        $this->assertCount(1, $this->cachedDocuments());
    }

    /**
     * Executes a document until it is stored: it is the second time it comes.
     */
    private function warm(Executor $executor, Schema $schema, string $query, ?array $variables = null): void
    {
        $this->execute($executor, $schema, $query, $variables);
        $this->execute($executor, $schema, $query, $variables);
    }

    /**
     * What the pool holds. The array adapter also tracks misses (as null values): only real entries.
     */
    private function entries(): array
    {
        $entries = array_map(static fn ($value) => null === $value ? null : unserialize($value), $this->cache->getValues());

        return array_filter($entries, static fn ($value) => null !== $value);
    }

    private function cachedDocuments(): array
    {
        return array_filter($this->entries(), static fn ($value) => is_array($value));
    }

    private function execute(Executor $executor, Schema $schema, string $query, ?array $variables = null): ExecutionResult
    {
        return $executor->execute($this->promiseAdapter, $schema, $query, null, null, $variables);
    }

    /**
     * @return array<string, mixed>
     */
    private function executeToArray(Executor $executor, Schema $schema, string $query, ?array $variables = null): array
    {
        return $this->execute($executor, $schema, $query, $variables)->toArray();
    }

    private function createSchema(): ExtensibleSchema
    {
        $nested = null;
        $nested = new ObjectType([
            'name' => 'Nested',
            'fields' => function () use (&$nested) {
                return [
                    'leaf' => ['type' => Type::string(), 'resolve' => fn () => 'leaf'],
                    'other' => ['type' => Type::string(), 'resolve' => fn () => 'other'],
                    'nested' => ['type' => $nested, 'resolve' => fn () => []],
                ];
            },
        ]);

        $schema = new ExtensibleSchema([
            'query' => new ObjectType([
                'name' => 'Query',
                'fields' => [
                    'hello' => [
                        'type' => Type::string(),
                        'args' => ['name' => ['type' => Type::string(), 'defaultValue' => 'world']],
                        'resolve' => fn ($root, array $args) => 'hello '.$args['name'],
                    ],
                    'fail' => [
                        'type' => Type::string(),
                        'resolve' => function (): void {
                            throw new RuntimeException('failure');
                        },
                    ],
                    'nested' => ['type' => $nested, 'resolve' => fn () => []],
                    'counted' => [
                        'type' => Type::int(),
                        'args' => ['count' => ['type' => Type::int()]],
                        'complexity' => fn (int $childrenComplexity, array $args) => $args['count'],
                        'resolve' => fn ($root, array $args) => $args['count'],
                    ],
                ],
            ]),
        ]);

        return $schema->setName('default');
    }
}

/**
 * Tells what is saved and for how long, and fails on demand.
 */
final class RecordingArrayAdapter extends ArrayAdapter
{
    public array $saved = [];
    public array $lifetimes = [];
    public bool $failOnRead = false;
    public bool $failOnWrite = false;

    public function getItem(mixed $key): CacheItem
    {
        if ($this->failOnRead) {
            throw new RuntimeException('Read failure.');
        }

        return parent::getItem($key);
    }

    public function save(CacheItemInterface $item): bool
    {
        if ($this->failOnWrite) {
            throw new RuntimeException('Write failure.');
        }

        $expiry = ((array) $item)["\0*\0expiry"];
        $this->saved[] = is_array($item->get()) ? 'document' : $item->get();
        $this->lifetimes[] = null === $expiry ? null : (int) round($expiry - microtime(true));

        return parent::save($item);
    }
}
