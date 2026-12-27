<?php

declare(strict_types=1);

namespace Overblog\GraphQLBundle\Tests\DependencyInjection;

use Overblog\GraphQLBundle\DependencyInjection\OverblogGraphQLExtension;
use Overblog\GraphQLBundle\EventListener\ClassLoaderListener;
use Overblog\GraphQLBundle\ExpressionLanguage\ExpressionLanguage;
use Overblog\GraphQLBundle\Generator\Converter\ExpressionConverter;
use Overblog\GraphQLBundle\Generator\TypeBuilder;
use Overblog\GraphQLBundle\Generator\TypeGenerator;
use Overblog\GraphQLBundle\Generator\TypeGeneratorOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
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

    public function testVisibilityOptionsOfTheDefinitions(): void
    {
        // by default as before, the new behaviour is opt-in
        $container = $this->load([]);
        $this->assertTrue($container->getParameter('overblog_graphql.generated_types_as_services'));

        $container = $this->load(['definitions' => ['generated_types_as_services' => false]]);
        $this->assertFalse($container->getParameter('overblog_graphql.generated_types_as_services'));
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
