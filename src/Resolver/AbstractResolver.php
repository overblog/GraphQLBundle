<?php

declare(strict_types=1);

namespace Overblog\GraphQLBundle\Resolver;

use Psr\Container\ContainerInterface;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

use function array_key_exists;
use function array_keys;
use function array_replace;
use function count;

abstract class AbstractResolver implements FluentResolverInterface, ResetInterface
{
    /**
     * Factories of the solutions registered at runtime with addSolution().
     */
    private array $solutionsFactory = [];
    /**
     * Solutions registered at runtime with addSolution(), once loaded. Cleared on reset.
     */
    private array $solutions = [];
    /**
     * @var array<string> alias => solution id
     */
    private array $aliases = [];
    private array $solutionOptions = [];

    /**
     * Solutions known at container compile time. They are described by constant arrays (shared
     * through opcache, no per request cost) and instantiated on demand through a service locator.
     */
    private ?ContainerInterface $solutionsLocator = null;

    /**
     * @var list<ContainerInterface> locators of earlier registrations, when solutions are registered more than once
     */
    private array $previousSolutionsLocators = [];

    /**
     * @var array<string, array<string, mixed>> solution id => options (the "id" option is the service id)
     */
    private array $lazySolutionOptions = [];

    /**
     * @var array<string, mixed> already loaded lazy solutions, cleared on reset
     */
    private array $lazySolutions = [];

    /**
     * Registers all the solutions known at compile time in a single call.
     *
     * As with addSolution(), the last registration of an id or of an alias wins: solutions registered
     * before are kept, unless one of the given ones has the same id.
     *
     * @param ContainerInterface                  $locator service locator, indexed by the "id" option
     * @param array<string, array<string, mixed>> $options solution id => options
     * @param array<string, string>               $aliases alias => solution id
     *
     * @return $this
     */
    public function setSolutionsLocator(ContainerInterface $locator, array $options, array $aliases = []): self
    {
        if ([] !== $this->solutionsFactory || [] !== $this->lazySolutions) {
            foreach ($options as $id => $solutionOptions) {
                unset($this->solutionsFactory[$id], $this->solutions[$id], $this->solutionOptions[$id], $this->lazySolutions[$id]);
            }
        }

        if (null !== $this->solutionsLocator) {
            $this->previousSolutionsLocators[] = $this->solutionsLocator;
            $options = array_replace($this->lazySolutionOptions, $options);
        }

        $this->solutionsLocator = $locator;
        $this->lazySolutionOptions = $options;
        // keep the (immutable) compiled array untouched in the common case
        $this->aliases = [] === $this->aliases ? $aliases : array_replace($this->aliases, $aliases);

        return $this;
    }

    public function addSolution(string $id, callable $factory, array $aliases = [], array $options = []): self
    {
        $this->addAliases($id, $aliases);

        $this->solutionsFactory[$id] = $factory;
        unset($this->solutions[$id]);
        $this->solutionOptions[$id] = $options;

        return $this;
    }

    public function hasSolution(string $id): bool
    {
        $id = $this->aliases[$id] ?? $id;

        return isset($this->solutionsFactory[$id]) || isset($this->lazySolutionOptions[$id]);
    }

    /**
     * @return mixed
     */
    public function getSolution(string $id)
    {
        return $this->loadSolution($id);
    }

    public function getSolutions(): array
    {
        return $this->loadSolutions();
    }

    public function getSolutionAliases(string $id): array
    {
        return array_keys($this->aliases, $id);
    }

    public function getAliases(): array
    {
        return $this->aliases;
    }

    /**
     * @return mixed
     */
    public function getSolutionOptions(string $id)
    {
        $id = $this->aliases[$id] ?? $id;

        return $this->solutionOptions[$id] ?? $this->lazySolutionOptions[$id] ?? [];
    }

    /**
     * Forgets the loaded solutions: the next request asks their factories, or the service locator, again.
     * Services that are not shared (the generated types) are created anew, so that a schema rebuilt after
     * the reset gets types built for that request.
     */
    public function reset(): void
    {
        $this->solutions = [];
        $this->lazySolutions = [];
    }

    /**
     * @param mixed $solution
     */
    protected function onLoadSolution($solution): void
    {
    }

    /**
     * @return mixed
     */
    private function loadSolution(string $id)
    {
        $id = $this->aliases[$id] ?? $id;

        // asked with the resolved id: a subclass can override hasSolution() to hide a solution
        if (!$this->hasSolution($id)) {
            return null;
        }

        // runtime registered solutions take precedence over compiled ones
        if (isset($this->solutionsFactory[$id])) {
            if (isset($this->solutions[$id]) || array_key_exists($id, $this->solutions)) {
                return $this->solutions[$id];
            }
            $this->solutions[$id] = $solution = ($this->solutionsFactory[$id])();
            $this->onLoadSolution($solution);

            return $solution;
        }

        if (isset($this->lazySolutions[$id]) || array_key_exists($id, $this->lazySolutions)) {
            return $this->lazySolutions[$id];
        }

        if (!isset($this->lazySolutionOptions[$id])) {
            return null;
        }

        $solution = $this->getSolutionsLocator($serviceId = $this->lazySolutionOptions[$id]['id'] ?? $id)->get($serviceId);

        // registered before it is announced, a solution may be asked for again while it is
        $this->lazySolutions[$id] = $solution;

        try {
            $this->onLoadSolution($solution);
        } catch (Throwable $e) {
            // not loaded: the next call must not hand out a solution nobody was told about
            unset($this->lazySolutions[$id]);

            throw $e;
        }

        return $solution;
    }

    /**
     * The locator a compiled solution comes from: the last one registered that knows it.
     */
    private function getSolutionsLocator(string $serviceId): ContainerInterface
    {
        /** @var ContainerInterface $locator */
        $locator = $this->solutionsLocator;

        if ([] !== $this->previousSolutionsLocators && !$locator->has($serviceId)) {
            for ($i = count($this->previousSolutionsLocators) - 1; $i >= 0; --$i) {
                if ($this->previousSolutionsLocators[$i]->has($serviceId)) {
                    return $this->previousSolutionsLocators[$i];
                }
            }
        }

        return $locator;
    }

    private function addAliases(string $id, array $aliases): void
    {
        foreach ($aliases as $alias) {
            $this->aliases[$alias] = $id;
        }
    }

    /**
     * @return mixed[]
     */
    private function loadSolutions(): array
    {
        $solutions = [];
        foreach ([...array_keys($this->lazySolutionOptions), ...array_keys($this->solutionsFactory)] as $name) {
            // an id can also be the alias of another solution, which is the one loaded (and returned) then
            $id = $this->aliases[$name] ?? (string) $name;
            if ($this->hasSolution($id)) {
                $solutions[$id] = $this->loadSolution((string) $name);
            }
        }

        return $solutions;
    }
}
