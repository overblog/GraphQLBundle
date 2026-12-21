<?php

declare(strict_types=1);

namespace Overblog\GraphQLBundle\Resolver;

use GraphQL\Executor\Promise\Adapter\SyncPromise;
use GraphQL\Executor\Promise\Promise;
use GraphQL\Executor\Promise\PromiseAdapter;
use GraphQL\Type\Definition\ListOfType;
use GraphQL\Type\Definition\ResolveInfo;
use Overblog\GraphQLBundle\Error\UserError;
use Overblog\GraphQLBundle\Error\UserWarning;
use Overblog\GraphQLBundle\Relay\Connection\Output\Connection;

use function call_user_func_array;
use function count;
use function is_iterable;

final class AccessResolver
{
    private PromiseAdapter $promiseAdapter;

    public function __construct(PromiseAdapter $promiseAdapter)
    {
        $this->promiseAdapter = $promiseAdapter;
    }

    /**
     * @return Promise|mixed|Connection
     */
    public function resolve(callable $accessChecker, callable $resolveCallback, array $resolveArgs = [], bool $useStrictAccess = false)
    {
        if ($useStrictAccess || self::isMutationRootField($resolveArgs[3])) {
            return $this->checkAccessForStrictMode($accessChecker, $resolveCallback, $resolveArgs);
        }

        $resultOrPromise = call_user_func_array($resolveCallback, $resolveArgs);

        if ($this->isThenable($resultOrPromise)) {
            return $this->createPromise(
                $resultOrPromise,
                fn ($result) => $this->processFilter($result, $accessChecker, $resolveArgs)
            );
        }

        return $this->processFilter($resultOrPromise, $accessChecker, $resolveArgs);
    }

    private static function isMutationRootField(ResolveInfo $info): bool
    {
        return 'mutation' === $info->operation->operation && $info->parentType === $info->schema->getMutationType();
    }

    /**
     * @return Promise|mixed
     */
    private function checkAccessForStrictMode(callable $accessChecker, callable $resolveCallback, array $resolveArgs = [])
    {
        $promiseOrHasAccess = $this->hasAccess($accessChecker, $resolveArgs);
        $callback = function ($hasAccess) use ($resolveArgs, $resolveCallback) {
            if (true === $hasAccess) {
                return call_user_func_array($resolveCallback, $resolveArgs);
            }

            $exceptionClassName = self::isMutationRootField($resolveArgs[3]) ? UserError::class : UserWarning::class;
            throw new $exceptionClassName('Access denied to this field.');
        };

        if ($this->isThenable($promiseOrHasAccess)) {
            return $this->createPromise($promiseOrHasAccess, $callback);
        }

        return $callback($promiseOrHasAccess);
    }

    /**
     * @param iterable|object|Connection $result
     *
     * @return Promise|Connection|iterable|object
     */
    private function processFilter($result, callable $accessChecker, array $resolveArgs)
    {
        /** @var ResolveInfo $resolveInfo */
        $resolveInfo = $resolveArgs[3];

        if (is_iterable($result) && $resolveInfo->returnType instanceof ListOfType) {
            return $this->filterList($result, $accessChecker, $resolveArgs);
        }

        if ($result instanceof Connection) {
            return $this->filterConnection($result, $accessChecker, $resolveArgs);
        }

        $accessOrPromise = $this->hasAccess($accessChecker, $resolveArgs, $result);

        if ($this->isThenable($accessOrPromise)) {
            return $this->createPromise($accessOrPromise, static function ($hasAccess) use ($result) {
                if (!$hasAccess) {
                    throw new UserWarning('Access denied to this field.');
                }

                return $result;
            });
        }

        if (!$accessOrPromise) {
            throw new UserWarning('Access denied to this field.');
        }

        return $result;
    }

    /**
     * @param iterable<int|string, mixed> $result
     *
     * @return iterable<int|string, mixed>|Promise
     */
    private function filterList(iterable $result, callable $accessChecker, array $resolveArgs)
    {
        $keys = [];
        $objects = [];
        $accesses = [];
        $hasPromise = false;

        foreach ($result as $key => $object) {
            $keys[] = $key;
            $objects[] = $object;
            $accessOrPromise = $this->hasAccess($accessChecker, $resolveArgs, $object);
            if ($this->isThenable($accessOrPromise)) {
                $hasPromise = true;
                $accessOrPromise = $this->createPromise($accessOrPromise);
            }
            $accesses[] = $accessOrPromise;
        }

        $apply = static function (array $accesses) use ($result, $keys, $objects) {
            foreach ($accesses as $position => $hasAccess) {
                $result[$keys[$position]] = $hasAccess ? $objects[$position] : null; // @phpstan-ignore-line
            }

            return $result;
        };

        if (!$hasPromise) {
            return $apply($accesses);
        }

        return $this->createPromise($this->promiseAdapter->all($accesses), $apply);
    }

    private function filterConnection(Connection $result, callable $accessChecker, array $resolveArgs): Connection|Promise
    {
        $edges = [];
        $nodes = [];
        $accesses = [];
        $hasPromise = false;

        foreach ($result->getEdges() as $edge) {
            $index = count($edges);
            $node = $edge->getNode();
            $edges[$index] = $edge;
            $nodes[$index] = $node;
            $accessOrPromise = $this->hasAccess($accessChecker, $resolveArgs, $node);
            if ($this->isThenable($accessOrPromise)) {
                $hasPromise = true;
                $accessOrPromise = $this->createPromise($accessOrPromise);
            }
            $accesses[$index] = $accessOrPromise;
        }

        $apply = static function (array $accesses) use ($result, $edges, $nodes): Connection {
            foreach ($edges as $index => $edge) {
                $edge->setNode($accesses[$index] ? $nodes[$index] : null);
            }

            return $result;
        };

        if (!$hasPromise) {
            return $apply($accesses);
        }

        return $this->createPromise($this->promiseAdapter->all($accesses), $apply);
    }

    /**
     * @param mixed $object
     *
     * @return mixed
     */
    private function hasAccess(callable $accessChecker, array $resolveArgs = [], $object = null)
    {
        $resolveArgs[] = $object;
        $accessOrPromise = $accessChecker(...$resolveArgs);

        return $accessOrPromise;
    }

    /**
     * @param mixed $object
     */
    private function isThenable($object): bool
    {
        $object = $this->extractAdoptedPromise($object);

        return $this->promiseAdapter->isThenable($object) || $object instanceof SyncPromise;
    }

    /**
     * @param mixed $object
     *
     * @return SyncPromise|mixed|\React\Promise\Promise
     */
    private function extractAdoptedPromise($object)
    {
        if ($object instanceof Promise) {
            $object = $object->adoptedPromise;
        }

        return $object;
    }

    /**
     * @param mixed $promise
     */
    private function createPromise($promise, ?callable $onFulfilled = null): Promise
    {
        return $this->promiseAdapter->then(
            new Promise($this->extractAdoptedPromise($promise), $this->promiseAdapter),
            $onFulfilled
        );
    }
}
