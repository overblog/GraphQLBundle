<?php

declare(strict_types=1);

namespace Overblog\GraphQLBundle\Tests\DependencyInjection;

use Overblog\GraphQLBundle\DependencyInjection\OverblogGraphQLExtension;
use Overblog\GraphQLBundle\EventListener\ClassLoaderListener;
use Overblog\GraphQLBundle\Executor\Executor;
use Overblog\GraphQLBundle\ExpressionLanguage\ExpressionLanguage;
use Overblog\GraphQLBundle\Generator\Converter\ExpressionConverter;
use Overblog\GraphQLBundle\Generator\TypeBuilder;
use Overblog\GraphQLBundle\Generator\TypeGenerator;
use Overblog\GraphQLBundle\Generator\TypeGeneratorOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Parameter;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\EventDispatcher;

use function sys_get_temp_dir;

final class OverblogGraphQLExtensionTest extends TestCase
{
    /**
     * The class map is loaded on kernel boot from a path of the container, and written by the generator
     * to a path of its own: they have to be the same file.
     */
    #[DataProvider('provideClassMapLocations')]
    public function testTheClassMapIsLoadedFromWhereTheGeneratorWritesIt(array $definitions, bool $loaded): void
    {
        $container = $this->load(['definitions' => $definitions]);
        $bag = $container->getParameterBag();

        /** @var string $namespace */
        $namespace = $container->getParameter('overblog_graphql.class_namespace');
        /** @var bool $useClassMap */
        $useClassMap = $container->getParameter('overblog_graphql.use_classloader_listener');
        /** @var string $kernelCacheDir */
        $kernelCacheDir = $container->getParameter('kernel.cache_dir');
        /** @var int|null $cacheDirMask */
        $cacheDirMask = $container->getParameter('overblog_graphql.cache_dir_permissions');

        $generator = new TypeGenerator(
            [],
            new TypeBuilder(new ExpressionConverter(new ExpressionLanguage()), $namespace),
            new EventDispatcher(),
            new TypeGeneratorOptions(
                $namespace,
                $bag->resolveValue($container->getParameter('overblog_graphql.cache_dir')),
                $useClassMap,
                $kernelCacheDir,
                $cacheDirMask,
            )
        );
        $classMapFile = $bag->resolveValue($container->getParameter('overblog_graphql.classes_map_file'));

        if (!$loaded) {
            $this->assertNull($classMapFile);
            $this->assertFalse($container->hasDefinition('overblog_graphql.event_listener.classloader_listener'));

            return;
        }

        $this->assertSame((fn () => $this->getClassesMap())->call($generator), $classMapFile);

        $listener = $container->getDefinition('overblog_graphql.event_listener.classloader_listener');
        $this->assertSame(ClassLoaderListener::class, $listener->getClass());
        $this->assertSame($classMapFile, $bag->resolveValue($listener->getArgument(1)));
    }

    public static function provideClassMapLocations(): iterable
    {
        yield 'default' => [[], true];
        yield 'own directory' => [['cache_dir' => '/var/graphql/types'], true];
        yield 'directory of the kernel' => [['cache_dir' => '%kernel.cache_dir%/types'], true];
        yield 'without class map' => [['use_classloader_listener' => false], false];
    }

    public function testNoDocumentCacheByDefault(): void
    {
        foreach ([[], ['document_cache' => false], ['document_cache' => null], ['document_cache' => ['pool' => null, 'lifetime' => 60]]] as $config) {
            $container = $this->load($config);

            $this->assertSame([], $container->getDefinition(Executor::class)->getArguments());
            $this->assertFalse($container->hasParameter('overblog_graphql.document_cache_validation'));
        }
    }

    /**
     * @param mixed $config
     */
    #[DataProvider('provideDocumentCacheConfigurations')]
    public function testDocumentCacheIsHandedToTheExecutor($config, ?bool $validation, ?int $lifetime, int $maxDocumentLength): void
    {
        $container = $this->load(['document_cache' => $config]);

        $this->assertEquals(
            [
                // created when a document is executed
                new ServiceClosureArgument(new Reference('app.cache.graphql')),
                // one namespace per build of the container
                new Parameter('container.build_id'),
                // false until the types tell (see TypeGeneratorPass)
                $validation ?? false,
                $lifetime,
                $maxDocumentLength,
                new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ],
            $container->getDefinition(Executor::class)->getArguments()
        );
        $this->assertSame($validation, $container->getParameter('overblog_graphql.document_cache_validation'));
    }

    public static function provideDocumentCacheConfigurations(): iterable
    {
        yield 'pool only' => ['app.cache.graphql', null, null, 16384];
        yield 'defaults' => [['pool' => 'app.cache.graphql'], null, null, 16384];
        yield 'explicit defaults' => [['pool' => 'app.cache.graphql', 'validation' => null, 'lifetime' => null], null, null, 16384];
        yield 'everything set' => [['pool' => 'app.cache.graphql', 'validation' => true, 'lifetime' => 3600, 'max_document_length' => 2048], true, 3600, 2048];
        yield 'validation not cached' => [['pool' => 'app.cache.graphql', 'validation' => false], false, null, 16384];
    }

    /**
     * @param mixed $config
     */
    #[DataProvider('provideInvalidDocumentCacheConfigurations')]
    public function testInvalidDocumentCacheConfigurationIsReported($config, string $message): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($message);

        $this->load(['document_cache' => $config]);
    }

    public static function provideInvalidDocumentCacheConfigurations(): iterable
    {
        yield 'enabled without pool' => [true, 'A cache pool is needed to cache documents: the pool must be the id of a cache pool service, got true.'];
        yield 'pool that is not a service id' => [['pool' => true], 'the pool must be the id of a cache pool service'];
        yield 'empty pool' => [['pool' => ''], 'the pool must be the id of a cache pool service'];
        yield 'no lifetime at all' => [['pool' => 'app.cache.graphql', 'lifetime' => 0], 'The lifetime must be a number of seconds greater than 0 or null'];
        yield 'lifetime that is not a number' => [['pool' => 'app.cache.graphql', 'lifetime' => '1 hour'], 'The lifetime must be a number of seconds greater than 0 or null'];
        yield 'validation that is not a choice' => [['pool' => 'app.cache.graphql', 'validation' => 'auto'], 'validation'];
        yield 'no document at all' => [['pool' => 'app.cache.graphql', 'max_document_length' => 0], 'max_document_length'];
    }

    /**
     * Documents are cached by the executor of the bundle: another one would silently ignore the option.
     */
    public function testDocumentCacheNeedsTheExecutorOfTheBundle(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The "overblog_graphql.document_cache" option is a feature of the default executor: it cannot be used with "app.executor" as "overblog_graphql.services.executor".');

        $this->load(['document_cache' => 'app.cache.graphql', 'services' => ['executor' => 'app.executor']]);
    }

    private function load(array $config): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);
        $container->setParameter('kernel.bundles', []);
        $container->setParameter('kernel.project_dir', __DIR__);
        $container->setParameter('kernel.cache_dir', sys_get_temp_dir().'/ogb-extension-test');

        (new OverblogGraphQLExtension())->load([$config], $container);

        return $container;
    }
}
