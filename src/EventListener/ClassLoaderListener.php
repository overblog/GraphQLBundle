<?php

declare(strict_types=1);

namespace Overblog\GraphQLBundle\EventListener;

use Overblog\GraphQLBundle\Generator\TypeGenerator;

final class ClassLoaderListener
{
    private ?TypeGenerator $typeGenerator;
    private ?string $classMapFile;

    /**
     * When a class map file is given, the type generator service is not needed: this avoids
     * instantiating it (and its whole dependency graph) on every request.
     */
    public function __construct(?TypeGenerator $typeGenerator = null, ?string $classMapFile = null)
    {
        $this->typeGenerator = $typeGenerator;
        $this->classMapFile = $classMapFile;
    }

    public function load(): void
    {
        if (null !== $this->classMapFile) {
            TypeGenerator::loadClassMap($this->classMapFile);
        } elseif (null !== $this->typeGenerator) {
            $this->typeGenerator->loadClasses();
        }
    }
}
