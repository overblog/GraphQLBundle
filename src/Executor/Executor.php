<?php

declare(strict_types=1);

namespace Overblog\GraphQLBundle\Executor;

use Closure;
use GraphQL\Error\Error;
use GraphQL\Executor\ExecutionResult;
use GraphQL\Executor\Promise\PromiseAdapter;
use GraphQL\GraphQL;
use GraphQL\Language\AST\DocumentNode;
use GraphQL\Language\AST\FragmentDefinitionNode;
use GraphQL\Language\AST\OperationDefinitionNode;
use GraphQL\Language\Parser;
use GraphQL\Language\Source;
use GraphQL\Type\Schema;
use GraphQL\Utils\AST;
use GraphQL\Utils\TypeInfo;
use GraphQL\Validator\DocumentValidator;
use GraphQL\Validator\QueryValidationContext;
use GraphQL\Validator\Rules\DisableIntrospection;
use GraphQL\Validator\Rules\QueryComplexity;
use GraphQL\Validator\Rules\QueryDepth;
use GraphQL\Validator\Rules\QuerySecurityRule;
use GraphQL\Validator\Rules\ValidationRule;
use Overblog\GraphQLBundle\Definition\Type\ExtensibleSchema;
use Overblog\GraphQLBundle\Executor\Promise\PromiseAdapterInterface;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

use function array_slice;
use function func_get_args;
use function hash;
use function is_array;
use function method_exists;
use function min;
use function sprintf;
use function strlen;
use function substr;

final class Executor implements ExecutorInterface
{
    /**
     * Entry of a document that came once: it is only stored when it comes again, so that documents
     * sent a single time (values written in the document instead of variables) do not fill the pool.
     */
    private const SEEN_ONCE = 1;

    /**
     * Entry of a document that is not stored: it cannot be parsed, is not valid, or is not only made
     * of operations and fragments.
     */
    private const NOT_CACHEABLE = 0;

    /**
     * Seconds the two entries above are kept: how long a document has to come again to be stored.
     */
    private const MARKER_LIFETIME = 600;

    /**
     * @var CacheItemPoolInterface|Closure|null
     */
    private $documentCache;
    private string $cacheNamespace;
    private bool $cacheValidation;
    private ?int $cacheLifetime;
    private int $maxDocumentLength;
    private ?LoggerInterface $logger;

    /**
     * @var (Closure(DisableIntrospection): bool)|null
     */
    private static ?Closure $introspectionIsDisabled = null;

    /**
     * @param CacheItemPoolInterface|(Closure(): CacheItemPoolInterface)|null $documentCache   when set, parsed documents are cached between requests
     * @param string                                                          $cacheNamespace  must change whenever the schemas may have changed; validation is not cached without it
     * @param bool                                                            $cacheValidation also skip the validation rules that only depend on the schema for cached documents
     */
    public function __construct(
        $documentCache = null,
        string $cacheNamespace = '',
        bool $cacheValidation = true,
        ?int $cacheLifetime = null,
        int $maxDocumentLength = 16384,
        ?LoggerInterface $logger = null
    ) {
        $this->documentCache = $documentCache instanceof CacheItemPoolInterface || $documentCache instanceof Closure ? $documentCache : null;
        $this->cacheNamespace = $cacheNamespace;
        $this->cacheValidation = $cacheValidation;
        $this->cacheLifetime = $cacheLifetime;
        $this->maxDocumentLength = $maxDocumentLength;
        $this->logger = $logger;
    }

