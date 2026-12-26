<?php

declare(strict_types=1);

namespace Overblog\GraphQLBundle\Resolver;

use Closure;
use GraphQL\Type\Definition\Type;
use Overblog\GraphQLBundle\Definition\Builder\TypeFactory;
use Overblog\GraphQLBundle\Event\Events;
use Overblog\GraphQLBundle\Event\TypeLoadedEvent;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

use function array_keys;
use function sprintf;

class TypeResolver extends AbstractResolver
{
    /**
     * @var array<string, array<array-key, Type|null>> schema name ("" without one) => alias => type
     */
    private array $cache = [];
    private ?string $currentSchemaName = null;

    /**
     * @var array<string, bool> schema name => whether the schema is built again after a reset
     */
    private array $resettableSchemas = [];
    private EventDispatcherInterface $dispatcher;
    private bool $ignoreUnresolvableException = false;

    public function setDispatcher(EventDispatcherInterface $dispatcher): void
    {
        $this->dispatcher = $dispatcher;
    }

    public function setCurrentSchemaName(?string $currentSchemaName): void
    {
        $this->currentSchemaName = $currentSchemaName;
    }

    public function getCurrentSchemaName(): ?string
    {
        return $this->currentSchemaName;
    }

    /**
     * Whether a schema is built again after a reset. One that is not keeps its types too: it holds them, and
     * graphql-php only accepts the instance it knows for a type name.
     */
    public function setSchemaResettable(string $schemaName, bool $resettable): void
    {
        $this->resettableSchemas[$schemaName] = $resettable;
    }

    public function setIgnoreUnresolvableException(bool $ignoreUnresolvableException): void
    {
        $this->ignoreUnresolvableException = $ignoreUnresolvableException;
    }

    /**
     * Registers the generated types: they are instantiated by the type factory when first needed.
     *
     * @param Closure(): TypeFactory $typeFactory returns the type factory, so that it is only created with the first type
     * @param array<string, string>  $classes     type alias => generated class
     */
    public function setGeneratedTypes(Closure $typeFactory, array $classes): void
    {
        $this->setSolutionsFromFactory(
            static fn (string $class): Type => $typeFactory()->create($class),
            $classes,
            ['generated' => true]
        );
    }

    /**
     * @param mixed $solution
     */
    protected function onLoadSolution($solution): void
    {
        if (isset($this->dispatcher)) {
            // @phpstan-ignore-next-line (only for Symfony 4.4)
            $this->dispatcher->dispatch(new TypeLoadedEvent($solution, $this->currentSchemaName), Events::TYPE_LOADED);
        }
    }

    /**
     * @param string $alias
     */
    public function resolve($alias): ?Type
    {
        if (null === $alias) {
            return null;
        }

        $schemaName = $this->currentSchemaName ?? '';

        if (!isset($this->cache[$schemaName][$alias])) {
            $type = $this->baseType($alias);
            $this->cache[$schemaName][$alias] = $type;
            if (isset($type->name) && $type->name !== $alias) {
                $this->cache[$schemaName][$type->name] = $type;
            }
        }

        return $this->cache[$schemaName][$alias];
    }

    private function baseType(string $alias): ?Type
    {
        $type = $this->getSolution($alias);
        if (null === $type && !$this->ignoreUnresolvableException) {
            throw new UnresolvableException(
                sprintf('Could not find type with alias "%s". Did you forget to define it?', $alias)
            );
        }

        return $type;
    }

    public function reset(): void
    {
        parent::reset();

        // A schema kept over the reset (not resettable) keeps the types it got, every other one gets types built
        // again for the next request.
        foreach (array_keys($this->cache) as $schemaName) {
            if ($this->resettableSchemas[$schemaName] ?? true) {
                unset($this->cache[$schemaName]);
            }
        }
    }

    protected function supportedSolutionClass(): ?string
    {
        return Type::class;
    }
}
