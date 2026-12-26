<?php

declare(strict_types=1);

namespace Overblog\GraphQLBundle\Generator;

use Composer\Autoload\ClassLoader;
use Overblog\GraphQLBundle\Config\Processor;
use Overblog\GraphQLBundle\Event\SchemaCompiledEvent;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

use function file_exists;
use function file_put_contents;
use function is_string;
use function str_replace;
use function var_export;

final class TypeGenerator
{
    public const MODE_DRY_RUN = 1;
    public const MODE_MAPPING_ONLY = 2;
    public const MODE_WRITE = 4;
    public const MODE_OVERRIDE = 8;
    public const GRAPHQL_SERVICES = 'services';

    private static bool $classMapLoaded = false;
    /**
     * The processed configuration of all types, or its packed form (see TypesConfigPacker).
     *
     * @var array|string
     */
    private $typeConfigs;
    private TypeGeneratorOptions $options;
    private TypeBuilder $typeBuilder;
    private EventDispatcherInterface $dispatcher;

    public function __construct(
        array|string $typeConfigs,
        TypeBuilder $typeBuilder,
        EventDispatcherInterface $dispatcher,
        TypeGeneratorOptions $options
    ) {
        $this->typeConfigs = $typeConfigs;
        $this->typeBuilder = $typeBuilder;
        $this->dispatcher = $dispatcher;
        $this->options = $options;
    }

    public function compile(int $mode): array
    {
        $cacheDir = $this->getCacheDirOrDefault();
        $writeMode = $mode & self::MODE_WRITE;

        // Configure write mode
        if ($writeMode && file_exists($cacheDir)) {
            $fs = new Filesystem();
            $fs->remove($cacheDir);
        }

        // Generate classes
        $classes = [];
        foreach ($this->getTypeConfigs() as $name => $config) {
            $config['config']['name'] ??= $name;
            $config['config']['class_name'] = $config['class_name'];
            $classMap = $this->generateClass($config, $cacheDir, $mode);
            $classes[$classMap[0]] = $classMap[1];
        }

        // Create class map file
        if ($writeMode && $this->options->useClassMap && count($classes) > 0) {
            $content = "<?php\nreturn ".var_export($classes, true).';';

            // replaced hard-coded absolute paths by __DIR__
            // (see https://github.com/overblog/GraphQLBundle/issues/167)
            $content = str_replace(" => '$cacheDir", " => __DIR__ . '", $content);

            file_put_contents($this->getClassesMap(), $content);

            $this->loadClasses(true);
        }

        $this->dispatcher->dispatch(new SchemaCompiledEvent());

        return $classes;
    }

    /**
     * @return iterable<string, array>
     */
    private function getTypeConfigs(): iterable
    {
        if (!is_string($this->typeConfigs)) {
            yield from Processor::process($this->typeConfigs);

            return;
        }

        // A packed configuration is decoded a few types at a time, for the time of the compilation
        // only: nothing has to look at all types at once at this stage.
        foreach (TypesConfigPacker::unpackChunks($this->typeConfigs) as $typeConfigs) {
            yield from Processor::process($typeConfigs);
        }
    }

    public function generateClass(array $config, ?string $outputDirectory, int $mode = self::MODE_WRITE): array
    {
        $className = $config['config']['class_name'];
        $path = "$outputDirectory/$className.php";

        if (!($mode & self::MODE_MAPPING_ONLY)) {
            $phpFile = $this->typeBuilder->build($config['config'], $config['type']);

            if ($mode & self::MODE_WRITE) {
                if (($mode & self::MODE_OVERRIDE) || !file_exists($path)) {
                    $phpFile->save($path, $this->getCacheDirMask());
                }
            }
        }

        $namespace = $this->options->namespace;

        return ["$namespace\\$className", $path];
    }

    public function loadClasses(bool $forceReload = false): void
    {
        if ($this->options->useClassMap) {
            self::loadClassMap($this->getClassesMap(), $forceReload);
        }
    }

    /**
     * Registers the autoloader of the generated types from a class map file.
     *
     * This is static on purpose: it runs on every kernel boot, so it must not require
     * instantiating the generator (type builder, expression language, expression functions...).
     */
    public static function loadClassMap(string $classMapFile, bool $forceReload = false): void
    {
        if (!self::$classMapLoaded || $forceReload) {
            $classes = file_exists($classMapFile) ? require $classMapFile : [];

            /** @var ClassLoader $mapClassLoader */
            static $mapClassLoader = null;

            if (null === $mapClassLoader) {
                $mapClassLoader = new ClassLoader();
                $mapClassLoader->setClassMapAuthoritative(true);
            } else {
                $mapClassLoader->unregister();
            }

            $mapClassLoader->addClassMap($classes);
            $mapClassLoader->register();

            self::$classMapLoaded = true;
        }
    }

    public function getCacheDir(): ?string
    {
        return $this->options->cacheDir;
    }

    public function getCacheDirMask(): int
    {
        return $this->options->cacheDirMask;
    }

    public function getCacheBaseDir(): ?string
    {
        return $this->options->cacheBaseDir;
    }

    public function setCacheBaseDir(string $dir): void
    {
        $this->options->cacheBaseDir = $dir;
    }

    public function getCacheDirOrDefault(): string
    {
        return $this->options->cacheDir ?? $this->options->cacheBaseDir.'/overblog/graphql-bundle/__definitions__';
    }

    private function getClassesMap(): string
    {
        return $this->getCacheDirOrDefault().'/__classes.map';
    }
}
