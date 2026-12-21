<?php

declare(strict_types=1);

namespace Overblog\GraphQLBundle\Config\Parser\MetadataParser;

final class ClassesTypesMap
{
    /**
     * @var array<string, array{class: string, type: string}>
     */
    private array $classesMap = [];

    /**
     * Reverse lookup of the classes map: class name => [GraphQL type name => kind], in registration order.
     *
     * @var array<string, array<string, string>>
     */
    private array $typesByClass = [];

    /**
     * The GraphQL type names per kind ("type", "interface", "enum"...), in registration order.
     *
     * @var array<string, array<string, true>>
     */
    private array $typesByKind = [];

    /**
     * @var array<string, array<string,string>>
     */
    private array $interfacesMap = [];

    public function hasType(string $gqlType): bool
    {
        return isset($this->classesMap[$gqlType]);
    }

    public function getType(string $gqlType): ?array
    {
        return $this->classesMap[$gqlType] ?? null;
    }

    /**
     * Add a class & a type to the map
     */
    public function addClassType(string $typeName, string $className, string $graphQLType): void
    {
        $isNew = !isset($this->classesMap[$typeName]);
        $this->classesMap[$typeName] = ['class' => $className, 'type' => $graphQLType];

        if ($isNew) {
            $this->typesByClass[$className][$typeName] = $graphQLType;
            $this->typesByKind[$graphQLType][$typeName] = true;

            return;
        }

        // An overwritten type keeps its position in the map: rebuild to resolve and search in the same order.
        $this->typesByClass = [];
        $this->typesByKind = [];
        foreach ($this->classesMap as $name => $config) {
            $this->typesByClass[$config['class']][$name] = $config['type'];
            $this->typesByKind[$config['type']][$name] = true;
        }
    }

    /**
     * Resolve the type associated with given class name
     */
    public function resolveType(string $className, array $filteredTypes = []): ?string
    {
        // Called for every guessed field and argument: must not scan the whole map.
        foreach ($this->typesByClass[$className] ?? [] as $gqlType => $type) {
            if (empty($filteredTypes) || in_array($type, $filteredTypes)) {
                return $gqlType;
            }
        }

        return null;
    }

    /**
     * Resolve the class name associated with given type
     */
    public function resolveClass(string $typeName): ?string
    {
        return $this->classesMap[$typeName]['class'] ?? null;
    }

    /**
     * Search the classes map for class by predicate.
     */
    public function searchClassesMapBy(callable $predicate, string $type): array
    {
        $classNames = [];
        // Called for every type without explicit interfaces (and every union without explicit types):
        // only the types of the requested kind are looked at, not the whole map.
        foreach ($this->typesByKind[$type] ?? [] as $gqlType => $_) {
            $config = $this->classesMap[$gqlType];

            if ($predicate($gqlType, $config)) {
                $classNames[$gqlType] = $config;
            }
        }

        return $classNames;
    }

    public function classesToArray(): array
    {
        return $this->classesMap;
    }

    /**
     * Add a type and its associated class to the interfaces map
     */
    public function addInterfaceType(string $interfaceType, string $graphqlType, string $className): void
    {
        if (!isset($this->interfacesMap[$interfaceType])) {
            $this->interfacesMap[$interfaceType] = [];
        }

        $this->interfacesMap[$interfaceType][$className] = $graphqlType;
    }

    public function interfacesToArray(): array
    {
        return $this->interfacesMap;
    }
}