    /**
     * {@inheritdoc}
     */
    public function execute(
        PromiseAdapter $promiseAdapter,
        Schema $schema,
        string $requestString,
        $rootValue = null,
        $contextValue = null,
        $variableValues = null,
        $operationName = null,
        ?callable $fieldResolver = null,
        ?array $validationRules = null
    ): ExecutionResult {
        if (!method_exists($promiseAdapter, 'wait')) {
            throw new RuntimeException(
                sprintf(
                    'PromiseAdapter should be an object instantiating "%s" or "%s" with a "wait" method.',
                    PromiseAdapterInterface::class,
                    PromiseAdapter::class
                )
            );
        }

        if (null === $this->documentCache
            || strlen($requestString) > $this->maxDocumentLength
            || null === $pool = $this->getPool()
        ) {
            return $promiseAdapter->wait(GraphQL::promiseToExecute(...func_get_args()));
        }

        // What validation says is only reused for the rules registered globally, and for a schema built
        // by the bundle in a known version of the application.
        $schemaName = $schema instanceof ExtensibleSchema ? $schema->getName() : null;
        $cacheValidation = $this->cacheValidation && null === $validationRules && null !== $schemaName && '' !== $this->cacheNamespace;

        $schemaRules = null;
        $requestRules = [];
        $idleComplexity = null;
        $mode = 'parsed';
        if ($cacheValidation) {
            [$schemaRules, $requestRules, $idleComplexity, $rulesKey] = self::splitRules(DocumentValidator::allRules());
            $mode = "validated\0".$schemaName."\0".$rulesKey;
        }

        try {
            // 64 characters, the length every pool has to accept
            $item = $pool->getItem('ogb_'.substr(hash('sha256', $this->cacheNamespace."\0".$mode."\0".$requestString), 0, 60));
            $cached = $item->isHit() ? $item->get() : null;
        } catch (Throwable $e) {
            $this->report('The GraphQL document cache could not be read.', $e);

            return $promiseAdapter->wait(GraphQL::promiseToExecute(...func_get_args()));
        }

        // Documents are stored as plain arrays (AST::toArray): unlike node objects, which drag the
        // whole token chain along, they are small, cheap to fetch and are hydrated lazily.
        $document = null;
        if (is_array($cached)) {
            try {
                $document = AST::fromArray($cached);
            } catch (Throwable $e) {
                // corrupted or incompatible entry
            }

            if (!$document instanceof DocumentNode || !isset($document->definitions)) {
                // stored again below
                $document = null;
                $cached = self::SEEN_ONCE;
            }
        }

        $fromCache = null !== $document;
        if (!$fromCache) {
            if (self::SEEN_ONCE !== $cached) {
                if (self::NOT_CACHEABLE !== $cached) {
                    $this->save($pool, $item, self::SEEN_ONCE, true);
                }

                return $promiseAdapter->wait(GraphQL::promiseToExecute(...func_get_args()));
            }

            // Only a document that passes the rules depending on the schema is stored, also when what they
            // say is not reused (it may then depend on the user): invalid documents stay out of the pool.
            $document = self::parse($schema, $requestString, $schemaRules ?? self::splitRules(DocumentValidator::allRules())[0]);
            if (null === $document) {
                // whatever is wrong with it is reported the usual way
                $this->save($pool, $item, self::NOT_CACHEABLE, true);

                return $promiseAdapter->wait(GraphQL::promiseToExecute(...func_get_args()));
            }

            $this->save($pool, $item, AST::toArray($document), false);
        }

        if ($cacheValidation) {
            if (null !== $idleComplexity) {
                // not asked to check anything, it still describes the last document it was given
                $idleComplexity->setRawVariableValues($variableValues);
                $idleComplexity->getVisitor(new QueryValidationContext($schema, $document, new TypeInfo($schema)));
            }

            // the rules depending on the schema only said yes to this document: the other ones are left
            $validationRules = $requestRules;
        }

        $result = $promiseAdapter->wait(GraphQL::promiseToExecute(
            $promiseAdapter,
            $schema,
            $document,
            $rootValue,
            $contextValue,
            $variableValues,
            $operationName,
            $fieldResolver,
            $validationRules,
            ...array_slice(func_get_args(), 9)
        ));

        if ($fromCache && $result instanceof ExecutionResult && [] !== $result->errors) {
            self::restoreSource($result->errors, $requestString);
        }

        return $result;
    }

    private function getPool(): ?CacheItemPoolInterface
    {
        if ($this->documentCache instanceof Closure) {
            // The pool is only created when a document is executed. One that cannot be created (APCu
            // on the command line, ...) must not prevent from executing documents.
            try {
                $pool = ($this->documentCache)();
                $this->documentCache = $pool instanceof CacheItemPoolInterface ? $pool : null;
            } catch (Throwable $e) {
                $this->documentCache = null;
                $this->report('The GraphQL document cache is not available, documents are not cached.', $e);
            }
        }

        return $this->documentCache instanceof CacheItemPoolInterface ? $this->documentCache : null;
    }

