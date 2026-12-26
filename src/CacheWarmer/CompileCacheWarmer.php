<?php

declare(strict_types=1);

namespace Overblog\GraphQLBundle\CacheWarmer;

use Overblog\GraphQLBundle\Generator\TypeGenerator;
use Symfony\Component\HttpKernel\CacheWarmer\CacheWarmerInterface;

use function is_dir;

final class CompileCacheWarmer implements CacheWarmerInterface
{
    private TypeGenerator $typeGenerator;
    private bool $compiled;

    /**
     * Output directories this instance already compiled the types into.
     *
     * @var array<string, true>
     */
    private array $warmedUp = [];

    public function __construct(TypeGenerator $typeGenerator, bool $compiled = true)
    {
        $this->typeGenerator = $typeGenerator;
        $this->compiled = $compiled;
    }

    /**
     * {@inheritdoc}
     */
    public function isOptional(): bool
    {
        return !$this->compiled;
    }

    /**
     * @return string[]
     */
    public function warmUp(string $cacheDir, ?string $buildDir = null): array
    {
        if ($this->compiled) {
            // use warm up cache dir if type generator cache dir not already explicitly declared
            $cacheBaseDir = $this->typeGenerator->getCacheBaseDir();

            if (null === $this->typeGenerator->getCacheDir()) {
                $this->typeGenerator->setCacheBaseDir($cacheDir);
            }

            // `cache:warmup` on an empty cache runs the mandatory warmers twice in the same process:
            // when the kernel boots with a fresh container, then again from the command itself.
            // Same container, same configuration, same directory: the second run has nothing to add.
            $outputDir = $this->typeGenerator->getCacheDirOrDefault();

            if (!isset($this->warmedUp[$outputDir]) || !is_dir($outputDir)) {
                $this->typeGenerator->compile(TypeGenerator::MODE_WRITE | TypeGenerator::MODE_OVERRIDE);
                $this->warmedUp[$outputDir] = true;
            }

            if (null !== $cacheBaseDir) {
                $this->typeGenerator->setCacheBaseDir($cacheBaseDir);
            }
        }

        return [];
    }
}