    /**
     * @param mixed $value
     */
    private function save(CacheItemPoolInterface $pool, CacheItemInterface $item, $value, bool $marker): void
    {
        $lifetime = $this->cacheLifetime;
        if ($marker) {
            $lifetime = null === $lifetime ? self::MARKER_LIFETIME : min(self::MARKER_LIFETIME, $lifetime);
        }

        try {
            $item->set($value);
            if (null !== $lifetime) {
                $item->expiresAfter($lifetime);
            }
            $pool->save($item);
        } catch (Throwable $e) {
            $this->report('The GraphQL document cache could not be written.', $e);
        }
    }

    private function report(string $message, Throwable $e): void
    {
        if (null !== $this->logger) {
            $this->logger->warning($message, ['exception' => $e]);
        }
    }

    /**
     * The document to store for a request string, null when it is not to be stored.
     *
     * @param array<ValidationRule> $schemaRules rules the document has to pass
     */
    private static function parse(Schema $schema, string $requestString, array $schemaRules): ?DocumentNode
    {
        try {
            $document = Parser::parse(new Source($requestString, 'GraphQL'));

            foreach ($document->definitions as $definition) {
                // a type system definition has no place in a request: left to validation, every time
                if (!$definition instanceof OperationDefinitionNode && !$definition instanceof FragmentDefinitionNode) {
                    return null;
                }
            }

            if ([] !== DocumentValidator::validate($schema, $document, $schemaRules)) {
                return null;
            }

            return $document;
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * Nodes hydrated from the cache know their position but not their source, which errors
     * need to compute their locations (line / column). Give it back before errors get formatted.
     *
     * @param array<Error> $errors
     */
    private static function restoreSource(array $errors, string $requestString): void
    {
        $source = new Source($requestString, 'GraphQL');

        foreach ($errors as $error) {
            foreach ($error->getNodes() ?? [] as $node) {
                if (null !== $node->loc && null === $node->loc->source) {
                    $node->loc->source = $source;
                }
            }
        }
    }

    /**
     * Splits the validation rules into the ones whose result only depends on the schema and the
     * document, and the ones that have to run on every request: the query complexity (it depends on
     * the variables) and the rules graphql-php does not come with (they may depend on anything).
     *
     * Returns the rules depending on the schema only, the other ones, the query complexity rule when
     * it has nothing to check, and what identifies the first ones.
     *
     * @param array<ValidationRule> $rules
     *
     * @return array{0: list<ValidationRule>, 1: list<ValidationRule>, 2: QueryComplexity|null, 3: string}
     */
    private static function splitRules(array $rules): array
    {
        $defaultRules = DocumentValidator::defaultRules();
        $schemaRules = [];
        $requestRules = [];
        $idleComplexity = null;
        $key = '';

        foreach ($rules as $rule) {
            $class = $rule::class;

            if (($defaultRules[$class] ?? null) === $rule) {
                $schemaRules[] = $rule;
                $key .= '|'.$class;
            } elseif (QueryDepth::class === $class) {
                /** @var QueryDepth $rule */
                if (QuerySecurityRule::DISABLED !== $rule->getMaxQueryDepth()) {
                    $schemaRules[] = $rule;
                    $key .= '|depth:'.$rule->getMaxQueryDepth();
                }
            } elseif (DisableIntrospection::class === $class) {
                self::$introspectionIsDisabled ??= Closure::bind(
                    static fn (DisableIntrospection $rule): bool => $rule->isEnabled(),
                    null,
                    DisableIntrospection::class
                );

                /** @var DisableIntrospection $rule */
                if ((self::$introspectionIsDisabled)($rule)) {
                    $schemaRules[] = $rule;
                    $key .= '|no-introspection';
                }
            } elseif (QueryComplexity::class === $class) {
                /** @var QueryComplexity $rule */
                if (QuerySecurityRule::DISABLED !== $rule->getMaxQueryComplexity()) {
                    $requestRules[] = $rule;
                } else {
                    $idleComplexity = $rule;
                }
            } else {
                $requestRules[] = $rule;
            }
        }

        return [$schemaRules, $requestRules, $idleComplexity, $key];
    }
}
